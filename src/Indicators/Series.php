<?php

declare(strict_types=1);

namespace TradingBot\Indicators;

use TradingBot\Data\Candle;

final class Series
{
    public static function closes(array $candles): array
    {
        return array_map(static fn (Candle $candle): float => $candle->close, $candles);
    }

    public static function highs(array $candles): array
    {
        return array_map(static fn (Candle $candle): float => $candle->high, $candles);
    }

    public static function lows(array $candles): array
    {
        return array_map(static fn (Candle $candle): float => $candle->low, $candles);
    }

    public static function volumes(array $candles): array
    {
        return array_map(static fn (Candle $candle): float => $candle->volume, $candles);
    }

    public static function lastFloat(array $values): ?float
    {
        for ($i = count($values) - 1; $i >= 0; $i--) {
            if (is_float($values[$i]) || is_int($values[$i])) {
                return (float) $values[$i];
            }
        }

        return null;
    }

    public static function previousFloat(array $values): ?float
    {
        $found = 0;

        for ($i = count($values) - 1; $i >= 0; $i--) {
            if (is_float($values[$i]) || is_int($values[$i])) {
                $found++;
                if ($found === 2) {
                    return (float) $values[$i];
                }
            }
        }

        return null;
    }
}
