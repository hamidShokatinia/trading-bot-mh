<?php

declare(strict_types=1);

namespace TradingBot\Trading;

interface ExchangeInterface
{
    public function getBalance(): Balance;

    public function createOrder(OrderRequest $request): Order;

    public function cancelOrder(string $orderId): void;

    public function getOrder(string $orderId): Order;

    public function getPosition(string $symbol): ExchangePosition;
}
