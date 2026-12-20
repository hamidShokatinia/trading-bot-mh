<?php

declare(strict_types=1);

namespace TradingBot\Trading\Execution;

use TradingBot\Risk\TradePlan;
use TradingBot\Support\AppTime;
use TradingBot\Support\Logger;
use TradingBot\Trading\LiveExecutor;
use TradingBot\Trading\Order;
use TradingBot\Trading\TradingModeResolver;

/**
 * Live skeleton: real Toobit order endpoints only when dual gate passes.
 */
final class LiveOrderExecutor implements OrderExecutorInterface
{
    public function __construct(
        private readonly TradingModeResolver $modeResolver,
        private readonly LiveExecutor $liveExecutor,
        private readonly Logger $logger,
    ) {
    }

    public function submit(Order $order): Order
    {
        if (!$this->modeResolver->canExecuteLiveOrders()) {
            $this->logger->warning('Live order blocked by safety gate', [
                'mode' => $this->modeResolver->mode()->value,
                'trading_enabled' => $this->modeResolver->tradingEnabled(),
                'kill_switch' => $this->modeResolver->killSwitchActive(),
                'order_id' => $order->id,
                'symbol' => $order->symbol,
            ]);

            return $order->with([
                'status' => Order::STATUS_REJECTED,
                'rejectReason' => 'live_requires_trading_enabled_and_mode_live',
                'updatedAt' => AppTime::now(),
            ]);
        }

        $side = strtoupper($order->side);
        $planSide = in_array($side, ['BUY', 'LONG'], true) ? 'LONG' : 'SHORT';
        $entry = (float) ($order->requestedPrice ?? $order->price ?? 0.0);
        $plan = new TradePlan(
            side: $planSide,
            entry: $entry,
            stopLoss: (float) ($order->stopLoss ?? 0.0),
            takeProfit: (float) ($order->takeProfit ?? 0.0),
            riskReward: (float) ($order->metadata['risk_reward'] ?? 2.0),
            leverage: max(1, $order->leverage),
            riskDistance: abs($entry - (float) ($order->stopLoss ?? $entry)),
            atr: (float) ($order->metadata['atr'] ?? 0.0),
            quantity: $order->quantity,
            margin: (float) ($order->metadata['margin'] ?? 0.0),
        );

        $opened = $this->liveExecutor->open($order->symbol, $planSide, $plan, true);
        if ($opened === null) {
            return $order->with([
                'status' => Order::STATUS_REJECTED,
                'rejectReason' => 'live_executor_returned_null',
                'updatedAt' => AppTime::now(),
            ]);
        }

        return $order->with([
            'status' => Order::STATUS_FILLED,
            'filledQuantity' => $opened->filledQuantity ?? $opened->quantity,
            'fillPrice' => $opened->price,
            'takeProfit' => isset($opened->metadata['effective_take_profit']) && (float) $opened->metadata['effective_take_profit'] > 0.0
                ? (float) $opened->metadata['effective_take_profit']
                : $order->takeProfit,
            'updatedAt' => AppTime::now(),
            'metadata' => array_merge($order->metadata, $opened->metadata, [
                'exchange_order_id' => $opened->id,
                'live' => true,
            ]),
        ]);
    }

    public function cancel(Order $order): Order
    {
        if (!$this->modeResolver->canExecuteLiveOrders()) {
            return $order->with([
                'status' => Order::STATUS_REJECTED,
                'rejectReason' => 'live_cancel_blocked',
                'updatedAt' => AppTime::now(),
            ]);
        }

        // Skeleton: cancel path reserved; PositionManager/LiveExecutor handle closes.
        return $order->with([
            'status' => Order::STATUS_CANCELLED,
            'updatedAt' => AppTime::now(),
        ]);
    }

    public function amend(Order $order): Order
    {
        return $order;
    }

    public function name(): string
    {
        return 'live';
    }
}
