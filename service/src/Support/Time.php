<?php

declare(strict_types=1);

namespace DailyPass\Support;

use DailyPass\Exception\ValidationException;

final class Time
{
    public static function format(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    public static function toMillis(\DateTimeImmutable $time): int
    {
        // Keep sub-second precision. A STOP at 12:00:00.900 must fence an event
        // stamped 12:00:00.500, even though both are in the same wall-clock
        // second. Truncating to seconds here would let that older event revive a
        // cancelled subscription.
        return ((int) $time->format('U')) * 1000 + ((int) $time->format('v'));
    }

    public static function addSeconds(\DateTimeImmutable $time, int $seconds): \DateTimeImmutable
    {
        return $time->modify(sprintf('%+d seconds', $seconds));
    }

    public static function addDays(\DateTimeImmutable $time, int $days): \DateTimeImmutable
    {
        return $time->modify(sprintf('%+d days', $days));
    }

    public static function billingDay(\DateTimeImmutable $now, string $timezone): string
    {
        return $now->setTimezone(new \DateTimeZone($timezone))->format('Y-m-d');
    }

    public static function assertBillingDay(string $day): void
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if ($parsed === false || $parsed->format('Y-m-d') !== $day) {
            throw new ValidationException('billing day must be a valid YYYY-MM-DD date');
        }
    }

    public static function parseEventMs(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $number = (int) $value;
            // Accept seconds or milliseconds. The Platform example uses milliseconds.
            return $number < 10_000_000_000 ? $number * 1000 : $number;
        }

        if (!is_string($value)) {
            return null;
        }

        $timestamp = strtotime($value);
        return $timestamp === false ? null : $timestamp * 1000;
    }
}
