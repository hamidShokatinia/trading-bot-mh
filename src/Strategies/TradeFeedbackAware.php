<?php

declare(strict_types=1);

namespace TradingBot\Strategies;

interface TradeFeedbackAware
{
    public function onTradeClosed(string $symbol, string $side, bool $won, int $closedAtUnix): void;
}
