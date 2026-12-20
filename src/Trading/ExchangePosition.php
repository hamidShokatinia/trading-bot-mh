<?php

declare(strict_types=1);

namespace TradingBot\Trading;

final class ExchangePosition
{
    public function __construct(
        public readonly string $symbol,
        public readonly string $side,
        public readonly float $quantity,
        public readonly float $entryPrice,
        public readonly int $leverage,
        public readonly ?float $unrealizedPnl = null,
        public readonly array $metadata = [],
    ) {
    }
}
