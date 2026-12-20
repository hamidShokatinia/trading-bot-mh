<?php

declare(strict_types=1);

namespace TradingBot\Strategies;

final class StrategyResult
{
    public const LONG = 'LONG';
    public const SHORT = 'SHORT';
    public const NONE = 'NONE';

    public function __construct(
        public readonly string $direction,
        public readonly int $confidence,
        public readonly array $reasons,
        public readonly ?float $entry = null,
        public readonly ?float $stopLoss = null,
        public readonly ?float $takeProfit = null,
        public readonly ?float $riskReward = null,
        public readonly array $metadata = [],
    ) {
    }

    public static function none(array $reasons = [], array $metadata = []): self
    {
        return new self(self::NONE, 0, $reasons, null, null, null, null, $metadata);
    }

    public function isTrade(): bool
    {
        return $this->direction === self::LONG || $this->direction === self::SHORT;
    }
}
