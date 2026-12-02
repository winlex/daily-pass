<?php

declare(strict_types=1);

namespace PlatformMock;

final class MockApp
{
    private readonly Db $db;

    public function __construct(private readonly Config $config)
    {
        $this->db = new Db($config->dbPath, $config);
    }

    public function handle(): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $path = is_string($path) ? $path : '/';
        $path = $path === '/' ? '/' : rtrim($path, '/');

        header('X-Content-Type-Options: nosniff');

        try {
            if ($method === 'GET' && $path === '/healthz') {
                $this->db->pdo()->query('SELECT 1');
                $this->json(['status' => 'ok']);
                return;
            }

            if ($method === 'GET' && $path === '/') {
                header('Content-Type: text/html; charset=utf-8');
                require __DIR__ . '/../views/home.php';
                return;
            }

            if ($method === 'POST' && $path === '/subscription/send') {
                $this->subscriptionSend();
                return;
            }

            if ($method === 'POST' && $path === '/sms/send') {
                $this->smsSend();
                return;
            }

            if ($method === 'POST' && $path === '/caas/direct/debit') {
                $this->directDebit();
                return;
            }

            if ($method === 'POST' && $path === '/mock/settings') {
                $this->updateSettings();
                return;
            }

            if ($method === 'POST' && $path === '/mock/subscriber-status') {
                $this->updateSubscriberStatus();
                return;
            }

            if ($method === 'GET' && $path === '/mock/state') {
                $this->json($this->db->state());
                return;
            }

            if ($method === 'POST' && $path === '/mock/notifications/push') {
                $this->pushNotification();
                return;
            }

            if ($method === 'POST' && $path === '/mock/mo') {
                $this->sendMo();
                return;
            }

            if ($method === 'POST' && $path === '/mock/reset') {
                $this->db->reset();
                $this->json($this->db->state());
                return;
            }

            $this->json(['error' => 'Route not found'], 404);
        } catch (\InvalidArgumentException $exception) {
            $this->json(['error' => $exception->getMessage()], 422);
        } catch (\Throwable $exception) {
            error_log('Mock request error: ' . $exception::class . ': ' . $exception->getMessage());
            $this->json(['error' => 'Mock internal error'], 500);
        }
    }

    private function subscriptionSend(): void
    {
        $body = $this->jsonBody();
        if (!$this->authorized($body)) {
            $this->json(['statusCode' => 'E1001', 'statusDetail' => 'Invalid credentials']);
            return;
        }

        $action = $body['action'] ?? null;
        if (!is_string($action) || !in_array($action, ['0', '1'], true)) {
            throw new \InvalidArgumentException('action must be "0" or "1"');
        }

        $subscriberId = $this->subscriberId($body);
        $status = $action === '1' ? 'REGISTERED' : 'UNREGISTERED';
        $this->db->upsertSubscription($subscriberId, $status);

        $requestId = (string) round(microtime(true) * 1000);
        $timeStamp = $requestId;

        if ($this->db->autoPush()) {
            try {
                $result = HttpClient::postJson($this->config->serviceCallbackUrl, [
                    'applicationId' => $this->config->applicationId,
                    'subscriberId' => $subscriberId,
                    'frequency' => 'DAILY',
                    'status' => $status,
                    'version' => '1.0',
                    'timeStamp' => $timeStamp,
                ], $this->config->httpTimeoutSeconds);
                $delivered = $result['http_status'] >= 200 && $result['http_status'] < 300;
                $this->db->setSetting('last_callback_error', $delivered ? '' : 'HTTP ' . $result['http_status']);
            } catch (\Throwable) {
                // A failed callback is not a subscription failure. The service can
                // still be driven by its own opt-in/opt-out code path.
                $this->db->setSetting('last_callback_error', 'transport error');
            }
        }

        $this->json([
            'version' => '1.0',
            'requestId' => $requestId,
            'statusCode' => 'S1000',
            'statusDetail' => 'SUCCESS',
            'subscriptionStatus' => $status,
        ]);
    }

    private function smsSend(): void
    {
        $body = $this->jsonBody();
        if (!$this->authorized($body)) {
            $this->json(['statusCode' => 'E1001', 'statusDetail' => 'Invalid credentials']);
            return;
        }

        $message = $body['message'] ?? null;
        if (!is_string($message) || trim($message) === '' || strlen($message) > 2000) {
            throw new \InvalidArgumentException('message must be a non-empty string');
        }

        $destinations = $body['destinationAddresses'] ?? null;
        if (!is_array($destinations) || $destinations === []) {
            throw new \InvalidArgumentException('destinationAddresses must be a non-empty array');
        }

        $requestId = (string) random_int(100_000, 999_999);
        foreach ($destinations as $destination) {
            if (!is_string($destination) || preg_match('/^tel:[\x21-\x7E]{1,128}$/D', $destination) !== 1) {
                throw new \InvalidArgumentException('destinationAddresses contains an invalid subscriberId');
            }
            $this->db->recordSms($destination, $message, $requestId);
        }

        $this->json([
            'statusCode' => 'S1000',
            'statusDetail' => 'Success',
            'requestId' => $requestId,
        ]);
    }

    private function directDebit(): void
    {
        $body = $this->jsonBody();
        if (!$this->authorized($body)) {
            $this->json(['statusCode' => 'E1001', 'statusDetail' => 'Invalid credentials']);
            return;
        }

        $externalTrxId = $body['externalTrxId'] ?? null;
        if (!is_string($externalTrxId) || preg_match('/^[\x21-\x7E]{1,128}$/D', $externalTrxId) !== 1) {
            throw new \InvalidArgumentException('externalTrxId is invalid');
        }

        $subscriberId = $this->subscriberId($body);

        $amount = $body['amount'] ?? null;
        if (!is_string($amount) || preg_match('/^(0|[1-9]\d{0,8})\.\d{2}$/D', $amount) !== 1 || (float) $amount <= 0) {
            throw new \InvalidArgumentException('amount must be a positive 2-decimal string');
        }

        $currency = $body['currency'] ?? null;
        if (!is_string($currency) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new \InvalidArgumentException('currency is invalid');
        }

        $delayMs = $this->db->chargeDelayMs();
        if ($delayMs > 0) {
            usleep($delayMs * 1000);
        }

        $result = $this->db->transactionImmediate(function () use (
            $externalTrxId,
            $subscriberId,
            $amount,
            $currency,
        ): array {
            $existing = $this->db->debit($externalTrxId);
            $now = Db::now();

            if ($existing !== null && $existing['status_code'] === 'S1000') {
                $statement = $this->db->pdo()->prepare(
                    'UPDATE debits SET request_count = request_count + 1, updated_at = ? WHERE external_trx_id = ?'
                );
                $statement->execute([$now, $externalTrxId]);

                return [
                    'statusCode' => 'E1337',
                    'statusDetail' => 'Duplicate request; original charge already succeeded',
                    'externalTrxId' => $externalTrxId,
                    'referenceId' => $existing['reference_id'],
                ];
            }

            $status = $this->db->chargeStatusFor($subscriberId);
            $referenceId = $status === 'S1000' ? (string) random_int(10_000_000, 99_999_999) : null;
            $internalTrxId = $status === 'S1000' ? (string) random_int(100_000_000_000_000, 999_999_999_999_999) : null;
            $detail = $this->detail($status);

            if ($existing === null) {
                $statement = $this->db->pdo()->prepare(
                    'INSERT INTO debits
                        (external_trx_id, subscriber_id, amount, currency, status_code, status_detail,
                         reference_id, internal_trx_id, request_count, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)'
                );
                $statement->execute([
                    $externalTrxId,
                    $subscriberId,
                    $amount,
                    $currency,
                    $status,
                    $detail,
                    $referenceId,
                    $internalTrxId,
                    $now,
                    $now,
                ]);
            } else {
                // A previous non-success attempt did not charge the subscriber.
                // Reusing the same externalTrxId is allowed so a top-up can be
                // retried without inventing a new logical charge.
                $statement = $this->db->pdo()->prepare(
                    'UPDATE debits
                     SET subscriber_id = ?, amount = ?, currency = ?, status_code = ?, status_detail = ?,
                         reference_id = ?, internal_trx_id = ?, request_count = request_count + 1, updated_at = ?
                     WHERE external_trx_id = ?'
                );
                $statement->execute([
                    $subscriberId,
                    $amount,
                    $currency,
                    $status,
                    $detail,
                    $referenceId,
                    $internalTrxId,
                    $now,
                    $externalTrxId,
                ]);
            }

            $response = [
                'statusCode' => $status,
                'statusDetail' => $detail,
                'externalTrxId' => $externalTrxId,
            ];
            if ($status === 'S1000') {
                $response['internalTrxId'] = $internalTrxId;
                $response['referenceId'] = $referenceId;
                $response['timeStamp'] = gmdate('Y-m-d\TH:i:sP');
            }

            return $response;
        });

        $this->json($result);
    }

    private function updateSettings(): void
    {
        $body = $this->jsonBody();

        if (array_key_exists('chargeStatus', $body)) {
            if (!is_string($body['chargeStatus']) || !in_array($body['chargeStatus'], Config::CHARGE_STATUSES, true)) {
                throw new \InvalidArgumentException('chargeStatus is unsupported');
            }
            $this->db->setSetting('charge_status', $body['chargeStatus']);
        }

        if (array_key_exists('autoPush', $body)) {
            $value = $body['autoPush'];
            if (!is_bool($value)) {
                throw new \InvalidArgumentException('autoPush must be a boolean');
            }
            $this->db->setSetting('auto_push', $value ? '1' : '0');
        }

        if (array_key_exists('chargeDelayMs', $body)) {
            $value = $body['chargeDelayMs'];
            if (!is_int($value) || $value < 0 || $value > 10_000) {
                throw new \InvalidArgumentException('chargeDelayMs must be an integer between 0 and 10000');
            }
            $this->db->setSetting('charge_delay_ms', (string) $value);
        }

        $this->json($this->db->state());
    }

    private function updateSubscriberStatus(): void
    {
        $body = $this->jsonBody();
        $subscriberId = $this->subscriberId($body);

        if (!array_key_exists('chargeStatus', $body) || $body['chargeStatus'] === null) {
            $this->db->setChargeStatusOverride($subscriberId, null);
            $this->json($this->db->state());
            return;
        }

        $status = $body['chargeStatus'];
        if (!is_string($status) || !in_array($status, Config::CHARGE_STATUSES, true)) {
            throw new \InvalidArgumentException('chargeStatus is unsupported');
        }

        $this->db->setChargeStatusOverride($subscriberId, $status);
        $this->json($this->db->state());
    }

    private function pushNotification(): void
    {
        $body = $this->jsonBody();
        $subscriberId = $this->subscriberId($body);

        $status = $body['status'] ?? 'REGISTERED';
        if (!is_string($status) || !in_array($status, ['REGISTERED', 'UNREGISTERED', 'PENDING', 'CHARGE'], true)) {
            throw new \InvalidArgumentException('status is invalid');
        }

        $timeStamp = $body['timeStamp'] ?? (string) round(microtime(true) * 1000);
        if (!is_string($timeStamp) && !is_int($timeStamp)) {
            throw new \InvalidArgumentException('timeStamp must be a string or integer');
        }

        if (in_array($status, ['REGISTERED', 'UNREGISTERED', 'PENDING'], true)) {
            $this->db->upsertSubscription($subscriberId, $status);
        }

        $result = HttpClient::postJson($this->config->serviceCallbackUrl, [
            'applicationId' => $this->config->applicationId,
            'subscriberId' => $subscriberId,
            'frequency' => 'DAILY',
            'status' => $status,
            'version' => '1.0',
            'timeStamp' => $timeStamp,
        ], $this->config->httpTimeoutSeconds);

        $this->json([
            'ok' => $result['http_status'] >= 200 && $result['http_status'] < 300,
            'http_status' => $result['http_status'],
            'response' => $result['body'] ?? $result['raw'],
        ], $result['http_status'] >= 200 && $result['http_status'] < 300 ? 200 : 502);
    }

    private function sendMo(): void
    {
        $body = $this->jsonBody();
        $subscriberId = $this->subscriberId($body);

        $message = $body['message'] ?? 'STOP';
        if (!is_string($message) || trim($message) === '') {
            throw new \InvalidArgumentException('message must be a non-empty string');
        }

        $result = HttpClient::postJson($this->config->serviceMoUrl, [
            'applicationId' => $this->config->applicationId,
            'sourceAddress' => $subscriberId,
            'message' => $message,
            'encoding' => '0',
            'version' => '1.0',
        ], $this->config->httpTimeoutSeconds);

        $this->json([
            'ok' => $result['http_status'] >= 200 && $result['http_status'] < 300,
            'http_status' => $result['http_status'],
            'response' => $result['body'] ?? $result['raw'],
        ], $result['http_status'] >= 200 && $result['http_status'] < 300 ? 200 : 502);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function authorized(array $body): bool
    {
        $applicationId = $body['applicationId'] ?? null;
        $password = $body['password'] ?? null;

        return is_string($applicationId)
            && is_string($password)
            && hash_equals($this->config->applicationId, $applicationId)
            && hash_equals($this->config->password, $password);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function subscriberId(array $body): string
    {
        $subscriberId = $body['subscriberId'] ?? null;
        if (!is_string($subscriberId) || preg_match('/^tel:[\x21-\x7E]{1,128}$/D', $subscriberId) !== 1) {
            throw new \InvalidArgumentException('subscriberId is invalid');
        }

        return $subscriberId;
    }

    private function detail(string $status): string
    {
        return match ($status) {
            'S1000' => 'Request was successfully processed',
            'E1326' => 'Insufficient balance',
            'E1308' => 'Permanent charging error',
            'E1337' => 'Duplicate request',
            'E1318' => 'Per-second transaction limit exceeded',
            default => 'Unknown status',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            throw new \InvalidArgumentException('JSON body is required');
        }
        if (strlen($raw) > 65536) {
            throw new \InvalidArgumentException('Request body is too large');
        }

        try {
            $decoded = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('Invalid JSON body');
        }

        if (!is_object($decoded)) {
            throw new \InvalidArgumentException('JSON body must be an object');
        }

        return (array) $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(array $payload, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
