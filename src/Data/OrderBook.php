<?php

declare(strict_types=1);

namespace TradingBot\Data;

final class OrderBook
{
    /**
     * @param list<array{price: float, size: float}> $bids
     * @param list<array{price: float, size: float}> $asks
     */
    public function __construct(
        public readonly string $symbol,
        public readonly array $bids,
        public readonly array $asks,
    ) {
    }

    /**
     * @return array{top_bids: list<array{price: float, size: float}>, top_asks: list<array{price: float, size: float}>}
     */
    public function top(int $levels = 10): array
    {
        $levels = max(1, $levels);

        return [
            'top_bids' => array_slice($this->bids, 0, $levels),
            'top_asks' => array_slice($this->asks, 0, $levels),
        ];
    }
}
