<?php

declare(strict_types=1);

namespace DailyPass;

use DailyPass\Billing\ChargeRepository;
use DailyPass\Billing\ChargeService;
use DailyPass\Billing\DailyChargeJob;
use DailyPass\Exception\BadRequestException;
use DailyPass\Exception\CarrierException;
use DailyPass\Exception\CarrierTransportException;
use DailyPass\Exception\ConflictException;
use DailyPass\Exception\NotFoundException;
use DailyPass\Exception\UnauthorizedException;
use DailyPass\Exception\ValidationException;
use DailyPass\Http\CarrierClient;
use DailyPass\Sms\SmsService;
use DailyPass\Subscription\SubscriberRepository;
use DailyPass\Subscription\SubscriptionEventRepository;
use DailyPass\Subscription\SubscriptionService;
use DailyPass\Subscription\WebhookService;
use DailyPass\Support\SubscriberId;
use DailyPass\Support\SystemClock;
use DailyPass\Support\Time;

final class App
{
    private readonly Database $database;
    private readonly SubscriberRepository $subscribers;
    private readonly ChargeRepository $charges;
    private readonly SubscriptionService $subscriptionService;
    private readonly WebhookService $webhookService;
    private readonly DailyChargeJob $dailyChargeJob;
    private readonly SystemClock $clock;

    public function __construct(private readonly Config $config)
    {
        $this->database = new Database($config->dbPath, $config->busyTimeoutMs);
        $pdo = $this->database->pdo();
        $this->clock = new SystemClock();
        $this->subscribers = new SubscriberRepository($pdo);
        $this->charges = new ChargeRepository($pdo);
        $carrier = new CarrierClient($config);
        $sms = new SmsService($pdo, $carrier, $this->clock);
        $this->subscriptionService = new SubscriptionService(
            $this->database,
            $this->subscribers,
            $carrier,
            $sms,
            $this->clock,
            $config,
        );
        $this->webhookService = new WebhookService(
            $this->database,
            $this->subscribers,
            new SubscriptionEventRepository($pdo),
            $sms,
            $this->clock,
            $config,
        );
        $chargeService = new ChargeService(
            $this->database,
            $this->subscribers,
            $this->charges,
            $carrier,
            $sms,
            $this->clock,
            $config,
        );
        $this->dailyChargeJob = new DailyChargeJob(
            $this->subscribers,
            $chargeService,
            $this->clock,
            $config,
        );
    }

    public function handle(): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $path = is_string($path) ? $path : '/';
        $path = $path === '/' ? '/' : rtrim($path, '/');

        header('X-Content-Type-Options: nosniff');

        try {
            $this->dispatch($method, $path);
        } catch (ValidationException $exception) {
            $this->json(['error' => $exception->getMessage()], 422);
        } catch (BadRequestException $exception) {
            $this->json(['error' => $exception->getMessage()], 400);
        } catch (UnauthorizedException $exception) {
            $this->json(['statusCode' => 'E1001', 'statusDetail' => $exception->getMessage()], 401);
        } catch (ConflictException $exception) {
            $this->json(['error' => $exception->getMessage()], 409);
        } catch (NotFoundException $exception) {
            $this->json(['error' => $exception->getMessage()], 404);
        } catch (CarrierTransportException $exception) {
            error_log('Carrier transport failure: ' . $exception::class);
            $this->json(['error' => 'Carrier is unavailable; the operation is safe to retry'], 502);
        } catch (CarrierException $exception) {
            $this->json(['error' => $exception->getMessage()], 502);
        } catch (\Throwable $exception) {
            error_log('Unhandled request error: ' . $exception::class . ': ' . $exception->getMessage());
            $this->json(['error' => 'Internal server error'], 500);
        }
    }

    private function dispatch(string $method, string $path): void
    {
        if ($method === 'GET' && $path === '/healthz') {
            $this->database->pdo()->query('SELECT 1');
            $this->json(['status' => 'ok']);
            return;
        }

        if ($method === 'GET' && $path === '/') {
            $this->html();
            return;
        }

        if ($method === 'POST' && $path === '/api/opt-in') {
            $body = $this->jsonBody(true);
            $msisdn = $this->stringField($body, 'msisdn');
            $this->json($this->subscriptionService->optIn($msisdn));
            return;
        }

        if ($method === 'GET' && $path === '/api/subscribers') {
            $this->json(['subscribers' => $this->safeSubscribers()]);
            return;
        }

        if ($method === 'GET' && preg_match('~^/api/subscribers/(.+)$~D', $path, $matches) === 1) {
            $this->showSubscriber($matches[1]);
            return;
        }

        if ($method === 'GET' && $path === '/api/finance/charges') {
            $this->financeCharges();
            return;
        }

        if ($method === 'POST' && $path === '/webhooks/subscription') {
            $body = $this->jsonBody(true);
            $this->assertWebhookApplication($body);
            $this->json($this->webhookService->handleSubscriptionNotification($body));
            return;
        }

        if ($method === 'POST' && $path === '/webhooks/mo') {
            $body = $this->jsonBody(true);
            $this->assertWebhookApplication($body);
            $subscriberId = $this->stringField($body, 'sourceAddress');
            $message = $this->stringField($body, 'message');
            SubscriberId::assertPlatformId($subscriberId);

            if (strtoupper(trim($message)) === 'STOP') {
                $this->subscriptionService->optOutByUser($subscriberId);
            }

            $this->json(['statusCode' => 'S1000', 'statusDetail' => 'Success']);
            return;
        }

        if ($method === 'POST' && $path === '/admin/run-daily') {
            $this->assertAdmin();
            $body = $this->jsonBody(false);
            $day = $body['day'] ?? ($_GET['day'] ?? null);
            if ($day !== null && !is_string($day)) {
                throw new ValidationException('day must be a string');
            }
            $forceRetry = $this->boolValue($body['force_retry'] ?? ($_GET['force_retry'] ?? false));
            $this->json($this->dailyChargeJob->run($day, $forceRetry));
            return;
        }

        throw new NotFoundException('Route not found');
    }

    private function showSubscriber(string $encodedSubscriberId): void
    {
        $subscriberId = rawurldecode($encodedSubscriberId);
        SubscriberId::assertPlatformId($subscriberId);
        $subscriber = $this->subscribers->find($subscriberId);
        if ($subscriber === null) {
            throw new NotFoundException('Subscriber not found');
        }

        $today = Time::billingDay($this->clock->now(), $this->config->timezone);
        $todayCharge = $this->charges->findByDay($subscriberId, $today);
        if ($todayCharge !== null) {
            $todayCharge['attempts'] = $this->charges->attemptsForCharge((int) $todayCharge['id']);
        }

        $this->json([
            'subscriber' => $this->safeSubscriber($subscriber),
            'billing_day' => $today,
            'today_charge' => $todayCharge,
        ]);
    }

    private function financeCharges(): void
    {
        $subscriberId = isset($_GET['msisdn']) ? (string) $_GET['msisdn'] : '';
        SubscriberId::assertPlatformId($subscriberId);

        $day = isset($_GET['day']) && $_GET['day'] !== ''
            ? (string) $_GET['day']
            : Time::billingDay($this->clock->now(), $this->config->timezone);
        Time::assertBillingDay($day);

        $charges = $this->charges->forSubscriber($subscriberId, $day);
        foreach ($charges as &$charge) {
            $charge['attempts'] = $this->charges->attemptsForCharge((int) $charge['id']);
        }
        unset($charge);

        $settled = null;
        foreach ($charges as $charge) {
            $hasReference = isset($charge['reference_id']) && $charge['reference_id'] !== null && $charge['reference_id'] !== '';
            if ($charge['status'] === 'SUCCESS' || ($charge['status'] === 'DUPLICATE' && $hasReference)) {
                $settled = $charge;
                break;
            }
        }

        $this->json([
            'subscriber_id' => $subscriberId,
            'billing_day' => $day,
            'charged' => $settled !== null,
            'reference_id' => $settled['reference_id'] ?? null,
            'charges' => $charges,
        ]);
    }

    private function assertWebhookApplication(array $body): void
    {
        $applicationId = isset($body['applicationId']) ? (string) $body['applicationId'] : '';
        if (!hash_equals($this->config->applicationId, $applicationId)) {
            throw new UnauthorizedException('Unknown applicationId');
        }
    }

    private function assertAdmin(): void
    {
        $token = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? ($_GET['token'] ?? '');
        if (!is_string($token) || !hash_equals($this->config->adminToken, $token)) {
            throw new UnauthorizedException('Invalid admin token');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBody(bool $required): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            if ($required) {
                throw new BadRequestException('JSON body is required');
            }
            return [];
        }
        if (strlen($raw) > 65536) {
            throw new BadRequestException('Request body is too large');
        }

        try {
            $decoded = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestException('Invalid JSON body');
        }

        if (!is_object($decoded)) {
            throw new BadRequestException('JSON body must be an object');
        }

        return (array) $decoded;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function stringField(array $body, string $name): string
    {
        if (!isset($body[$name]) || !is_string($body[$name]) || $body[$name] === '') {
            throw new ValidationException($name . ' is required and must be a non-empty string');
        }

        return $body[$name];
    }

    private function boolValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 'yes'], true);
        }

        return false;
    }

    /**
     * @param array<string, mixed> $subscriber
     * @return array<string, mixed>
     */
    private function safeSubscriber(array $subscriber): array
    {
        unset($subscriber['last_error'], $subscriber['last_event_ms']);
        $subscriber['optout_sync_pending'] = (bool) $subscriber['optout_sync_pending'];
        return $subscriber;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function safeSubscribers(): array
    {
        return array_map(fn (array $subscriber): array => $this->safeSubscriber($subscriber), $this->subscribers->all());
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

    private function html(): void
    {
        header('Content-Type: text/html; charset=utf-8');
        $applicationId = $this->config->applicationId;
        require __DIR__ . '/../views/home.php';
    }
}
