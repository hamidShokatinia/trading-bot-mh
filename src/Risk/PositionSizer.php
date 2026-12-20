<?php

declare(strict_types=1);

namespace TradingBot\Risk;

final class PositionSizer
{
    public function quantity(float $equity, float $riskPercent, float $entry, float $stopLoss): float
    {
        $distance = abs($entry - $stopLoss);

        if ($distance <= 0 || $equity <= 0 || $riskPercent <= 0) {
            return 0.0;
        }

        return ($equity * ($riskPercent / 100)) / $distance;
    }

    public function quantityForSize(float $positionSize, float $entry, int $leverage): float
    {
        if ($positionSize <= 0 || $entry <= 0 || $leverage <= 0) {
            return 0.0;
        }

        return ($positionSize * $leverage) / $entry;
    }

    /**
     * @return array{quantity: float, margin: float, notional: float}
     */
    public function ensureExchangeMinimum(
        float $margin,
        float $entry,
        int $leverage,
        float $minQty = 0.0,
        float $stepSize = 0.0,
        float $minNotional = 0.0,
        float $minAmount = 0.0,
        float $contractMultiplier = 0.0
    ): array {
        $leverage = max(1, $leverage);
        if ($entry <= 0) {
            return ['quantity' => 0.0, 'margin' => max(0.0, $margin), 'notional' => 0.0];
        }

        $quantity = $this->quantityForSize(max(0.0, $margin), $entry, $leverage);
        $floorNotional = max($minNotional, $minAmount, 0.0);

        if ($contractMultiplier > 0.0) {
            if ($minQty >= 1.0 - 1e-12) {
                $minQty *= $contractMultiplier;
            }
            if ($stepSize >= 1.0 - 1e-12) {
                $stepSize *= $contractMultiplier;
            }
        }

        if ($minQty > 0.0 && $quantity + 1e-12 < $minQty) {
            $quantity = $minQty;
        }

        if ($floorNotional > 0.0 && ($quantity * $entry) + 1e-12 < $floorNotional) {
            $quantity = $floorNotional / $entry;
        }

        if ($stepSize > 0.0) {
            $steps = ceil(($quantity / $stepSize) - 1e-12);
            $quantity = max($stepSize, $steps * $stepSize);
        }

        if ($minQty > 0.0 && $quantity + 1e-12 < $minQty) {
            if ($stepSize > 0.0) {
                $steps = ceil(($minQty / $stepSize) - 1e-12);
                $quantity = max($stepSize, $steps * $stepSize);
            } else {
                $quantity = $minQty;
            }
        }

        if ($floorNotional > 0.0 && ($quantity * $entry) + 1e-12 < $floorNotional) {
            $needed = $floorNotional / $entry;
            if ($stepSize > 0.0) {
                $steps = ceil(($needed / $stepSize) - 1e-12);
                $quantity = max($stepSize, $steps * $stepSize);
            } else {
                $quantity = $needed;
            }
        }

        $notional = $quantity * $entry;
        $cap = max(max(0.0, $margin) * $leverage, $floorNotional) * 3.0;
        if ($contractMultiplier > 0.0 && $cap > 0.0 && $notional > $cap + 1e-8) {
            return $this->ensureExchangeMinimum(
                $margin,
                $entry,
                $leverage,
                $minQty * $contractMultiplier,
                $stepSize * $contractMultiplier,
                $minNotional,
                $minAmount,
                0.0
            );
        }

        $adjustedMargin = $notional / $leverage;

        return [
            'quantity' => $quantity,
            'margin' => $adjustedMargin,
            'notional' => $notional,
        ];
    }

    public function marginForNotional(float $notional, int $leverage): float
    {
        if ($notional <= 0 || $leverage <= 0) {
            return 0.0;
        }

        return $notional / $leverage;
    }
}
