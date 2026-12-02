<?php

declare(strict_types=1);

namespace PlatformMock;

use PDO;

final class Db
{
    private PDO $pdo;

    public function __construct(string $path, private readonly Config $config)
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to create the mock database directory');
        }

        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->migrate();
        $this->seedSettings();
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function setting(string $key): ?string
    {
        $statement = $this->pdo->prepare('SELECT value FROM settings WHERE key = ?');
        $statement->execute([$key]);
        $value = $statement->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    /**
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    public function transactionImmediate(callable $callback): mixed
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $callback($this->pdo);
            $this->pdo->exec('COMMIT');
            return $result;
        } catch (\Throwable $exception) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (\Throwable) {
                // Preserve the original failure.
            }
            throw $exception;
        }
    }

    public function setSetting(string $key, string $value): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO settings (key, value) VALUES (?, ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value'
        );
        $statement->execute([$key, $value]);
    }

    public function chargeStatus(): string
    {
        return $this->setting('charge_status') ?? $this->config->defaultChargeStatus;
    }

    /**
     * A per-subscriber override lets the demo change one subscriber's charge
     * result without changing the global mock status for every other ACTIVE
     * subscriber.
     */
    public function chargeStatusFor(string $subscriberId): string
    {
        $statement = $this->pdo->prepare(
            'SELECT status_code FROM charge_status_overrides WHERE subscriber_id = ?'
        );
        $statement->execute([$subscriberId]);
        $value = $statement->fetchColumn();

        return $value === false ? $this->chargeStatus() : (string) $value;
    }

    public function setChargeStatusOverride(string $subscriberId, ?string $statusCode): void
    {
        if ($statusCode === null) {
            $statement = $this->pdo->prepare('DELETE FROM charge_status_overrides WHERE subscriber_id = ?');
            $statement->execute([$subscriberId]);
            return;
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO charge_status_overrides (subscriber_id, status_code) VALUES (?, ?)
             ON CONFLICT(subscriber_id) DO UPDATE SET status_code = excluded.status_code'
        );
        $statement->execute([$subscriberId, $statusCode]);
    }

    public function autoPush(): bool
    {
        return ($this->setting('auto_push') ?? ($this->config->autoPush ? '1' : '0')) === '1';
    }

    public function chargeDelayMs(): int
    {
        return max(0, min(10_000, (int) ($this->setting('charge_delay_ms') ?? '0')));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function subscription(string $subscriberId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM subscriptions WHERE subscriber_id = ?');
        $statement->execute([$subscriberId]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    public function upsertSubscription(string $subscriberId, string $status): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO subscriptions (subscriber_id, status, updated_at) VALUES (?, ?, ?)
             ON CONFLICT(subscriber_id) DO UPDATE SET status = excluded.status, updated_at = excluded.updated_at'
        );
        $statement->execute([$subscriberId, $status, self::now()]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function debit(string $externalTrxId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM debits WHERE external_trx_id = ?');
        $statement->execute([$externalTrxId]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    public function recordSms(string $destination, string $message, string $requestId): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO sms (destination, message, request_id, created_at) VALUES (?, ?, ?, ?)'
        );
        $statement->execute([$destination, $message, $requestId, self::now()]);
    }

    /**
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $settings = [];
        foreach ($this->pdo->query('SELECT key, value FROM settings ORDER BY key')->fetchAll() as $row) {
            $settings[$row['key']] = $row['value'];
        }

        $subscriptions = $this->pdo->query('SELECT * FROM subscriptions ORDER BY updated_at DESC LIMIT 50')->fetchAll();
        $debits = $this->pdo->query('SELECT * FROM debits ORDER BY updated_at DESC LIMIT 50')->fetchAll();
        $sms = $this->pdo->query('SELECT * FROM sms ORDER BY id DESC LIMIT 50')->fetchAll();
        $overrides = $this->pdo->query(
            'SELECT * FROM charge_status_overrides ORDER BY subscriber_id'
        )->fetchAll();

        return [
            'settings' => $settings,
            'charge_status_overrides' => $overrides,
            'subscriptions' => $subscriptions,
            'debits' => $debits,
            'sms' => $sms,
            'callback_url' => $this->config->serviceCallbackUrl,
            'mo_url' => $this->config->serviceMoUrl,
        ];
    }

    public function reset(): void
    {
        $this->pdo->exec('DELETE FROM subscriptions');
        $this->pdo->exec('DELETE FROM debits');
        $this->pdo->exec('DELETE FROM sms');
        $this->pdo->exec('DELETE FROM charge_status_overrides');
        $this->pdo->exec('DELETE FROM settings');
        $this->seedSettings();
    }

    public static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }

    private function seedSettings(): void
    {
        $defaults = [
            'charge_status' => $this->config->defaultChargeStatus,
            'auto_push' => $this->config->autoPush ? '1' : '0',
            'charge_delay_ms' => '0',
        ];

        $statement = $this->pdo->prepare('INSERT OR IGNORE INTO settings (key, value) VALUES (?, ?)');
        foreach ($defaults as $key => $value) {
            $statement->execute([$key, $value]);
        }
    }

    private function migrate(): void
    {
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS settings (
    key TEXT PRIMARY KEY,
    value TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS subscriptions (
    subscriber_id TEXT PRIMARY KEY,
    status TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS charge_status_overrides (
    subscriber_id TEXT PRIMARY KEY,
    status_code TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS debits (
    external_trx_id TEXT PRIMARY KEY,
    subscriber_id TEXT NOT NULL,
    amount TEXT NOT NULL,
    currency TEXT NOT NULL,
    status_code TEXT NOT NULL,
    status_detail TEXT NOT NULL,
    reference_id TEXT,
    internal_trx_id TEXT,
    request_count INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS sms (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    destination TEXT NOT NULL,
    message TEXT NOT NULL,
    request_id TEXT NOT NULL,
    created_at TEXT NOT NULL
);
SQL);
    }
}
