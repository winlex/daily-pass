<?php

declare(strict_types=1);

namespace PlatformMock;

final class HttpClient
{
    /**
     * @param array<string, mixed> $payload
     * @return array{http_status: int, body: array<string, mixed>|null, raw: string}
     */
    public static function postJson(string $url, array $payload, int $timeoutSeconds): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nAccept: application/json\r\n",
                'content' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'timeout' => $timeoutSeconds,
                'ignore_errors' => true,
            ],
        ]);

        $httpStatus = 0;
        $raw = '';

        set_error_handler(static fn (): bool => true);
        try {
            $raw = (string) @file_get_contents($url, false, $context);
            $headers = $http_response_header ?? [];
            if (isset($headers[0]) && preg_match('/\s(\d{3})\s/', $headers[0], $match)) {
                $httpStatus = (int) $match[1];
            }
        } catch (\Throwable) {
            throw new \RuntimeException('Callback transport failed');
        } finally {
            restore_error_handler();
        }

        $body = null;
        if ($raw !== '') {
            try {
                $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $body = $decoded;
                }
            } catch (\JsonException) {
                // Keep raw response for diagnostics.
            }
        }

        return ['http_status' => $httpStatus, 'body' => $body, 'raw' => $raw];
    }
}
