<?php

declare(strict_types=1);

namespace DailyPass\Subscription;

use PDO;

final class SubscriberRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $subscriberId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM subscribers WHERE subscriber_id = ?');
        $statement->execute([$subscriberId]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @return list<string>
     */
    public function activeSubscriberIds(): array
    {
        $statement = $this->pdo->query("SELECT subscriber_id FROM subscribers WHERE status = 'ACTIVE' ORDER BY subscriber_id");

        return array_map(static fn (array $row): string => (string) $row['subscriber_id'], $statement->fetchAll());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(int $limit = 100): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM subscribers ORDER BY updated_at DESC LIMIT ?');
        $statement->bindValue(1, $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    public function createPending(string $subscriberId, string $now): void
    {
        $statement = $this->pdo->prepare(
            "INSERT OR IGNORE INTO subscribers (subscriber_id, status, cycle, created_at, updated_at)
             VALUES (?, 'PENDING', 0, ?, ?)"
        );
        $statement->execute([$subscriberId, $now, $now]);
    }

    public function markPending(string $subscriberId, string $now): void
    {
        $statement = $this->pdo->prepare(
            "UPDATE subscribers
             SET status = 'PENDING', updated_at = ?, last_error = NULL
             WHERE subscriber_id = ? AND status = 'INACTIVE'"
        );
        $statement->execute([$now, $subscriberId]);
    }

    public function abandonPending(string $subscriberId, string $now, string $error): void
    {
        $statement = $this->pdo->prepare(
            "UPDATE subscribers
             SET status = 'INACTIVE', updated_at = ?, last_error = ?
             WHERE subscriber_id = ? AND status = 'PENDING'"
        );
        $statement->execute([$now, $error, $subscriberId]);
    }

    /**
     * @return array{cycle: int, transitioned: bool}
     */
    public function activate(string $subscriberId, string $now, ?int $eventMs = null): array
    {
        $subscriber = $this->find($subscriberId);

        if ($subscriber === null) {
            $statement = $this->pdo->prepare(
                "INSERT INTO subscribers
                    (subscriber_id, status, cycle, created_at, updated_at, activated_at, last_event_ms)
                 VALUES (?, 'ACTIVE', 1, ?, ?, ?, ?)"
            );
            $statement->execute([$subscriberId, $now, $now, $now, $eventMs]);

            return ['cycle' => 1, 'transitioned' => true];
        }

        $lastEventMs = $this->maxEventMs($subscriber, $eventMs);

        if ($subscriber['status'] === 'ACTIVE') {
            $statement = $this->pdo->prepare(
                'UPDATE subscribers SET updated_at = ?, last_event_ms = ? WHERE subscriber_id = ?'
            );
            $statement->execute([$now, $lastEventMs, $subscriberId]);

            return ['cycle' => (int) $subscriber['cycle'], 'transitioned' => false];
        }

        $cycle = (int) $subscriber['cycle'] + 1;
        $statement = $this->pdo->prepare(
            "UPDATE subscribers
             SET status = 'ACTIVE', cycle = ?, updated_at = ?, activated_at = ?,
                 deactivated_at = NULL, suspended_at = NULL, grace_until = NULL,
                 last_error = NULL, optout_sync_pending = 0, last_event_ms = ?
             WHERE subscriber_id = ?"
        );
        $statement->execute([$cycle, $now, $now, $lastEventMs, $subscriberId]);

        return ['cycle' => $cycle, 'transitioned' => true];
    }

    /**
     * @return array{cycle: int, transitioned: bool, existed: bool, optout_sync_pending: bool}
     */
    public function deactivate(
        string $subscriberId,
        string $now,
        bool $syncPending,
        ?int $eventMs = null,
    ): array {
        $subscriber = $this->find($subscriberId);

        if ($subscriber === null) {
            $statement = $this->pdo->prepare(
                "INSERT INTO subscribers
                    (subscriber_id, status, cycle, created_at, updated_at, deactivated_at, optout_sync_pending, last_event_ms)
                 VALUES (?, 'INACTIVE', 0, ?, ?, ?, ?, ?)"
            );
            $statement->execute([$subscriberId, $now, $now, $now, $syncPending ? 1 : 0, $eventMs]);

            return [
                'cycle' => 0,
                'transitioned' => false,
                'existed' => false,
                'optout_sync_pending' => $syncPending,
            ];
        }

        // SUSPENDED is still a live Platform subscription. A STOP from a suspended
        // subscriber must therefore still call the Platform opt-out and send the
        // goodbye SMS, otherwise the Platform would remain REGISTERED while we are
        // locally INACTIVE. ACTIVE/PENDING/SUSPENDED all count as a real transition.
        $wasSubscribed = in_array($subscriber['status'], ['ACTIVE', 'PENDING', 'SUSPENDED'], true);
        $pending = $wasSubscribed && $syncPending
            ? 1
            : ($syncPending ? (int) $subscriber['optout_sync_pending'] : 0);
        $lastEventMs = $this->maxEventMs($subscriber, $eventMs);

        $statement = $this->pdo->prepare(
            "UPDATE subscribers
             SET status = 'INACTIVE', updated_at = ?, deactivated_at = ?,
                 suspended_at = NULL, grace_until = NULL, optout_sync_pending = ?,
                 last_event_ms = ?
             WHERE subscriber_id = ?"
        );
        $statement->execute([$now, $now, $pending, $lastEventMs, $subscriberId]);

        return [
            'cycle' => (int) $subscriber['cycle'],
            'transitioned' => $wasSubscribed,
            'existed' => true,
            'optout_sync_pending' => $pending === 1,
        ];
    }

    public function markOptOutSynced(string $subscriberId, string $now): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE subscribers SET optout_sync_pending = 0, last_error = NULL, updated_at = ? WHERE subscriber_id = ?'
        );
        $statement->execute([$now, $subscriberId]);
    }

    public function markOptOutSyncFailed(string $subscriberId, string $now, string $error): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE subscribers SET optout_sync_pending = 1, last_error = ?, updated_at = ? WHERE subscriber_id = ?'
        );
        $statement->execute([$error, $now, $subscriberId]);
    }

    public function suspend(string $subscriberId, string $now, string $reason): void
    {
        $statement = $this->pdo->prepare(
            "UPDATE subscribers
             SET status = 'SUSPENDED', suspended_at = ?, updated_at = ?, grace_until = NULL, last_error = ?
             WHERE subscriber_id = ?"
        );
        $statement->execute([$now, $now, $reason, $subscriberId]);
    }

    public function setGraceUntil(string $subscriberId, string $graceUntil, string $now): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE subscribers SET grace_until = ?, updated_at = ? WHERE subscriber_id = ?'
        );
        $statement->execute([$graceUntil, $now, $subscriberId]);
    }

    public function clearGrace(string $subscriberId, string $now): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE subscribers SET grace_until = NULL, last_error = NULL, updated_at = ? WHERE subscriber_id = ?'
        );
        $statement->execute([$now, $subscriberId]);
    }

    public function touchLastEvent(string $subscriberId, string $now, ?int $eventMs): void
    {
        $subscriber = $this->find($subscriberId);
        if ($subscriber === null) {
            return;
        }

        $statement = $this->pdo->prepare(
            'UPDATE subscribers SET updated_at = ?, last_event_ms = ? WHERE subscriber_id = ?'
        );
        $statement->execute([$now, $this->maxEventMs($subscriber, $eventMs), $subscriberId]);
    }

    /**
     * @param array<string, mixed> $subscriber
     */
    private function maxEventMs(array $subscriber, ?int $eventMs): ?int
    {
        $current = $subscriber['last_event_ms'] === null ? null : (int) $subscriber['last_event_ms'];
        if ($current === null) {
            return $eventMs;
        }
        if ($eventMs === null) {
            return $current;
        }

        return max($current, $eventMs);
    }
}
