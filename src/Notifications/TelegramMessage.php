<?php

declare(strict_types=1);

namespace TradingBot\Notifications;

final class TelegramMessage
{
    public function __construct(
        public readonly int $id,
        public readonly string $text,
    ) {
    }
}
