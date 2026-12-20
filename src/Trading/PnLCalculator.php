<?php

declare(strict_types=1);

namespace TradingBot\Trading;

final class PnLCalculator
{
    public function __construct(private readonly CostModel $costs = new ZeroCostModel())
    {
    }

    public function calculatePriceChangePercent(string $side, float $entry, float $current): float
    {
        return $this->priceChangePercent($side, $entry, $current);
    }

    public function priceChangePercent(string $side, float $entry, float $current): float
    {
        if ($entry == 0.0) {
            return 0.0;
        }

        if (strtoupper($side) === 'LONG') {
            return (($current - $entry) / $entry) * 100;
        }

        return (($entry - $current) / $entry) * 100;
    }

    public function calculateLeveragedPnlPercent(string $side, float $entry, float $current, int $leverage): float
    {
        return $this->grossLeveragedPercent($side, $entry, $current, $leverage);
    }

    public function grossLeveragedPercent(string $side, float $entry, float $current, int $leverage): float
    {
        return $this->priceChangePercent($side, $entry, $current) * $leverage;
    }

    public function calculateNetPnlPercent(string $side, float $entry, float $current, int $leverage): float
    {
        return $this->leveragedPercent($side, $entry, $current, $leverage);
    }

    public function leveragedPercent(string $side, float $entry, float $current, int $leverage): float
    {
        return $this->grossLeveragedPercent($side, $entry, $current, $leverage)
            - $this->costs->percentFees($side, $entry, $current, $leverage);
    }

    /**
     * Exit price that yields approximately the given net leveraged % after fees.
     */
    public function exitPriceForNetLeveragedPercent(
        string $side,
        float $entry,
        int $leverage,
        float $targetNetPercent
    ): ?float {
        if ($entry <= 0.0 || $leverage <= 0) {
            return null;
        }

        $side = strtoupper(trim($side));
        $leverage = max(1, $leverage);

        if ($this->costs instanceof ToobitFuturesCostModel) {
            $t = $this->costs->takerRate();
            if ($t >= 1.0) {
                return null;
            }

            $term = $targetNetPercent / (100.0 * $leverage);
            if ($side === 'SHORT') {
                $ratio = (1.0 - $t - $term) / (1.0 + $t);
                if ($ratio <= 0.0) {
                    return null;
                }

                return $entry * $ratio;
            }

            $ratio = ($term + 1.0 + $t) / (1.0 - $t);
            if ($ratio <= 0.0) {
                return null;
            }

            return $entry * $ratio;
        }

        if ($this->costs instanceof ZeroCostModel) {
            $priceMove = $targetNetPercent / $leverage / 100.0;
            $exit = $side === 'SHORT'
                ? $entry * (1.0 - $priceMove)
                : $entry * (1.0 + $priceMove);

            return $exit > 0.0 ? $exit : null;
        }

        $lo = $side === 'SHORT' ? $entry * 0.01 : $entry;
        $hi = $side === 'SHORT' ? $entry : $entry * 3.0;
        $best = null;
        for ($i = 0; $i < 48; $i++) {
            $mid = ($lo + $hi) / 2.0;
            $net = $this->leveragedPercent($side, $entry, $mid, $leverage);
            $best = $mid;
            if ($side === 'SHORT') {
                if ($net > $targetNetPercent) {
                    $hi = $mid;
                } else {
                    $lo = $mid;
                }
            } elseif ($net > $targetNetPercent) {
                $hi = $mid;
            } else {
                $lo = $mid;
            }
        }

        return $best !== null && $best > 0.0 ? $best : null;
    }

    public function feePercent(string $side, float $entry, float $current, int $leverage): float
    {
        return $this->costs->percentFees($side, $entry, $current, $leverage);
    }

    /**
     * @return array{price_change_percent:float,gross_leveraged_percent:float,fee_percent:float,net_leveraged_percent:float}
     */
    public function breakdown(string $side, float $entry, float $current, int $leverage): array
    {
        $price = $this->priceChangePercent($side, $entry, $current);
        $gross = $price * $leverage;
        $fees = $this->costs->percentFees($side, $entry, $current, $leverage);

        return [
            'price_change_percent' => $price,
            'gross_leveraged_percent' => $gross,
            'fee_percent' => $fees,
            'net_leveraged_percent' => $gross - $fees,
        ];
    }

    public function money(float $percent, float $positionSize): float
    {
        return $positionSize * $percent / 100;
    }

    public function settlementFromPrices(
        string $side,
        float $entry,
        float $exit,
        float $quantity,
        int $leverage,
        float $margin,
        float $fundingFee = 0.0,
        ?float $openFeeOverride = null,
    ): TradeSettlement {
        if ($this->costs instanceof ToobitFuturesCostModel) {
            $costs = $this->costs;
        } elseif ($this->costs instanceof ZeroCostModel) {
            $openNotional = abs($entry * max($quantity, 0.0));
            if ($openNotional <= 0 && $margin > 0 && $leverage > 0 && $entry > 0) {
                $quantity = ($margin * $leverage) / $entry;
                $openNotional = $margin * $leverage;
            }
            $realized = $quantity > 0
                ? ((strtoupper($side) === 'SHORT') ? ($entry - $exit) : ($exit - $entry)) * $quantity
                : 0.0;
            $openFee = $openFeeOverride !== null
                ? ($openFeeOverride > 0 ? -$openFeeOverride : $openFeeOverride)
                : 0.0;
            $funding = $fundingFee > 0 ? -$fundingFee : $fundingFee;

            return new TradeSettlement(
                closePrice: $exit,
                realizedPnlUsdt: $realized,
                openFee: $openFee,
                closeFee: 0.0,
                fundingFee: $funding,
                positionPnlUsdt: $realized + $openFee + $funding,
                quantity: $quantity > 0 ? $quantity : null,
            );
        } else {
            $costs = new ToobitFuturesCostModel();
        }

        $openNotional = abs($entry * $quantity);
        if ($openNotional <= 0 && $margin > 0 && $leverage > 0) {
            $openNotional = $margin * $leverage;
            $quantity = $entry > 0 ? $openNotional / $entry : 0.0;
        }

        $closeNotional = abs($exit * max($quantity, 0.0));
        $realized = $costs->realizedPnlUsdt($side, $entry, $exit, max($quantity, 0.0));
        $openFee = $openFeeOverride !== null
            ? ($openFeeOverride > 0 ? -$openFeeOverride : $openFeeOverride)
            : $costs->openFeeUsdt($openNotional);
        $closeFee = $costs->closeFeeUsdt($closeNotional > 0 ? $closeNotional : $openNotional);
        $funding = $fundingFee > 0 ? -$fundingFee : $fundingFee;
        $positionPnl = $costs->positionPnlUsdt($realized, $openFee, $closeFee, $funding);

        return new TradeSettlement(
            closePrice: $exit,
            realizedPnlUsdt: $realized,
            openFee: $openFee,
            closeFee: $closeFee,
            fundingFee: $funding,
            positionPnlUsdt: $positionPnl,
            quantity: $quantity > 0 ? $quantity : null,
        );
    }

    public function leveragedFromSettlement(TradeSettlement $settlement, float $margin): float
    {
        if ($margin <= 0) {
            return 0.0;
        }

        return ($settlement->positionPnlUsdt / $margin) * 100;
    }

    public function takerFeeUsdt(float $notional): float
    {
        if ($notional <= 0) {
            return 0.0;
        }

        if ($this->costs instanceof ToobitFuturesCostModel) {
            return abs($this->costs->openFeeUsdt($notional));
        }

        return 0.0;
    }

    public function unrealizedGrossUsdt(string $side, float $entry, float $mark, float $quantity): float
    {
        if ($quantity <= 0 || $entry <= 0) {
            return 0.0;
        }

        if (strtoupper($side) === 'SHORT') {
            return ($entry - $mark) * $quantity;
        }

        return ($mark - $entry) * $quantity;
    }

    public function markPnlUsdt(string $side, float $entry, float $mark, float $quantity): float
    {
        return $this->unrealizedGrossUsdt($side, $entry, $mark, $quantity);
    }

    public function unrealizedNetUsdt(
        string $side,
        float $entry,
        float $mark,
        float $quantity,
        ?float $openFee = null,
        float $fundingFee = 0.0,
    ): float {
        $gross = $this->unrealizedGrossUsdt($side, $entry, $mark, $quantity);
        if ($quantity <= 0.0 || $entry <= 0.0 || $mark <= 0.0) {
            return $gross;
        }

        if ($this->costs instanceof ToobitFuturesCostModel) {
            $open = $openFee !== null
                ? ($openFee > 0 ? -$openFee : $openFee)
                : $this->costs->openFeeUsdt($entry * $quantity);
            $estClose = $this->costs->closeFeeUsdt($mark * $quantity);
            $funding = $fundingFee > 0 ? -$fundingFee : $fundingFee;

            return $this->costs->positionPnlUsdt($gross, $open, $estClose, $funding);
        }

        if ($this->costs instanceof ZeroCostModel) {
            $open = $openFee !== null ? ($openFee > 0 ? -$openFee : $openFee) : 0.0;
            $funding = $fundingFee > 0 ? -$fundingFee : $fundingFee;

            return $gross + $open + $funding;
        }

        $open = $openFee !== null ? ($openFee > 0 ? -$openFee : $openFee) : 0.0;
        $funding = $fundingFee > 0 ? -$fundingFee : $fundingFee;
        $feePct = $this->costs->percentFees($side, $entry, $mark, 1);
        $feeUsdt = ($entry * $quantity) * ($feePct / 100.0);

        return $gross - $feeUsdt + $open + $funding;
    }

    public function breakEvenPrice(
        string $side,
        float $entry,
        float $quantity = 0.0,
        ?float $openFee = null,
        float $fundingFee = 0.0,
    ): float {
        if ($entry <= 0.0) {
            return 0.0;
        }

        if ($this->costs instanceof ToobitFuturesCostModel) {
            return $this->costs->breakEvenPrice($side, $entry, $quantity, $openFee, $fundingFee);
        }

        return $this->exitPriceForNetLeveragedPercent($side, $entry, 1, 0.0) ?? $entry;
    }

    public function breakEvenPriceForPosition(Position $position): float
    {
        return $this->breakEvenPrice(
            $position->side,
            $position->entryPrice,
            (float) ($position->quantity ?? 0.0),
            $position->openFee,
            (float) ($position->fundingFee ?? 0.0),
        );
    }

    public function estimatedCloseFeeUsdt(float $markPrice, float $quantity): float
    {
        if ($markPrice <= 0.0 || $quantity <= 0.0) {
            return 0.0;
        }

        if ($this->costs instanceof ToobitFuturesCostModel) {
            return abs($this->costs->closeFeeUsdt($markPrice * $quantity));
        }

        return 0.0;
    }

    public function result(float $pnlPercent, float $epsilon = 1e-6): string
    {
        if ($pnlPercent > $epsilon) {
            return 'WIN';
        }
        if ($pnlPercent < -$epsilon) {
            return 'LOSS';
        }

        return 'BREAKEVEN';
    }
}
