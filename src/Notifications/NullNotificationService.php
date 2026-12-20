<?php

declare(strict_types=1);

namespace TradingBot\Notifications;

final class NullNotificationService implements NotificationService
{
    private int $nextId = 1;

    public function sendMessage(string $text): TelegramMessage
    {
        return new TelegramMessage($this->nextId++, $text);
    }

    public function replyToMessage(int $messageId, string $text): TelegramMessage
    {
        return new TelegramMessage($this->nextId++, $text);
    }
}
