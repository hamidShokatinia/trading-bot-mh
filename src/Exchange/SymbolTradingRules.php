<?php

declare(strict_types=1);

namespace TradingBot\Exchange;

final class SymbolTradingRules
{
    public function __construct(
        public readonly string $symbol,
        public readonly float $minQty = 0.0,
        public readonly float $maxQty = 0.0,
        public readonly float $stepSize = 0.0,
        public readonly float $minNotional = 0.0,
        public readonly float $minAmount = 0.0,
        public readonly float $contractMultiplier = 0.0,
        public readonly float $tickSize = 0.0,
    ) {
    }

    public function minimumNotionalUsdt(): float
    {
        return max($this->minNotional, $this->minAmount, 0.0);
    }
}
