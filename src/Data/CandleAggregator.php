<?php

declare(strict_types=1);

namespace TradingBot\Data;

final class CandleAggregator
{
    /**
     * @param Candle[] $candles
     * @return Candle[]
     */
    public static function aggregate(array $candles, int $factor): array
    {
        if ($factor <= 1 || $candles === []) {
            return array_values($candles);
        }

        $out = [];
        $chunk = [];

        foreach (array_values($candles) as $candle) {
            if (!$candle instanceof Candle) {
                continue;
            }

            $chunk[] = $candle;

            if (count($chunk) < $factor) {
                continue;
            }

            $out[] = self::mergeChunk($chunk);
            $chunk = [];
        }

        return $out;
    }

    /**
     * @param Candle[] $chunk
     */
    private static function mergeChunk(array $chunk): Candle
    {
        $first = $chunk[0];
        $last = $chunk[array_key_last($chunk)];
        $high = $first->high;
        $low = $first->low;
        $volume = 0.0;

        foreach ($chunk as $candle) {
            $high = max($high, $candle->high);
            $low = min($low, $candle->low);
            $volume += $candle->volume;
        }

        return new Candle(
            $first->openTime,
            $first->open,
            $high,
            $low,
            $last->close,
            $volume,
            $last->closeTime
        );
    }
}
