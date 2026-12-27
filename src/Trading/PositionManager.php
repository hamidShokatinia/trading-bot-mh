<?php

declare(strict_types=1);

namespace TradingBot\Trading;

use TradingBot\Data\Candle;
use TradingBot\Exchange\ToobitSymbol;
use TradingBot\Repository\PositionRepositoryInterface;
use TradingBot\Repository\PositionUpdateRepositoryInterface;
use TradingBot\Exchange\ToobitTradingStop;
use TradingBot\Risk\ProfitLockStop;
use TradingBot\Strategies\Martingale\MartingaleCycleRepositoryInterface;
use TradingBot\Support\AppTime;
use TradingBot\Support\Config;
use RuntimeException;

final class PositionManager
{
    private readonly ProfitLockStop $profitLock;

    public function __construct(
        private readonly PositionRepositoryInterface $positions,
        private readonly PositionUpdateRepositoryInterface $updates,
        private readonly PnLCalculator $pnl,
        private readonly OhlcResolver $ohlc,
        private readonly Config $config,
        private readonly ?LiveExecutor $live = null,
        ?ProfitLockStop $profitLock = null,
        private readonly ?MartingaleCycleRepositoryInterface $martingaleCycles = null,
    ) {
        $this->profitLock = $profitLock ?? new ProfitLockStop($config, $pnl);
    }

    public function applyCandles(Position $position, array $candles, ?float $lastPrice = null, bool $persistUpdate = true): Position
    {
        if (!$position->isOpen()) {
            return $position;
        }

        $openedMs = AppTime::toUnix($position->openedAt) * 1000;
        $mode = $this->ohlcModeFor($position);

        foreach ($candles as $candle) {
            if (!$candle instanceof Candle) {
                continue;
            }

            $openMs = $candle->openTime > 0 ? $candle->openTime : $candle->closeTime;

            if ($openMs < $openedMs) {
                continue;
            }

            $extreme = $this->profitLock->extremePrice($position->side, $candle);
            $position = $this->applyProfitLock($position, $extreme);

            $slArmed = $this->isStopLossArmed($position);
            if ($slArmed) {
                $hit = $this->ohlc->resolveCandle($position->side, $position->stopLoss, $position->takeProfit, $candle, $mode);
            } else {
                // Martingale safety orders not yet exhausted: evaluate TP only, never SL.
                $tpHit = $position->takeProfit > 0.0 && (strtoupper($position->side) === 'SHORT'
                    ? ($candle->low <= $position->takeProfit)
                    : ($candle->high >= $position->takeProfit));
                $hit = $tpHit ? Position::TP_HIT : null;
            }

            if ($hit === OhlcResolver::AMBIGUOUS || $hit === null) {
                continue;
            }

            if ($this->holdsMirroredPaperUntilLiveClose($position)) {
                continue;
            }

            $priceChange = $this->pnl->priceChangePercent($position->side, $position->entryPrice, $candle->close);
            $leveraged = $this->pnl->leveragedPercent($position->side, $position->entryPrice, $candle->close, $position->leverage);
            $this->positions->updatePrice($position->id, $candle->close, $priceChange, $leveraged);
            $fresh = $this->positions->find($position->id) ?? $position;

            if ($this->live !== null && $this->live->shouldManageExchange($fresh)) {
                $fresh = $this->syncExchangeState($fresh);
                if (!$fresh->isOpen()) {
                    return $fresh;
                }

                $confirmPrice = $lastPrice !== null && $lastPrice > 0.0 ? $lastPrice : $candle->close;
                $stillHit = $this->marketExitHit(
                    $fresh->side,
                    $confirmPrice,
                    (float) $fresh->stopLoss,
                    (float) $fresh->takeProfit,
                    $this->isStopLossArmed($fresh)
                );
                if ($stillHit === null) {
                    // Wick touched TP/SL, but price reversed and the exchange position is still open.
                    $position = $fresh;
                    continue;
                }

                return $this->close($fresh, $stillHit, $confirmPrice);
            }

            return $this->close($fresh, $hit, $candle->close);
        }

        if ($lastPrice !== null) {
            return $this->applyPrice($position, $lastPrice, $persistUpdate);
        }

        return $position;
    }

    public function applyPrice(
        Position $position,
        float $price,
        bool $persistUpdate = true,
        bool $persistPrice = true
    ): Position {
        if (!$position->isOpen()) {
            return $position;
        }

        $price = (float) $price;
        $side = strtoupper(trim($position->side));

        $priceChange = $this->pnl->priceChangePercent($side, $position->entryPrice, $price);
        $leveraged = $this->pnl->leveragedPercent($side, $position->entryPrice, $price, $position->leverage);

        $nextStop = $this->profitLock->nextStopLoss(
            $side,
            $position->entryPrice,
            (float) $position->stopLoss,
            $price,
            $position->leverage,
            (float) $position->takeProfit,
            $this->profitLockOverridesFor($position)
        );
        $slArmed = $this->isStopLossArmed($position);
        $effectiveStop = $nextStop ?? (float) $position->stopLoss;
        $pendingHit = $this->marketExitHit($side, $price, $effectiveStop, (float) $position->takeProfit, $slArmed);
        $needsWrite = $persistPrice || $nextStop !== null || $pendingHit !== null;

        if (!$needsWrite) {
            return $position->with([
                'currentPrice' => $price,
                'pnlPercent' => $priceChange,
                'leveragedPnlPercent' => $leveraged,
            ]);
        }

        $this->positions->updatePrice($position->id, $price, $priceChange, $leveraged);
        $fresh = $this->positions->find($position->id) ?? $position->with([
            'currentPrice' => $price,
            'pnlPercent' => $priceChange,
            'leveragedPnlPercent' => $leveraged,
        ]);
        $fresh = $this->applyProfitLock($fresh, $price);

        if ($persistUpdate) {
            $this->updates->create([
                'position_id' => $fresh->id,
                'price' => $price,
                'price_change_percent' => $priceChange,
                'leveraged_pnl_percent' => $leveraged,
            ]);
        }

        $hit = $this->marketExitHit(
            $side,
            $price,
            (float) $fresh->stopLoss,
            (float) $fresh->takeProfit,
            $this->isStopLossArmed($fresh)
        );

        if ($hit === null) {
            return $fresh;
        }

        if ($this->holdsMirroredPaperUntilLiveClose($fresh)) {
            return $fresh;
        }

        return $this->close($fresh, $hit, $price);
    }

    public function syncExchangeState(Position $position, ?ExchangePosition $presetExchangePosition = null): Position
    {
        if (!$position->isOpen() || $this->live === null || !$this->live->shouldManageExchange($position)) {
            return $position;
        }

        $exchangePosition = $presetExchangePosition !== null
            ? $this->live->normalizeExchangePosition($presetExchangePosition, $position)
            : $this->live->exchangePosition($position->symbol, $position->side, $position);
        if ($exchangePosition === null) {
            return $position;
        }

        if ($exchangePosition->quantity <= 0) {
            $settlement = $this->live->settle($position, $position->currentPrice);
            $exit = $settlement?->closePrice ?? $position->currentPrice;
            $status = $this->liveGoneStatus(
                $position->side,
                (float) $exit,
                (float) $position->stopLoss,
                (float) $position->takeProfit,
                $settlement
            );

            if ($settlement === null && in_array($status, [Position::SL_HIT, Position::TP_HIT], true)) {
                $exit = $this->ohlc->exitPrice($status, $position->stopLoss, $position->takeProfit);
            }

            return $this->close($position, $status, $exit, $settlement, true);
        }

        $expectedQty = $this->expectedQuantity($position);
        $isPartial = $expectedQty > 0
            && $exchangePosition->quantity < ($expectedQty * 0.99);

        $qtyDiff = abs($exchangePosition->quantity - (float) ($position->quantity ?? 0)) / max($expectedQty, $exchangePosition->quantity, 1e-12);
        $entryDiff = $exchangePosition->entryPrice > 0.0 && $position->entryPrice > 0.0
            ? abs($exchangePosition->entryPrice - $position->entryPrice) / $position->entryPrice
            : ($exchangePosition->entryPrice > 0.0 ? 1.0 : 0.0);
        $levDiff = $exchangePosition->leverage > 0 && $exchangePosition->leverage !== $position->leverage;
        $exMargin = isset($exchangePosition->metadata['margin']) && is_numeric($exchangePosition->metadata['margin'])
            ? (float) $exchangePosition->metadata['margin']
            : null;
        $marginDiff = $exMargin !== null && $exMargin > 0.0
            && abs($exMargin - (float) ($position->marginUsed ?? 0.0)) / max($exMargin, (float) ($position->marginUsed ?? 0.0), 1e-12) > 0.005;

        if ($isPartial || $qtyDiff > 0.001 || $entryDiff > 0.0001 || $levDiff || $marginDiff) {
            $syncEntry = $exchangePosition->entryPrice > 0.0 ? $exchangePosition->entryPrice : $position->entryPrice;
            $syncLev = $exchangePosition->leverage > 0 ? $exchangePosition->leverage : $position->leverage;
            $syncMargin = ($exMargin !== null && $exMargin > 0.0)
                ? $exMargin
                : (($syncEntry > 0.0 && $syncLev > 0) ? ($exchangePosition->quantity * $syncEntry) / $syncLev : $position->marginUsed);
            $this->positions->updateExchangeSync(
                $position->id,
                $syncEntry,
                $exchangePosition->quantity,
                $syncLev,
                $syncMargin
            );
            $position = $this->positions->find($position->id) ?? $position->with([
                'entryPrice' => $syncEntry,
                'quantity' => $exchangePosition->quantity,
                'leverage' => $syncLev,
                'marginUsed' => $syncMargin,
            ]);

            if ($position->strategySlug === 'martingale' && $this->martingaleCycles !== null) {
                try {
                    $cycle = $this->martingaleCycles->findActiveByPositionId($position->id);
                    if ($cycle !== null) {
                        $this->martingaleCycles->update($cycle->id, [
                            'total_quantity' => $exchangePosition->quantity,
                            'weighted_avg_price' => $syncEntry,
                            'allocated_margin' => $syncMargin ?? $cycle->allocatedMargin,
                        ]);
                    }
                } catch (\Throwable) {
                }
            }
        }

        if ($isPartial && $this->shouldClosePartialRemainder($position, $exchangePosition)) {
            return $this->close($position, Position::SL_HIT, $position->currentPrice);
        }

        return $position;
    }

    /**
     * Reconcile all DB open live positions against Toobit's currently open futures positions:
     * - Closes DB live positions that are flat on Toobit
     * - Syncs quantity, entry price, leverage, and margin for matching open positions
     * - Imports untracked open Toobit positions missing from the DB
     *
     * @return array{ok: bool, synced: int, closed: int, imported: int}
     */
    public function reconcileLivePositions(int $defaultStrategyId = 1, string $defaultStrategySlug = 'martingale'): array
    {
        if ($this->live === null || !$this->live->isLive()) {
            return ['ok' => false, 'synced' => 0, 'closed' => 0, 'imported' => 0];
        }

        $exchangePositions = $this->live->allExchangePositions();
        if ($exchangePositions === null) {
            return ['ok' => false, 'synced' => 0, 'closed' => 0, 'imported' => 0];
        }

        $byKey = [];
        foreach ($exchangePositions as $exPos) {
            if ($exPos->quantity <= 0.0) {
                continue;
            }
            $key = strtoupper($exPos->symbol) . '|' . strtoupper($exPos->side);
            $byKey[$key] = $exPos;
        }

        $synced = 0;
        $closed = 0;
        $imported = 0;
        $matched = [];

        foreach ($this->positions->open() as $pos) {
            if (!$pos->isExchangeLive()) {
                continue;
            }

            $key = strtoupper($pos->symbol) . '|' . strtoupper($pos->side);
            $exPos = $byKey[$key] ?? null;
            if ($exPos !== null) {
                $matched[$key] = true;
            }

            $updated = $this->syncExchangeState($pos, $exPos);
            if (!$updated->isOpen()) {
                $closed++;
            } else {
                $synced++;
            }
        }

        $importOffset = 0;
        foreach ($byKey as $key => $exPos) {
            if (isset($matched[$key])) {
                continue;
            }

            $entry = $exPos->entryPrice > 0.0 ? $exPos->entryPrice : 0.0;
            if ($entry <= 0.0 || $exPos->quantity <= 0.0) {
                continue;
            }

            $leverage = max(1, $exPos->leverage);
            $margin = isset($exPos->metadata['margin']) && is_numeric($exPos->metadata['margin']) && (float) $exPos->metadata['margin'] > 0.0
                ? (float) $exPos->metadata['margin']
                : (($entry * $exPos->quantity) / $leverage);
            $sl = isset($exPos->metadata['stop_loss']) && is_numeric($exPos->metadata['stop_loss'])
                ? (float) $exPos->metadata['stop_loss']
                : 0.0;
            $tp = isset($exPos->metadata['take_profit']) && is_numeric($exPos->metadata['take_profit'])
                ? (float) $exPos->metadata['take_profit']
                : 0.0;
            $openFee = -abs(ToobitFuturesCostModel::standard()->openFeeUsdt($entry * $exPos->quantity));
            $marginType = strtoupper(trim((string) ($exPos->metadata['margin_type'] ?? 'ISOLATED')));
            if ($marginType === '') {
                $marginType = 'ISOLATED';
            }

            try {
                $this->positions->create([
                    'symbol' => strtoupper($exPos->symbol),
                    'side' => strtoupper($exPos->side),
                    'timeframe' => '5m',
                    'strategy_id' => max(1, $defaultStrategyId),
                    'strategy_slug' => $defaultStrategySlug,
                    'confidence' => 100,
                    'risk_reward' => 0.0,
                    'leverage' => $leverage,
                    'reasons' => ['Synced from Toobit open futures position'],
                    'candle_open_time' => (int) (microtime(true) * 1000) + ($importOffset++),
                    'entry_price' => $entry,
                    'stop_loss' => $sl,
                    'take_profit' => $tp,
                    'current_price' => $entry,
                    'status' => Position::OPEN,
                    'quantity' => $exPos->quantity,
                    'position_size' => $margin,
                    'open_fee' => $openFee,
                    'exchange_order_id' => 'sync_' . strtolower($exPos->symbol) . '_' . strtolower($exPos->side) . '_' . time(),
                    'exchange_symbol' => (string) ($exPos->metadata['exchange_symbol'] ?? ToobitSymbol::toFutures($exPos->symbol)),
                    'margin_mode' => $marginType,
                    'experiment_key' => 'live:exchange_sync',
                ]);
                $imported++;
            } catch (\Throwable) {
            }
        }

        return [
            'ok' => true,
            'synced' => $synced,
            'closed' => $closed,
            'imported' => $imported,
        ];
    }

    public function marketExitHit(
        string $side,
        float $price,
        float $stopLoss,
        float $takeProfit,
        bool $allowStopLoss = true
    ): ?string {
        $side = strtoupper(trim($side));
        $hasSl = $stopLoss > 0.0;
        $hasTp = $takeProfit > 0.0;

        if ($side === 'LONG') {
            if ($allowStopLoss && $hasSl && $price <= $stopLoss) {
                return Position::SL_HIT;
            }

            if ($hasTp && $price >= $takeProfit) {
                return Position::TP_HIT;
            }

            return null;
        }

        if ($side === 'SHORT') {
            if ($allowStopLoss && $hasSl && $price >= $stopLoss) {
                return Position::SL_HIT;
            }

            if ($hasTp && $price <= $takeProfit) {
                return Position::TP_HIT;
            }

            return null;
        }

        return null;
    }

    public function inferExitStatus(string $side, float $exitPrice, float $stopLoss, float $takeProfit): string
    {
        $hit = $this->marketExitHit($side, $exitPrice, $stopLoss, $takeProfit);
        if ($hit !== null) {
            return $hit;
        }

        $distSl = abs($exitPrice - $stopLoss);
        $distTp = abs($exitPrice - $takeProfit);

        if ($distTp < $distSl) {
            return Position::TP_HIT;
        }

        if ($distSl < $distTp) {
            return Position::SL_HIT;
        }

        return Position::CLOSED;
    }

    public function liveGoneStatus(
        string $side,
        float $exitPrice,
        float $stopLoss,
        float $takeProfit,
        ?TradeSettlement $settlement = null
    ): string {
        $hit = $this->marketExitHit($side, $exitPrice, $stopLoss, $takeProfit);
        if ($hit !== null) {
            return $hit;
        }

        if ($settlement !== null) {
            if ($settlement->positionPnlUsdt < -1e-4) {
                return Position::SL_HIT;
            }
            if ($settlement->positionPnlUsdt > 1e-4) {
                return Position::TP_HIT;
            }
        }

        return $this->inferExitStatus($side, $exitPrice, $stopLoss, $takeProfit);
    }

    public function close(
        Position $position,
        string $status,
        ?float $marketPrice = null,
        ?TradeSettlement $presetSettlement = null,
        bool $alreadyFlatOnExchange = false
    ): Position {
        if (!$position->isOpen()) {
            return $position;
        }

        $theoreticalExit = $this->ohlc->exitPrice($status, $position->stopLoss, $position->takeProfit);
        $manageLive = $this->live !== null && $this->live->shouldManageExchange($position);
        $useMarket = $marketPrice !== null && $marketPrice > 0 && (
            $manageLive
            || $this->settlesMirroredPaperAtProvidedExit($position)
            || !in_array($status, [Position::TP_HIT, Position::SL_HIT], true)
        );
        $exit = $useMarket ? $marketPrice : $theoreticalExit;
        $fallbackMargin = (float) $this->config->get('trading.position_size', 100.0);
        $margin = $position->isolatedMarginUsdt($fallbackMargin);
        $settlement = $presetSettlement;
        $alreadyFlat = $alreadyFlatOnExchange || $presetSettlement !== null || $status === Position::CLOSED_BY_USER;

        if ($manageLive && !$alreadyFlat) {
            $order = $this->live->close($position);
            if ($order === null) {
                $exchangePos = $this->live->exchangePosition($position->symbol, $position->side, $position);
                if ($exchangePos === null) {
                    throw new RuntimeException('Live close order failed and Toobit position status could not be verified for #' . $position->id);
                }
                if ($exchangePos->quantity > 0.0) {
                    throw new RuntimeException(sprintf(
                        'Live close order failed on Toobit; position #%d (%s %s) is still open on exchange (qty=%s).',
                        $position->id,
                        $position->symbol,
                        $position->side,
                        (string) $exchangePos->quantity
                    ));
                }
                $alreadyFlat = true;
            } else {
                if ($order->price !== null && $order->price > 0) {
                    $exit = (float) $order->price;
                }
                if ($order->filledQuantity !== null && $order->filledQuantity > 0) {
                    $position = $position->with(['quantity' => (float) $order->filledQuantity]);
                }
            }

            $settlement = $this->live->settle($position, $exit) ?? $settlement;
        } elseif ($manageLive && $settlement === null) {
            $settlement = $this->live->settle($position, $exit);
        }

        if ($settlement === null) {
            $settlement = $this->pnl->settlementFromPrices(
                $position->side,
                $position->entryPrice,
                $exit,
                (float) ($position->quantity ?? 0),
                $position->leverage,
                $margin,
                (float) ($position->fundingFee ?? 0.0),
                $position->openFee
            );
        }

        $raw = $settlement->raw;
        $exchangeMargin = (float) ($raw['isolatedMargin'] ?? $raw['positionMargin'] ?? $raw['margin'] ?? 0);
        if ($exchangeMargin > 0) {
            $margin = $exchangeMargin;
        }

        $exit = $settlement->closePrice > 0 ? $settlement->closePrice : $exit;
        $priceChange = $this->pnl->priceChangePercent($position->side, $position->entryPrice, $exit);
        $leveraged = $this->pnl->leveragedFromSettlement($settlement, $margin);
        $result = $settlement->positionPnlUsdt > 0 ? 'WIN' : ($settlement->positionPnlUsdt < 0 ? 'LOSS' : 'BREAKEVEN');
        $closedAt = AppTime::now();

        $closed = $this->positions->close(
            $position->id,
            $status,
            $exit,
            $priceChange,
            $leveraged,
            $result,
            $closedAt,
            [
                'open_fee' => $settlement->openFee,
                'close_fee' => $settlement->closeFee,
                'funding_fee' => $settlement->fundingFee,
                'realized_pnl_usdt' => $settlement->realizedPnlUsdt,
                'position_pnl_usdt' => $settlement->positionPnlUsdt,
                'quantity' => $settlement->quantity,
                'position_size' => $margin,
            ]
        );

        if ($closed->isOpen()) {
            throw new RuntimeException('Position close did not persist for #' . $position->id);
        }

        return $closed;
    }

    public function applyProfitLock(Position $position, float $markPrice): Position
    {
        if (!$position->isOpen() || $position->strategySlug === 'martingale') {
            return $position;
        }

        $next = $this->profitLock->nextStopLoss(
            $position->side,
            $position->entryPrice,
            (float) $position->stopLoss,
            $markPrice,
            $position->leverage,
            (float) $position->takeProfit,
            $this->profitLockOverridesFor($position)
        );

        if ($next === null) {
            return $position;
        }

        $this->positions->updateStopLoss($position->id, $next);
        if ($this->live !== null && $this->live->shouldManageExchange($position)) {
            $withSl = $position->with(['stopLoss' => $next]);
            if (!$this->live->updateTradingStop($withSl, $markPrice)
                && ToobitTradingStop::isBreached($position->side, $next, $markPrice)
            ) {
                $fresh = $this->positions->find($position->id) ?? $withSl;

                return $this->close($fresh, Position::SL_HIT, $markPrice);
            }
        }

        return $this->positions->find($position->id) ?? $position->with(['stopLoss' => $next]);
    }

    public function holdsMirroredPaperUntilLiveClose(Position $position): bool
    {
        if ($position->isExchangeLive() || $position->strategySlug !== 'martingale' || $this->martingaleCycles === null) {
            return false;
        }

        $cycle = $this->martingaleCycles->findActiveByPositionId($position->id);
        if ($cycle === null) {
            return false;
        }

        $liveCycleId = trim((string) ($cycle->contextData['mirrored_from_live_cycle_id'] ?? ''));
        if ($liveCycleId === '') {
            return false;
        }

        $liveCycle = $this->martingaleCycles->findByCycleId($liveCycleId);

        return $liveCycle !== null && $liveCycle->isActive();
    }

    /**
     * Mirrored paper must settle at the live fill, including TP/SL closes.
     * Independent paper keeps the resting take-profit / stop price.
     */
    private function settlesMirroredPaperAtProvidedExit(Position $position): bool
    {
        if ($position->isExchangeLive() || $position->strategySlug !== 'martingale' || $this->martingaleCycles === null) {
            return false;
        }

        $cycle = $this->martingaleCycles->findActiveByPositionId($position->id);
        if ($cycle === null) {
            return false;
        }

        return trim((string) ($cycle->contextData['mirrored_from_live_cycle_id'] ?? '')) !== '';
    }

    private function isStopLossArmed(Position $position): bool
    {
        if ($position->strategySlug !== 'martingale' || $this->martingaleCycles === null) {
            return true;
        }

        $cycle = $this->martingaleCycles->findActiveByPositionId($position->id);
        if ($cycle === null) {
            return true;
        }

        return $cycle->isExhausted();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function profitLockOverridesFor(Position $position): ?array
    {
        return null;
    }

    private function ohlcModeFor(Position $position): string
    {
        return (string) $this->config->get('trading.ohlc_mode', OhlcResolver::CONSERVATIVE);
    }

    private function expectedQuantity(Position $position): float
    {
        $qty = (float) ($position->quantity ?? 0);
        if ($qty > 0) {
            return $qty;
        }

        $margin = $position->marginUsed !== null && $position->marginUsed > 0
            ? (float) $position->marginUsed
            : (float) $this->config->get('trading.position_size', 100.0);
        if ($position->entryPrice <= 0 || $position->leverage <= 0 || $margin <= 0) {
            return 0.0;
        }

        return ($position->isolatedMarginUsdt($margin) * $position->leverage) / $position->entryPrice;
    }

    private function shouldClosePartialRemainder(Position $position, ExchangePosition $exchangePosition): bool
    {
        if (!(bool) $this->config->get(
            'trading.live.cut_loss_enabled',
            $this->config->get('trading.live_cut_loss_enabled', true)
        )) {
            return false;
        }

        $price = (float) $position->currentPrice;
        if ($price <= 0) {
            return false;
        }

        $pastStop = $this->marketExitHit(
            $position->side,
            $price,
            (float) $position->stopLoss,
            (float) $position->takeProfit,
            $this->isStopLossArmed($position)
        ) === Position::SL_HIT;

        if (!$pastStop) {
            return false;
        }

        $priceChange = $this->pnl->priceChangePercent($position->side, $position->entryPrice, $price);
        $unrealized = $exchangePosition->unrealizedPnl;
        $inLoss = $priceChange < 0 || ($unrealized !== null && $unrealized < 0);

        return $inLoss;
    }
}
