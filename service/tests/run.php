<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/TestSupport.php';

use DailyPass\Billing\ChargeStatus;
use DailyPass\Exception\ValidationException;
use DailyPass\Subscription\SubscriberStatus;
use DailyPass\Support\IdempotencyKey;
use DailyPass\Support\Money;
use DailyPass\Tests\TestContext;

function withContext(callable $callback): void
{
    $context = DailyPass\Tests\context();
    try {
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

$tests['F1: a second opt-in for an ACTIVE subscriber does not subscribe again'] = static function (): void {
    withContext(static function (TestContext $ctx): void {
        $first = $ctx->subscriptionService->optIn('tel:1000000007');
        $second = $ctx->subscriptionService->optIn('tel:1000000007');

        assertSame(false, $first['already_active'], 'first opt-in should be new');
        assertSame(true, $second['already_active'], 'second opt-in should be a no-op');
        assertCount(1, array_filter($ctx->carrier->subscriptionCalls, static fn (array $call): bool => $call['action'] === '1'), 'platform opt-in must be called once');
        $welcomes = array_values(array_filter(
            $ctx->carrier->sms,
            static fn (array $sms): bool => str_contains($sms['message'], 'Welcome to Daily Pass'),
        ));
        assertCount(1, $welcomes, 'welcome SMS must be sent once');
    });
};

$tests['F3: re-running the daily job charges exactly once and sends one receipt'] = static function (): void {
    withContext(static function (TestContext $ctx): void {
        $ctx->subscriptionService->optIn('tel:1000000001');

        $first = $ctx->dailyChargeJob->run('2026-12-01');
        $second = $ctx->dailyChargeJob->run('2026-12-01');

        assertSame(1, $first['charged'], 'first run should charge one subscriber');
        assertSame(0, $second['charged'], 'second run must not charge again');
        assertCount(1, $ctx->carrier->debits, 'carrier must receive exactly one debit');

        $charge = $ctx->charges->findByDay('tel:1000000001', '2026-12-01');
        assertTrue($charge !== null, 'charge row must exist');
        assertSame(ChargeStatus::SUCCESS, $charge['status'], 'charge should be SUCCESS');
        assertTrue(!empty($charge['reference_id']), 'referenceId must be persisted');
        assertCount(1, $ctx->charges->attemptsForCharge((int) $charge['id']), 'one attempt should be audited');

        $receipts = $ctx->carrier->receiptMessages();
        assertCount(1, $receipts, 'exactly one receipt SMS expected');
        assertContainsString((string) $charge['reference_id'], $receipts[0]['message'], 'receipt must include referenceId');
    });
};

$tests['F3: a receipt lost after commit is repaired on the next run without a second charge'] = static function (): void {
    withContext(static function (TestContext $ctx): void {
        $ctx->subscriptionService->optIn('tel:1000000013');
        $ctx->dailyChargeJob->run('2026-12-01');
        assertCount(1, $ctx->carrier->debits, 'first run should charge once');

        // Simulate a process crash after the charge committed but before the SMS
        // was claimed: the money row exists, the receipt row does not.
        $ctx->database->pdo()->exec("DELETE FROM sms_log WHERE kind = 'RECEIPT'");
        $ctx->carrier->sms = [];

        $rerun = $ctx->dailyChargeJob->run('2026-12-01');
        assertSame(0, $rerun['charged'], 'repair run must not charge again');
        assertCount(1, $ctx->carrier->debits, 'repair run must not reach Direct Debit');
        assertCount(1, $ctx->carrier->receiptMessages(), 'the missing receipt should be sent once');
    });
};

$tests['F2: duplicate/subsequent REGISTERED webhooks never create a charge'] = static function (): void {
    withContext(static function (TestContext $ctx): void {
        $payload = DailyPass\Tests\webhookPayload('REGISTERED');

        $first = $ctx->webhookService->handleSubscriptionNotification($payload);
        $second = $ctx->webhookService->handleSubscriptionNotification($payload);

        assertSame('S1000', $first['statusCode'], 'first webhook must reply S1000');
        assertSame('S1000', $second['statusCode'], 'duplicate webhook must reply S1000');
        assertCount(0, $ctx->carrier->debits, 'webhook itself must never debit');

        $subscriber = $ctx->subscribers->find('tel:1000000001');
        assertSame(SubscriberStatus::ACTIVE, $subscriber['status'], 'subscriber should be ACTIVE');

        $ctx->dailyChargeJob->run('2026-12-01');
        assertCount(1, $ctx->carrier->debits, 'job should charge once');

        // Replay the same event with a fresh timestamp as well. No webhook path
        // calls Direct Debit, and no second charge may appear.
        $ctx->webhookService->handleSubscriptionNotification(
            DailyPass\Tests\webhookPayload('REGISTERED', 'tel:1000000001', '1700000000999'),
        );
        $ctx->dailyChargeJob->run('2026-12-01');

        assertCount(1, $ctx->carrier->debits, 'webhook replay must not create a second debit');
        assertCount(1, $ctx->charges->forSubscriber('tel:1000000001', '2026-12-01'), 'only one daily charge row');
    });
};

$tests['F3: a restarted process reuses the same daily charge and never debits again'] = static function (): void {
    $dbPath = DailyPass\Tests\tempDbPath();
    $first = new TestContext($dbPath);
    $second = null;

    try {
        $first->subscriptionService->optIn('tel:1000000011');
        $firstRun = $first->dailyChargeJob->run('2026-12-01');
        assertSame(1, $firstRun['charged'], 'first process should charge once');

        $charge = $first->charges->findByDay('tel:1000000011', '2026-12-01');
        assertTrue($charge !== null, 'charge row must exist after first process');
        $key = (string) $charge['external_trx_id'];

        // A completely new process/context opens the same SQLite file. It has its
        // own carrier client, so an accidental second debit would be visible.
        $second = new TestContext($dbPath);
        $secondRun = $second->dailyChargeJob->run('2026-12-01');

        assertSame(0, $secondRun['charged'], 'restart must not charge again');
        assertCount(0, $second->carrier->debits, 'restart must not reach Direct Debit');
        $reloaded = $second->charges->findByDay('tel:1000000011', '2026-12-01');
        assertSame($key, $reloaded['external_trx_id'], 'the persisted key must survive a restart');
        assertCount(1, $second->charges->attemptsForCharge((int) $reloaded['id']), 'restart must not add an attempt');
    } finally {
        $second?->cleanup();
        $first->cleanup();
    }
};

$tests['F2: UNREGISTERED webhook marks INACTIVE, sends one goodbye and stops charging'] = static function (): void {
    withContext(static function (TestContext $ctx): void {
        $ctx->subscriptionService->optIn('tel:1000000012');

        $result = $ctx->webhookService->handleSubscriptionNotification(
            DailyPass\Tests\webhookPayload('UNREGISTERED', 'tel:1000000012', '1796126401000'),
        );

        assertSame('S1000', $result['statusCode'], 'UNREGISTERED must reply S1000');
        assertSame(SubscriberStatus::INACTIVE, $ctx->subscribers->find('tel:1000000012')['status'], 'UNREGISTERED must deactivate');
        $goodbyes = array_values(array_filter(
            $ctx->carrier->sms,
            static fn (array $sms): bool => str_contains($sms['message'], 'cancelled'),
        ));
        assertCount(1, $goodbyes, 'one goodbye SMS expected');

        $ctx->dailyChargeJob->run('2026-12-01');
        assertCount(0, $ctx->carrier->debits, 'an unregistered subscriber must not be charged');
    });
};

$tests['F3: E1326 retries with the same externalTrxId and then completes'] = static function (): void {
    withContext(static function (TestContext $ctx): void {
        $ctx->subscriptionService->optIn('tel:1000000001');
        $ctx->carrier->debitQueue = ['E1326'];

        $first = $ctx->dailyChargeJob->run('2026-12-01');
        assertSame(1, $first['retry_scheduled'], 'first E1326 should schedule a retry');
        assertCount(1, $ctx->carrier->debits, 'one debit attempt expected');
        assertCount(0, $ctx->carrier->receiptMessages(), 'no receipt without a successful charge');

        $charge = $ctx->charges->findByDay('tel:1000000001', '2026-12-01');
        assertSame(ChargeStatus::RETRY_SCHEDULED, $charge['status'], 'charge should be retryable');
        assertTrue($charge['next_retry_at'] !== null, 'backoff must be persisted');
        assertSame(SubscriberStatus::ACTIVE, $ctx->subscribers->find('tel:1000000001')['status'], 'E1326 must not suspend');

        $beforeBackoff = $ctx->dailyChargeJob->run('2026-12-01');
        assertSame(1, $beforeBackoff['skipped'], 'run inside backoff should skip');
        assertCount(1, $ctx->carrier->debits, 'no request inside backoff');

        $ctx->clock->advance(6);
        $ctx->carrier->debitQueue = ['S1000'];
        $third = $ctx->dailyChargeJob->run('2026-12-01');

        assertSame(1, $third['charged'], 'retry should succeed');
        assertCount(2, $ctx->carrier->debits, 'two attempts total');
        assertSame($ctx->carrier->debits[0]['external_trx_id'], $ctx->carrier->debits[1]['external_trx_id'], 'retry must reuse the idempotency key');

        $charge = $ctx->charges->findByDay('tel:1000000001', '2026-12-01');
        assertSame(ChargeStatus::SUCCESS, $charge['status'], 'charge should finish SUCCESS');
        assertCount(2, $ctx->charges->attemptsForCharge((int) $charge['id']), 'both attempts should be audited');
        assertCount(1, $ctx->carrier->receiptMessages(), 'one receipt after eventual success');
    });
};

$tests['F3: E1308 is permanent, suspends the subscriber and is never retried'] = static function (): void {
    withContext(static function (TestContext $ctx): void {
        $ctx->subscriptionService->optIn('tel:1000000002');
        $ctx->carrier->defaultDebitStatus = 'E1308';

        $first = $ctx->dailyChargeJob->run('2026-12-01');
        assertSame(1, $first['permanent_failed'], 'E1308 should be permanent failure');
        assertSame(SubscriberStatus::SUSPENDED, $ctx->subscribers->find('tel:1000000002')['status'], 'E1308 must suspend');
        assertSame(ChargeStatus::PERMANENT_FAILED, $ctx->charges->findByDay('tel:1000000002', '2026-12-01')['status'], 'charge must be terminal');
        assertCount(0, $ctx->carrier->receiptMessages(), 'no receipt on failure');

        $second = $ctx->dailyChargeJob->run('2026-12-01');
        assertSame(0, $second['subscribers'], 'suspended subscriber leaves the active set');
        assertCount(1, $ctx->carrier->debits, 'no retry after E1308');
    });
};

$tests['F3: E1337 duplicate is terminal, does not retry and does not send a second receipt'] = static function (): void {
    withContext(static function (TestContext $ctx): void {
        $ctx->subscriptionService->optIn('tel:1000000003');
        $ctx->carrier->defaultDebitStatus = 'E1337';

        $first = $ctx->dailyChargeJob->run('2026-12-01');
        assertSame(1, $first['duplicate'], 'E1337 should be classified as duplicate');
        assertSame(ChargeStatus::DUPLICATE, $ctx->charges->findByDay('tel:1000000003', '2026-12-01')['status'], 'duplicate is terminal');
        assertCount(0, $ctx->carrier->receiptMessages(), 'duplicate must not produce a receipt');

        $ctx->dailyChargeJob->run('2026-12-01');
        assertCount(1, $ctx->carrier->debits, 'E1337 must never be retried');
    });
};

$tests['F3: retry exhaustion stays ACTIVE in grace, then stops same-day attempts'] = static function (): void {
    withContext(static function (TestContext $ctx): void {
        $ctx->subscriptionService->optIn('tel:1000000004');
        $ctx->carrier->debitQueue = ['E1326', 'E1326', 'E1326'];

        $ctx->dailyChargeJob->run('2026-12-01');
        $ctx->clock->advance(6);
        $ctx->dailyChargeJob->run('2026-12-01');
        $ctx->clock->advance(16);
        $third = $ctx->dailyChargeJob->run('2026-12-01');

        assertSame(1, $third['retry_exhausted'], 'third retryable failure should exhaust attempts');
        $charge = $ctx->charges->findByDay('tel:1000000004', '2026-12-01');
        assertSame(ChargeStatus::RETRY_EXHAUSTED, $charge['status'], 'charge is exhausted for the day');
        assertTrue($charge['grace_until'] !== null, 'grace until must be persisted');
        assertSame(SubscriberStatus::ACTIVE, $ctx->subscribers->find('tel:1000000004')['status'], 'grace keeps service active');

        $ctx->clock->advance(3600);
        $ctx->dailyChargeJob->run('2026-12-01');
        assertCount(3, $ctx->carrier->debits, 'no fourth attempt on the same day');
    });
};

$tests['F4: STOP marks INACTIVE before a stale job can charge'] = static function (): void {
    withContext(static function (TestContext $ctx): void {
        $ctx->subscriptionService->optIn('tel:1000000005');

        // Simulate a job that already took its active-subscriber snapshot.
        $snapshot = $ctx->subscribers->activeSubscriberIds();
        assertTrue(in_array('tel:1000000005', $snapshot, true), 'subscriber is in the job snapshot');

        $result = $ctx->subscriptionService->optOutByUser('tel:1000000005');
        assertSame(SubscriberStatus::INACTIVE, $result['status'], 'STOP must mark INACTIVE');
        assertCount(1, array_filter($ctx->carrier->subscriptionCalls, static fn (array $c): bool => $c['action'] === '0'), 'platform opt-out must be called');

        $job = $ctx->dailyChargeJob->run('2026-12-01');
        assertSame(0, $job['charged'], 'stale job must charge nobody');
        assertCount(0, $ctx->carrier->debits, 'no debit after opt-out');
        assertCount(0, $ctx->charges->forSubscriber('tel:1000000005', '2026-12-01'), 'no charge row after opt-out');

        // Replayed STOP must not send a second goodbye or call the Platform twice.
        $ctx->subscriptionService->optOutByUser('tel:1000000005');
        $goodbyes = array_values(array_filter(
            $ctx->carrier->sms,
            static fn (array $sms): bool => str_contains($sms['message'], 'cancelled'),
        ));
        assertCount(1, $goodbyes, 'goodbye SMS must be at-most-once');
        assertCount(1, array_filter($ctx->carrier->subscriptionCalls, static fn (array $c): bool => $c['action'] === '0'), 'duplicate STOP should not re-call opt-out');
    });
};

$tests['F4: STOP on a SUSPENDED subscriber syncs the Platform opt-out and sends goodbye'] = static function (): void {
    withContext(static function (TestContext $ctx): void {
        $ctx->subscriptionService->optIn('tel:1000000014');
        $ctx->carrier->defaultDebitStatus = 'E1308';
        $ctx->dailyChargeJob->run('2026-12-01');

        assertSame(SubscriberStatus::SUSPENDED, $ctx->subscribers->find('tel:1000000014')['status'], 'E1308 must suspend the subscriber');

        $result = $ctx->subscriptionService->optOutByUser('tel:1000000014');

        assertSame(SubscriberStatus::INACTIVE, $result['status'], 'STOP must mark a suspended subscriber INACTIVE');
        assertSame(true, $result['platform_synced'], 'Platform opt-out must be synced for a suspended subscriber');
        assertCount(1, array_filter($ctx->carrier->subscriptionCalls, static fn (array $c): bool => $c['action'] === '0'), 'platform opt-out must be called');
        $goodbyes = array_values(array_filter(
            $ctx->carrier->sms,
            static fn (array $sms): bool => str_contains($sms['message'], 'cancelled'),
        ));
        assertCount(1, $goodbyes, 'one goodbye SMS expected');

        $ctx->dailyChargeJob->run('2026-12-01');
        assertCount(1, $ctx->carrier->debits, 'no charge after STOP on a suspended subscriber');
    });
};

$tests['F4: a delayed REGISTERED event older than STOP cannot revive the subscription'] = static function (): void {
    $clock = new DailyPass\Tests\FrozenClock(new \DateTimeImmutable('2026-12-01T12:00:00.500000+00:00'));
    $context = new TestContext(DailyPass\Tests\tempDbPath(), $clock);

    try {
        $subscriberId = 'tel:1000000021';
        $context->subscriptionService->optIn($subscriberId);
        $stop = $context->subscriptionService->optOutByUser($subscriberId);
        assertSame(SubscriberStatus::INACTIVE, $stop['status'], 'STOP must mark INACTIVE');

        // 12:00:00.400 is before the STOP at .500, but in the same wall-clock
        // second. A seconds-truncated watermark would wrongly accept it.
        $eventMs = (new \DateTimeImmutable('2026-12-01T12:00:00.400000+00:00'))->getTimestamp() * 1000 + 400;
        $context->webhookService->handleSubscriptionNotification(
            DailyPass\Tests\webhookPayload('REGISTERED', $subscriberId, (string) $eventMs),
        );

        assertSame(
            SubscriberStatus::INACTIVE,
            $context->subscribers->find($subscriberId)['status'],
            'an older REGISTERED event must not reactivate after STOP',
        );

        $job = $context->dailyChargeJob->run('2026-12-01');
        assertSame(0, $job['charged'], 'no charge after STOP');
        assertCount(0, $context->carrier->debits, 'no debit after STOP');
    } finally {
        $context->cleanup();
    }
};

$tests['F4: a delayed UNREGISTERED from the previous cycle cannot cancel a re-opt-in'] = static function (): void {
    $clock = new DailyPass\Tests\FrozenClock(new \DateTimeImmutable('2026-12-01T12:00:00.500000+00:00'));
    $context = new TestContext(DailyPass\Tests\tempDbPath(), $clock);

    try {
        $subscriberId = 'tel:1000000022';
        $context->subscriptionService->optIn($subscriberId);
        $context->subscriptionService->optOutByUser($subscriberId);

        // Re-opt-in 200 ms after STOP. This must advance the event watermark.
        $clock->advanceMillis(200);
        $context->subscriptionService->optIn($subscriberId);
        assertSame(
            SubscriberStatus::ACTIVE,
            $context->subscribers->find($subscriberId)['status'],
            're-opt-in must be ACTIVE',
        );

        // 12:00:00.600 is after the STOP (.500) but before the re-opt-in (.700).
        $eventMs = (new \DateTimeImmutable('2026-12-01T12:00:00.600000+00:00'))->getTimestamp() * 1000 + 600;
        $context->webhookService->handleSubscriptionNotification(
            DailyPass\Tests\webhookPayload('UNREGISTERED', $subscriberId, (string) $eventMs),
        );

        assertSame(
            SubscriberStatus::ACTIVE,
            $context->subscribers->find($subscriberId)['status'],
            'a delayed UNREGISTERED older than the re-opt-in must be ignored',
        );

        $job = $context->dailyChargeJob->run('2026-12-01');
        assertSame(1, $job['charged'], 'the re-opted-in subscriber must still be charged');
        assertCount(1, $context->carrier->debits, 'exactly one debit');
    } finally {
        $context->cleanup();
    }
};

$tests['Masked subscriberId is treated as an opaque stable alias'] = static function (): void {
    withContext(static function (TestContext $ctx): void {
        $masked = 'tel:masked-7f3a9c';
        $ctx->webhookService->handleSubscriptionNotification(
            DailyPass\Tests\webhookPayload('REGISTERED', $masked, '1700000000100'),
        );

        $job = $ctx->dailyChargeJob->run('2026-12-01');
        assertSame(1, $job['charged'], 'masked alias should charge');
        assertSame($masked, $ctx->carrier->debits[0]['subscriber_id'], 'opaque alias must be passed through unchanged');
        assertTrue($ctx->charges->findByDay($masked, '2026-12-01') !== null, 'charge stored against alias');
    });
};

$tests['Boundary validation rejects malformed MSISDN before the platform call'] = static function (): void {
    withContext(static function (TestContext $ctx): void {
        foreach (['1000000001', 'tel:123', 'tel:12ab34', 'tel: 1000000001'] as $junk) {
            try {
                $ctx->subscriptionService->optIn($junk);
                fail('junk MSISDN should be rejected: ' . $junk);
            } catch (DailyPass\Exception\ValidationException) {
                // Expected.
            }
        }
        assertCount(0, $ctx->carrier->subscriptionCalls, 'junk must not reach the Platform');
        assertCount(0, $ctx->subscribers->all(), 'junk must not create subscribers');
    });
};

$tests['E1318 is classified as retryable, not permanent'] = static function (): void {
    withContext(static function (TestContext $ctx): void {
        $ctx->subscriptionService->optIn('tel:1000000006');
        $ctx->carrier->defaultDebitStatus = 'E1318';
        $ctx->dailyChargeJob->run('2026-12-01');

        assertSame(ChargeStatus::RETRY_SCHEDULED, $ctx->charges->findByDay('tel:1000000006', '2026-12-01')['status'], 'E1318 must be retryable');
        assertSame(SubscriberStatus::ACTIVE, $ctx->subscribers->find('tel:1000000006')['status'], 'E1318 must not suspend');
    });
};

$tests['Amount validation rejects junk and accepts exactly 2 decimals'] = static function (): void {
    foreach (['5', '5.0', '5.000', '-1.00', '01.00', '1e2', '0.00'] as $junk) {
        try {
            Money::assertAmount($junk);
            fail('amount should be rejected: ' . $junk);
        } catch (ValidationException) {
            // Expected.
        }
    }

    Money::assertAmount('0.01');
    Money::assertAmount('5.00');
    Money::assertAmount('999999999.99');
};

$tests['Idempotency key is deterministic per subscriber/day and never attempt-scoped'] = static function (): void {
    $first = IdempotencyKey::daily('APP_TEST', 'tel:1000000001', '2026-12-01');
    $same = IdempotencyKey::daily('APP_TEST', 'tel:1000000001', '2026-12-01');
    $nextDay = IdempotencyKey::daily('APP_TEST', 'tel:1000000001', '2026-12-02');
    $otherSubscriber = IdempotencyKey::daily('APP_TEST', 'tel:1000000002', '2026-12-01');

    assertSame($first, $same, 'same logical daily charge must reuse the key');
    assertTrue($first !== $nextDay, 'a new billing day gets a new key');
    assertTrue($first !== $otherSubscriber, 'different subscriber gets a different key');
    assertTrue(str_starts_with($first, 'DP1') && strlen($first) <= 64, 'key must fit the Platform field');
};

$tests['F4: concurrent in-flight charge is linearized before STOP commits'] = static function (): void {
    $context = new TestContext(DailyPass\Tests\tempDbPath());
    $marker = $context->config->dbPath . '.marker';
    $process = null;
    $pipes = [];
    try {
        $context->subscriptionService->optIn('tel:1000000010');

        $descriptors = [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/workers/charge_worker.php'],
            $descriptors,
            $pipes,
            dirname(__DIR__),
            [
                'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                'TEST_DB_PATH' => $context->config->dbPath,
                'TEST_MARKER' => $marker,
            ],
        );
        assertTrue(is_resource($process), 'worker process must start');

        $deadline = microtime(true) + 5.0;
        while (!is_file($marker) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        assertTrue(is_file($marker), 'charge worker did not reach Direct Debit');

        $started = microtime(true);
        $result = $context->subscriptionService->optOutByUser('tel:1000000010');
        $elapsed = microtime(true) - $started;

        assertSame(SubscriberStatus::INACTIVE, $result['status'], 'STOP must complete with INACTIVE');
        assertTrue($elapsed >= 0.25, 'STOP should wait for the in-flight write transaction');

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $pipes = [];
        $exitCode = proc_close($process);
        $process = null;

        assertSame(0, $exitCode, 'charge worker should exit cleanly: ' . $stderr);
        $workerResult = json_decode(trim((string) $stdout), true);
        assertSame('charged', $workerResult['outcome'] ?? null, 'in-flight charge should have completed first');

        $charge = $context->charges->findByDay('tel:1000000010', '2026-12-01');
        assertSame(ChargeStatus::SUCCESS, $charge['status'], 'exactly one successful charge');
        assertCount(1, $context->charges->attemptsForCharge((int) $charge['id']), 'exactly one debit attempt');

        $context->dailyChargeJob->run('2026-12-01');
        assertCount(0, $context->carrier->debits, 'no new debit after STOP has committed');
        assertCount(1, $context->charges->attemptsForCharge((int) $charge['id']), 'no extra attempt after STOP');
    } finally {
        if (is_resource($process)) {
            $status = proc_get_status($process);
            if ($status['running']) {
                proc_terminate($process);
            }
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            @proc_close($process);
        }
        if (is_file($marker)) {
            @unlink($marker);
        }
        $context->cleanup();
    }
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

$duration = microtime(true) - $startedAt;
fwrite(STDOUT, sprintf(
    "\n%d test(s), %d failure(s), %.2fs\n",
    count($tests),
    $failures,
    $duration,
));

exit($failures === 0 ? 0 : 1);

