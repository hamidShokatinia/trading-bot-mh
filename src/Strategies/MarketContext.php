<?php

declare(strict_types=1);

namespace TradingBot\Strategies;

use TradingBot\Data\Candle;
use TradingBot\Data\OrderBook;
use TradingBot\Data\Ticker;

/**
 * Market snapshot passed to StrategyInterface::generate().
 */
final class MarketContext
{
    /**
     * @param list<Candle> $candles
     * @param array<string, mixed> $indicators
     * @param array<string, mixed> $extra
     */
    public function __construct(
        public readonly string $symbol,
        public readonly string $timeframe,
        public readonly array $candles,
        public readonly ?Ticker $ticker = null,
        public readonly ?OrderBook $orderBook = null,
        public readonly ?float $fundingRate = null,
        public readonly array $indicators = [],
        public readonly array $extra = [],
    ) {
    }

    public function lastClose(): ?float
    {
        if ($this->candles === []) {
            return $this->ticker?->price;
        }

        $last = $this->candles[array_key_last($this->candles)];

        return $last instanceof Candle ? $last->close : null;
    }

    public function markPrice(): ?float
    {
        return $this->ticker?->price ?? $this->lastClose();
    }
}
