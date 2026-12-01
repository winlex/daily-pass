<?php

declare(strict_types=1);

namespace DailyPass;

use PDO;

final class Database
{
    private PDO $pdo;

    public function __construct(string $path, int $busyTimeoutMs)
    {
        if ($path !== ':memory:') {
            $directory = dirname($path);
            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                throw new \RuntimeException('Unable to create the database directory');
            }
        }

        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA busy_timeout = ' . $busyTimeoutMs);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA synchronous = NORMAL');

        $this->migrate();
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * BEGIN IMMEDIATE acquires SQLite's write reservation before any read-modify-write
     * sequence. For a charge this lock is intentionally held across the Direct Debit
     * request so an opt-out and a charge are linearized, not interleaved.
     *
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

    private function migrate(): void
    {
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS subscribers (
    subscriber_id TEXT PRIMARY KEY,
    status TEXT NOT NULL CHECK (status IN ('PENDING', 'ACTIVE', 'INACTIVE', 'SUSPENDED')),
    cycle INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    activated_at TEXT,
    deactivated_at TEXT,
    suspended_at TEXT,
    grace_until TEXT,
    last_error TEXT,
    optout_sync_pending INTEGER NOT NULL DEFAULT 0,
    last_event_ms INTEGER
);

CREATE TABLE IF NOT EXISTS subscription_events (
    event_key TEXT PRIMARY KEY,
    subscriber_id TEXT NOT NULL,
    status TEXT NOT NULL,
    event_ms INTEGER,
    received_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS charges (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    subscriber_id TEXT NOT NULL,
    billing_day TEXT NOT NULL,
    external_trx_id TEXT NOT NULL UNIQUE,
    amount TEXT NOT NULL,
    currency TEXT NOT NULL,
    status TEXT NOT NULL,
    attempt_count INTEGER NOT NULL DEFAULT 0,
    next_retry_at TEXT,
    reference_id TEXT,
    internal_trx_id TEXT,
    last_status_code TEXT,
    last_status_detail TEXT,
    grace_until TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (subscriber_id, billing_day)
);

CREATE INDEX IF NOT EXISTS charges_by_day ON charges (billing_day, subscriber_id);
CREATE INDEX IF NOT EXISTS charges_by_subscriber ON charges (subscriber_id, billing_day DESC);

CREATE TABLE IF NOT EXISTS charge_attempts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    charge_id INTEGER NOT NULL,
    attempt_no INTEGER NOT NULL,
    external_trx_id TEXT NOT NULL,
    status_code TEXT NOT NULL,
    status_detail TEXT,
    reference_id TEXT,
    internal_trx_id TEXT,
    transport_ok INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    UNIQUE (charge_id, attempt_no),
    FOREIGN KEY (charge_id) REFERENCES charges(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS attempts_by_charge ON charge_attempts (charge_id, attempt_no);

CREATE TABLE IF NOT EXISTS sms_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    dedupe_key TEXT NOT NULL UNIQUE,
    subscriber_id TEXT NOT NULL,
    kind TEXT NOT NULL,
    message TEXT NOT NULL,
    status_code TEXT,
    request_id TEXT,
    created_at TEXT NOT NULL,
    sent_at TEXT
);

CREATE INDEX IF NOT EXISTS sms_by_subscriber ON sms_log (subscriber_id, created_at);
SQL);
    }
}
