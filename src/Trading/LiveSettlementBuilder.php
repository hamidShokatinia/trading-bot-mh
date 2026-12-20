<?php

declare(strict_types=1);

namespace TradingBot\Trading;

final class LiveSettlementBuilder
{
    public function __construct(private readonly ToobitFuturesCostModel $costs = new ToobitFuturesCostModel())
    {
    }

    public function fromHistoryRow(
        array $row,
        string $side,
        ?float $fallbackExit,
        ?float $fallbackQty,
        float $margin,
        int $leverage,
        ?float $entryPrice = null,
        float $fundingFee = 0.0
    ): TradeSettlement {
        $side = strtoupper($side) === 'SHORT' ? 'SHORT' : 'LONG';
        $openPx = $this->num($row, ['openAvgPrice', 'avgOpenPrice', 'openAvgPrice', 'openPrice', 'entryPrice', 'avgPrice'])
            ?? (($entryPrice !== null && $entryPrice > 0) ? $entryPrice : 0.0);
        $closePx = $this->num($row, ['closeAvgPrice', 'avgClosePrice', 'closeAvgPrice', 'closePrice', 'exitPrice'])
            ?? (($fallbackExit !== null && $fallbackExit > 0) ? $fallbackExit : 0.0);
        $openValue = $this->num($row, ['openValue', 'openNotional']);
        $closeValue = $this->num($row, ['closeValue', 'closeNotional']);
        $rawQty = $this->num($row, ['closeTotalQty', 'closeTotalQty', 'closedVolume', 'positionAmt', 'position', 'qty'])
            ?? (($fallbackQty !== null && $fallbackQty > 0) ? $fallbackQty : 0.0);

        $coinQty = $this->coinQuantity(
            $openPx,
            $closePx,
            $openValue,
            $closeValue,
            $rawQty,
            $margin,
            $leverage,
            $fallbackQty
        );

        $openNotional = ($openValue !== null && $openValue > 0)
            ? $openValue
            : ($openPx > 0 && $coinQty > 0 ? $openPx * $coinQty : max(0.0, $margin) * max(1, $leverage));
        $closeNotional = ($closeValue !== null && $closeValue > 0)
            ? $closeValue
            : ($closePx > 0 && $coinQty > 0 ? $closePx * $coinQty : $openNotional);

        $openFee = $this->saneFee($this->num($row, ['openFee', 'openFee', 'openCommission']), $this->costs->openFeeUsdt($openNotional));
        $closeFee = $this->saneFee($this->num($row, ['closeFee', 'closeFee', 'closeCommission']), $this->costs->closeFeeUsdt($closeNotional));

        $grossFromPrices = ($openPx > 0 && $closePx > 0 && $coinQty > 0)
            ? $this->costs->realizedPnlUsdt($side, $openPx, $closePx, $coinQty)
            : null;
        $grossReported = $this->num($row, ['realizedPnlWithoutFee', 'realizedPnlWithoutFee', 'grossPnl']);
        $netReported = $this->num($row, ['realizedPnL', 'realizedPnl', 'closedPnl', 'closeProfit', 'netPnl']);
        $rate = $this->num($row, ['realizedPnlRate', 'realizedPnlRate', 'pnlRate']);
        if (($netReported === null || abs($netReported) < 1e-10) && $rate !== null && abs($rate) > 1e-12) {
            $base = $openValue !== null && $openValue > 0 ? $openValue : $openNotional;
            if ($base > 0) {
                $netReported = $rate * $base;
            }
        }

        $gross = $this->chooseGross($grossReported, $grossFromPrices, $netReported, $openFee, $closeFee);
        $positionPnl = $this->chooseNet($netReported, $gross, $openFee, $closeFee, $fundingFee);

        return new TradeSettlement(
            closePrice: $closePx > 0 ? $closePx : (float) ($fallbackExit ?? 0),
            realizedPnlUsdt: $gross,
            openFee: $openFee,
            closeFee: $closeFee,
            fundingFee: $fundingFee > 0 ? -$fundingFee : $fundingFee,
            positionPnlUsdt: $positionPnl,
            quantity: $coinQty > 0 ? $coinQty : null,
            raw: $row,
        );
    }

    private function coinQuantity(
        float $openPx,
        float $closePx,
        ?float $openValue,
        ?float $closeValue,
        float $rawQty,
        float $margin,
        int $leverage,
        ?float $fallbackQty
    ): float {
        if ($closeValue !== null && $closeValue > 0 && $closePx > 0) {
            return $closeValue / $closePx;
        }
        if ($openValue !== null && $openValue > 0 && $openPx > 0) {
            return $openValue / $openPx;
        }

        $expected = $margin > 0 ? $margin * max(1, $leverage) : 0.0;
        $px = $openPx > 0 ? $openPx : $closePx;
        if ($rawQty > 0 && $px > 0) {
            if ($this->notionalClose($rawQty * $px, $expected)) {
                return $rawQty;
            }
            foreach ([0.001, 0.01, 0.1, 0.0001, 10.0, 100.0, 1000.0] as $mult) {
                if ($this->notionalClose($rawQty * $mult * $px, $expected)) {
                    return $rawQty * $mult;
                }
            }
        }

        if ($expected > 0 && $px > 0) {
            return $expected / $px;
        }

        return ($fallbackQty !== null && $fallbackQty > 0) ? $fallbackQty : max(0.0, $rawQty);
    }

    private function chooseGross(?float $reported, ?float $fromPrices, ?float $net, float $openFee, float $closeFee): float
    {
        if ($reported !== null && $this->meaningful($reported)) {
            return $reported;
        }
        if ($net !== null && $this->meaningful($net)) {
            $feeDeductions = abs($openFee) + abs($closeFee);
            return $net + $feeDeductions;
        }
        if ($fromPrices !== null && $this->meaningful($fromPrices)) {
            return $fromPrices;
        }
        if ($reported !== null) {
            return $reported;
        }

        return $fromPrices ?? 0.0;
    }

    private function chooseNet(?float $reported, float $gross, float $openFee, float $closeFee, float $fundingFee): float
    {
        $fromParts = $this->costs->positionPnlUsdt($gross, $openFee, $closeFee, $fundingFee > 0 ? -$fundingFee : $fundingFee);
        if ($reported !== null && $this->meaningful($reported)) {
            return $reported + ($fundingFee > 0 ? -$fundingFee : $fundingFee);
        }

        return $fromParts;
    }

    private function saneFee(?float $apiFee, float $expected): float
    {
        if ($apiFee === null) {
            return $expected;
        }

        $signed = $apiFee > 0 ? -$apiFee : $apiFee;
        $absApi = abs($signed);
        $absExp = abs($expected);
        if ($absExp < 1e-12) {
            return $signed;
        }
        if ($absApi < 1e-12) {
            return $expected;
        }
        if ($absApi <= $absExp * 8) {
            return $signed;
        }

        foreach ([10.0, 100.0, 1000.0, 10000.0] as $div) {
            $scaled = $absApi / $div;
            if ($absExp > 0 && abs($scaled - $absExp) / $absExp <= 0.35) {
                return -$scaled;
            }
        }

        return $expected;
    }

    private function notionalClose(float $actual, float $expected): bool
    {
        if ($actual <= 0.0 || $expected <= 0.0) {
            return false;
        }

        $ratio = $actual / $expected;

        return $ratio > 0.4 && $ratio < 2.5;
    }

    private function meaningful(float $value): bool
    {
        return abs($value) > 1e-8;
    }

    /**
     * @param list<string> $keys
     */
    private function num(array $row, array $keys): ?float
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $row) || $row[$key] === null || $row[$key] === '') {
                continue;
            }
            if (is_numeric($row[$key])) {
                return (float) $row[$key];
            }
        }

        return null;
    }
}
