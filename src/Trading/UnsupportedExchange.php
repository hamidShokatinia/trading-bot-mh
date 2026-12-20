<?php

declare(strict_types=1);

namespace TradingBot\Trading;

use LogicException;

final class UnsupportedExchange implements ExchangeInterface
{
    public function getBalance(): Balance
    {
        throw new LogicException('Real trading is not enabled.');
    }

    public function createOrder(OrderRequest $request): Order
    {
        throw new LogicException('Real trading is not enabled.');
    }

    public function cancelOrder(string $orderId): void
    {
        throw new LogicException('Real trading is not enabled.');
    }

    public function getOrder(string $orderId): Order
    {
        throw new LogicException('Real trading is not enabled.');
    }

    public function getPosition(string $symbol): ExchangePosition
    {
        throw new LogicException('Real trading is not enabled.');
    }
}
