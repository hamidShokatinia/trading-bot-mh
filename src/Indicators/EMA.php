<?php

declare(strict_types=1);

namespace TradingBot\Indicators;

final class EMA
{
    public static function compute(array $values, int $period): array
    {
        $count = count($values);
        $out = array_fill(0, $count, null);

        if ($period <= 0 || $count < $period) {
            return $out;
        }

        $sum = 0.0;

        for ($i = 0; $i < $period; $i++) {
            $sum += (float) $values[$i];
        }

        $ema = $sum / $period;
        $out[$period - 1] = $ema;
        $k = 2 / ($period + 1);

        for ($i = $period; $i < $count; $i++) {
            $ema = ((float) $values[$i] * $k) + ($ema * (1 - $k));
            $out[$i] = $ema;
        }

        return $out;
    }

    public static function last(array $values, int $period): ?float
    {
        return Series::lastFloat(self::compute($values, $period));
    }
}
