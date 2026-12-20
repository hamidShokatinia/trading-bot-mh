<?php

declare(strict_types=1);

namespace TradingBot\Strategies\Martingale;

use TradingBot\Exchange\SymbolTradingRules;
use TradingBot\Risk\PositionSizer;

/**
 * Pure mathematical engine for the Martingale DCA Strategy (Sections 4, 5, 6, 8).
 */
final class MartingaleMath
{
    public static function stepDeviationPct(float $initialDeviationPct, float $stepScale, int $step): float
    {
        if ($step <= 0) {
            return 0.0;
        }

        return $initialDeviationPct * ($stepScale ** ($step - 1));
    }

    public static function cumulativeDeviationPct(float $initialDeviationPct, float $stepScale, int $step): float
    {
        if ($step <= 0) {
            return 0.0;
        }

        $sum = 0.0;
        for ($i = 0; $i < $step; $i++) {
            $sum += $initialDeviationPct * ($stepScale ** $i);
        }

        return $sum;
    }

    public static function targetPrice(
        string $side,
        float $baseEntryPrice,
        float $initialDeviationPct,
        float $stepScale,
        int $step
    ): float {
        if ($baseEntryPrice <= 0.0) {
            return 0.0;
        }
        if ($step <= 0) {
            return $baseEntryPrice;
        }

        $cumDev = self::cumulativeDeviationPct($initialDeviationPct, $stepScale, $step) / 100.0;
        $side = strtoupper(trim($side));

        if ($side === 'SHORT') {
            return $baseEntryPrice * (1.0 + $cumDev);
        }

        return max(1e-12, $baseEntryPrice * (1.0 - $cumDev));
    }

    public static function safetyOrderMargin(
        float $safetyOrderSize,
        float $volumeScale,
        int $step,
        float $maxCycleAllocation,
        float $allocatedSoFar
    ): float {
        if ($step <= 0 || $safetyOrderSize <= 0.0) {
            return 0.0;
        }

        $raw = $safetyOrderSize * ($volumeScale ** ($step - 1));
        $remaining = max(0.0, $maxCycleAllocation - $allocatedSoFar);

        return min($raw, $remaining);
    }

    public static function fillQuantity(float $margin, int $leverage, float $fillPrice): float
    {
        if ($margin <= 0.0 || $leverage <= 0 || $fillPrice <= 0.0) {
            return 0.0;
        }

        return ($margin * $leverage) / $fillPrice;
    }

    public static function weightedAvgPrice(
        float $prevAvgPrice,
        float $prevTotalQty,
        float $fillPrice,
        float $fillQty
    ): float {
        $totalQty = $prevTotalQty + $fillQty;
        if ($totalQty <= 0.0) {
            return 0.0;
        }

        return (($prevAvgPrice * $prevTotalQty) + ($fillPrice * $fillQty)) / $totalQty;
    }

    public static function takeProfitPrice(string $side, float $weightedAvgPrice, float $takeProfitPct): float
    {
        if ($weightedAvgPrice <= 0.0) {
            return 0.0;
        }

        $ratio = $takeProfitPct / 100.0;
        $side = strtoupper(trim($side));

        if ($side === 'SHORT') {
            return max(1e-12, $weightedAvgPrice * (1.0 - $ratio));
        }

        return $weightedAvgPrice * (1.0 + $ratio);
    }

    public static function hardCycleStopLossPrice(
        string $side,
        float $baseEntryPrice,
        int $maxSafetyOrders,
        float $initialDeviationPct,
        float $stepScale,
        float $cycleStopLossPct
    ): float {
        if ($baseEntryPrice <= 0.0) {
            return 0.0;
        }

        $finalPrice = $maxSafetyOrders > 0
            ? self::targetPrice($side, $baseEntryPrice, $initialDeviationPct, $stepScale, $maxSafetyOrders)
            : $baseEntryPrice;

        $ratio = $cycleStopLossPct / 100.0;
        $side = strtoupper(trim($side));

        if ($side === 'SHORT') {
            return $finalPrice * (1.0 + $ratio);
        }

        return max(1e-12, $finalPrice * (1.0 - $ratio));
    }

    /**
     * Dynamic Volatility & Liquidation-Safe Leverage Engine (Section 4).
     */
    public static function computeDynamicLeverage(
        float $entryPrice,
        float $atr,
        float $cycleStopLossPrice,
        bool $dynamicEnabled = true,
        int $baseLeverage = 10,
        float $refAtrPct = 1.0,
        float $bufferFactor = 0.85,
        int $minLeverage = 2,
        int $maxLeverage = 15
    ): int {
        $minLev = max(1, $minLeverage);
        $maxLev = max($minLev, $maxLeverage);
        $staticClamped = min($maxLev, max($minLev, $baseLeverage));

        if (!$dynamicEnabled || $entryPrice <= 0.0 || $atr <= 0.0) {
            return $staticClamped;
        }

        $atrPct = ($atr / $entryPrice) * 100.0;
        if ($atrPct <= 0.0) {
            return $staticClamped;
        }

        $levVol = (int) round($baseLeverage * ($refAtrPct / $atrPct));

        $slDistance = abs($cycleStopLossPrice - $entryPrice) / $entryPrice;
        $levSafe = $slDistance > 0.0
            ? (int) floor($bufferFactor / $slDistance)
            : $maxLev;

        return min($maxLev, max($minLev, min($levVol, $levSafe)));
    }

    /**
     * Pre-flight validation (Section 6):
     * 6.1 Lot-Size Inflation Check
     * 6.2 Full Cycle Allocation Feasibility Check
     * 6.3 Available Balance Check
     *
     * @return array{
     *     ok: bool,
     *     reason: ?string,
     *     message: ?string,
     *     step0_margin: float,
     *     total_required_margin: float,
     *     step_margins: list<float>
     * }
     */
    public static function validatePreFlight(
        string $side,
        float $entryPrice,
        int $leverage,
        float $baseOrderSize,
        float $safetyOrderSize,
        int $maxSafetyOrders,
        float $priceDeviationPct,
        float $stepScale,
        float $volumeScale,
        float $maxCycleAllocation,
        ?SymbolTradingRules $rules = null,
        ?float $availableUsdt = null,
        bool $checkAvailableBalance = false,
        ?PositionSizer $sizer = null
    ): array {
        if ($entryPrice <= 0.0 || $leverage <= 0 || $baseOrderSize <= 0.0) {
            return [
                'ok' => false,
                'reason' => 'invalid_parameters',
                'message' => 'Entry price, leverage, and base order size must be positive.',
                'step0_margin' => 0.0,
                'total_required_margin' => 0.0,
                'step_margins' => [],
            ];
        }

        $sizer ??= new PositionSizer();

        $step0Sized = self::exchangeAdjustedMargin($baseOrderSize, $entryPrice, $leverage, $rules, $sizer);
        $step0Margin = $step0Sized['margin'];
        $inflationLimit = max(4.0 * $baseOrderSize, $baseOrderSize + 14.0);

        if ($step0Margin > $inflationLimit + 1e-8) {
            return [
                'ok' => false,
                'reason' => 'lot_size_inflation',
                'message' => sprintf(
                    'Step 0 exchange minimum margin (%.2f USDT) exceeds inflation limit (%.2f USDT for base %.2f USDT).',
                    $step0Margin,
                    $inflationLimit,
                    $baseOrderSize
                ),
                'step0_margin' => $step0Margin,
                'total_required_margin' => $step0Margin,
                'step_margins' => [$step0Margin],
            ];
        }

        $stepMargins = [$step0Margin];
        $allocated = $step0Margin;

        for ($s = 1; $s <= $maxSafetyOrders; $s++) {
            $rawStepMargin = $safetyOrderSize * ($volumeScale ** ($s - 1));
            $targetPx = self::targetPrice($side, $entryPrice, $priceDeviationPct, $stepScale, $s);
            $stepSized = self::exchangeAdjustedMargin($rawStepMargin, $targetPx, $leverage, $rules, $sizer);
            $stepMargins[] = $stepSized['margin'];
            $allocated += $stepSized['margin'];
        }

        if ($allocated > $maxCycleAllocation + 1e-8) {
            return [
                'ok' => false,
                'reason' => 'cycle_allocation_exceeded',
                'message' => sprintf(
                    'Full cycle required margin (%.2f USDT) exceeds max_cycle_allocation (%.2f USDT).',
                    $allocated,
                    $maxCycleAllocation
                ),
                'step0_margin' => $step0Margin,
                'total_required_margin' => $allocated,
                'step_margins' => $stepMargins,
            ];
        }

        if ($checkAvailableBalance && $availableUsdt !== null && $allocated > $availableUsdt + 1e-8) {
            return [
                'ok' => false,
                'reason' => 'insufficient_available_balance',
                'message' => sprintf(
                    'Full cycle required margin (%.2f USDT) exceeds available balance (%.2f USDT).',
                    $allocated,
                    $availableUsdt
                ),
                'step0_margin' => $step0Margin,
                'total_required_margin' => $allocated,
                'step_margins' => $stepMargins,
            ];
        }

        return [
            'ok' => true,
            'reason' => null,
            'message' => null,
            'step0_margin' => $step0Margin,
            'total_required_margin' => $allocated,
            'step_margins' => $stepMargins,
        ];
    }

    /**
     * Real-time capacity calculation (Section 8.2).
     *
     * @return array{cycle_margin: float, total_margin: float, max_safe_base_size: ?float, exceeds_available: bool}
     */
    public static function capacitySummary(
        float $baseOrderSize,
        float $safetyOrderSize,
        int $maxSafetyOrders,
        float $volumeScale,
        int $maxConcurrentCycles,
        ?float $availableUsdt = null
    ): array {
        $cycleMargin = max(0.0, $baseOrderSize);
        for ($s = 1; $s <= max(0, $maxSafetyOrders); $s++) {
            $cycleMargin += max(0.0, $safetyOrderSize) * ($volumeScale ** ($s - 1));
        }

        $concurrent = max(1, $maxConcurrentCycles);
        $totalMargin = $cycleMargin * $concurrent;

        $maxSafeBase = null;
        if ($availableUsdt !== null && $availableUsdt >= 0.0 && $baseOrderSize > 0.0 && $cycleMargin > 0.0) {
            $multiplier = ($cycleMargin / $baseOrderSize) * $concurrent;
            $maxSafeBase = $multiplier > 0.0 ? ($availableUsdt / $multiplier) : 0.0;
        }

        $exceeds = $availableUsdt !== null && $availableUsdt >= 0.0 && ($totalMargin > $availableUsdt + 1e-8);

        return [
            'cycle_margin' => round($cycleMargin, 4),
            'total_margin' => round($totalMargin, 4),
            'max_safe_base_size' => $maxSafeBase !== null ? round($maxSafeBase, 4) : null,
            'exceeds_available' => $exceeds,
        ];
    }

    public static function breakEvenPrice(
        string $side,
        float $weightedAvgPrice,
        float $totalQuantity = 0.0,
        ?float $accumulatedOpenFee = null,
        float $fundingFee = 0.0,
    ): float {
        return \TradingBot\Trading\ToobitFuturesCostModel::standard()->breakEvenPrice(
            $side,
            $weightedAvgPrice,
            $totalQuantity,
            $accumulatedOpenFee,
            $fundingFee,
        );
    }

    /**
     * @return array{quantity: float, margin: float, notional: float}
     */
    private static function exchangeAdjustedMargin(
        float $margin,
        float $price,
        int $leverage,
        ?SymbolTradingRules $rules,
        PositionSizer $sizer
    ): array {
        if ($rules === null || $price <= 0.0) {
            $qty = $sizer->quantityForSize($margin, $price, $leverage);

            return [
                'quantity' => $qty,
                'margin' => $margin,
                'notional' => $margin * $leverage,
            ];
        }

        return $sizer->ensureExchangeMinimum(
            $margin,
            $price,
            $leverage,
            $rules->minQty,
            $rules->stepSize,
            $rules->minNotional,
            $rules->minAmount,
            $rules->contractMultiplier
        );
    }
}
