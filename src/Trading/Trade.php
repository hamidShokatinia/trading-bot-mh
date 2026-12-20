<?php

declare(strict_types=1);

namespace TradingBot\Trading;

/**
 * Closed round-trip trade audit record (required for every paper fill cycle).
 */
final class Trade
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public readonly string $id,
        public readonly string $strategy,
        public readonly string $symbol,
        public readonly string $side,
        public readonly float $quantity,
        public readonly float $requestedPrice,
        public readonly float $fillPrice,
        public readonly float $fees,
        public readonly float $slippage,
        public readonly float $funding,
        public readonly float $grossPnl,
        public readonly float $netPnl,
        public readonly string $openedAt,
        public readonly string $closedAt,
        public readonly ?string $orderId = null,
        public readonly ?int $positionId = null,
        public readonly string $mode = 'paper',
        public readonly array $metadata = [],
    ) {
    }
}
