<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use RuntimeException;
use TradingBot\Support\Logger;

final class GptChatCompletionsClient implements GeminiClientInterface
{
    private const DEFAULT_BASE_URL = 'https://api.gapgpt.app/v1/chat/completions';

    private readonly string $endpoint;

    public function __construct(
        private readonly Logger $logger,
        private readonly string $apiKey,
        private readonly string $model = 'gpt-4o',
        private readonly int $timeoutSeconds = 30,
        string $baseUrl = self::DEFAULT_BASE_URL,
    ) {
        $this->endpoint = self::resolveEndpoint($baseUrl);
    }

    public function enabled(): bool
    {
        return trim($this->apiKey) !== '';
    }

    public function endpoint(): string
    {
        return $this->endpoint;
    }

    public function model(): string
    {
        return $this->model;
    }

    public static function resolveEndpoint(string $baseUrl): string
    {
        $base = rtrim(trim($baseUrl), '/');
        if ($base === '') {
            return self::DEFAULT_BASE_URL;
        }

        $lower = strtolower($base);
        if (str_ends_with($lower, '/chat/completions')) {
            return $base;
        }
        if (str_ends_with($lower, '/v1')) {
            return $base . '/chat/completions';
        }

        return $base . '/v1/chat/completions';
    }

    /**
     * @param array<string, mixed> $responseSchema
     * @return array{interaction_id: ?string, text: string, parsed: ?array, raw: array}
     */
    public function reviewTrade(string $systemInstruction, string $userInput, array $responseSchema): array
    {
        unset($responseSchema);

        if (!$this->enabled()) {
            throw new RuntimeException('GPT API key is missing.');
        }

        $body = [
            'model' => $this->model,
            'messages' => [
                ['role' => 'system', 'content' => $systemInstruction],
                ['role' => 'user', 'content' => $userInput],
            ],
            'response_format' => [
                'type' => 'json_object',
            ],
        ];

        $raw = $this->post($body);
        $text = self::extractOutputText($raw);
        $parsed = null;
        if ($text !== '') {
            $decoded = json_decode($text, true);
            if (is_array($decoded)) {
                $parsed = $decoded;
            }
        }

        return [
            'interaction_id' => isset($raw['id']) ? (string) $raw['id'] : null,
            'text' => $text,
            'parsed' => $parsed,
            'raw' => $raw,
        ];
    }

    /**
     * @param array<string, mixed> $raw
     */
    public static function extractOutputText(array $raw): string
    {
        $content = $raw['choices'][0]['message']['content'] ?? null;
        if (!is_string($content)) {
            return '';
        }

        $text = trim($content);
        if ($text === '') {
            return '';
        }

        if (preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $text, $matches) === 1) {
            return trim($matches[1]);
        }

        return $text;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function post(array $payload): array
    {
        $handle = curl_init($this->endpoint);
        if ($handle === false) {
            throw new RuntimeException('Unable to initialize GPT HTTP client.');
        }

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new RuntimeException('Unable to encode GPT request body.');
        }

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $this->apiKey,
        ];

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => $this->timeoutSeconds,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $encoded,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'TradingBot/1.0',
        ]);

        $body = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        if ($body === false || $errno !== 0) {
            $this->logger->error('GPT transport error', [
                'label' => 'ai_analyst',
                'error' => $error,
                'errno' => $errno,
            ]);
            throw new RuntimeException('GPT transport error: ' . $error, $errno === 28 ? 28 : 0);
        }

        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('GPT returned invalid JSON.');
        }

        if ($status < 200 || $status >= 300) {
            $message = (string) ($decoded['error']['message'] ?? ('HTTP ' . $status));
            $this->logger->error('GPT API error', [
                'label' => 'ai_analyst',
                'status' => $status,
                'error' => $message,
            ]);
            throw new RuntimeException('GPT API error: ' . $message, $status);
        }

        return $decoded;
    }
}
