<?php

declare(strict_types=1);

namespace TradingBot\Trading\Execution;

use TradingBot\Trading\Order;

interface OrderExecutorInterface
{
    public function submit(Order $order): Order;

    public function cancel(Order $order): Order;

    public function amend(Order $order): Order;

    public function name(): string;
}
