<?php

declare(strict_types=1);

namespace TradingBot\Trading;

use TradingBot\Repository\PaperLedgerRepositoryInterface;
use TradingBot\Risk\RiskManager;
use TradingBot\Risk\TradePlan;
use TradingBot\Signals\TradeSignal;
use TradingBot\Support\AppTime;
use TradingBot\Support\Logger;
use TradingBot\Trading\Execution\OrderExecutorFactory;
use TradingBot\Trading\Execution\OrderExecutorInterface;
use TradingBot\Trading\Paper\PaperPortfolioService;

/**
 * Shared order lifecycle: risk → executor → ledger.
 * Strategies never call executors directly.
 */
final class OrderManager
{
    public function __construct(
        private readonly OrderExecutorFactory $executorFactory,
        private readonly RiskManager $risk,
        private readonly PaperLedgerRepositoryInterface $ledger,
        private readonly PaperPortfolioService $portfolio,
        private readonly TradingModeResolver $modeResolver,
        private readonly Logger $logger,
    ) {
    }

    public function executor(): OrderExecutorInterface
    {
        return $this->executorFactory->make();
    }

    public function orderFromSignal(TradeSignal $signal, ?TradePlan $plan = null, string $mode = 'paper'): Order
    {
        $requested = $signal->price
            ?? $plan?->entry
            ?? (float) ($signal->metadata['mark_price'] ?? 0.0);
        $qty = $signal->quantity;
        if ($plan !== null && ($plan->quantity ?? 0) > 0) {
            $qty = (float) $plan->quantity;
        }
        $leverage = max(1, $plan?->leverage ?? $signal->leverage);
        $id = 'ord_' . bin2hex(random_bytes(8));

        return new Order(
            id: $id,
            symbol: strtoupper($signal->symbol),
            side: $signal->orderSide(),
            type: strtoupper($signal->type),
            status: Order::STATUS_NEW,
            quantity: $qty,
            price: $signal->price,
            filledQuantity: 0.0,
            metadata: array_merge($signal->metadata, [
                'confidence' => $signal->confidence,
                'reasons' => $signal->reasons,
                'timeframe' => $signal->timeframe,
                'candle_open_time' => $signal->candleOpenTime,
                'mark_price' => $requested,
                'position_side' => $signal->normalizedSide(),
            ]),
            requestedPrice: $requested > 0 ? $requested : null,
            stopPrice: $signal->stopPrice,
            stopLoss: $signal->stopLoss ?? $plan?->stopLoss,
            takeProfit: $signal->takeProfit ?? $plan?->takeProfit,
            leverage: $leverage,
            strategy: $signal->strategy,
            createdAt: AppTime::now(),
            updatedAt: AppTime::now(),
            mode: $mode,
        );
    }

    /**
     * Validate and execute. Returns rejected order without calling live exchange when gated.
     */
    public function submit(Order $order, ?Portfolio $portfolio = null): Order
    {
        $orderMode = strtolower(trim($order->mode));
        $mode = in_array($orderMode, ['live', 'paper', 'sim'], true)
            ? $orderMode
            : $this->modeResolver->mode()->value;
        $normalizedMode = $mode === 'live' ? 'live' : 'paper';
        $portfolio ??= $this->portfolio->current('paper');
        $order = $order->with(['mode' => $normalizedMode]);

        if ($this->modeResolver->isDisabled()) {
            $rejected = $order->with([
                'status' => Order::STATUS_REJECTED,
                'rejectReason' => 'trading_disabled_or_kill_switch',
                'updatedAt' => AppTime::now(),
            ]);
            $this->ledger->saveOrder($rejected);
            $this->ledger->saveRiskEvent('order_rejected', 'trading_disabled_or_kill_switch', [
                'order_id' => $rejected->id,
                'symbol' => $rejected->symbol,
                'strategy' => $rejected->strategy,
            ]);

            return $rejected;
        }

        $block = $this->risk->validateOrder($order, $portfolio);
        if ($block !== null) {
            $rejected = $order->with([
                'status' => Order::STATUS_REJECTED,
                'rejectReason' => $block['reason'],
                'updatedAt' => AppTime::now(),
            ]);
            $this->ledger->saveOrder($rejected);
            $this->ledger->saveRiskEvent('order_rejected', $block['reason'], array_merge($block['context'] ?? [], [
                'order_id' => $rejected->id,
                'symbol' => $rejected->symbol,
                'strategy' => $rejected->strategy,
            ]));
            $this->logger->warning('Order rejected by risk', [
                'reason' => $block['reason'],
                'order_id' => $rejected->id,
                'symbol' => $rejected->symbol,
                'mode' => $order->mode,
            ]);

            return $rejected;
        }

        $executor = $this->executorFactory->forMode($normalizedMode);
        $this->ledger->saveOrder($order);
        $executed = $executor->submit($order);
        $this->ledger->saveOrder($executed);

        $fills = $executed->metadata['fills'] ?? [];
        foreach ($fills as $fill) {
            if ($fill instanceof Fill) {
                $this->ledger->saveFill($fill, $executed->id);
                $this->portfolio->applyFill($executed, $fill);
            }
        }

        if ($executed->status === Order::STATUS_FILLED || $executed->status === Order::STATUS_PARTIAL) {
            $execPrice = (float) ($executed->fillPrice ?? $executed->requestedPrice ?? $executed->price ?? 0.0);
            $execQty = (float) ($executed->filledQuantity ?? $executed->quantity);
            $execSide = (string) ($executed->metadata['position_side']
                ?? (in_array(strtoupper($executed->side), ['BUY', 'LONG'], true) ? 'LONG' : 'SHORT'));
            $rawFee = isset($executed->metadata['fee']) ? (float) $executed->metadata['fee'] : null;
            $breakEvenPrice = isset($executed->metadata['break_even_price']) && (float) $executed->metadata['break_even_price'] > 0.0
                ? (float) $executed->metadata['break_even_price']
                : ($execPrice > 0.0 ? ToobitFuturesCostModel::standard()->breakEvenPrice($execSide, $execPrice, $execQty, $rawFee) : null);

            $this->logger->event('Order executed', [
                'order_id' => $executed->id,
                'symbol' => $executed->symbol,
                'side' => $executed->side,
                'status' => $executed->status,
                'quantity' => $execQty,
                'requested_price' => $executed->requestedPrice,
                'fill_price' => $executed->fillPrice,
                'break_even_price' => $breakEvenPrice,
                'fees' => $executed->metadata['fee'] ?? null,
                'slippage' => $executed->metadata['slippage'] ?? null,
                'strategy' => $executed->strategy,
                'mode' => $executed->mode,
                'executor' => $executor->name(),
            ]);
        }

        return $executed;
    }

    public function canSendLiveOrders(): bool
    {
        return $this->modeResolver->canExecuteLiveOrders();
    }

    public function canExecutePaper(): bool
    {
        return $this->modeResolver->canExecutePaper();
    }
}
