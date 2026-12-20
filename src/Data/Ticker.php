<?php

declare(strict_types=1);

namespace TradingBot\Data;

final class Ticker
{
    public function __construct(
        public readonly string $symbol,
        public readonly float $price,
        public readonly ?float $volume24h = null,
    ) {
    }
}
