<?php

declare(strict_types=1);

namespace DailyPass\Subscription;

use PDO;

final class SubscriptionEventRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return bool true when this exact event was seen for the first time
     */
    public function recordIfNew(
        string $eventKey,
        string $subscriberId,
        string $status,
        ?int $eventMs,
        string $receivedAt,
    ): bool {
        $statement = $this->pdo->prepare(
            'INSERT OR IGNORE INTO subscription_events (event_key, subscriber_id, status, event_ms, received_at)
             VALUES (?, ?, ?, ?, ?)'
        );
        $statement->execute([$eventKey, $subscriberId, $status, $eventMs, $receivedAt]);

        return $statement->rowCount() === 1;
    }
}
