<?php

declare(strict_types=1);

namespace DailyPass\Support;

use DailyPass\Exception\ValidationException;

final class SubscriberId
{
    /**
     * Public opt-in input: deliberately strict (tel: + digits).
     */
    public static function assertUserMsisdn(string $subscriberId): void
    {
        if (!preg_match('/^tel:\d{5,15}$/D', $subscriberId)) {
            throw new ValidationException('msisdn must look like tel: followed by 5-15 digits');
        }
    }

    /**
     * Platform-originated IDs are opaque. They can be real numbers or stable masked
     * aliases; this service never parses a phone number out of this value.
     */
    public static function assertPlatformId(string $subscriberId): void
    {
        if (!preg_match('/^tel:[\x21-\x7E]{1,128}$/D', $subscriberId)) {
            throw new ValidationException('subscriberId must start with tel: and contain printable, non-space characters');
        }
    }
}
