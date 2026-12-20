<?php

declare(strict_types=1);

namespace TradingBot\Indicators;

final class ATR
{
    public static function trueRanges(array $highs, array $lows, array $closes): array
    {
        $count = count($closes);
        $tr = array_fill(0, $count, null);

        if ($count === 0) {
            return $tr;
        }

        $tr[0] = (float) $highs[0] - (float) $lows[0];

        for ($i = 1; $i < $count; $i++) {
            $tr[$i] = max(
                (float) $highs[$i] - (float) $lows[$i],
                abs((float) $highs[$i] - (float) $closes[$i - 1]),
                abs((float) $lows[$i] - (float) $closes[$i - 1])
            );
        }

        return $tr;
    }

    public static function compute(array $highs, array $lows, array $closes, int $period = 14): array
    {
        $tr = self::trueRanges($highs, $lows, $closes);
        $count = count($tr);
        $out = array_fill(0, $count, null);

        if ($period <= 0 || $count < $period) {
            return $out;
        }

        $sum = 0.0;

        for ($i = 0; $i < $period; $i++) {
            $sum += (float) $tr[$i];
        }

        $atr = $sum / $period;
        $out[$period - 1] = $atr;

        for ($i = $period; $i < $count; $i++) {
            $atr = (($atr * ($period - 1)) + (float) $tr[$i]) / $period;
            $out[$i] = $atr;
        }

        return $out;
    }

    public static function last(array $highs, array $lows, array $closes, int $period = 14): ?float
    {
        return Series::lastFloat(self::compute($highs, $lows, $closes, $period));
    }
}
