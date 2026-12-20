<?php

declare(strict_types=1);

namespace TradingBot\Trading\Paper;

use TradingBot\Support\AppTime;
use TradingBot\Support\Config;
use TradingBot\Trading\Fill;
use TradingBot\Trading\Order;
use TradingBot\Trading\ToobitFuturesCostModel;

/**
 * Simulates fills with fees, slippage, and optional partial fills.
 * Never touches live exchange order endpoints.
 */
final class PaperFillSimulator
{
    private readonly ToobitFuturesCostModel $costs;
    private readonly float $slippageBps;

    public function __construct(private readonly Config $config)
    {
        $this->costs = ToobitFuturesCostModel::standard();
        $this->slippageBps = (float) $config->get('trading.paper_slippage_bps', 2.0);
    }

    /**
     * @return array{order: Order, fills: list<Fill>}|null null if limit not crossed
     */
    public function simulate(Order $order, float $markPrice, ?float $availableBookQty = null): ?array
    {
        $requested = $order->requestedPrice ?? $order->price ?? $markPrice;
        if ($requested <= 0.0) {
            $requested = $markPrice;
        }
        if ($markPrice <= 0.0) {
            return null;
        }

        $type = strtoupper($order->type);
        $side = strtoupper($order->side);
        $isBuy = in_array($side, ['BUY', 'LONG'], true);

        if ($type === Order::TYPE_LIMIT || $type === Order::TYPE_STOP_LIMIT) {
            $limit = (float) ($order->price ?? $requested);
            if ($isBuy && $markPrice > $limit) {
                return null;
            }
            if (!$isBuy && $markPrice < $limit) {
                return null;
            }
            $requested = $limit;
        }

        $remaining = $order->remainingQuantity();
        if ($remaining <= 0.0) {
            return null;
        }

        $fillQty = $remaining;
        $partial = false;
        if ($availableBookQty !== null && $availableBookQty > 0.0 && $availableBookQty < $remaining) {
            $fillQty = $availableBookQty;
            $partial = true;
        }

        $slipFrac = $this->slippageBps / 10000.0;
        $fillPrice = $isBuy
            ? $requested * (1.0 + $slipFrac)
            : $requested * (1.0 - $slipFrac);
        $slippageCost = abs($fillPrice - $requested) * $fillQty;

        $liquidity = ($type === Order::TYPE_MARKET || $type === Order::TYPE_STOP)
            ? Fill::LIQUIDITY_TAKER
            : Fill::LIQUIDITY_MAKER;
        $feeRate = $liquidity === Fill::LIQUIDITY_TAKER
            ? $this->costs->takerRate()
            : $this->costs->makerRate();
        $notional = $fillPrice * $fillQty;
        $fee = -abs($notional * $feeRate);
        $positionSide = (string) ($order->metadata['position_side'] ?? ($isBuy ? 'LONG' : 'SHORT'));
        $breakEvenPrice = $this->costs->breakEvenPrice($positionSide, $fillPrice, $fillQty, $fee);

        $filledTotal = (float) ($order->filledQuantity ?? 0.0) + $fillQty;
        $status = $filledTotal + 1e-12 >= $order->quantity
            ? Order::STATUS_FILLED
            : Order::STATUS_PARTIAL;

        $fillId = 'pf_' . bin2hex(random_bytes(8));
        $fill = new Fill(
            id: $fillId,
            orderId: $order->id,
            symbol: $order->symbol,
            side: $order->side,
            quantity: $fillQty,
            fillPrice: $fillPrice,
            fee: $fee,
            slippage: $slippageCost,
            liquidity: $liquidity,
            filledAt: AppTime::now(),
            metadata: [
                'requested_price' => $requested,
                'mark_price' => $markPrice,
                'partial' => $partial,
                'break_even_price' => $breakEvenPrice,
            ],
        );

        $updated = $order->with([
            'status' => $status,
            'filledQuantity' => $filledTotal,
            'fillPrice' => $fillPrice,
            'requestedPrice' => $requested,
            'updatedAt' => AppTime::now(),
            'metadata' => array_merge($order->metadata, [
                'last_fill_id' => $fillId,
                'slippage' => $slippageCost,
                'fee' => $fee,
                'break_even_price' => $breakEvenPrice,
            ]),
        ]);

        return ['order' => $updated, 'fills' => [$fill]];
    }

    public function costModel(): ToobitFuturesCostModel
    {
        return $this->costs;
    }
}
