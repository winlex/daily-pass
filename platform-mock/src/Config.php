<?php

declare(strict_types=1);

namespace PlatformMock;

final class Config
{
    public const CHARGE_STATUSES = ['S1000', 'E1326', 'E1308', 'E1337', 'E1318'];

    public function __construct(
        public readonly string $dbPath,
        public readonly string $applicationId,
        public readonly string $password,
        public readonly string $defaultChargeStatus,
        public readonly bool $autoPush,
        public readonly string $serviceCallbackUrl,
        public readonly string $serviceMoUrl,
        public readonly int $httpTimeoutSeconds,
    ) {
        if ($password === '') {
            throw new \RuntimeException('MOCK_PASSWORD must not be empty');
        }
        if (!in_array($defaultChargeStatus, self::CHARGE_STATUSES, true)) {
            throw new \RuntimeException('MOCK_CHARGE_STATUS is unsupported');
        }
    }

    public static function fromEnv(): self
    {
        return new self(
            dbPath: self::requiredEnv('MOCK_DB_PATH'),
            applicationId: self::requiredEnv('MOCK_APPLICATION_ID'),
            password: self::requiredEnv('MOCK_PASSWORD'),
            defaultChargeStatus: self::env('MOCK_CHARGE_STATUS', 'S1000'),
            autoPush: filter_var(self::env('MOCK_AUTO_PUSH', 'true'), FILTER_VALIDATE_BOOLEAN),
            serviceCallbackUrl: self::env('MOCK_SERVICE_CALLBACK_URL', 'http://service:8080/webhooks/subscription'),
            serviceMoUrl: self::env('MOCK_SERVICE_MO_URL', 'http://service:8080/webhooks/mo'),
            httpTimeoutSeconds: (int) self::env('MOCK_HTTP_TIMEOUT_SECONDS', '3'),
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
