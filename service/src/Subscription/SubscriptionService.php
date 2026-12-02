<?php

declare(strict_types=1);

namespace DailyPass\Subscription;

use DailyPass\Config;
use DailyPass\Database;
use DailyPass\Exception\CarrierException;
use DailyPass\Exception\CarrierTransportException;
use DailyPass\Exception\ConflictException;
use DailyPass\Http\CarrierGateway;
use DailyPass\Sms\SmsService;
use DailyPass\Support\Clock;
use DailyPass\Support\SubscriberId;
use DailyPass\Support\Time;

final class SubscriptionService
{
    public function __construct(
        private readonly Database $database,
        private readonly SubscriberRepository $subscribers,
        private readonly CarrierGateway $carrier,
        private readonly SmsService $sms,
        private readonly Clock $clock,
        private readonly Config $config,
    ) {
    }

    /**
     * F1. The local status is PENDING while the Platform call is in flight. The
     * Platform may also push REGISTERED synchronously; both paths converge on
     * ACTIVE without creating a second subscription.
     *
     * @return array<string, mixed>
     */
    public function optIn(string $msisdn): array
    {
        SubscriberId::assertUserMsisdn($msisdn);
        $startedAt = $this->clock->now();
        $startedAtMs = Time::toMillis($startedAt);
        $now = Time::format($startedAt);

        $decision = $this->database->transactionImmediate(function () use ($msisdn, $now): array {
            $subscriber = $this->subscribers->find($msisdn);

            if ($subscriber !== null && $subscriber['status'] === SubscriberStatus::ACTIVE) {
                return ['proceed' => false, 'reason' => 'already_active'];
            }
            if ($subscriber !== null && $subscriber['status'] === SubscriberStatus::SUSPENDED) {
                throw new ConflictException('Subscriber is suspended and cannot self-subscribe');
            }
            if ($subscriber !== null && $subscriber['status'] === SubscriberStatus::PENDING) {
                throw new ConflictException('An opt-in for this subscriber is already in progress');
            }

            if ($subscriber === null) {
                $this->subscribers->createPending($msisdn, $now);
            } else {
                $this->subscribers->markPending($msisdn, $now);
            }

            return ['proceed' => true];
        });

        if ($decision['proceed'] === false) {
            return [
                'status' => SubscriberStatus::ACTIVE,
                'subscriber_id' => $msisdn,
                'already_active' => true,
                'message' => 'Subscriber is already active; no second subscription was created.',
            ];
        }

        try {
            $response = $this->carrier->sendSubscription($msisdn, '1');
        } catch (CarrierTransportException $exception) {
            $this->abandonPending($msisdn, 'Carrier transport error during opt-in');
            throw $exception;
        }

        $registered = $response->subscriptionStatus === null || $response->subscriptionStatus === 'REGISTERED';
        if (!$response->isSuccess() || !$registered) {
            $this->abandonPending($msisdn, 'Opt-in rejected: ' . $response->statusCode);
            throw new CarrierException('Carrier rejected the opt-in: ' . $response->statusCode);
        }

        // The opt-in start time is a state watermark: a delayed REGISTERED or
        // UNREGISTERED callback older than this request must not resurrect or
        // cancel the new subscription.
        $activation = $this->database->transactionImmediate(function () use ($msisdn, $startedAtMs): array {
            return $this->subscribers->activate(
                $msisdn,
                Time::format($this->clock->now()),
                $startedAtMs,
            );
        });

        // The Platform's synchronous REGISTERED notification may have won the
        // activation race. In that case cycle is already correct and dedupe keeps
        // the welcome SMS single-shot.
        $this->sms->welcome($msisdn, $activation['cycle'], $this->config->dailyAmount, $this->config->currency);

        return [
            'status' => SubscriberStatus::ACTIVE,
            'subscriber_id' => $msisdn,
            'already_active' => false,
            'cycle' => $activation['cycle'],
            'message' => 'Subscribed. Welcome SMS sent.',
        ];
    }

    /**
     * F4. Marking INACTIVE happens before the Platform opt-out call and before the
     * MO endpoint replies. The charge path takes the SQLite write lock around a
     * debit, so a charge either completes entirely before this opt-out or sees
     * INACTIVE and skips. No new charge can start after the opt-out commits.
     *
     * @return array<string, mixed>
     */
    public function optOutByUser(string $subscriberId): array
    {
        SubscriberId::assertPlatformId($subscriberId);

        $change = $this->database->transactionImmediate(function () use ($subscriberId): array {
            // Read the clock only after acquiring the write lock. If a charge is
            // in flight, this timestamp is after that charge committed. The event
            // timestamp also fences off delayed REGISTERED callbacks.
            $now = $this->clock->now();

            return $this->subscribers->deactivate(
                $subscriberId,
                Time::format($now),
                true,
                Time::toMillis($now),
            );
        });

        $shouldSync = $change['transitioned'] || $change['optout_sync_pending'];
        $platformSynced = !$shouldSync;

        if ($shouldSync) {
            try {
                $response = $this->carrier->sendSubscription($subscriberId, '0');
                $unregistered = $response->subscriptionStatus === null || $response->subscriptionStatus === 'UNREGISTERED';

                if ($response->isSuccess() && $unregistered) {
                    $syncedAt = Time::format($this->clock->now());
                    $this->database->transactionImmediate(
                        fn () => $this->subscribers->markOptOutSynced($subscriberId, $syncedAt),
                    );
                    $platformSynced = true;
                } else {
                    $this->recordOptOutFailure($subscriberId, 'Platform opt-out returned ' . $response->statusCode);
                }
            } catch (\Throwable) {
                $this->recordOptOutFailure($subscriberId, 'Platform opt-out transport error');
            }
        }

        if ($change['transitioned'] && $change['existed']) {
            $this->sms->goodbye($subscriberId, $change['cycle']);
        }

        return [
            'status' => SubscriberStatus::INACTIVE,
            'subscriber_id' => $subscriberId,
            'changed' => $change['transitioned'],
            'platform_synced' => $platformSynced,
        ];
    }

    private function abandonPending(string $msisdn, string $reason): void
    {
        $now = Time::format($this->clock->now());
        $this->database->transactionImmediate(
            fn () => $this->subscribers->abandonPending($msisdn, $now, $reason),
        );
    }

    private function recordOptOutFailure(string $subscriberId, string $reason): void
    {
        $now = Time::format($this->clock->now());
        $this->database->transactionImmediate(
            fn () => $this->subscribers->markOptOutSyncFailed($subscriberId, $now, $reason),
        );
    }
}
