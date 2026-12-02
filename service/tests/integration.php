<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/TestSupport.php';

use DailyPass\Billing\ChargeRepository;
use DailyPass\Billing\ChargeService;
use DailyPass\Billing\ChargeStatus;
use DailyPass\Billing\DailyChargeJob;
use DailyPass\Config;
use DailyPass\Database;
use DailyPass\Http\CarrierClient;
use DailyPass\Sms\SmsService;
use DailyPass\Subscription\SubscriberRepository;
use DailyPass\Subscription\SubscriptionEventRepository;
use DailyPass\Subscription\SubscriptionService;
use DailyPass\Subscription\SubscriberStatus;
use DailyPass\Subscription\WebhookService;
use DailyPass\Tests\FrozenClock;
use function DailyPass\Tests\tempDbPath;

/**
 * Integration tests that use the real platform-mock over HTTP instead of the
 * in-memory fake carrier used by tests/run.php.
 */
final class IntegrationContext
{
    public readonly Config $config;
    public readonly Database $database;
    public readonly FrozenClock $clock;
    public readonly CarrierClient $carrier;
    public readonly SubscriberRepository $subscribers;
    public readonly ChargeRepository $charges;
    public readonly SmsService $sms;
    public readonly SubscriptionService $subscriptionService;
    public readonly WebhookService $webhookService;
    public readonly ChargeService $chargeService;
    public readonly DailyChargeJob $dailyChargeJob;

    public function __construct(string $dbPath)
    {
        $baseUrl = getenv('PLATFORM_MOCK_URL')
            ?: (getenv('CARRIER_BASE_URL') ?: 'http://platform-mock:8081');
        $applicationId = getenv('CARRIER_APPLICATION_ID') ?: 'APP_000123';
        $password = getenv('CARRIER_PASSWORD') ?: 'daily-pass-local-demo-password';

        $this->config = new Config(
            dbPath: $dbPath,
            carrierBaseUrl: $baseUrl,
            applicationId: $applicationId,
            password: $password,
            dailyAmount: '5.00',
            currency: 'XTS',
            timezone: 'UTC',
            httpTimeoutSeconds: 5,
            maxChargeAttempts: 3,
            retryBackoffSeconds: [5, 15, 45],
            graceDays: 3,
            adminToken: 'test-admin-token',
            smsSourceAddress: 'DailyPass',
            busyTimeoutMs: 3000,
            environment: 'integration',
        );

        $this->database = new Database($dbPath, $this->config->busyTimeoutMs);
        $this->clock = new FrozenClock(new \DateTimeImmutable('2026-12-02T12:00:00+00:00'));
        $pdo = $this->database->pdo();
        $this->subscribers = new SubscriberRepository($pdo);
        $this->charges = new ChargeRepository($pdo);
        $this->carrier = new CarrierClient($this->config);
        $this->sms = new SmsService($pdo, $this->carrier, $this->clock);
        $this->subscriptionService = new SubscriptionService(
            $this->database,
            $this->subscribers,
            $this->carrier,
            $this->sms,
            $this->clock,
            $this->config,
        );
        $this->webhookService = new WebhookService(
            $this->database,
            $this->subscribers,
            new SubscriptionEventRepository($pdo),
            $this->sms,
            $this->clock,
            $this->config,
        );
        $this->chargeService = new ChargeService(
            $this->database,
            $this->subscribers,
            $this->charges,
            $this->carrier,
            $this->sms,
            $this->clock,
            $this->config,
        );
        $this->dailyChargeJob = new DailyChargeJob(
            $this->subscribers,
            $this->chargeService,
            $this->clock,
            $this->config,
        );
    }

    public function cleanup(): void
    {
        foreach ([$this->config->dbPath, $this->config->dbPath . '-wal', $this->config->dbPath . '-shm'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}

function mockBaseUrl(): string
{
    return rtrim(
        getenv('PLATFORM_MOCK_URL') ?: (getenv('CARRIER_BASE_URL') ?: 'http://platform-mock:8081'),
        '/',
    );
}

/**
 * @param array<string, mixed>|null $body
 * @return array<string, mixed>
 */
function mockRequest(string $method, string $path, ?array $body = null): array
{
    $options = [
        'http' => [
            'method' => $method,
            'header' => "Content-Type: application/json\r\nAccept: application/json\r\n",
            'timeout' => 5,
            'ignore_errors' => true,
        ],
    ];
    if ($body !== null) {
        $options['http']['content'] = json_encode($body, JSON_THROW_ON_ERROR);
    }

    $raw = @file_get_contents(mockBaseUrl() . $path, false, stream_context_create($options));
    if ($raw === false || $raw === '') {
        throw new RuntimeException(sprintf('Mock request failed: %s %s', $method, $path));
    }

    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new RuntimeException(sprintf('Mock returned non-object JSON for %s %s', $method, $path));
    }
    if (isset($decoded['error'])) {
        throw new RuntimeException(sprintf('Mock error for %s %s: %s', $method, $path, (string) $decoded['error']));
    }

    return $decoded;
}

/**
 * @return array<string, mixed>
 */
function mockState(): array
{
    return mockRequest('GET', '/mock/state');
}

/**
 * @param bool $deterministic Pin mock settings that keep the tests
 *                            deterministic (auto-push off). The final cleanup
 *                            passes false so the mock ends on its configured
 *                            defaults (MOCK_AUTO_PUSH etc.), not on test pins.
 */
function mockReset(bool $deterministic = true): void
{
    mockRequest('POST', '/mock/reset');
    if (!$deterministic) {
        // POST /mock/reset re-seeds settings from the mock's environment,
        // restoring whatever MOCK_AUTO_PUSH / MOCK_CHARGE_STATUS were configured.
        return;
    }

    mockRequest('POST', '/mock/settings', [
        'chargeStatus' => 'S1000',
        'autoPush' => false,
        'chargeDelayMs' => 0,
    ]);
}

function mockSetSubscriberStatus(string $subscriberId, ?string $statusCode): void
{
    mockRequest('POST', '/mock/subscriber-status', [
        'subscriberId' => $subscriberId,
        'chargeStatus' => $statusCode,
    ]);
}

/**
 * @param array<string, mixed> $state
 * @return list<array<string, mixed>>
 */
function mockSmsFor(array $state, string $subscriberId, string $needle): array
{
    return array_values(array_filter(
        $state['sms'],
        static fn (array $sms): bool => $sms['destination'] === $subscriberId
            && str_contains((string) $sms['message'], $needle),
    ));
}

/**
 * @param array<string, mixed> $state
 * @return list<array<string, mixed>>
 */
function mockDebitsFor(array $state, string $subscriberId): array
{
    return array_values(array_filter(
        $state['debits'],
        static fn (array $debit): bool => $debit['subscriber_id'] === $subscriberId,
    ));
}

/**
 * @param array<string, mixed> $state
 * @return list<array<string, mixed>>
 */
function mockSubscriptionsFor(array $state, string $subscriberId): array
{
    return array_values(array_filter(
        $state['subscriptions'],
        static fn (array $subscription): bool => $subscription['subscriber_id'] === $subscriberId,
    ));
}

/**
 * @return array<string, mixed>
 */
function integrationWebhookPayload(
    IntegrationContext $context,
    string $status,
    string $subscriberId,
    string $timeStamp,
): array {
    return [
        'applicationId' => $context->config->applicationId,
        'subscriberId' => $subscriberId,
        'frequency' => 'DAILY',
        'status' => $status,
        'version' => '1.0',
        'timeStamp' => $timeStamp,
    ];
}

function withIntegrationContext(callable $callback): void
{
    $context = new IntegrationContext(tempDbPath('-integration'));
    try {
        mockReset();
        $callback($context);
    } finally {
        $context->cleanup();
    }
}

function fail(string $message): never
{
    throw new RuntimeException($message);
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        fail($message);
    }
}

function assertSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        fail($message . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')');
    }
}

function assertCount(int $expected, array $actual, string $message): void
{
    assertSame($expected, count($actual), $message);
}

function assertContainsString(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        fail($message . ' (missing ' . var_export($needle, true) . ')');
    }
}

$tests = [];

$tests['real mock: opt-in registers the subscriber and sends welcome'] = static function (): void {
    withIntegrationContext(static function (IntegrationContext $ctx): void {
        $result = $ctx->subscriptionService->optIn('tel:2000000001');

        assertSame(false, $result['already_active'], 'first opt-in must be new');
        assertSame(
            SubscriberStatus::ACTIVE,
            $ctx->subscribers->find('tel:2000000001')['status'],
            'subscriber must be ACTIVE',
        );

        $state = mockState();
        $subscriptions = mockSubscriptionsFor($state, 'tel:2000000001');
        assertCount(1, $subscriptions, 'mock must know the subscription');
        assertSame('REGISTERED', $subscriptions[0]['status'], 'mock subscription must be REGISTERED');
        assertCount(1, mockSmsFor($state, 'tel:2000000001', 'Welcome'), 'one welcome SMS expected');
    });
};

$tests['real mock: daily charge succeeds once, stores reference and rerun is a no-op'] = static function (): void {
    withIntegrationContext(static function (IntegrationContext $ctx): void {
        $ctx->subscriptionService->optIn('tel:2000000002');

        $first = $ctx->dailyChargeJob->run('2026-12-02');
        assertSame(1, $first['charged'], 'first run must charge once');

        $charge = $ctx->charges->findByDay('tel:2000000002', '2026-12-02');
        assertTrue($charge !== null, 'charge row must exist');
        assertSame(ChargeStatus::SUCCESS, $charge['status'], 'charge must be SUCCESS');
        assertTrue(!empty($charge['reference_id']), 'referenceId must be stored');
        assertCount(1, $ctx->charges->attemptsForCharge((int) $charge['id']), 'one attempt expected');

        $state = mockState();
        $debits = mockDebitsFor($state, 'tel:2000000002');
        assertCount(1, $debits, 'mock must have exactly one debit row');
        assertSame('S1000', $debits[0]['status_code'], 'mock debit must be S1000');
        assertSame(1, (int) $debits[0]['request_count'], 'mock must have one request');

        $receipts = mockSmsFor($state, 'tel:2000000002', 'receipt');
        assertCount(1, $receipts, 'one receipt SMS expected');
        assertContainsString(
            (string) $charge['reference_id'],
            (string) $receipts[0]['message'],
            'receipt must contain referenceId',
        );

        $second = $ctx->dailyChargeJob->run('2026-12-02');
        assertSame(0, $second['charged'], 'second run must not charge');

        $state = mockState();
        $debits = mockDebitsFor($state, 'tel:2000000002');
        assertCount(1, $debits, 'second run must not create a debit');
        assertSame(1, (int) $debits[0]['request_count'], 'second run must not reach Direct Debit');
        assertCount(1, mockSmsFor($state, 'tel:2000000002', 'receipt'), 'second run must not send a second receipt');
    });
};

$tests['real mock: E1326 retries with the same key, then succeeds'] = static function (): void {
    withIntegrationContext(static function (IntegrationContext $ctx): void {
        mockSetSubscriberStatus('tel:2000000003', 'E1326');
        $ctx->subscriptionService->optIn('tel:2000000003');

        $first = $ctx->dailyChargeJob->run('2026-12-02');
        assertSame(1, $first['retry_scheduled'], 'first E1326 must schedule a retry');

        $charge = $ctx->charges->findByDay('tel:2000000003', '2026-12-02');
        assertSame(ChargeStatus::RETRY_SCHEDULED, $charge['status'], 'charge must be retryable');
        $key = (string) $charge['external_trx_id'];
        assertTrue($charge['next_retry_at'] !== null, 'backoff must be persisted');

        mockSetSubscriberStatus('tel:2000000003', 'S1000');
        $ctx->clock->advance(6);
        $second = $ctx->dailyChargeJob->run('2026-12-02');
        assertSame(1, $second['charged'], 'retry after backoff must succeed');

        $charge = $ctx->charges->findByDay('tel:2000000003', '2026-12-02');
        assertSame(ChargeStatus::SUCCESS, $charge['status'], 'charge must finish SUCCESS');
        assertSame($key, $charge['external_trx_id'], 'retry must reuse the key');
        assertCount(2, $ctx->charges->attemptsForCharge((int) $charge['id']), 'both attempts must be audited');

        $state = mockState();
        $debits = mockDebitsFor($state, 'tel:2000000003');
        assertCount(1, $debits, 'same key must reuse the mock debit row');
        assertSame(2, (int) $debits[0]['request_count'], 'mock must see two requests for the same key');
        assertCount(1, mockSmsFor($state, 'tel:2000000003', 'receipt'), 'one receipt after eventual success');
    });
};

$tests['real mock: E1308 suspends and is never retried'] = static function (): void {
    withIntegrationContext(static function (IntegrationContext $ctx): void {
        mockSetSubscriberStatus('tel:2000000004', 'E1308');
        $ctx->subscriptionService->optIn('tel:2000000004');

        $first = $ctx->dailyChargeJob->run('2026-12-02');
        assertSame(1, $first['permanent_failed'], 'E1308 must be permanent');
        assertSame(
            SubscriberStatus::SUSPENDED,
            $ctx->subscribers->find('tel:2000000004')['status'],
            'subscriber must be SUSPENDED',
        );
        assertSame(
            ChargeStatus::PERMANENT_FAILED,
            $ctx->charges->findByDay('tel:2000000004', '2026-12-02')['status'],
            'charge must be terminal',
        );
        assertCount(0, mockSmsFor(mockState(), 'tel:2000000004', 'receipt'), 'no receipt on failure');

        $second = $ctx->dailyChargeJob->run('2026-12-02');
        assertSame(0, $second['subscribers'], 'suspended subscriber must leave the active set');
        assertCount(1, mockDebitsFor(mockState(), 'tel:2000000004'), 'no retry after E1308');
    });
};

$tests['real mock: E1337 is terminal and never retried'] = static function (): void {
    withIntegrationContext(static function (IntegrationContext $ctx): void {
        mockSetSubscriberStatus('tel:2000000005', 'E1337');
        $ctx->subscriptionService->optIn('tel:2000000005');

        $first = $ctx->dailyChargeJob->run('2026-12-02');
        assertSame(1, $first['duplicate'], 'E1337 must be classified as duplicate');
        assertSame(
            ChargeStatus::DUPLICATE,
            $ctx->charges->findByDay('tel:2000000005', '2026-12-02')['status'],
            'duplicate must be terminal',
        );
        assertCount(0, mockSmsFor(mockState(), 'tel:2000000005', 'receipt'), 'no receipt for duplicate');

        // The first call did reach Direct Debit (that is where E1337 came from),
        // so the mock keeps one E1337 row. If the service incorrectly retried,
        // the row's request_count would grow and/or a later S1000 would appear.
        mockSetSubscriberStatus('tel:2000000005', 'S1000');
        $second = $ctx->dailyChargeJob->run('2026-12-02');
        assertSame(0, $second['charged'], 'terminal duplicate must not retry');

        $debits = mockDebitsFor(mockState(), 'tel:2000000005');
        assertCount(1, $debits, 'terminal duplicate must not create a second debit request');
        assertSame('E1337', $debits[0]['status_code'], 'the debit row must stay a duplicate');
        assertSame(1, (int) $debits[0]['request_count'], 'terminal duplicate must not be retried');
    });
};

$tests['real mock: per-subscriber status override isolates one subscriber and can be cleared'] = static function (): void {
    withIntegrationContext(static function (IntegrationContext $ctx): void {
        mockSetSubscriberStatus('tel:2000000009', 'E1326');
        $ctx->subscriptionService->optIn('tel:2000000009');
        $ctx->subscriptionService->optIn('tel:2000000010');

        $first = $ctx->dailyChargeJob->run('2026-12-02');
        assertSame(1, $first['retry_scheduled'], 'the overridden subscriber must be retryable');
        assertSame(1, $first['charged'], 'the other subscriber must still succeed');

        assertSame(
            ChargeStatus::RETRY_SCHEDULED,
            $ctx->charges->findByDay('tel:2000000009', '2026-12-02')['status'],
            'the override must apply only to its subscriber',
        );
        assertSame(
            ChargeStatus::SUCCESS,
            $ctx->charges->findByDay('tel:2000000010', '2026-12-02')['status'],
            'the global S1000 default must still apply to everyone else',
        );

        $state = mockState();
        assertCount(1, $state['charge_status_overrides'], 'exactly one override expected');
        assertSame('tel:2000000009', $state['charge_status_overrides'][0]['subscriber_id'], 'wrong override subscriber');

        mockSetSubscriberStatus('tel:2000000009', null);
        assertCount(0, mockState()['charge_status_overrides'], 'clearing the override must remove it');

        $ctx->clock->advance(6);
        $retry = $ctx->dailyChargeJob->run('2026-12-02');
        assertSame(1, $retry['charged'], 'the retry must succeed after clearing the override');
        assertSame(
            ChargeStatus::SUCCESS,
            $ctx->charges->findByDay('tel:2000000009', '2026-12-02')['status'],
            'the retried charge must be SUCCESS',
        );
    });
};

$tests['real mock: duplicate webhook does not create a second charge'] = static function (): void {
    withIntegrationContext(static function (IntegrationContext $ctx): void {
        $payload = integrationWebhookPayload($ctx, 'REGISTERED', 'tel:2000000006', '1700000000000');

        assertSame(
            'S1000',
            $ctx->webhookService->handleSubscriptionNotification($payload)['statusCode'],
            'first webhook must reply S1000',
        );
        assertSame(
            'S1000',
            $ctx->webhookService->handleSubscriptionNotification($payload)['statusCode'],
            'duplicate webhook must reply S1000',
        );
        assertSame(
            SubscriberStatus::ACTIVE,
            $ctx->subscribers->find('tel:2000000006')['status'],
            'webhook must activate the subscriber',
        );

        $first = $ctx->dailyChargeJob->run('2026-12-02');
        assertSame(1, $first['charged'], 'job must charge once');
        assertCount(1, mockDebitsFor(mockState(), 'tel:2000000006'), 'one debit expected');

        $ctx->webhookService->handleSubscriptionNotification(
            integrationWebhookPayload($ctx, 'REGISTERED', 'tel:2000000006', '1700000000999'),
        );
        $second = $ctx->dailyChargeJob->run('2026-12-02');
        assertSame(0, $second['charged'], 'replayed webhook must not cause a second charge');
        assertCount(1, mockDebitsFor(mockState(), 'tel:2000000006'), 'still exactly one debit');
    });
};

$tests['real mock: STOP unregisters the subscriber, sends goodbye and stops charging'] = static function (): void {
    withIntegrationContext(static function (IntegrationContext $ctx): void {
        $ctx->subscriptionService->optIn('tel:2000000007');

        $result = $ctx->subscriptionService->optOutByUser('tel:2000000007');
        assertSame(SubscriberStatus::INACTIVE, $result['status'], 'STOP must mark INACTIVE');
        assertSame(true, $result['platform_synced'], 'Platform opt-out must be synced');

        $state = mockState();
        $subscriptions = mockSubscriptionsFor($state, 'tel:2000000007');
        assertCount(1, $subscriptions, 'mock must know the subscription');
        assertSame('UNREGISTERED', $subscriptions[0]['status'], 'mock subscription must be UNREGISTERED');
        assertCount(1, mockSmsFor($state, 'tel:2000000007', 'cancelled'), 'one goodbye SMS expected');

        $run = $ctx->dailyChargeJob->run('2026-12-02');
        assertSame(0, $run['charged'], 'opted-out subscriber must not be charged');
        assertCount(0, mockDebitsFor(mockState(), 'tel:2000000007'), 'no debit after STOP');
    });
};

$tests['real mock: STOP on a SUSPENDED subscriber still unregisters and sends goodbye'] = static function (): void {
    withIntegrationContext(static function (IntegrationContext $ctx): void {
        mockSetSubscriberStatus('tel:2000000008', 'E1308');
        $ctx->subscriptionService->optIn('tel:2000000008');
        $ctx->dailyChargeJob->run('2026-12-02');
        assertSame(
            SubscriberStatus::SUSPENDED,
            $ctx->subscribers->find('tel:2000000008')['status'],
            'E1308 must suspend the subscriber',
        );

        $result = $ctx->subscriptionService->optOutByUser('tel:2000000008');
        assertSame(SubscriberStatus::INACTIVE, $result['status'], 'STOP must mark INACTIVE');
        assertSame(true, $result['platform_synced'], 'Platform opt-out must be synced');

        $state = mockState();
        $subscriptions = mockSubscriptionsFor($state, 'tel:2000000008');
        assertSame('UNREGISTERED', $subscriptions[0]['status'], 'mock subscription must be UNREGISTERED');
        assertCount(1, mockSmsFor($state, 'tel:2000000008', 'cancelled'), 'one goodbye SMS expected');
    });
};

$failures = 0;
$startedAt = microtime(true);

foreach ($tests as $name => $test) {
    fwrite(STDOUT, sprintf("[ RUN ] %s\n", $name));
    try {
        $test();
        fwrite(STDOUT, "         OK\n");
    } catch (Throwable $exception) {
        $failures++;
        fwrite(STDERR, sprintf("         FAIL: %s\n", $exception->getMessage()));
        if (getenv('TEST_DEBUG') === '1') {
            fwrite(STDERR, $exception->getTraceAsString() . "\n");
        }
    }
}

// Leave the mock clean for the next demo/test run: wipe demo data and restore
// the configured defaults (auto-push back to MOCK_AUTO_PUSH, status to
// MOCK_CHARGE_STATUS) so README scenario 1 works again after the test run.
try {
    mockReset(false);
} catch (Throwable $exception) {
    $failures++;
    fwrite(STDERR, 'Could not reset mock after integration tests: ' . $exception->getMessage() . "\n");
}

$duration = microtime(true) - $startedAt;
fwrite(STDOUT, sprintf(
    "\n%d integration test(s), %d failure(s), %.2fs\n",
    count($tests),
    $failures,
    $duration,
));

exit($failures === 0 ? 0 : 1);
