<?php

declare(strict_types=1);

namespace TradingBot\Indicators;

final class RSI
{
    public static function compute(array $closes, int $period = 14): array
    {
        $count = count($closes);
        $out = array_fill(0, $count, null);

        if ($period <= 0 || $count < $period + 1) {
            return $out;
        }

        $gains = 0.0;
        $losses = 0.0;

        for ($i = 1; $i <= $period; $i++) {
            $change = (float) $closes[$i] - (float) $closes[$i - 1];
            if ($change >= 0) {
                $gains += $change;
            } else {
                $losses -= $change;
            }
        }

        $avgGain = $gains / $period;
        $avgLoss = $losses / $period;
        $out[$period] = self::fromAverages($avgGain, $avgLoss);

        for ($i = $period + 1; $i < $count; $i++) {
            $change = (float) $closes[$i] - (float) $closes[$i - 1];
            $gain = $change > 0 ? $change : 0.0;
            $loss = $change < 0 ? -$change : 0.0;
            $avgGain = (($avgGain * ($period - 1)) + $gain) / $period;
            $avgLoss = (($avgLoss * ($period - 1)) + $loss) / $period;
            $out[$i] = self::fromAverages($avgGain, $avgLoss);
        }

        return $out;
    }

    public static function last(array $closes, int $period = 14): ?float
    {
        return Series::lastFloat(self::compute($closes, $period));
    }

    private static function fromAverages(float $avgGain, float $avgLoss): float
    {
        if ($avgLoss == 0.0) {
            return 100.0;
        }

        if ($avgGain == 0.0) {
            return 0.0;
        }

        return 100 - (100 / (1 + ($avgGain / $avgLoss)));
    }
}
