<?php

declare(strict_types=1);

namespace TradingBot\Trading;

final class OrderRequest
{
    public function __construct(
        public readonly string $symbol,
        public readonly string $side,
        public readonly string $type,
        public readonly float $quantity,
        public readonly ?float $price = null,
        public readonly ?float $stopPrice = null,
        public readonly int $leverage = 1,
        public readonly array $metadata = [],
    ) {
    }
}
