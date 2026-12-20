<?php

declare(strict_types=1);

namespace TradingBot\Trading;

/**
 * Paper (or live-tracked) account equity and exposure state.
 */
final class Portfolio
{
    /**
     * @param array<string, float> $symbolExposure notional by symbol
     * @param array<string, float> $strategyExposure notional by strategy slug
     */
    public function __construct(
        public readonly float $cash,
        public readonly float $equity,
        public readonly float $peakEquity,
        public readonly float $startingDayEquity,
        public readonly string $currency = 'USDT',
        public readonly float $unrealizedPnl = 0.0,
        public readonly float $realizedPnlToday = 0.0,
        public readonly float $totalExposure = 0.0,
        public readonly array $symbolExposure = [],
        public readonly array $strategyExposure = [],
        public readonly int $openTrades = 0,
        public readonly string $mode = 'paper',
        public readonly ?string $updatedAt = null,
    ) {
    }

    public function drawdown(): float
    {
        if ($this->peakEquity <= 0.0) {
            return 0.0;
        }

        return max(0.0, ($this->peakEquity - $this->equity) / $this->peakEquity);
    }

    public function dailyLossFraction(): float
    {
        if ($this->startingDayEquity <= 0.0) {
            return 0.0;
        }

        $loss = $this->startingDayEquity - $this->equity;
        if ($loss <= 0.0) {
            return 0.0;
        }

        return $loss / $this->startingDayEquity;
    }

    public function with(array $overrides): self
    {
        return new self(
            cash: array_key_exists('cash', $overrides) ? (float) $overrides['cash'] : $this->cash,
            equity: array_key_exists('equity', $overrides) ? (float) $overrides['equity'] : $this->equity,
            peakEquity: array_key_exists('peakEquity', $overrides) ? (float) $overrides['peakEquity'] : $this->peakEquity,
            startingDayEquity: array_key_exists('startingDayEquity', $overrides) ? (float) $overrides['startingDayEquity'] : $this->startingDayEquity,
            currency: array_key_exists('currency', $overrides) ? (string) $overrides['currency'] : $this->currency,
            unrealizedPnl: array_key_exists('unrealizedPnl', $overrides) ? (float) $overrides['unrealizedPnl'] : $this->unrealizedPnl,
            realizedPnlToday: array_key_exists('realizedPnlToday', $overrides) ? (float) $overrides['realizedPnlToday'] : $this->realizedPnlToday,
            totalExposure: array_key_exists('totalExposure', $overrides) ? (float) $overrides['totalExposure'] : $this->totalExposure,
            symbolExposure: array_key_exists('symbolExposure', $overrides) ? (array) $overrides['symbolExposure'] : $this->symbolExposure,
            strategyExposure: array_key_exists('strategyExposure', $overrides) ? (array) $overrides['strategyExposure'] : $this->strategyExposure,
            openTrades: array_key_exists('openTrades', $overrides) ? (int) $overrides['openTrades'] : $this->openTrades,
            mode: array_key_exists('mode', $overrides) ? (string) $overrides['mode'] : $this->mode,
            updatedAt: array_key_exists('updatedAt', $overrides) ? $overrides['updatedAt'] : $this->updatedAt,
        );
    }
}
