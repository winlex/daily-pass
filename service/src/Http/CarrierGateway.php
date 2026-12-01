<?php

declare(strict_types=1);

namespace DailyPass\Http;

interface CarrierGateway
{
    public function sendSubscription(string $subscriberId, string $action): CarrierResponse;

    public function sendSms(string $subscriberId, string $message): CarrierResponse;

    public function directDebit(
        string $externalTrxId,
        string $subscriberId,
        string $amount,
        string $currency,
    ): CarrierResponse;
}
