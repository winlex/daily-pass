<?php

declare(strict_types=1);

namespace DailyPass\Support;

final class IdempotencyKey
{
    /**
     * One logical daily charge = one externalTrxId.
     *
     * The key is deliberately independent of attempt number, amount and currency:
     * a job re-run, a transient retry, or a config change inside the same billing
     * day must reuse the exact same value. The Platform can then collapse a
     * duplicate request into E1337 instead of creating a second charge.
     */
    public static function daily(string $applicationId, string $subscriberId, string $billingDay): string
    {
        $material = implode("\0", ['daily-pass', 'v1', $applicationId, $subscriberId, $billingDay]);
        $hash = strtoupper(substr(hash('sha256', $material), 0, 32));

        return 'DP1' . $hash;
    }
}
