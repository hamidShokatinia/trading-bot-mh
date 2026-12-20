<?php

declare(strict_types=1);

namespace TradingBot\Trading;

final class ZeroCostModel implements CostModel
{
    public function percentFees(string $side, float $entry, float $exit, int $leverage): float
    {
        return 0.0;
    }
}
