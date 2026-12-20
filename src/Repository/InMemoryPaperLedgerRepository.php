<?php

declare(strict_types=1);

namespace TradingBot\Repository;

use TradingBot\Support\AppTime;
use TradingBot\Trading\Fill;
use TradingBot\Trading\Order;
use TradingBot\Trading\Portfolio;
use TradingBot\Trading\Trade;

final class InMemoryPaperLedgerRepository implements PaperLedgerRepositoryInterface
{
    /** @var array<string, Order> */
    private array $orders = [];

    /** @var list<Fill> */
    private array $fills = [];

    /** @var list<Trade> */
    private array $trades = [];

    /** @var list<array<string, mixed>> */
    private array $funding = [];

    /** @var list<array<string, mixed>> */
    private array $riskEvents = [];

    /** @var list<array<string, mixed>> */
    private array $equitySnapshots = [];

    /** @var list<array<string, mixed>> */
    private array $marketSnapshots = [];

    /** @var array<string, array{enabled: bool, config: array}> */
    private array $strategyConfigs = [];

    /** @var array<string, Portfolio> */
    private array $portfolios = [];

    public function __construct(float $initialBalance = 10000.0, string $currency = 'USDT')
    {
        $this->portfolios['paper'] = new Portfolio(
            cash: $initialBalance,
            equity: $initialBalance,
            peakEquity: $initialBalance,
            startingDayEquity: $initialBalance,
            currency: $currency,
            mode: 'paper',
            updatedAt: AppTime::now(),
        );
    }

    public function saveOrder(Order $order): Order
    {
        $this->orders[$order->id] = $order;

        return $order;
    }

    public function findOrder(string $clientOrderId): ?Order
    {
        return $this->orders[$clientOrderId] ?? null;
    }

    public function openOrders(?string $symbol = null): array
    {
        $out = [];
        foreach ($this->orders as $order) {
            if (!$order->isOpen()) {
                continue;
            }
            if ($symbol !== null && strtoupper($order->symbol) !== strtoupper($symbol)) {
                continue;
            }
            $out[] = $order;
        }

        return $out;
    }

    public function saveFill(Fill $fill, string $clientOrderId): void
    {
        $this->fills[] = $fill;
    }

    public function saveTrade(Trade $trade): void
    {
        $this->trades[] = $trade;
    }

    public function saveFundingPayment(array $row): void
    {
        $this->funding[] = $row;
    }

    public function saveRiskEvent(string $eventType, string $reason, array $context = []): void
    {
        $this->riskEvents[] = [
            'event_type' => $eventType,
            'reason' => $reason,
            'context' => $context,
            'created_at' => AppTime::now(),
        ];
    }

    public function getPortfolio(string $mode = 'paper'): Portfolio
    {
        return $this->portfolios[$mode] ?? new Portfolio(
            cash: 0.0,
            equity: 0.0,
            peakEquity: 0.0,
            startingDayEquity: 0.0,
            mode: $mode,
        );
    }

    public function savePortfolio(Portfolio $portfolio): void
    {
        $this->portfolios[$portfolio->mode] = $portfolio;
    }

    public function saveEquitySnapshot(Portfolio $portfolio): void
    {
        $this->equitySnapshots[] = [
            'mode' => $portfolio->mode,
            'cash' => $portfolio->cash,
            'equity' => $portfolio->equity,
            'peak_equity' => $portfolio->peakEquity,
            'drawdown' => $portfolio->drawdown(),
            'snapshot_at' => AppTime::now(),
        ];
    }

    public function saveMarketSnapshot(array $row): void
    {
        $this->marketSnapshots[] = $row;
    }

    public function saveStrategyConfiguration(string $slug, bool $enabled, array $config = []): void
    {
        $this->strategyConfigs[$slug] = ['enabled' => $enabled, 'config' => $config];
    }

    /** @return list<Trade> */
    public function trades(): array
    {
        return $this->trades;
    }

    /** @return list<Fill> */
    public function fills(): array
    {
        return $this->fills;
    }

    /** @return list<array<string, mixed>> */
    public function riskEvents(): array
    {
        return $this->riskEvents;
    }

    /** @return list<array<string, mixed>> */
    public function fundingPayments(): array
    {
        return $this->funding;
    }
}
