<?php

declare(strict_types=1);

namespace TradingBot\Risk;

use TradingBot\Data\Candle;
use TradingBot\Support\Config;
use TradingBot\Trading\PnLCalculator;

final class ProfitLockStop
{
    public function __construct(
        private readonly Config $config,
        private readonly PnLCalculator $pnl = new PnLCalculator(),
    ) {
    }

    /**
     * @param array<string, mixed>|null $overrides
     */
    public function enabled(?array $overrides = null): bool
    {
        if ($overrides !== null && array_key_exists('profit_lock_enabled', $overrides)) {
            return (bool) $overrides['profit_lock_enabled'];
        }

        return (bool) $this->config->get('trading.profit_lock_enabled', true);
    }

    public function extremePrice(string $side, Candle $candle): float
    {
        return strtoupper(trim($side)) === 'SHORT' ? (float) $candle->low : (float) $candle->high;
    }

    /**
     * Activate / step / lock percents are net leveraged % after fees.
     *
     * @param array<string, mixed>|null $overrides
     */
    public function nextStopLoss(
        string $side,
        float $entry,
        float $currentStop,
        float $markPrice,
        int $leverage,
        ?float $takeProfit = null,
        ?array $overrides = null
    ): ?float {
        if (!$this->enabled($overrides) || $entry <= 0.0 || $markPrice <= 0.0) {
            return null;
        }

        $side = strtoupper(trim($side));
        $leverage = max(1, $leverage);
        $activateAt = max(0.0, (float) ($overrides['profit_lock_activate_percent']
            ?? $this->config->get('trading.profit_lock_activate_percent', 12.0)));
        $step = (float) ($overrides['profit_lock_step_percent']
            ?? $this->config->get('trading.profit_lock_step_percent', 2.0));
        $ratio = (float) ($overrides['profit_lock_ratio']
            ?? $this->config->get('trading.profit_lock_ratio', 0.6));
        $minR = max(0.0, (float) ($overrides['profit_lock_min_r']
            ?? $this->config->get('trading.profit_lock_min_r', 1.0)));
        $minBreathingPct = max(0.0, (float) ($overrides['profit_lock_min_breathing_pct']
            ?? $this->config->get('trading.profit_lock_min_breathing_pct', 0.0035)));

        if ($step <= 0.0 || $ratio <= 0.0) {
            return null;
        }

        // R-multiple validation: Do not lock profit until trade has advanced at least minR (e.g. 1.0R)
        if ($minR > 0.0 && $currentStop > 0.0) {
            $initialRisk = $side === 'LONG' ? ($entry - $currentStop) : ($currentStop - $entry);
            if ($initialRisk > 0.0) {
                $currentProfit = $side === 'LONG' ? ($markPrice - $entry) : ($entry - $markPrice);
                if ($currentProfit < ($initialRisk * $minR)) {
                    return null;
                }
            }
        }

        $pnlPercent = $this->pnl->leveragedPercent($side, $entry, $markPrice, $leverage) + 1e-9;

        if ($pnlPercent < $activateAt) {
            return null;
        }

        $stepLevel = floor($pnlPercent / $step) * $step;
        if ($stepLevel < $activateAt) {
            return null;
        }

        $protectPercent = $stepLevel * $ratio;
        $next = $this->pnl->exitPriceForNetLeveragedPercent($side, $entry, $leverage, $protectPercent);
        if ($next === null || $next <= 0.0) {
            return null;
        }

        // Ensure breathing room so the stop is not placed directly on top of mark price
        if ($minBreathingPct > 0.0) {
            if ($side === 'LONG') {
                $maxAllowedStop = $markPrice * (1.0 - $minBreathingPct);
                if ($next > $maxAllowedStop) {
                    $next = $maxAllowedStop;
                }
            } else {
                $minAllowedStop = $markPrice * (1.0 + $minBreathingPct);
                if ($next < $minAllowedStop) {
                    $next = $minAllowedStop;
                }
            }
        }

        if ($side === 'LONG') {
            if ($next <= $currentStop + 1e-12) {
                return null;
            }
            if ($next >= $markPrice) {
                return null;
            }
            if ($takeProfit !== null && $takeProfit > 0.0 && $next >= $takeProfit) {
                return null;
            }

            return $next;
        }

        if ($side === 'SHORT') {
            if ($next >= $currentStop - 1e-12) {
                return null;
            }
            if ($next <= $markPrice) {
                return null;
            }
            if ($takeProfit !== null && $takeProfit > 0.0 && $next <= $takeProfit) {
                return null;
            }

            return $next;
        }

        return null;
    }
}
