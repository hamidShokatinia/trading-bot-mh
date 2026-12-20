<?php

declare(strict_types=1);

namespace TradingBot\Indicators;

final class MACD
{
    public static function compute(array $closes, int $fast = 12, int $slow = 26, int $signal = 9): array
    {
        $count = count($closes);
        $macdLine = array_fill(0, $count, null);
        $signalLine = array_fill(0, $count, null);
        $histogram = array_fill(0, $count, null);

        $emaFast = EMA::compute($closes, $fast);
        $emaSlow = EMA::compute($closes, $slow);
        $macdValues = [];
        $macdIndexes = [];

        for ($i = 0; $i < $count; $i++) {
            if ($emaFast[$i] === null || $emaSlow[$i] === null) {
                continue;
            }

            $macdLine[$i] = $emaFast[$i] - $emaSlow[$i];
            $macdValues[] = $macdLine[$i];
            $macdIndexes[] = $i;
        }

        $signalEma = EMA::compute($macdValues, $signal);

        foreach ($macdIndexes as $j => $i) {
            if ($signalEma[$j] === null) {
                continue;
            }

            $signalLine[$i] = $signalEma[$j];
            $histogram[$i] = $macdLine[$i] - $signalEma[$j];
        }

        return [
            'macd' => $macdLine,
            'signal' => $signalLine,
            'histogram' => $histogram,
        ];
    }

    public static function last(array $closes, int $fast = 12, int $slow = 26, int $signal = 9): array
    {
        $series = self::compute($closes, $fast, $slow, $signal);

        return [
            'macd' => Series::lastFloat($series['macd']),
            'signal' => Series::lastFloat($series['signal']),
            'histogram' => Series::lastFloat($series['histogram']),
            'previous_macd' => Series::previousFloat($series['macd']),
            'previous_signal' => Series::previousFloat($series['signal']),
        ];
    }
}
