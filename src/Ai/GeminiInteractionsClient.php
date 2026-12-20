<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use RuntimeException;
use TradingBot\Support\Logger;

final class GeminiInteractionsClient implements GeminiClientInterface
{
    private const DEFAULT_PROXY_BASE_URL = 'https://ai.one-developer.ir';
    private const API_REVISION = '2026-05-20';

    private readonly string $endpoint;

    public function __construct(
        private readonly Logger $logger,
        private readonly string $apiKey,
        private readonly string $model = 'gemini-3.8-flash',
        private readonly int $timeoutSeconds = 30,
        string $baseUrl = self::DEFAULT_PROXY_BASE_URL,
        private readonly string $puterToken = '',
        private readonly string $puterModel = 'gpt-5.6-luna',
    ) {
        $this->endpoint = self::resolveEndpoint($baseUrl);
    }

    public function enabled(): bool
    {
        return trim($this->apiKey) !== '' || trim($this->puterToken) !== '';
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
            $base = self::DEFAULT_PROXY_BASE_URL;
        }
        if (str_ends_with(strtolower($base), '/interactions')) {
            return $base;
        }

        return $base . '/interactions';
    }

    /**
     * @param array<string, mixed> $responseSchema
     * @return array{interaction_id: ?string, text: string, parsed: ?array, raw: array}
     */
    public function reviewTrade(string $systemInstruction, string $userInput, array $responseSchema): array
    {
        if (!$this->enabled()) {
            throw new RuntimeException('Gemini API key and Puter token are missing.');
        }

        $body = [
            'model' => $this->model,
            'store' => false,
            'system_instruction' => $systemInstruction,
            'input' => $userInput,
            'api_key' => $this->apiKey,
            'puter_token' => $this->puterToken,
            'puter_model' => $this->puterModel !== '' ? $this->puterModel : 'gpt-5.6-luna',
            'response_format' => [
                'type' => 'text',
                'mime_type' => 'application/json',
                'schema' => $responseSchema,
            ],
        ];

        $raw = $this->post($body);
        $text = $this->extractOutputText($raw);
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
     * @return array<string, mixed>
     */
    public static function tradeReviewSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'decision' => ['type' => 'string', 'enum' => ['APPROVE', 'REJECT', 'WAIT']],
                'side' => ['type' => 'string', 'enum' => ['LONG', 'SHORT']],
                'entry_price' => ['type' => 'number'],
                'stop_loss' => ['type' => 'number'],
                'take_profit' => ['type' => 'number'],
                'confidence' => ['type' => 'integer'],
                'labels' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
                'rationale' => ['type' => 'string'],
            ],
            'required' => [
                'decision',
                'side',
                'entry_price',
                'stop_loss',
                'take_profit',
                'confidence',
                'labels',
                'rationale',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function post(array $payload): array
    {
        $handle = curl_init($this->endpoint);
        if ($handle === false) {
            throw new RuntimeException('Unable to initialize Gemini HTTP client.');
        }

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new RuntimeException('Unable to encode Gemini request body.');
        }

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'Api-Revision: ' . self::API_REVISION,
        ];
        if (trim($this->apiKey) !== '') {
            $headers[] = 'x-goog-api-key: ' . $this->apiKey;
        }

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
            $this->logger->error('Gemini transport error', [
                'label' => 'ai_analyst',
                'error' => $error,
                'errno' => $errno,
            ]);
            throw new RuntimeException('Gemini transport error: ' . $error, $errno === 28 ? 28 : 0);
        }

        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Gemini returned invalid JSON.');
        }

        if ($status < 200 || $status >= 300) {
            $message = (string) ($decoded['error']['message'] ?? ('HTTP ' . $status));
            $this->logger->error('Gemini API error', [
                'label' => 'ai_analyst',
                'status' => $status,
                'error' => $message,
            ]);
            throw new RuntimeException('Gemini API error: ' . $message, $status);
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $raw
     */
    private function extractOutputText(array $raw): string
    {
        if (isset($raw['output_text']) && is_string($raw['output_text'])) {
            return trim($raw['output_text']);
        }

        $puterContent = $raw['result']['message']['content'] ?? null;
        if (is_string($puterContent) && trim($puterContent) !== '') {
            return trim($puterContent);
        }

        $chunks = [];
        $steps = $raw['steps'] ?? [];
        if (!is_array($steps)) {
            return '';
        }

        foreach ($steps as $step) {
            if (!is_array($step)) {
                continue;
            }
            $type = (string) ($step['type'] ?? '');
            if ($type !== 'model_output' && $type !== 'text') {
                continue;
            }
            $content = $step['content'] ?? null;
            if (is_string($content)) {
                $chunks[] = $content;
                continue;
            }
            if (!is_array($content)) {
                continue;
            }
            foreach ($content as $part) {
                if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                    $chunks[] = $part['text'];
                } elseif (is_string($part)) {
                    $chunks[] = $part;
                }
            }
        }

        return trim(implode("\n", $chunks));
    }
}
