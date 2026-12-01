<?php

declare(strict_types=1);

namespace DailyPass\Billing;

use PDO;

final class ChargeRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM charges WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByDay(string $subscriberId, string $billingDay): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM charges WHERE subscriber_id = ? AND billing_day = ?');
        $statement->execute([$subscriberId, $billingDay]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forSubscriber(string $subscriberId, ?string $billingDay = null, int $limit = 100): array
    {
        if ($billingDay !== null) {
            $statement = $this->pdo->prepare(
                'SELECT * FROM charges WHERE subscriber_id = ? AND billing_day = ? ORDER BY id DESC LIMIT ?'
            );
            $statement->bindValue(1, $subscriberId);
            $statement->bindValue(2, $billingDay);
            $statement->bindValue(3, $limit, PDO::PARAM_INT);
            $statement->execute();

            return $statement->fetchAll();
        }

        $statement = $this->pdo->prepare('SELECT * FROM charges WHERE subscriber_id = ? ORDER BY billing_day DESC, id DESC LIMIT ?');
        $statement->bindValue(1, $subscriberId);
        $statement->bindValue(2, $limit, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function attemptsForCharge(int $chargeId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM charge_attempts WHERE charge_id = ? ORDER BY attempt_no');
        $statement->execute([$chargeId]);

        return $statement->fetchAll();
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO charges
                (subscriber_id, billing_day, external_trx_id, amount, currency, status,
                 attempt_count, next_retry_at, reference_id, internal_trx_id,
                 last_status_code, last_status_detail, grace_until, created_at, updated_at)
             VALUES
                (:subscriber_id, :billing_day, :external_trx_id, :amount, :currency, :status,
                 :attempt_count, :next_retry_at, :reference_id, :internal_trx_id,
                 :last_status_code, :last_status_detail, :grace_until, :created_at, :updated_at)'
        );
        $statement->execute([
            'subscriber_id' => $data['subscriber_id'],
            'billing_day' => $data['billing_day'],
            'external_trx_id' => $data['external_trx_id'],
            'amount' => $data['amount'],
            'currency' => $data['currency'],
            'status' => $data['status'],
            'attempt_count' => $data['attempt_count'] ?? 0,
            'next_retry_at' => $data['next_retry_at'] ?? null,
            'reference_id' => $data['reference_id'] ?? null,
            'internal_trx_id' => $data['internal_trx_id'] ?? null,
            'last_status_code' => $data['last_status_code'] ?? null,
            'last_status_detail' => $data['last_status_detail'] ?? null,
            'grace_until' => $data['grace_until'] ?? null,
            'created_at' => $data['created_at'],
            'updated_at' => $data['updated_at'],
        ]);

        $charge = $this->findById((int) $this->pdo->lastInsertId());
        if ($charge === null) {
            throw new \RuntimeException('Failed to read the created charge');
        }

        return $charge;
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function update(int $id, array $fields): void
    {
        $allowed = [
            'status',
            'attempt_count',
            'next_retry_at',
            'reference_id',
            'internal_trx_id',
            'last_status_code',
            'last_status_detail',
            'grace_until',
            'updated_at',
        ];

        $sets = [];
        $values = [];
        foreach ($fields as $field => $value) {
            if (!in_array($field, $allowed, true)) {
                throw new \LogicException('Unsupported charge field: ' . $field);
            }
            $sets[] = $field . ' = ?';
            $values[] = $value;
        }

        if ($sets === []) {
            return;
        }

        $values[] = $id;
        $statement = $this->pdo->prepare('UPDATE charges SET ' . implode(', ', $sets) . ' WHERE id = ?');
        $statement->execute($values);
    }

    public function addAttempt(
        int $chargeId,
        int $attemptNo,
        string $externalTrxId,
        string $statusCode,
        ?string $statusDetail,
        ?string $referenceId,
        ?string $internalTrxId,
        bool $transportOk,
        string $createdAt,
    ): void {
        $statement = $this->pdo->prepare(
            'INSERT INTO charge_attempts
                (charge_id, attempt_no, external_trx_id, status_code, status_detail,
                 reference_id, internal_trx_id, transport_ok, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([
            $chargeId,
            $attemptNo,
            $externalTrxId,
            $statusCode,
            $statusDetail,
            $referenceId,
            $internalTrxId,
            $transportOk ? 1 : 0,
            $createdAt,
        ]);
    }
}
