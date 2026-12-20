<?php

declare(strict_types=1);

namespace TradingBot\Notifications;

use TradingBot\Support\HttpClient;
use TradingBot\Support\Logger;
use RuntimeException;
use Throwable;

final class TelegramBot implements NotificationService
{
    public function __construct(
        private readonly HttpClient $http,
        private readonly Logger $logger,
        private readonly string $token,
        private readonly string $chatId,
        private readonly string $parseMode = 'HTML',
        private readonly string $apiUrl = 'https://telegram.one-developer.ir/sendMessage',
    ) {
    }

    public function sendMessage(string $text): TelegramMessage
    {
        return $this->dispatch($text, null);
    }

    public function replyToMessage(int $messageId, string $text): TelegramMessage
    {
        return $this->dispatch($text, $messageId);
    }

    private function dispatch(string $text, ?int $replyTo): TelegramMessage
    {
        $proxyFields = [
            'token' => $this->token,
            'chat_id' => $this->chatId,
            'text' => $text,
            'parse_mode' => $this->parseMode,
            'disable_web_page_preview' => true,
        ];

        if ($replyTo !== null && $replyTo > 0) {
            $proxyFields['reply_to_message_id'] = $replyTo;
        }

        $officialFields = $proxyFields;
        unset($officialFields['token']);

        $endpoints = [];
        if (trim($this->apiUrl) !== '') {
            $endpoints[] = ['url' => $this->apiUrl, 'fields' => $proxyFields];
        }
        $endpoints[] = [
            'url' => 'https://api.telegram.org/bot' . $this->token . '/sendMessage',
            'fields' => $officialFields,
        ];

        $lastError = null;

        foreach ($endpoints as $endpoint) {
            try {
                $response = $this->http->postJson($endpoint['url'], $endpoint['fields'], 20);
                $messageId = $this->extractMessageId($response);

                if ($messageId !== null) {
                    return new TelegramMessage($messageId, $text);
                }

                $lastError = new RuntimeException('Telegram API rejected message.');
                $this->logger->error('Telegram API rejected message', [
                    'url' => $endpoint['url'],
                    'response' => $response,
                ]);
            } catch (Throwable $exception) {
                $lastError = $exception;
                $this->logger->exception('Telegram endpoint failed', $exception, [
                    'url' => $endpoint['url'],
                ]);
            }
        }

        throw $lastError ?? new RuntimeException('Telegram send failed.');
    }

    private function extractMessageId(array $response): ?int
    {
        $candidates = [
            $response['result']['message_id'] ?? null,
            $response['result']['id'] ?? null,
            $response['message_id'] ?? null,
            $response['id'] ?? null,
            is_numeric($response['result'] ?? null) ? $response['result'] : null,
        ];

        foreach ($candidates as $candidate) {
            if (is_numeric($candidate) && (int) $candidate > 0) {
                return (int) $candidate;
            }
        }

        return null;
    }
}
