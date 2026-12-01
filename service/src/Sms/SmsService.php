<?php

declare(strict_types=1);

namespace DailyPass\Sms;

use DailyPass\Http\CarrierGateway;
use DailyPass\Support\Clock;
use DailyPass\Support\Time;
use PDO;

final class SmsService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly CarrierGateway $carrier,
        private readonly Clock $clock,
    ) {
    }

    public function welcome(string $subscriberId, int $cycle, string $amount, string $currency): void
    {
        $this->sendOnce(
            dedupeKey: 'welcome:' . $subscriberId . ':' . $cycle,
            subscriberId: $subscriberId,
            kind: 'WELCOME',
            message: sprintf('Welcome to Daily Pass. Daily fee: %s %s. Reply STOP to cancel.', $amount, $currency),
        );
    }

    public function receipt(
        string $subscriberId,
        int $chargeId,
        string $billingDay,
        string $amount,
        string $currency,
        string $referenceId,
    ): void {
        $this->sendOnce(
            dedupeKey: 'receipt:charge:' . $chargeId,
            subscriberId: $subscriberId,
            kind: 'RECEIPT',
            message: sprintf(
                'Daily Pass receipt: %s %s charged for %s. Reference: %s.',
                $amount,
                $currency,
                $billingDay,
                $referenceId,
            ),
        );
    }

    public function goodbye(string $subscriberId, int $cycle): void
    {
        $this->sendOnce(
            dedupeKey: 'goodbye:' . $subscriberId . ':' . $cycle,
            subscriberId: $subscriberId,
            kind: 'GOODBYE',
            message: 'Daily Pass is cancelled. You will not be charged again. Reply STOP at any time.',
        );
    }

    /**
     * At-most-once SMS: the dedupe key is claimed before the carrier call. A crash
     * or carrier failure may lose one message, but can never send the same logical
     * receipt twice. Money state is never rolled back because of an SMS failure.
     *
     * @return array<string, mixed>|null
     */
    public function sendOnce(
        string $dedupeKey,
        string $subscriberId,
        string $kind,
        string $message,
    ): ?array {
        $now = Time::format($this->clock->now());

        $insert = $this->pdo->prepare(
            'INSERT OR IGNORE INTO sms_log (dedupe_key, subscriber_id, kind, message, created_at)
             VALUES (?, ?, ?, ?, ?)'
        );
        $insert->execute([$dedupeKey, $subscriberId, $kind, $message, $now]);

        if ($insert->rowCount() === 0) {
            return null;
        }

        $id = (int) $this->pdo->lastInsertId();

        try {
            $response = $this->carrier->sendSms($subscriberId, $message);
            $update = $this->pdo->prepare(
                'UPDATE sms_log SET status_code = ?, request_id = ?, sent_at = ? WHERE id = ?'
            );
            $update->execute([
                $response->statusCode,
                $response->requestId,
                $response->isSuccess() ? Time::format($this->clock->now()) : null,
                $id,
            ]);
        } catch (\Throwable) {
            $update = $this->pdo->prepare('UPDATE sms_log SET status_code = ? WHERE id = ?');
            $update->execute(['TRANSPORT_ERROR', $id]);
            error_log('SMS delivery failed; kind=' . $kind);
        }

        $statement = $this->pdo->prepare('SELECT * FROM sms_log WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }
}
