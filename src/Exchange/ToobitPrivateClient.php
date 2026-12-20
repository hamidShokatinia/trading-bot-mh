<?php

declare(strict_types=1);

namespace TradingBot\Exchange;

use Closure;
use TradingBot\Support\Logger;
use RuntimeException;

final class ToobitPrivateClient
{
    /**
     * @param (Closure(string, string, array<string, mixed>): array<string, mixed>)|null $mockResponder
     */
    public function __construct(
        private readonly Logger $logger,
        private readonly string $apiKey,
        private readonly string $apiSecret,
        private readonly string $baseUrl = 'https://api.toobit.com',
        private readonly int $timeoutSeconds = 15,
        private readonly int $recvWindow = 15000,
        private readonly ?Closure $mockResponder = null,
    ) {
    }

    public function get(string $path, array $params = []): array
    {
        return $this->request('GET', $path, $params);
    }

    public function post(string $path, array $params = []): array
    {
        return $this->request('POST', $path, $params);
    }

    private function request(string $method, string $path, array $params): array
    {
        if ($this->mockResponder !== null) {
            return ($this->mockResponder)(strtoupper($method), $path, $params);
        }

        if ($this->apiKey === '' || $this->apiSecret === '') {
            throw new RuntimeException('Toobit API key/secret are not configured.');
        }

        $params['timestamp'] = (string) (int) floor(microtime(true) * 1000);
        $params['recvWindow'] = (string) $this->recvWindow;

        $query = $this->buildQuery($params);
        $signature = hash_hmac('sha256', $query, $this->apiSecret);
        $signed = $query . '&signature=' . $signature;

        $url = rtrim($this->baseUrl, '/') . $path;
        $headers = [
            'Accept: application/json',
            'X-BB-APIKEY: ' . $this->apiKey,
            'User-Agent: TradingBot/1.0',
        ];

        $handle = curl_init();

        if ($handle === false) {
            throw new RuntimeException('Unable to initialize Toobit HTTP client.');
        }

        if (strtoupper($method) === 'GET') {
            curl_setopt_array($handle, [
                CURLOPT_URL => $url . '?' . $signed,
                CURLOPT_HTTPGET => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => $this->timeoutSeconds,
                CURLOPT_TIMEOUT => $this->timeoutSeconds,
                CURLOPT_HTTPHEADER => $headers,
            ]);
        } else {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            curl_setopt_array($handle, [
                CURLOPT_URL => $url,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $signed,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => $this->timeoutSeconds,
                CURLOPT_TIMEOUT => $this->timeoutSeconds,
                CURLOPT_HTTPHEADER => $headers,
            ]);
        }

        $body = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        if ($body === false || $errno !== 0) {
            throw new RuntimeException('Toobit transport error: ' . $error);
        }

        $decoded = json_decode((string) $body, true);

        if (!is_array($decoded)) {
            throw new RuntimeException('Toobit invalid JSON response (HTTP ' . $status . ').');
        }

        if ($status < 200 || $status >= 300) {
            $message = $decoded['msg'] ?? $decoded['message'] ?? ('HTTP ' . $status);
            $this->logger->error('Toobit API error', [
                'path' => $path,
                'status' => $status,
                'message' => $message,
            ]);
            throw new RuntimeException('Toobit API error: ' . $message, $status);
        }

        if (isset($decoded['code']) && (int) $decoded['code'] !== 0 && (int) $decoded['code'] !== 200) {
            $message = (string) ($decoded['msg'] ?? $decoded['message'] ?? 'Unknown Toobit error');
            throw new RuntimeException('Toobit API error: ' . $message, (int) $decoded['code']);
        }

        return $decoded;
    }

    private function buildQuery(array $params): string
    {
        $parts = [];

        foreach ($params as $key => $value) {
            if ($value === null) {
                continue;
            }

            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }

            $parts[] = $key . '=' . $value;
        }

        return implode('&', $parts);
    }
}
