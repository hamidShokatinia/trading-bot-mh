<?php

declare(strict_types=1);

namespace TradingBot\Repository;

use TradingBot\Trading\Fill;
use TradingBot\Trading\Order;
use TradingBot\Trading\Portfolio;
use TradingBot\Trading\Trade;

interface PaperLedgerRepositoryInterface
{
    public function saveOrder(Order $order): Order;

    public function findOrder(string $clientOrderId): ?Order;

    /** @return list<Order> */
    public function openOrders(?string $symbol = null): array;

    public function saveFill(Fill $fill, string $clientOrderId): void;

    public function saveTrade(Trade $trade): void;

    public function saveFundingPayment(array $row): void;

    public function saveRiskEvent(string $eventType, string $reason, array $context = []): void;

    public function getPortfolio(string $mode = 'paper'): Portfolio;

    public function savePortfolio(Portfolio $portfolio): void;

    public function saveEquitySnapshot(Portfolio $portfolio): void;

    public function saveMarketSnapshot(array $row): void;

    public function saveStrategyConfiguration(string $slug, bool $enabled, array $config = []): void;
}
