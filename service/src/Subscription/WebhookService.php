<?php

declare(strict_types=1);

namespace DailyPass\Subscription;

use DailyPass\Config;
use DailyPass\Database;
use DailyPass\Exception\UnauthorizedException;
use DailyPass\Exception\ValidationException;
use DailyPass\Sms\SmsService;
use DailyPass\Support\Clock;
use DailyPass\Support\SubscriberId;
use DailyPass\Support\Time;

final class WebhookService
{
    private const STATUSES = ['REGISTERED', 'UNREGISTERED', 'PENDING', 'CHARGE'];

    public function __construct(
        private readonly Database $database,
        private readonly SubscriberRepository $subscribers,
        private readonly SubscriptionEventRepository $events,
        private readonly SmsService $sms,
        private readonly Clock $clock,
        private readonly Config $config,
    ) {
    }

    /**
     * F2. No webhook ever calls Direct Debit. Even a replayed or delayed event can
     * therefore only affect subscription state, never the money path.
     *
     * @param array<string, mixed> $payload
     * @return array{statusCode: string, statusDetail: string}
     */
    public function handleSubscriptionNotification(array $payload): array
    {
        $applicationId = isset($payload['applicationId']) ? (string) $payload['applicationId'] : '';
        if (!hash_equals($this->config->applicationId, $applicationId)) {
            throw new UnauthorizedException('Unknown applicationId');
        }

        $subscriberId = isset($payload['subscriberId']) ? (string) $payload['subscriberId'] : '';
        SubscriberId::assertPlatformId($subscriberId);

        $status = strtoupper(isset($payload['status']) ? (string) $payload['status'] : '');
        if (!in_array($status, self::STATUSES, true)) {
            throw new ValidationException('Unsupported subscription status');
        }

        $frequency = isset($payload['frequency']) ? (string) $payload['frequency'] : '';
        $version = isset($payload['version']) ? (string) $payload['version'] : '';
        $rawTimestamp = $payload['timeStamp'] ?? null;
        $eventMs = Time::parseEventMs($rawTimestamp);
        $receivedAt = Time::format($this->clock->now());

        $eventKey = hash('sha256', json_encode([
            'applicationId' => $applicationId,
            'subscriberId' => $subscriberId,
            'frequency' => $frequency,
            'status' => $status,
            'version' => $version,
            'timeStamp' => $rawTimestamp,
        ], JSON_THROW_ON_ERROR));

        $result = $this->database->transactionImmediate(function () use (
            $eventKey,
            $subscriberId,
            $status,
            $eventMs,
            $receivedAt,
        ): array {
            if (!$this->events->recordIfNew($eventKey, $subscriberId, $status, $eventMs, $receivedAt)) {
                return ['duplicate' => true, 'transitioned' => false, 'existed' => true, 'cycle' => 0];
            }

            $subscriber = $this->subscribers->find($subscriberId);
            $lastEventMs = $subscriber['last_event_ms'] ?? null;

            if (
                $subscriber !== null
                && $eventMs !== null
                && $lastEventMs !== null
                && $eventMs < (int) $lastEventMs
            ) {
                return ['duplicate' => false, 'stale' => true, 'transitioned' => false, 'existed' => true, 'cycle' => (int) $subscriber['cycle']];
            }

            if ($status === 'REGISTERED') {
                $activation = $this->subscribers->activate($subscriberId, $receivedAt, $eventMs);
                return [
                    'duplicate' => false,
                    'transitioned' => $activation['transitioned'],
                    'existed' => $subscriber !== null,
                    'cycle' => $activation['cycle'],
                ];
            }

            if ($status === 'UNREGISTERED') {
                $change = $this->subscribers->deactivate($subscriberId, $receivedAt, false, $eventMs);
                return [
                    'duplicate' => false,
                    'transitioned' => $change['transitioned'],
                    'existed' => $change['existed'],
                    'cycle' => $change['cycle'],
                ];
            }

            if ($status === 'PENDING' && $subscriber === null) {
                $this->subscribers->createPending($subscriberId, $receivedAt);
                $this->subscribers->touchLastEvent($subscriberId, $receivedAt, $eventMs);
            } else {
                $this->subscribers->touchLastEvent($subscriberId, $receivedAt, $eventMs);
            }

            return ['duplicate' => false, 'transitioned' => false, 'existed' => $subscriber !== null, 'cycle' => (int) ($subscriber['cycle'] ?? 0)];
        });

        if (
            $status === 'UNREGISTERED'
            && !$result['duplicate']
            && !($result['stale'] ?? false)
            && $result['transitioned']
            && $result['existed']
        ) {
            $this->sms->goodbye($subscriberId, $result['cycle']);
        }

        return ['statusCode' => 'S1000', 'statusDetail' => 'Success'];
    }
}
