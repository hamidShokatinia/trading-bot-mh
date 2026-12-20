<?php

declare(strict_types=1);

namespace TradingBot\Indicators;

final class ADX
{
    public static function compute(array $highs, array $lows, array $closes, int $period = 14): array
    {
        $count = count($closes);
        $adx = array_fill(0, $count, null);
        $plusDi = array_fill(0, $count, null);
        $minusDi = array_fill(0, $count, null);

        if ($period <= 0 || $count < ($period * 2)) {
            return ['adx' => $adx, 'plus_di' => $plusDi, 'minus_di' => $minusDi];
        }

        $tr = [0.0];
        $plusDm = [0.0];
        $minusDm = [0.0];

        for ($i = 1; $i < $count; $i++) {
            $upMove = (float) $highs[$i] - (float) $highs[$i - 1];
            $downMove = (float) $lows[$i - 1] - (float) $lows[$i];
            $plusDm[$i] = ($upMove > $downMove && $upMove > 0) ? $upMove : 0.0;
            $minusDm[$i] = ($downMove > $upMove && $downMove > 0) ? $downMove : 0.0;
            $tr[$i] = max(
                (float) $highs[$i] - (float) $lows[$i],
                abs((float) $highs[$i] - (float) $closes[$i - 1]),
                abs((float) $lows[$i] - (float) $closes[$i - 1])
            );
        }

        $smoothedTr = 0.0;
        $smoothedPlus = 0.0;
        $smoothedMinus = 0.0;

        for ($i = 1; $i <= $period; $i++) {
            $smoothedTr += $tr[$i];
            $smoothedPlus += $plusDm[$i];
            $smoothedMinus += $minusDm[$i];
        }

        $dx = [];
        $plus = $smoothedTr == 0.0 ? 0.0 : 100.0 * ($smoothedPlus / $smoothedTr);
        $minus = $smoothedTr == 0.0 ? 0.0 : 100.0 * ($smoothedMinus / $smoothedTr);
        $plusDi[$period] = $plus;
        $minusDi[$period] = $minus;
        $dx[$period] = ($plus + $minus) == 0.0 ? 0.0 : 100.0 * abs($plus - $minus) / ($plus + $minus);

        for ($i = $period + 1; $i < $count; $i++) {
            $smoothedTr = $smoothedTr - ($smoothedTr / $period) + $tr[$i];
            $smoothedPlus = $smoothedPlus - ($smoothedPlus / $period) + $plusDm[$i];
            $smoothedMinus = $smoothedMinus - ($smoothedMinus / $period) + $minusDm[$i];
            $plus = $smoothedTr == 0.0 ? 0.0 : 100.0 * ($smoothedPlus / $smoothedTr);
            $minus = $smoothedTr == 0.0 ? 0.0 : 100.0 * ($smoothedMinus / $smoothedTr);
            $plusDi[$i] = $plus;
            $minusDi[$i] = $minus;
            $dx[$i] = ($plus + $minus) == 0.0 ? 0.0 : 100.0 * abs($plus - $minus) / ($plus + $minus);
        }

        $firstAdxIndex = (2 * $period) - 1;

        if (!isset($dx[$firstAdxIndex])) {
            return ['adx' => $adx, 'plus_di' => $plusDi, 'minus_di' => $minusDi];
        }

        $adxSum = 0.0;

        for ($i = $period; $i <= $firstAdxIndex; $i++) {
            $adxSum += $dx[$i];
        }

        $adx[$firstAdxIndex] = $adxSum / $period;

        for ($i = $firstAdxIndex + 1; $i < $count; $i++) {
            $adx[$i] = (((float) $adx[$i - 1] * ($period - 1)) + $dx[$i]) / $period;
        }

        return ['adx' => $adx, 'plus_di' => $plusDi, 'minus_di' => $minusDi];
    }

    public static function last(array $highs, array $lows, array $closes, int $period = 14): array
    {
        $series = self::compute($highs, $lows, $closes, $period);

        return [
            'adx' => Series::lastFloat($series['adx']),
            'plus_di' => Series::lastFloat($series['plus_di']),
            'minus_di' => Series::lastFloat($series['minus_di']),
        ];
    }
}
