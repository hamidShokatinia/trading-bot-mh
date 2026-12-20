<?php

declare(strict_types=1);

namespace TradingBot\Trading;

interface CostModel
{
    public function percentFees(string $side, float $entry, float $exit, int $leverage): float;
}
