<?php

declare(strict_types=1);

namespace TradingBot\Signals;

/**
 * Mode-agnostic trade intent produced by strategies.
 * Same object is used for paper and live; only the executor differs.
 */
final class TradeSignal
{
    public const SIDE_BUY = 'BUY';
    public const SIDE_SELL = 'SELL';
    public const SIDE_LONG = 'LONG';
    public const SIDE_SHORT = 'SHORT';

    public const TYPE_MARKET = 'MARKET';
    public const TYPE_LIMIT = 'LIMIT';
    public const TYPE_STOP = 'STOP';
    public const TYPE_STOP_LIMIT = 'STOP_LIMIT';

    /**
     * @param array<string, mixed> $metadata
     * @param list<string> $reasons
     */
    public function __construct(
        public readonly string $strategy,
        public readonly string $symbol,
        public readonly string $side,
        public readonly string $type,
        public readonly float $quantity,
        public readonly ?float $price = null,
        public readonly ?float $stopPrice = null,
        public readonly ?float $stopLoss = null,
        public readonly ?float $takeProfit = null,
        public readonly int $leverage = 1,
        public readonly int $confidence = 0,
        public readonly array $reasons = [],
        public readonly array $metadata = [],
        public readonly ?string $timeframe = null,
        public readonly ?int $candleOpenTime = null,
    ) {
    }

    public function normalizedSide(): string
    {
        $side = strtoupper(trim($this->side));

        return match ($side) {
            self::SIDE_BUY, self::SIDE_LONG => self::SIDE_LONG,
            self::SIDE_SELL, self::SIDE_SHORT => self::SIDE_SHORT,
            default => $side,
        };
    }

    public function orderSide(): string
    {
        return $this->normalizedSide() === self::SIDE_LONG ? self::SIDE_BUY : self::SIDE_SELL;
    }

    public function isActionable(): bool
    {
        return $this->quantity > 0
            && in_array($this->normalizedSide(), [self::SIDE_LONG, self::SIDE_SHORT], true);
    }
}
