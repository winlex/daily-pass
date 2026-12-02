<?php

declare(strict_types=1);

namespace DailyPass\Billing;

use DailyPass\Config;
use DailyPass\Database;
use DailyPass\Exception\CarrierTransportException;
use DailyPass\Http\CarrierGateway;
use DailyPass\Http\CarrierResponse;
use DailyPass\Sms\SmsService;
use DailyPass\Subscription\SubscriberRepository;
use DailyPass\Subscription\SubscriberStatus;
use DailyPass\Support\Clock;
use DailyPass\Support\IdempotencyKey;
use DailyPass\Support\SubscriberId;
use DailyPass\Support\Time;

final class ChargeService
{
    public function __construct(
        private readonly Database $database,
        private readonly SubscriberRepository $subscribers,
        private readonly ChargeRepository $charges,
        private readonly CarrierGateway $carrier,
        private readonly SmsService $sms,
        private readonly Clock $clock,
        private readonly Config $config,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function charge(string $subscriberId, ?string $billingDay = null, bool $forceRetry = false): array
    {
        SubscriberId::assertPlatformId($subscriberId);

        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $nowSql = Time::format($now);
        $billingDay ??= Time::billingDay($now, $this->config->timezone);
        Time::assertBillingDay($billingDay);

        $result = $this->database->transactionImmediate(function () use (
            $subscriberId,
            $billingDay,
            $forceRetry,
            $now,
            $nowSql,
        ): array {
            $subscriber = $this->subscribers->find($subscriberId);
            if ($subscriber === null) {
                return ['outcome' => 'skipped', 'reason' => 'unknown_subscriber'];
            }
            if ($subscriber['status'] !== SubscriberStatus::ACTIVE) {
                return ['outcome' => 'skipped', 'reason' => 'not_active'];
            }

            $charge = $this->charges->findByDay($subscriberId, $billingDay);

            if ($charge !== null) {
                if (in_array($charge['status'], ChargeStatus::TERMINAL, true)) {
                    return [
                        'outcome' => 'skipped',
                        'reason' => 'already_terminal',
                        'charge_id' => (int) $charge['id'],
                        'charge_status' => $charge['status'],
                        'reference_id' => $charge['reference_id'],
                        'external_trx_id' => $charge['external_trx_id'],
                        'amount' => $charge['amount'],
                        'currency' => $charge['currency'],
                    ];
                }

                if ($charge['status'] === ChargeStatus::IN_PROGRESS) {
                    // Should not occur: IN_PROGRESS is never committed. Refusing to
                    // race an unknown in-flight attempt is the money-safe choice.
                    return ['outcome' => 'skipped', 'reason' => 'charge_in_progress'];
                }

                if ($charge['status'] === ChargeStatus::RETRY_SCHEDULED) {
                    if (!$forceRetry && $charge['next_retry_at'] !== null && $charge['next_retry_at'] > $nowSql) {
                        return [
                            'outcome' => 'skipped',
                            'reason' => 'retry_backoff',
                            'next_retry_at' => $charge['next_retry_at'],
                        ];
                    }
                    if ((int) $charge['attempt_count'] >= $this->config->maxChargeAttempts) {
                        return ['outcome' => 'skipped', 'reason' => 'retry_limit_reached'];
                    }
                }

                $externalTrxId = (string) $charge['external_trx_id'];
                $amount = (string) $charge['amount'];
                $currency = (string) $charge['currency'];
                $attemptNo = (int) $charge['attempt_count'] + 1;

                $this->charges->update((int) $charge['id'], [
                    'status' => ChargeStatus::IN_PROGRESS,
                    'attempt_count' => $attemptNo,
                    'next_retry_at' => null,
                    'updated_at' => $nowSql,
                ]);
            } else {
                $externalTrxId = IdempotencyKey::daily(
                    $this->config->applicationId,
                    $subscriberId,
                    $billingDay,
                );
                $amount = $this->config->dailyAmount;
                $currency = $this->config->currency;
                $attemptNo = 1;

                $charge = $this->charges->create([
                    'subscriber_id' => $subscriberId,
                    'billing_day' => $billingDay,
                    'external_trx_id' => $externalTrxId,
                    'amount' => $amount,
                    'currency' => $currency,
                    'status' => ChargeStatus::IN_PROGRESS,
                    'attempt_count' => 1,
                    'created_at' => $nowSql,
                    'updated_at' => $nowSql,
                ]);
            }

            try {
                $response = $this->carrier->directDebit($externalTrxId, $subscriberId, $amount, $currency);
            } catch (CarrierTransportException) {
                $this->charges->addAttempt(
                    (int) $charge['id'],
                    $attemptNo,
                    $externalTrxId,
                    'TRANSPORT_ERROR',
                    'Carrier transport error',
                    null,
                    null,
                    false,
                    $nowSql,
                );

                return $this->scheduleRetry(
                    $charge,
                    $attemptNo,
                    $now,
                    'TRANSPORT_ERROR',
                    'Carrier transport error',
                    ChargeStatus::MANUAL_REVIEW,
                    false,
                );
            }

            $this->charges->addAttempt(
                (int) $charge['id'],
                $attemptNo,
                $externalTrxId,
                $response->statusCode,
                $response->statusDetail,
                $response->referenceId,
                $response->internalTrxId,
                true,
                $nowSql,
            );

            return $this->applyResponse($subscriberId, $charge, $attemptNo, $now, $response);
        });

        // The receipt is at-most-once per charge id. Sending it after the money
        // transaction means an SMS failure can never roll back a charge. The
        // terminal-success branch also lets a later job re-run repair a receipt
        // that was lost because the process died after committing the charge.
        $sendReceipt = ($result['outcome'] ?? null) === 'charged'
            || (
                ($result['outcome'] ?? null) === 'skipped'
                && ($result['charge_status'] ?? null) === ChargeStatus::SUCCESS
                && ($result['reference_id'] ?? null) !== null
                && ($result['reference_id'] ?? '') !== ''
            );

        if ($sendReceipt) {
            $this->sms->receipt(
                $subscriberId,
                (int) $result['charge_id'],
                $billingDay,
                (string) $result['amount'],
                (string) $result['currency'],
                (string) $result['reference_id'],
            );
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $charge
     * @return array<string, mixed>
     */
    private function applyResponse(
        string $subscriberId,
        array $charge,
        int $attemptNo,
        \DateTimeImmutable $now,
        CarrierResponse $response,
    ): array {
        $nowSql = Time::format($now);
        $base = [
            'charge_id' => (int) $charge['id'],
            'external_trx_id' => (string) $charge['external_trx_id'],
            'status_code' => $response->statusCode,
        ];

        if ($response->statusCode === 'S1000') {
            $this->charges->update((int) $charge['id'], [
                'status' => ChargeStatus::SUCCESS,
                'next_retry_at' => null,
                'reference_id' => $response->referenceId,
                'internal_trx_id' => $response->internalTrxId,
                'last_status_code' => $response->statusCode,
                'last_status_detail' => $response->statusDetail,
                'updated_at' => $nowSql,
            ]);
            $this->subscribers->clearGrace($subscriberId, $nowSql);

            return $base + [
                'outcome' => 'charged',
                'reference_id' => (string) ($response->referenceId ?? ''),
                'amount' => (string) $charge['amount'],
                'currency' => (string) $charge['currency'],
            ];
        }

        if ($response->statusCode === 'E1308') {
            $this->charges->update((int) $charge['id'], [
                'status' => ChargeStatus::PERMANENT_FAILED,
                'next_retry_at' => null,
                'last_status_code' => $response->statusCode,
                'last_status_detail' => $response->statusDetail,
                'updated_at' => $nowSql,
            ]);
            $this->subscribers->suspend($subscriberId, $nowSql, 'Permanent charging error: E1308');

            return $base + ['outcome' => 'permanent_failed'];
        }

        if ($response->statusCode === 'E1337') {
            // The Platform says this logical daily charge already exists. Never
            // retry and never send a second receipt; the duplicate itself proves
            // the key did its job.
            $this->charges->update((int) $charge['id'], [
                'status' => ChargeStatus::DUPLICATE,
                'next_retry_at' => null,
                'reference_id' => $response->referenceId,
                'internal_trx_id' => $response->internalTrxId,
                'last_status_code' => $response->statusCode,
                'last_status_detail' => $response->statusDetail,
                'updated_at' => $nowSql,
            ]);

            return $base + [
                'outcome' => 'duplicate',
                'reference_id' => $response->referenceId,
            ];
        }

        if (in_array($response->statusCode, ['E1326', 'E1318'], true)) {
            return $this->scheduleRetry(
                $charge,
                $attemptNo,
                $now,
                $response->statusCode,
                $response->statusDetail,
                ChargeStatus::RETRY_EXHAUSTED,
                true,
            );
        }

        // Unknown codes are deliberately not retried. Retrying an unknown money
        // operation is how double charges happen; a human should reconcile it.
        $this->charges->update((int) $charge['id'], [
            'status' => ChargeStatus::MANUAL_REVIEW,
            'next_retry_at' => null,
            'last_status_code' => $response->statusCode,
            'last_status_detail' => $response->statusDetail,
            'updated_at' => $nowSql,
        ]);

        return $base + ['outcome' => 'manual_review'];
    }

    /**
     * @param array<string, mixed> $charge
     * @return array<string, mixed>
     */
    private function scheduleRetry(
        array $charge,
        int $attemptNo,
        \DateTimeImmutable $now,
        string $statusCode,
        string $statusDetail,
        string $finalStatus,
        bool $applyGrace,
    ): array {
        $nowSql = Time::format($now);
        $base = [
            'charge_id' => (int) $charge['id'],
            'external_trx_id' => (string) $charge['external_trx_id'],
            'status_code' => $statusCode,
        ];

        if ($attemptNo < $this->config->maxChargeAttempts) {
            $backoffIndex = min($attemptNo - 1, count($this->config->retryBackoffSeconds) - 1);
            $nextRetryAt = Time::format(Time::addSeconds($now, $this->config->retryBackoffSeconds[$backoffIndex]));

            $this->charges->update((int) $charge['id'], [
                'status' => ChargeStatus::RETRY_SCHEDULED,
                'next_retry_at' => $nextRetryAt,
                'last_status_code' => $statusCode,
                'last_status_detail' => $statusDetail,
                'updated_at' => $nowSql,
            ]);

            return $base + [
                'outcome' => 'retry_scheduled',
                'next_retry_at' => $nextRetryAt,
                'attempt_no' => $attemptNo,
            ];
        }

        $graceUntil = Time::format(Time::addDays($now, $this->config->graceDays));
        $this->charges->update((int) $charge['id'], [
            'status' => $finalStatus,
            'next_retry_at' => null,
            'last_status_code' => $statusCode,
            'last_status_detail' => $statusDetail,
            'grace_until' => $applyGrace ? $graceUntil : null,
            'updated_at' => $nowSql,
        ]);

        if ($applyGrace) {
            $this->subscribers->setGraceUntil((string) $charge['subscriber_id'], $graceUntil, $nowSql);
        }

        return $base + [
            'outcome' => $applyGrace ? 'retry_exhausted' : 'manual_review',
            'attempt_no' => $attemptNo,
            'grace_until' => $applyGrace ? $graceUntil : null,
        ];
    }
}
