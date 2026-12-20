<?php

declare(strict_types=1);

namespace TradingBot\Exchange;

final class ToobitTradingStop
{
    public static function roundPrice(float $price, ?float $tickSize = null): float
    {
        if ($price <= 0.0) {
            return $price;
        }

        if ($tickSize !== null && $tickSize > 0.0) {
            return round($price / $tickSize) * $tickSize;
        }

        if ($price >= 1000.0) {
            return round($price, 1);
        }

        if ($price >= 100.0) {
            return round($price, 2);
        }

        if ($price >= 1.0) {
            return round($price, 4);
        }

        return round($price, 6);
    }

    public static function isValid(string $side, float $stopLoss, float $takeProfit, float $mark): bool
    {
        if ($mark <= 0.0) {
            return true;
        }

        $side = strtoupper(trim($side));
        $buffer = max($mark * 1e-6, 1e-8);

        if ($side === 'LONG') {
            if ($stopLoss > 0.0 && $stopLoss >= $mark - $buffer) {
                return false;
            }

            if ($takeProfit > 0.0 && $takeProfit <= $mark + $buffer) {
                return false;
            }

            return true;
        }

        if ($side === 'SHORT') {
            if ($stopLoss > 0.0 && $stopLoss <= $mark + $buffer) {
                return false;
            }

            if ($takeProfit > 0.0 && $takeProfit >= $mark - $buffer) {
                return false;
            }

            return true;
        }

        return true;
    }

    public static function isBreached(string $side, float $stopLoss, float $mark): bool
    {
        if ($stopLoss <= 0.0 || $mark <= 0.0) {
            return false;
        }

        $side = strtoupper(trim($side));

        return $side === 'LONG' ? $mark <= $stopLoss : $mark >= $stopLoss;
    }
}
