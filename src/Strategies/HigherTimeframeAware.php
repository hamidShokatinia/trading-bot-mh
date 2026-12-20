<?php

declare(strict_types=1);

namespace TradingBot\Strategies;

interface HigherTimeframeAware
{
    /**
     * @param array<string, array> $candlesByTimeframe e.g. ['1h' => Candle[], '15m' => Candle[]]
     */
    public function setHigherTimeframes(array $candlesByTimeframe): void;
}
