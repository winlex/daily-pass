<?php

declare(strict_types=1);

namespace DailyPass\Subscription;

final class SubscriberStatus
{
    public const PENDING = 'PENDING';
    public const ACTIVE = 'ACTIVE';
    public const INACTIVE = 'INACTIVE';
    public const SUSPENDED = 'SUSPENDED';
}
