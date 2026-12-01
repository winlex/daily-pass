<?php

declare(strict_types=1);

namespace DailyPass\Billing;

final class ChargeStatus
{
    public const IN_PROGRESS = 'IN_PROGRESS';
    public const SUCCESS = 'SUCCESS';
    public const RETRY_SCHEDULED = 'RETRY_SCHEDULED';
    public const RETRY_EXHAUSTED = 'RETRY_EXHAUSTED';
    public const PERMANENT_FAILED = 'PERMANENT_FAILED';
    public const DUPLICATE = 'DUPLICATE';
    public const MANUAL_REVIEW = 'MANUAL_REVIEW';

    public const TERMINAL = [
        self::SUCCESS,
        self::RETRY_EXHAUSTED,
        self::PERMANENT_FAILED,
        self::DUPLICATE,
        self::MANUAL_REVIEW,
    ];
}
