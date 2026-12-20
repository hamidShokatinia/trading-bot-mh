<?php

declare(strict_types=1);

namespace TradingBot\Trading;

use TradingBot\Data\Candle;

final class OhlcResolver
{
    public const CONSERVATIVE = 'CONSERVATIVE';
    public const OPTIMISTIC = 'OPTIMISTIC';
    public const AMBIGUOUS = 'AMBIGUOUS';

    public function resolveCandle(string $side, float $stopLoss, float $takeProfit, Candle $candle, string $mode): ?string
    {
        $side = strtoupper(trim($side));
        $hasSl = $stopLoss > 0.0;
        $hasTp = $takeProfit > 0.0;
        $slHit = $hasSl && ($side === 'LONG' ? $candle->low <= $stopLoss : $candle->high >= $stopLoss);
        $tpHit = $hasTp && ($side === 'LONG' ? $candle->high >= $takeProfit : $candle->low <= $takeProfit);

        return $this->decide($slHit, $tpHit, $mode);
    }

    public function resolvePrice(string $side, float $stopLoss, float $takeProfit, float $price, string $mode = self::CONSERVATIVE): ?string
    {
        $side = strtoupper(trim($side));
        $hasSl = $stopLoss > 0.0;
        $hasTp = $takeProfit > 0.0;

        if ($side === 'LONG') {
            $slHit = $hasSl && $price <= $stopLoss;
            $tpHit = $hasTp && $price >= $takeProfit;
        } elseif ($side === 'SHORT') {
            $slHit = $hasSl && $price >= $stopLoss;
            $tpHit = $hasTp && $price <= $takeProfit;
        } else {
            return null;
        }

        if ($mode === self::AMBIGUOUS) {
            $mode = self::CONSERVATIVE;
        }

        return $this->decide($slHit, $tpHit, $mode);
    }

    public function exitPrice(string $outcome, float $stopLoss, float $takeProfit): float
    {
        return $outcome === Position::TP_HIT ? $takeProfit : $stopLoss;
    }

    private function decide(bool $slHit, bool $tpHit, string $mode): ?string
    {
        $mode = strtoupper($mode);

        if ($slHit && $tpHit) {
            return match ($mode) {
                self::OPTIMISTIC => Position::TP_HIT,
                self::AMBIGUOUS => self::AMBIGUOUS,
                default => Position::SL_HIT,
            };
        }

        if ($tpHit) {
            return Position::TP_HIT;
        }

        if ($slHit) {
            return Position::SL_HIT;
        }

        return null;
    }
}
