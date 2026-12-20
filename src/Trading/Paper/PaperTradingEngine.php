<?php

declare(strict_types=1);

namespace TradingBot\Trading\Paper;

use TradingBot\Data\MarketDataProvider;
use TradingBot\Repository\PaperLedgerRepositoryInterface;
use TradingBot\Repository\PositionRepositoryInterface;
use TradingBot\Support\AppTime;
use TradingBot\Support\Config;
use TradingBot\Support\Logger;
use TradingBot\Trading\Execution\PaperOrderExecutor;
use TradingBot\Trading\KillSwitch;
use TradingBot\Trading\Order;
use TradingBot\Trading\OrderManager;
use TradingBot\Trading\Portfolio;
use TradingBot\Trading\Position;
use TradingBot\Trading\TradingModeResolver;

/**
 * Paper trading loop helpers: mark-to-market, resting fills, funding, TP/SL.
 */
final class PaperTradingEngine
{
    public function __construct(
        private readonly Config $config,
        private readonly OrderManager $orders,
        private readonly PaperOrderExecutor $paperExecutor,
        private readonly PaperPortfolioService $portfolio,
        private readonly PaperLedgerRepositoryInterface $ledger,
        private readonly PositionRepositoryInterface $positions,
        private readonly MarketDataProvider $market,
        private readonly TradingModeResolver $modeResolver,
        private readonly KillSwitch $killSwitch,
        private readonly Logger $logger,
        private readonly PaperFillSimulator $simulator,
    ) {
    }

    public function portfolio(): Portfolio
    {
        return $this->portfolio->current();
    }

    public function isRunning(): bool
    {
        return $this->modeResolver->canExecutePaper();
    }

    /**
     * Apply funding to open paper positions: payment = -qty * mark * rate for longs.
     *
     * @param array<string, float> $rates symbol => funding rate
     */
    public function settleFunding(array $rates, ?float $markOverride = null): int
    {
        if (!$this->modeResolver->canExecutePaper()) {
            return 0;
        }

        $count = 0;
        foreach ($this->positions->open() as $position) {
            if ($position->isExchangeLive()) {
                continue;
            }
            $symbol = strtoupper($position->symbol);
            if (!isset($rates[$symbol])) {
                continue;
            }
            $rate = (float) $rates[$symbol];
            $mark = $markOverride;
            if ($mark === null || $mark <= 0.0) {
                try {
                    $mark = $this->market->getTicker($symbol)->price;
                } catch (\Throwable) {
                    $mark = $position->currentPrice;
                }
            }
            $qty = (float) ($position->quantity ?? 0.0);
            if ($qty <= 0.0 || $mark <= 0.0) {
                continue;
            }

            // Longs pay when rate > 0; shorts receive.
            $signedQty = strtoupper($position->side) === 'SHORT' ? -$qty : $qty;
            $payment = -$signedQty * $mark * $rate;
            $this->portfolio->applyFunding(
                $payment,
                $symbol,
                $position->id,
                $position->strategySlug,
                $rate,
                $mark,
                $qty
            );
            $this->logger->event('Funding payment applied', [
                'symbol' => $symbol,
                'position_id' => $position->id,
                'rate' => $rate,
                'mark' => $mark,
                'quantity' => $qty,
                'payment' => $payment,
                'mode' => 'paper',
            ]);
            $count++;
        }

        return $count;
    }

    /**
     * Try fill resting paper limits and check TP/SL on open paper positions.
     *
     * @return array{fills: int, tp_sl: int}
     */
    public function markToMarket(): array
    {
        if (!$this->modeResolver->canExecutePaper()) {
            return ['fills' => 0, 'tp_sl' => 0];
        }

        $fills = 0;
        foreach ($this->ledger->openOrders() as $order) {
            $mark = $this->safeMark($order->symbol);
            if ($mark <= 0.0) {
                continue;
            }
            $updated = $this->paperExecutor->tryFillResting($order, $mark);
            if ($updated->status !== $order->status || ($updated->filledQuantity ?? 0) > ($order->filledQuantity ?? 0)) {
                $this->ledger->saveOrder($updated);
                foreach ($updated->metadata['fills'] ?? [] as $fill) {
                    if ($fill instanceof \TradingBot\Trading\Fill) {
                        $this->ledger->saveFill($fill, $updated->id);
                        $this->portfolio->applyFill($updated, $fill);
                        $fills++;
                    }
                }
            }
        }

        $tpSl = 0;
        foreach ($this->positions->open() as $position) {
            if ($position->isExchangeLive()) {
                continue;
            }
            if ($this->maybeHitTpSl($position)) {
                $tpSl++;
            }
        }

        $this->ledger->saveEquitySnapshot($this->portfolio->current());

        return ['fills' => $fills, 'tp_sl' => $tpSl];
    }

    private function maybeHitTpSl(Position $position): bool
    {
        $mark = $this->safeMark($position->symbol);
        if ($mark <= 0.0) {
            return false;
        }

        $side = strtoupper($position->side);
        $hitTp = $side === 'LONG'
            ? $mark >= $position->takeProfit
            : $mark <= $position->takeProfit;
        $hitSl = $side === 'LONG'
            ? $mark <= $position->stopLoss
            : $mark >= $position->stopLoss;

        if (!$hitTp && !$hitSl) {
            return false;
        }

        $exit = $hitSl ? $position->stopLoss : $position->takeProfit;
        $status = $hitSl ? Position::SL_HIT : Position::TP_HIT;
        $qty = (float) ($position->quantity ?? 0.0);
        $costs = $this->simulator->costModel();
        $gross = $costs->realizedPnlUsdt($side, $position->entryPrice, $exit, max($qty, 0.0));
        $openNotional = $position->entryPrice * max($qty, 0.0);
        $openFee = $position->openFee !== null
            ? abs((float) $position->openFee)
            : abs($costs->openFeeUsdt($openNotional));
        $closeNotional = $exit * max($qty, 0.0);
        $closeFee = abs($costs->closeFeeUsdt($closeNotional));
        $rawFunding = (float) ($position->fundingFee ?? 0.0);
        $funding = $rawFunding > 0.0 ? -$rawFunding : $rawFunding;
        $slippageBps = (float) $this->config->get('trading.paper_slippage_bps', 2.0);
        $slippage = abs($exit * ($slippageBps / 10000.0) * max($qty, 0.0));

        $net = $gross - $openFee - $closeFee + $funding - $slippage;
        $breakEvenPrice = $costs->breakEvenPrice($side, $position->entryPrice, max($qty, 0.0), -$openFee, $funding);
        $margin = $position->isolatedMarginUsdt(max($qty * $position->entryPrice / max(1, $position->leverage), 1.0));
        $pnlPercent = $position->entryPrice > 0
            ? (($exit - $position->entryPrice) / $position->entryPrice) * 100 * (strtoupper($position->side) === 'SHORT' ? -1 : 1)
            : 0.0;
        $leveraged = $margin > 0 ? ($net / $margin) * 100 : $pnlPercent * $position->leverage;
        $result = $net > 0 ? 'WIN' : ($net < 0 ? 'LOSS' : 'BREAKEVEN');

        $this->portfolio->recordClosedTrade(
            strategy: (string) ($position->strategySlug ?? 'unknown'),
            symbol: $position->symbol,
            side: $position->side,
            quantity: max($qty, 0.0),
            requestedPrice: $exit,
            fillPrice: $exit,
            fees: $openFee + $closeFee,
            slippage: $slippage,
            funding: $funding,
            grossPnl: $gross,
            positionId: $position->id,
        );

        $this->positions->close(
            $position->id,
            $status,
            $exit,
            $pnlPercent,
            $leveraged,
            $result,
            AppTime::now(),
            [
                'realized_pnl_usdt' => $gross,
                'open_fee' => -abs($openFee),
                'close_fee' => -abs($closeFee),
                'funding_fee' => $funding,
                'position_pnl_usdt' => $net,
            ]
        );

        $this->logger->event('Paper TP/SL hit', [
            'position_id' => $position->id,
            'symbol' => $position->symbol,
            'status' => $status,
            'exit' => $exit,
            'gross_pnl' => $gross,
            'open_fee' => -abs($openFee),
            'close_fee' => -abs($closeFee),
            'funding_fee' => $funding,
            'break_even_price' => $breakEvenPrice,
            'net_pnl' => $net,
            'mode' => 'paper',
        ]);

        return true;
    }

    private function safeMark(string $symbol): float
    {
        try {
            return $this->market->getTicker($symbol)->price;
        } catch (\Throwable) {
            return 0.0;
        }
    }

    public function statusSummary(): array
    {
        $p = $this->portfolio->current();

        return array_merge($this->modeResolver->status(), [
            'kill_switch_path' => $this->killSwitch->path(),
            'cash' => $p->cash,
            'equity' => $p->equity,
            'peak_equity' => $p->peakEquity,
            'drawdown' => $p->drawdown(),
            'daily_loss_fraction' => $p->dailyLossFraction(),
            'open_trades' => $p->openTrades,
            'total_exposure' => $p->totalExposure,
            'currency' => $p->currency,
        ]);
    }
}
