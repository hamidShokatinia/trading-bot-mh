<?php

declare(strict_types=1);

namespace TradingBot\Risk;

final class TradePlan
{
    public function __construct(
        public readonly string $side,
        public readonly float $entry,
        public readonly float $stopLoss,
        public readonly float $takeProfit,
        public readonly float $riskReward,
        public readonly int $leverage,
        public readonly float $riskDistance,
        public readonly float $atr,
        public readonly ?float $quantity = null,
        public readonly float $margin = 0.0,
    ) {
    }
}
