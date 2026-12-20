<?php

declare(strict_types=1);

namespace TradingBot\Ai;

final class TimeframeSeconds
{
    public static function of(string $timeframe): int
    {
        return match (strtolower(trim($timeframe))) {
            '1m' => 60,
            '5m' => 300,
            '15m' => 900,
            '30m' => 1800,
            '1h' => 3600,
            '4h' => 14400,
            '1d' => 86400,
            default => 300,
        };
    }
}
