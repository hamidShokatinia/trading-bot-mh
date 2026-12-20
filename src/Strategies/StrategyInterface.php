<?php

declare(strict_types=1);

namespace TradingBot\Strategies;

use TradingBot\Signals\TradeSignal;

interface StrategyInterface
{
    public function analyze(string $symbol, string $timeframe, array $candles): StrategyResult;

    public function slug(): string;

    public function version(): string;

    /**
     * Preferred signal path for the shared Order Manager pipeline.
     * Default adapter converts analyze() → TradeSignal when not overridden.
     *
     * @return list<TradeSignal>
     */
    public function generate(MarketContext $ctx): array;
}

