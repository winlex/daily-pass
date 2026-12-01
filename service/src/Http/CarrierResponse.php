<?php

declare(strict_types=1);

namespace DailyPass\Http;

final class CarrierResponse
{
    public function __construct(
        public readonly string $statusCode,
        public readonly string $statusDetail,
        public readonly ?string $referenceId = null,
        public readonly ?string $internalTrxId = null,
        public readonly ?string $subscriptionStatus = null,
        public readonly ?string $requestId = null,
        public readonly ?string $externalTrxId = null,
    ) {
    }

    public function isSuccess(): bool
    {
        return $this->statusCode === 'S1000';
    }
}
