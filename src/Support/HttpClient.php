<?php

declare(strict_types=1);

namespace TradingBot\Support;

use RuntimeException;

final class HttpClient
{
    public function __construct(
        private readonly Logger $logger,
        private readonly int $timeoutSeconds = 10,
        private readonly int $retries = 2,
        private readonly ?string $proxy = null,
    ) {
    }

    public function getJson(string $url, array $query = [], ?int $timeoutSeconds = null): array
    {
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }

        $attempt = 0;
        $lastError = null;

        while ($attempt <= $this->retries) {
            $attempt++;

            try {
                return $this->request($url, [], false, false, $timeoutSeconds);
            } catch (RuntimeException $exception) {
                $lastError = $exception;

                if ($attempt > $this->retries || !$this->isRetryable($exception)) {
                    $this->logger->error('HTTP request failed', [
                        'url' => $url,
                        'attempt' => $attempt,
                        'error' => $exception->getMessage(),
                    ]);
                    throw $exception;
                }

                usleep(250000 * $attempt);
            }
        }

        throw $lastError ?? new RuntimeException('HTTP request failed.');
    }

    public function postJson(string $url, array $fields = [], ?int $timeoutSeconds = null): array
    {
        $attempt = 0;
        $lastError = null;

        while ($attempt <= $this->retries) {
            $attempt++;

            try {
                return $this->request($url, $fields, true, true, $timeoutSeconds);
            } catch (RuntimeException $exception) {
                $lastError = $exception;

                if ($attempt > $this->retries || !$this->isRetryable($exception)) {
                    $this->logger->error('HTTP POST failed', [
                        'url' => $url,
                        'attempt' => $attempt,
                        'error' => $exception->getMessage(),
                    ]);
                    throw $exception;
                }

                usleep(250000 * $attempt);
            }
        }

        throw $lastError ?? new RuntimeException('HTTP POST failed.');
    }

    private function request(
        string $url,
        array $fields = [],
        bool $post = false,
        bool $jsonBody = false,
        ?int $timeoutSeconds = null
    ): array {
        $handle = curl_init($url);

        if ($handle === false) {
            throw new RuntimeException('Unable to initialize HTTP client.');
        }

        $timeout = $timeoutSeconds ?? $this->timeoutSeconds;
        $headers = ['Accept: application/json'];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'TradingBot/1.0',
        ];

        if ($post) {
            $options[CURLOPT_POST] = true;
            if ($jsonBody) {
                $encoded = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($encoded === false) {
                    throw new RuntimeException('Unable to encode JSON body.');
                }
                $options[CURLOPT_POSTFIELDS] = $encoded;
                $headers[] = 'Content-Type: application/json';
            } else {
                $options[CURLOPT_POSTFIELDS] = http_build_query($fields);
            }
        }

        $options[CURLOPT_HTTPHEADER] = $headers;
        if ($this->proxy !== null && trim($this->proxy) !== '') {
            $options[CURLOPT_PROXY] = trim($this->proxy);
            $options[CURLOPT_PROXYTYPE] = CURLPROXY_HTTP;
            $options[CURLOPT_SSL_VERIFYPEER] = false;
            $options[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        curl_setopt_array($handle, $options);

        $body = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        if ($body === false || $errno !== 0) {
            throw new RuntimeException('HTTP timeout or transport error: ' . $error, $errno === 28 ? 28 : 0);
        }

        if ($status >= 500 || $status === 429) {
            throw new RuntimeException('HTTP retryable status: ' . $status, $status);
        }

        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('HTTP error status: ' . $status, $status);
        }

        $decoded = json_decode((string) $body, true);

        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid JSON response.');
        }

        return $decoded;
    }

    private function isRetryable(RuntimeException $exception): bool
    {
        $code = $exception->getCode();

        return $code === 28 || $code === 429 || $code >= 500;
    }
}
