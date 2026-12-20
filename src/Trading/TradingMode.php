<?php

declare(strict_types=1);

namespace TradingBot\Trading;

/**
 * Application trading mode. Live exchange orders require TRADING_MODE=live
 * AND TRADING_ENABLED=true (and kill switch off).
 */
enum TradingMode: string
{
    case Disabled = 'disabled';
    case Paper = 'paper';
    case Live = 'live';

    public static function fromEnv(?string $value): self
    {
        $normalized = strtolower(trim((string) $value));

        return match ($normalized) {
            'disabled', 'off', 'none' => self::Disabled,
            'live' => self::Live,
            'paper', '' => self::Paper,
            default => self::Paper,
        };
    }

    public function allowsPaperExecution(): bool
    {
        return $this === self::Paper;
    }

    public function allowsLiveOrders(bool $tradingEnabled): bool
    {
        return $this === self::Live && $tradingEnabled;
    }

    public function label(): string
    {
        return $this->value;
    }
}
