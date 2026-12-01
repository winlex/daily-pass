<?php

declare(strict_types=1);

namespace DailyPass;

use DailyPass\Exception\ValidationException;
use DailyPass\Support\Money;

final class Config
{
    /**
     * @param list<int> $retryBackoffSeconds
     */
    public function __construct(
        public readonly string $dbPath,
        public readonly string $carrierBaseUrl,
        public readonly string $applicationId,
        public readonly string $password,
        public readonly string $dailyAmount,
        public readonly string $currency,
        public readonly string $timezone,
        public readonly int $httpTimeoutSeconds,
        public readonly int $maxChargeAttempts,
        public readonly array $retryBackoffSeconds,
        public readonly int $graceDays,
        public readonly string $adminToken,
        public readonly string $smsSourceAddress,
        public readonly int $busyTimeoutMs,
        public readonly string $environment,
    ) {
        Money::assertAmount($dailyAmount);

        if (!preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new ValidationException('currency must be a 3-letter ISO code');
        }
        if (!preg_match('/^[\x21-\x7E]{1,128}$/D', $applicationId)) {
            throw new ValidationException('CARRIER_APPLICATION_ID is invalid');
        }
        if ($password === '') {
            throw new ValidationException('CARRIER_PASSWORD must not be empty');
        }
        if (!filter_var($carrierBaseUrl, FILTER_VALIDATE_URL)) {
            throw new ValidationException('CARRIER_BASE_URL must be a valid URL');
        }
        if ($maxChargeAttempts < 1 || $maxChargeAttempts > 20) {
            throw new ValidationException('MAX_CHARGE_ATTEMPTS must be between 1 and 20');
        }
        if ($retryBackoffSeconds === []) {
            throw new ValidationException('RETRY_BACKOFF_SECONDS must contain at least one value');
        }
        foreach ($retryBackoffSeconds as $seconds) {
            if ($seconds < 0) {
                throw new ValidationException('RETRY_BACKOFF_SECONDS values must be non-negative');
            }
        }
        if ($graceDays < 0) {
            throw new ValidationException('GRACE_DAYS must be non-negative');
        }
        if ($adminToken === '') {
            throw new ValidationException('ADMIN_TOKEN must not be empty');
        }
        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw new ValidationException('BILLING_TIMEZONE is invalid');
        }
        if ($httpTimeoutSeconds < 1 || $httpTimeoutSeconds > 60) {
            throw new ValidationException('CARRIER_TIMEOUT_SECONDS must be between 1 and 60');
        }
        if ($busyTimeoutMs < 1) {
            throw new ValidationException('DB_BUSY_TIMEOUT_MS must be positive');
        }
    }

    public static function fromEnv(): self
    {
        $backoff = array_map(
            static fn (string $part): int => (int) trim($part),
            explode(',', self::env('RETRY_BACKOFF_SECONDS', '5,15,45')),
        );

        return new self(
            dbPath: self::requiredEnv('DB_PATH'),
            carrierBaseUrl: self::requiredEnv('CARRIER_BASE_URL'),
            applicationId: self::requiredEnv('CARRIER_APPLICATION_ID'),
            password: self::requiredEnv('CARRIER_PASSWORD'),
            dailyAmount: self::env('DAILY_AMOUNT', '5.00'),
            currency: self::env('CURRENCY', 'XTS'),
            timezone: self::env('BILLING_TIMEZONE', 'UTC'),
            httpTimeoutSeconds: (int) self::env('CARRIER_TIMEOUT_SECONDS', '5'),
            maxChargeAttempts: (int) self::env('MAX_CHARGE_ATTEMPTS', '3'),
            retryBackoffSeconds: $backoff,
            graceDays: (int) self::env('GRACE_DAYS', '3'),
            adminToken: self::requiredEnv('ADMIN_TOKEN'),
            smsSourceAddress: self::env('SMS_SOURCE_ADDRESS', 'DailyPass'),
            busyTimeoutMs: (int) self::env('DB_BUSY_TIMEOUT_MS', '10000'),
            environment: self::env('APP_ENV', 'production'),
        );
    }

    private static function requiredEnv(string $name): string
    {
        $value = getenv($name);
        if ($value === false || trim($value) === '') {
            throw new \RuntimeException(sprintf('Required environment variable %s is missing', $name));
        }

        return $value;
    }

    private static function env(string $name, string $default): string
    {
        $value = getenv($name);
        return $value === false || $value === '' ? $default : $value;
    }
}
