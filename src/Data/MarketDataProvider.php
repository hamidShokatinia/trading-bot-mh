<?php

declare(strict_types=1);

namespace TradingBot\Data;

interface MarketDataProvider
{
    public function getTicker(string $symbol): Ticker;

    public function getTickers(array $symbols): array;

    public function getCandles(string $symbol, string $timeframe, int $limit, ?int $startTimeMs = null): array;

    public function getOrderBook(string $symbol, int $limit = 50): OrderBook;
}
