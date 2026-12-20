<?php

declare(strict_types=1);

namespace TradingBot\Trading;

/**
 * Single fill against an order (paper or live).
 */
final class Fill
{
    public const LIQUIDITY_MAKER = 'maker';
    public const LIQUIDITY_TAKER = 'taker';

    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public readonly string $id,
        public readonly string $orderId,
        public readonly string $symbol,
        public readonly string $side,
        public readonly float $quantity,
        public readonly float $fillPrice,
        public readonly float $fee,
        public readonly float $slippage,
        public readonly string $liquidity,
        public readonly string $filledAt,
        public readonly array $metadata = [],
    ) {
    }
}
