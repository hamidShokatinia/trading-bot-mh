<?php

declare(strict_types=1);

namespace TradingBot\Trading;

final class TradeSettlement
{
    public function __construct(
        public readonly float $closePrice,
        public readonly float $realizedPnlUsdt,
        public readonly float $openFee,
        public readonly float $closeFee,
        public readonly float $fundingFee,
        public readonly float $positionPnlUsdt,
        public readonly ?float $quantity = null,
        public readonly array $raw = [],
    ) {
    }
}
