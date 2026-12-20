<?php

declare(strict_types=1);

namespace TradingBot\Trading;

final class ToobitFuturesCostModel implements CostModel
{
    public const TAKER_FEE_RATE = 0.0006;
    public const MAKER_FEE_RATE = 0.0002;

    public function __construct(
        private readonly float $takerRate = self::TAKER_FEE_RATE,
        private readonly float $makerRate = self::MAKER_FEE_RATE,
    ) {
    }

    public static function standard(): self
    {
        return new self(self::TAKER_FEE_RATE, self::MAKER_FEE_RATE);
    }

    public function percentFees(string $side, float $entry, float $exit, int $leverage): float
    {
        if ($entry <= 0 || $exit <= 0 || $leverage <= 0) {
            return 0.0;
        }

        $openFeePctOfMargin = $this->takerRate * $leverage * 100;
        $closeFeePctOfMargin = $this->takerRate * $leverage * 100 * ($exit / $entry);

        return $openFeePctOfMargin + $closeFeePctOfMargin;
    }

    public function openFeeUsdt(float $notional): float
    {
        return -abs($notional * $this->takerRate);
    }

    public function closeFeeUsdt(float $notional): float
    {
        return -abs($notional * $this->takerRate);
    }

    public function realizedPnlUsdt(string $side, float $entry, float $exit, float $quantity): float
    {
        if ($quantity <= 0) {
            return 0.0;
        }

        if (strtoupper($side) === 'SHORT') {
            return ($entry - $exit) * $quantity;
        }

        return ($exit - $entry) * $quantity;
    }

    public function positionPnlUsdt(float $realizedPnlUsdt, float $openFee, float $closeFee, float $fundingFee): float
    {
        return $realizedPnlUsdt
            + $this->asSignedFee($openFee)
            + $this->asSignedFee($closeFee)
            + $this->asSignedFee($fundingFee);
    }

    public function leveragedPercentFromPositionPnl(float $positionPnlUsdt, float $margin): float
    {
        if ($margin <= 0) {
            return 0.0;
        }

        return ($positionPnlUsdt / $margin) * 100;
    }

    public function takerRate(): float
    {
        return $this->takerRate;
    }

    public function makerRate(): float
    {
        return $this->makerRate;
    }

    public function netPnlUsdt(
        float $grossPnlUsdt,
        float $openFee,
        float $closeFee,
        float $fundingFee = 0.0
    ): float {
        return $this->positionPnlUsdt($grossPnlUsdt, $openFee, $closeFee, $fundingFee);
    }

    /**
     * Price at which net realized PnL equals zero after entry fee, exit taker fee,
     * and accrued funding fee.
     *
     * LONG:  P_be = (E * Q + |openFee| + |fundingFee|) / (Q * (1 - closeFeeRate))
     * SHORT: P_be = (E * Q - |openFee| - |fundingFee|) / (Q * (1 + closeFeeRate))
     */
    public function breakEvenPrice(
        string $side,
        float $entryPrice,
        float $quantity = 0.0,
        ?float $openFee = null,
        float $fundingFee = 0.0,
        ?float $closeFeeRate = null
    ): float {
        if ($entryPrice <= 0.0) {
            return 0.0;
        }

        $rOpen = $this->takerRate;
        $rClose = max(0.0, $closeFeeRate ?? $this->takerRate);
        $isShort = strtoupper(trim($side)) === 'SHORT';

        if ($quantity > 0.0) {
            $knownOpenFee = $openFee !== null ? abs($openFee) : ($entryPrice * $quantity * $rOpen);
            $fundingCost = $fundingFee < 0.0 ? abs($fundingFee) : abs($fundingFee);
            if ($isShort) {
                $denom = $quantity * (1.0 + $rClose);
                $be = $denom > 0.0
                    ? (($entryPrice * $quantity) - $knownOpenFee - $fundingCost) / $denom
                    : 0.0;

                return max(0.0, $be);
            }

            $denom = $quantity * (1.0 - $rClose);
            if ($denom <= 0.0) {
                return $entryPrice;
            }

            return max(0.0, (($entryPrice * $quantity) + $knownOpenFee + $fundingCost) / $denom);
        }

        if ($isShort) {
            $denom = 1.0 + $rClose;
            return $denom > 0.0 ? max(0.0, $entryPrice * (1.0 - $rOpen) / $denom) : 0.0;
        }

        $denom = 1.0 - $rClose;
        return $denom > 0.0 ? max(0.0, $entryPrice * (1.0 + $rOpen) / $denom) : $entryPrice;
    }

    private function asSignedFee(float $fee): float
    {
        if ($fee > 0) {
            return -$fee;
        }

        return $fee;
    }
}
