<?php

declare(strict_types=1);

namespace TradingBot\Indicators;

final class BollingerBands
{
    public static function compute(array $closes, int $period = 20, float $stdDev = 2.0): array
    {
        $count = count($closes);
        $middle = array_fill(0, $count, null);
        $upper = array_fill(0, $count, null);
        $lower = array_fill(0, $count, null);

        if ($period <= 0 || $count < $period) {
            return ['middle' => $middle, 'upper' => $upper, 'lower' => $lower];
        }

        for ($i = $period - 1; $i < $count; $i++) {
            $slice = array_slice($closes, $i - $period + 1, $period);
            $sma = array_sum($slice) / $period;
            $variance = 0.0;

            foreach ($slice as $value) {
                $variance += (((float) $value) - $sma) ** 2;
            }

            $sd = sqrt($variance / $period);
            $middle[$i] = $sma;
            $upper[$i] = $sma + ($stdDev * $sd);
            $lower[$i] = $sma - ($stdDev * $sd);
        }

        return ['middle' => $middle, 'upper' => $upper, 'lower' => $lower];
    }

    public static function last(array $closes, int $period = 20, float $stdDev = 2.0): array
    {
        $series = self::compute($closes, $period, $stdDev);

        return [
            'middle' => Series::lastFloat($series['middle']),
            'upper' => Series::lastFloat($series['upper']),
            'lower' => Series::lastFloat($series['lower']),
        ];
    }
}
