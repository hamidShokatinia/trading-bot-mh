<?php

declare(strict_types=1);

namespace TradingBot\Trading;

final class TradingProfile
{
    public const LIVE = 'live';
    public const PAPER = 'paper';

    /**
     * @param list<string> $symbols
     * @param array<string, array{enabled: bool, direction_mode: string, signal_mode: string}> $strategies
     */
    public function __construct(
        public readonly string $mode,
        public readonly bool $enabled,
        public readonly array $symbols,
        public readonly int $defaultLeverage,
        public readonly int $maxOpenPositions,
        public readonly int $minSignalConfidence,
        public readonly float $riskReward,
        public readonly float $atrSlMultiplier,
        public readonly float $positionSize,
        public readonly string $sizingMode,
        public readonly float $riskPerTradePercent,
        public readonly float $maxRiskPercent,
        public readonly float $initialBalance,
        public readonly float $virtualEquity,
        public readonly bool $onePositionPerSymbol,
        public readonly bool $paperTrackInverse,
        public readonly array $strategies,
        public readonly bool $cutLossEnabled = true,
        public readonly float $maxProfitPercent = 0.0,
        public readonly float $minProfitPercent = 0.0,
        public readonly bool $minProfitProtectionEnabled = false,
        public readonly float $maxLossPercent = 0.0,
        public readonly bool $lossCapCloseEnabled = false,
        public readonly bool $profitCapCloseEnabled = false,
        public readonly float $profitCapCloseFeeCoverRatio = 1.0,
        public readonly bool $openPositionPollEnabled = true,
        public readonly int $openPositionPollIntervalSeconds = 3,
        public readonly int $openPositionPollBudgetSeconds = 55,
        public readonly bool $openPositionWsEnabled = false,
        public readonly int $openPositionWsSeconds = 55,
        public readonly int $maxSameSidePositions = 2,
    ) {
    }

    public function isLive(): bool
    {
        return $this->mode === self::LIVE;
    }

    public function isPaper(): bool
    {
        return $this->mode === self::PAPER;
    }

    public function isSimulated(): bool
    {
        return !$this->isLive();
    }

    public function executionMode(): string
    {
        return $this->mode === self::LIVE ? 'live' : 'sim';
    }

    public function experimentContext(): string
    {
        return $this->mode === self::LIVE ? 'live' : 'sim';
    }

    public function bookPrefix(): string
    {
        return $this->mode === self::LIVE ? 'live:' : 'sim:';
    }

    public function isStrategyEnabled(string $slug): bool
    {
        $slug = trim($slug);
        if ($slug === '' || !isset($this->strategies[$slug])) {
            return false;
        }

        return (bool) ($this->strategies[$slug]['enabled'] ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function policyOverride(string $strategySlug): array
    {
        $strategy = $this->strategies[$strategySlug] ?? [];

        return [
            'execution_mode' => $this->executionMode(),
            'direction_mode' => (string) ($strategy['direction_mode'] ?? 'ALL'),
            'signal_mode' => (string) ($strategy['signal_mode'] ?? 'NORMAL'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function planOverrides(): array
    {
        return [
            'default_leverage' => $this->defaultLeverage,
            'atr_sl_multiplier' => $this->atrSlMultiplier,
            'risk_reward' => $this->riskReward,
            'position_size' => $this->positionSize,
            'sizing_mode' => $this->sizingMode,
            'risk_per_trade_percent' => $this->riskPerTradePercent,
            'equity' => $this->isPaper() ? $this->virtualEquity : $this->initialBalance,
        ];
    }
}
