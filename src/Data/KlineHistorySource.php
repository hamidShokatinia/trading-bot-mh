<?php

declare(strict_types=1);

namespace TradingBot\Data;

interface KlineHistorySource
{
    /**
     * @return Candle[]
     */
    public function getKlines(
        string $symbol,
        string $timeframe,
        int $limit,
        ?int $startTimeMs = null,
        ?int $endTimeMs = null
    ): array;

    public function intervalMilliseconds(string $interval): int;
}
