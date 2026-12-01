<?php

declare(strict_types=1);

namespace DailyPass\Support;

use DailyPass\Exception\ValidationException;

final class Money
{
    public static function assertAmount(string $amount): void
    {
        if (!preg_match('/^(0|[1-9]\d{0,8})\.\d{2}$/D', $amount)) {
            throw new ValidationException('amount must be a positive decimal string with exactly 2 fractional digits');
        }

        if ((float) $amount <= 0.0) {
            throw new ValidationException('amount must be greater than zero');
        }
    }
}
