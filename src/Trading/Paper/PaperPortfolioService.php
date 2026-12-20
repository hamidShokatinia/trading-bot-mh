<?php

declare(strict_types=1);

namespace TradingBot\Trading\Paper;

use TradingBot\Repository\PaperLedgerRepositoryInterface;
use TradingBot\Support\AppTime;
use TradingBot\Support\Config;
use TradingBot\Trading\Fill;
use TradingBot\Trading\Order;
use TradingBot\Trading\Portfolio;
use TradingBot\Trading\Trade;

/**
 * Maintains paper cash/equity and records trades with full audit fields.
 */
final class PaperPortfolioService
{
    public function __construct(
        private readonly PaperLedgerRepositoryInterface $ledger,
        private readonly Config $config,
    ) {
    }

    public function current(string $mode = 'paper'): Portfolio
    {
        $mode = $this->normalizeMode($mode);
        $portfolio = $this->ledger->getPortfolio($mode);
        if ($portfolio->equity <= 0.0 && $portfolio->cash <= 0.0) {
            $initial = (float) $this->config->get(
                'trading.paper.initial_balance',
                $this->config->get('trading.paper_initial_balance', $this->config->get('trading.initial_balance', 1000.0))
            );
            if ($initial <= 0.0) {
                $initial = 1000.0;
            }
            $currency = (string) $this->config->get('trading.paper_currency', 'USDT');
            $portfolio = new Portfolio(
                cash: $initial,
                equity: $initial,
                peakEquity: $initial,
                startingDayEquity: $initial,
                currency: $currency,
                mode: $mode,
                updatedAt: AppTime::now(),
            );
            $this->ledger->savePortfolio($portfolio);
        }

        return $portfolio;
    }

    public function applyFill(Order $order, Fill $fill): Portfolio
    {
        $mode = $this->normalizeMode($order->mode);
        $portfolio = $this->current($mode);
        $feeAbs = abs($fill->fee);
        $slippage = abs($fill->slippage);
        $notional = $fill->fillPrice * $fill->quantity;
        $leverage = max(1, $order->leverage);
        $margin = $notional / $leverage;

        // Margin reserved + fees + slippage deducted from cash on open-like fills.
        $cash = $portfolio->cash - $margin - $feeAbs - $slippage;
        $symbol = strtoupper($order->symbol);
        $strategy = (string) ($order->strategy ?? 'unknown');
        $symbolExposure = $portfolio->symbolExposure;
        $strategyExposure = $portfolio->strategyExposure;
        $symbolExposure[$symbol] = ($symbolExposure[$symbol] ?? 0.0) + $notional;
        $strategyExposure[$strategy] = ($strategyExposure[$strategy] ?? 0.0) + $notional;
        $totalExposure = $portfolio->totalExposure + $notional;
        $equity = $cash + $portfolio->unrealizedPnl + $margin;
        $peak = max($portfolio->peakEquity, $equity);

        $updated = $portfolio->with([
            'cash' => $cash,
            'equity' => $equity,
            'peakEquity' => $peak,
            'totalExposure' => $totalExposure,
            'symbolExposure' => $symbolExposure,
            'strategyExposure' => $strategyExposure,
            'openTrades' => $portfolio->openTrades + ($order->status === Order::STATUS_FILLED ? 1 : 0),
            'updatedAt' => AppTime::now(),
        ]);
        $this->ledger->savePortfolio($updated);
        $this->ledger->saveEquitySnapshot($updated);

        return $updated;
    }

    /**
     * Close / realize PnL for a paper trade with full audit trail.
     */
    public function recordClosedTrade(
        string $strategy,
        string $symbol,
        string $side,
        float $quantity,
        float $requestedPrice,
        float $fillPrice,
        float $fees,
        float $slippage,
        float $funding,
        float $grossPnl,
        ?string $orderId = null,
        ?int $positionId = null,
        string $mode = 'paper',
    ): Trade {
        $mode = $this->normalizeMode($mode);
        $netPnl = $grossPnl + (-abs($fees)) + (-abs($slippage)) + $funding;
        $now = AppTime::now();
        $trade = new Trade(
            id: 'tr_' . bin2hex(random_bytes(8)),
            strategy: $strategy,
            symbol: strtoupper($symbol),
            side: $side,
            quantity: $quantity,
            requestedPrice: $requestedPrice,
            fillPrice: $fillPrice,
            fees: -abs($fees),
            slippage: -abs($slippage),
            funding: $funding,
            grossPnl: $grossPnl,
            netPnl: $netPnl,
            openedAt: $now,
            closedAt: $now,
            orderId: $orderId,
            positionId: $positionId,
            mode: $mode,
        );
        $this->ledger->saveTrade($trade);

        $portfolio = $this->current($mode);
        $equity = $portfolio->equity + $netPnl;
        $cash = $portfolio->cash + $netPnl;
        $peak = max($portfolio->peakEquity, $equity);
        $updated = $portfolio->with([
            'cash' => $cash,
            'equity' => $equity,
            'peakEquity' => $peak,
            'realizedPnlToday' => $portfolio->realizedPnlToday + $netPnl,
            'openTrades' => max(0, $portfolio->openTrades - 1),
            'updatedAt' => $now,
        ]);
        $this->ledger->savePortfolio($updated);
        $this->ledger->saveEquitySnapshot($updated);

        return $trade;
    }

    public function applyFunding(float $payment, string $symbol, ?int $positionId, ?string $strategy, float $rate, float $mark, float $qty, string $mode = 'paper'): Portfolio
    {
        $mode = $this->normalizeMode($mode);
        $this->ledger->saveFundingPayment([
            'symbol' => strtoupper($symbol),
            'position_id' => $positionId,
            'strategy' => $strategy,
            'funding_rate' => $rate,
            'mark_price' => $mark,
            'quantity' => $qty,
            'payment' => $payment,
            'mode' => $mode,
            'settled_at' => AppTime::now(),
        ]);

        $portfolio = $this->current($mode);
        $equity = $portfolio->equity + $payment;
        $cash = $portfolio->cash + $payment;
        $peak = max($portfolio->peakEquity, $equity);
        $updated = $portfolio->with([
            'cash' => $cash,
            'equity' => $equity,
            'peakEquity' => $peak,
            'realizedPnlToday' => $portfolio->realizedPnlToday + $payment,
            'updatedAt' => AppTime::now(),
        ]);
        $this->ledger->savePortfolio($updated);

        return $updated;
    }

    private function normalizeMode(string $mode): string
    {
        return 'paper';
    }
}
