<?php

declare(strict_types=1);

namespace TradingBot\Indicators;

final class SMA
{
    /**
     * Compute a Simple Moving Average series.
     *
     * @param list<float|int> $values
     * @return list<float|null>
     */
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

        $out[$period - 1] = $sum / $period;

        for ($i = $period; $i < $count; $i++) {
            $sum += (float) $values[$i] - (float) $values[$i - $period];
            $out[$i] = $sum / $period;
        }

        return $out;
    }

    /**
     * Compute the last SMA value.
     *
     * @param list<float|int> $values
     */
    public static function last(array $values, int $period): ?float
    {
        return Series::lastFloat(self::compute($values, $period));
    }
}
