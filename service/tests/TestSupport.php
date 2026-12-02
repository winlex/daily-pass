<?php

declare(strict_types=1);

namespace DailyPass\Tests;

use DailyPass\Billing\ChargeRepository;
use DailyPass\Billing\ChargeService;
use DailyPass\Billing\DailyChargeJob;
use DailyPass\Config;
use DailyPass\Database;
use DailyPass\Exception\CarrierTransportException;
use DailyPass\Http\CarrierGateway;
use DailyPass\Http\CarrierResponse;
use DailyPass\Sms\SmsService;
use DailyPass\Subscription\SubscriberRepository;
use DailyPass\Subscription\SubscriptionEventRepository;
use DailyPass\Subscription\SubscriptionService;
use DailyPass\Subscription\WebhookService;
use DailyPass\Support\Clock;

final class FrozenClock implements Clock
{
    public function __construct(private \DateTimeImmutable $now)
    {
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(int $seconds): void
    {
        $this->now = $this->now->modify(sprintf('%+d seconds', $seconds));
    }

    public function advanceMillis(int $milliseconds): void
    {
        $this->now = $this->now->modify(sprintf('%+d microseconds', $milliseconds * 1000));
    }
}

final class FakeCarrierGateway implements CarrierGateway
{
    /** @var list<array<string, mixed>> */
    public array $debits = [];

    /** @var list<array<string, mixed>> */
    public array $sms = [];

    /** @var list<array<string, mixed>> */
    public array $subscriptionCalls = [];

    /** @var list<string> */
    public array $debitQueue = [];

    public string $defaultDebitStatus = 'S1000';
    public ?\Closure $onDebit = null;
    private int $nextReference = 1000;

    public function sendSubscription(string $subscriberId, string $action): CarrierResponse
    {
        $this->subscriptionCalls[] = ['subscriber_id' => $subscriberId, 'action' => $action];

        return new CarrierResponse(
            statusCode: 'S1000',
            statusDetail: 'SUCCESS',
            subscriptionStatus: $action === '1' ? 'REGISTERED' : 'UNREGISTERED',
            requestId: (string) random_int(100000, 999999),
        );
    }

    public function sendSms(string $subscriberId, string $message): CarrierResponse
    {
        $this->sms[] = ['subscriber_id' => $subscriberId, 'message' => $message];

        return new CarrierResponse(statusCode: 'S1000', statusDetail: 'Success', requestId: 'sms-' . count($this->sms));
    }

    public function directDebit(
        string $externalTrxId,
        string $subscriberId,
        string $amount,
        string $currency,
    ): CarrierResponse {
        $this->debits[] = [
            'external_trx_id' => $externalTrxId,
            'subscriber_id' => $subscriberId,
            'amount' => $amount,
            'currency' => $currency,
        ];

        if ($this->onDebit !== null) {
            ($this->onDebit)($externalTrxId, $subscriberId);
        }

        $status = $this->debitQueue === [] ? $this->defaultDebitStatus : array_shift($this->debitQueue);
        if ($status === 'TRANSPORT') {
            throw new CarrierTransportException('simulated transport failure');
        }

        $referenceId = $status === 'S1000' ? (string) (++$this->nextReference) : null;

        return new CarrierResponse(
            statusCode: $status,
            statusDetail: 'simulated ' . $status,
            referenceId: $referenceId,
            internalTrxId: $status === 'S1000' ? 'internal-' . $this->nextReference : null,
            externalTrxId: $externalTrxId,
        );
    }

    public function receiptMessages(): array
    {
        return array_values(array_filter(
            $this->sms,
            static fn (array $sms): bool => str_contains($sms['message'], 'receipt'),
        ));
    }
}

final class TestContext
{
    public readonly Config $config;
    public readonly Database $database;
    public readonly FrozenClock $clock;
    public readonly FakeCarrierGateway $carrier;
    public readonly SubscriberRepository $subscribers;
    public readonly ChargeRepository $charges;
    public readonly SmsService $sms;
    public readonly SubscriptionService $subscriptionService;
    public readonly WebhookService $webhookService;
    public readonly ChargeService $chargeService;
    public readonly DailyChargeJob $dailyChargeJob;

    public function __construct(string $dbPath, ?FrozenClock $clock = null, ?CarrierGateway $carrierOverride = null)
    {
        $this->config = new Config(
            dbPath: $dbPath,
            carrierBaseUrl: 'http://carrier.invalid',
            applicationId: 'APP_TEST',
            password: 'test-password',
            dailyAmount: '5.00',
            currency: 'XTS',
            timezone: 'UTC',
            httpTimeoutSeconds: 1,
            maxChargeAttempts: 3,
            retryBackoffSeconds: [5, 15, 45],
            graceDays: 3,
            adminToken: 'test-admin-token',
            smsSourceAddress: 'DailyPass',
            busyTimeoutMs: 3000,
            environment: 'test',
        );
        $this->database = new Database($dbPath, $this->config->busyTimeoutMs);
        $this->clock = $clock ?? new FrozenClock(new \DateTimeImmutable('2026-12-01T12:00:00+00:00'));
        $this->carrier = $carrierOverride instanceof FakeCarrierGateway
            ? $carrierOverride
            : new FakeCarrierGateway();

        $pdo = $this->database->pdo();
        $this->subscribers = new SubscriberRepository($pdo);
        $this->charges = new ChargeRepository($pdo);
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

function tempDbPath(string $suffix = ''): string
{
    $directory = '/tmp/opencode/daily-pass-tests';
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        $directory = sys_get_temp_dir();
    }

    return $directory . '/service-' . bin2hex(random_bytes(8)) . $suffix . '.sqlite3';
}

function context(): TestContext
{
    return new TestContext(tempDbPath());
}

/**
 * @param array<string, mixed> $payload
 * @return array<string, mixed>
 */
function webhookPayload(string $status, string $subscriberId = 'tel:1000000001', string $timeStamp = '1700000000000'): array
{
    return [
        'applicationId' => 'APP_TEST',
        'subscriberId' => $subscriberId,
        'frequency' => 'DAILY',
        'status' => $status,
        'version' => '1.0',
        'timeStamp' => $timeStamp,
    ];
}
