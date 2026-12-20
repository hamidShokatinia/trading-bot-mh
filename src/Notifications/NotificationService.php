<?php

declare(strict_types=1);

namespace TradingBot\Notifications;

interface NotificationService
{
    public function sendMessage(string $text): TelegramMessage;

    public function replyToMessage(int $messageId, string $text): TelegramMessage;
}
