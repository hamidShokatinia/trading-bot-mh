<?php

declare(strict_types=1);

namespace TradingBot\Trading\Execution;

use TradingBot\Support\AppTime;
use TradingBot\Trading\Order;

/**
 * Used when TRADING_MODE=disabled or kill switch is engaged.
 */
final class NullOrderExecutor implements OrderExecutorInterface
{
    public function submit(Order $order): Order
    {
        return $order->with([
            'status' => Order::STATUS_REJECTED,
            'rejectReason' => 'trading_disabled_or_kill_switch',
            'updatedAt' => AppTime::now(),
        ]);
    }

    public function cancel(Order $order): Order
    {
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
        return 'null';
    }
}
