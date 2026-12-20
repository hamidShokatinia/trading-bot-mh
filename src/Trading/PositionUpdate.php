<?php

declare(strict_types=1);

namespace TradingBot\Trading;

final class PositionUpdate
{
    public function __construct(
        public readonly int $id,
        public readonly int $positionId,
        public readonly float $price,
        public readonly float $priceChangePercent,
        public readonly float $leveragedPnlPercent,
        public readonly ?int $telegramMessageId,
        public readonly string $createdAt,
    ) {
    }
}
