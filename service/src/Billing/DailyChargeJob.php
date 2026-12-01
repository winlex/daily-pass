<?php

declare(strict_types=1);

namespace DailyPass\Billing;

use DailyPass\Config;
use DailyPass\Subscription\SubscriberRepository;
use DailyPass\Support\Clock;
use DailyPass\Support\Time;

final class DailyChargeJob
{
    public function __construct(
        private readonly SubscriberRepository $subscribers,
        private readonly ChargeService $chargeService,
        private readonly Clock $clock,
        private readonly Config $config,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function run(?string $billingDay = null, bool $forceRetry = false): array
    {
        $billingDay ??= Time::billingDay($this->clock->now(), $this->config->timezone);
        Time::assertBillingDay($billingDay);

        // This snapshot may become stale immediately. ChargeService re-checks the
        // subscriber status inside the same write transaction as the debit, which
        // closes the opt-out / stale-job race.
        $subscriberIds = $this->subscribers->activeSubscriberIds();

        $counts = [
            'subscribers' => count($subscriberIds),
            'charged' => 0,
            'skipped' => 0,
            'retry_scheduled' => 0,
            'retry_exhausted' => 0,
            'permanent_failed' => 0,
            'duplicate' => 0,
            'manual_review' => 0,
            'errors' => 0,
        ];
        $details = [];

        foreach ($subscriberIds as $subscriberId) {
            try {
                $result = $this->chargeService->charge($subscriberId, $billingDay, $forceRetry);
                $outcome = (string) ($result['outcome'] ?? 'error');
                if (array_key_exists($outcome, $counts)) {
                    $counts[$outcome]++;
                }
                $details[] = ['subscriber_id' => $subscriberId] + $result;
            } catch (\Throwable $exception) {
                $counts['errors']++;
                $details[] = [
                    'subscriber_id' => $subscriberId,
                    'outcome' => 'error',
                    'error' => $exception::class,
                ];
                error_log('Daily charge failed for one subscriber: ' . $exception::class);
            }
        }

        return [
            'billing_day' => $billingDay,
            'force_retry' => $forceRetry,
        ] + $counts + ['details' => $details];
    }
}
