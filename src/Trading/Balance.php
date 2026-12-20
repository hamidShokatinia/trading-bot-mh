<?php

declare(strict_types=1);

namespace TradingBot\Trading;

final class Balance
{
    public function __construct(
        public readonly string $asset,
        public readonly float $available,
        public readonly float $total,
    ) {
    }
}
