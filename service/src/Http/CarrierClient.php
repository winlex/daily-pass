<?php

declare(strict_types=1);

namespace DailyPass\Http;

use DailyPass\Config;
use DailyPass\Exception\CarrierTransportException;

final class CarrierClient implements CarrierGateway
{
    public function __construct(private readonly Config $config)
    {
    }

    public function sendSubscription(string $subscriberId, string $action): CarrierResponse
    {
        return $this->post('/subscription/send', [
            'applicationId' => $this->config->applicationId,
            'password' => $this->config->password,
            'version' => '1.0',
            'action' => $action,
            'subscriberId' => $subscriberId,
        ]);
    }

    public function sendSms(string $subscriberId, string $message): CarrierResponse
    {
        return $this->post('/sms/send', [
            'applicationId' => $this->config->applicationId,
            'password' => $this->config->password,
            'message' => $message,
            'destinationAddresses' => [$subscriberId],
            'version' => '1.0',
            'sourceAddress' => $this->config->smsSourceAddress,
            'encoding' => '0',
        ]);
    }

    public function directDebit(
        string $externalTrxId,
        string $subscriberId,
        string $amount,
        string $currency,
    ): CarrierResponse {
        return $this->post('/caas/direct/debit', [
            'applicationId' => $this->config->applicationId,
            'password' => $this->config->password,
            'externalTrxId' => $externalTrxId,
            'subscriberId' => $subscriberId,
            'paymentInstrumentName' => 'Mobile Account',
            'amount' => $amount,
            'currency' => $currency,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function post(string $path, array $payload): CarrierResponse
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $url = rtrim($this->config->carrierBaseUrl, '/') . $path;

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nAccept: application/json\r\n",
                'content' => $body,
                'timeout' => $this->config->httpTimeoutSeconds,
                'ignore_errors' => true,
            ],
        ]);

        $httpStatus = 0;
        $responseBody = null;

        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $responseBody = file_get_contents($url, false, $context);
            $headers = $http_response_header ?? [];
            if (isset($headers[0]) && preg_match('/\s(\d{3})\s/', $headers[0], $match)) {
                $httpStatus = (int) $match[1];
            }
        } catch (\Throwable) {
            throw new CarrierTransportException('Carrier request failed in transport');
        } finally {
            restore_error_handler();
        }

        if ($responseBody === false || $responseBody === '') {
            throw new CarrierTransportException('Carrier request failed in transport');
        }

        try {
            $data = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new CarrierTransportException('Carrier returned a non-JSON response');
        }

        if (!is_array($data) || !isset($data['statusCode']) || !is_string($data['statusCode'])) {
            throw new CarrierTransportException('Carrier response has no statusCode');
        }

        // A valid JSON statusCode is the integration contract. HTTP status is only
        // diagnostic; the carrier reference uses 200 + statusCode for business errors.
        if ($httpStatus >= 500) {
            throw new CarrierTransportException('Carrier returned an HTTP server error');
        }

        return new CarrierResponse(
            statusCode: $data['statusCode'],
            statusDetail: (string) ($data['statusDetail'] ?? ''),
            referenceId: isset($data['referenceId']) ? (string) $data['referenceId'] : null,
            internalTrxId: isset($data['internalTrxId']) ? (string) $data['internalTrxId'] : null,
            subscriptionStatus: isset($data['subscriptionStatus']) ? (string) $data['subscriptionStatus'] : null,
            requestId: isset($data['requestId']) ? (string) $data['requestId'] : null,
            externalTrxId: isset($data['externalTrxId']) ? (string) $data['externalTrxId'] : null,
        );
    }
}
