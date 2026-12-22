<?php

declare(strict_types=1);

namespace TradingBot\Strategies\Martingale;

use Throwable;
use TradingBot\Data\Candle;
use TradingBot\Data\MarketDataProvider;
use TradingBot\Exchange\SymbolTradingRules;
use TradingBot\Exchange\ToobitTradingStop;
use TradingBot\Indicators\IndicatorCalculator;
use TradingBot\Repository\PositionRepositoryInterface;
use TradingBot\Risk\PositionSizer;
use TradingBot\Risk\TradePlan;
use TradingBot\Strategies\MartingaleStrategy;
use TradingBot\Strategies\StrategyResult;
use TradingBot\Support\Config;
use TradingBot\Support\Format;
use TradingBot\Support\Logger;
use TradingBot\Trading\LiveExecutor;
use TradingBot\Trading\PaperTrader;
use TradingBot\Trading\PnLCalculator;
use TradingBot\Trading\Position;
use TradingBot\Trading\PositionManager;
use TradingBot\Trading\ToobitFuturesCostModel;
use TradingBot\Trading\TradingModeResolver;
use TradingBot\Trading\TradingProfile;

/**
 * Orchestrates the full Martingale DCA Finite State Machine:
 * - IDLE -> ACTIVE -> AVERAGING -> CLOSING -> COMPLETED
 * - Per-symbol lock, global concurrent cycle cap, and post-cycle cooldown
 * - Pre-flight lot-size inflation, cycle allocation, and available balance checks
 * - Closed-candle anti-wick safety order triggers with dynamic TP ratcheting
 * - Exhausted hard cycle SL evaluation (only after step N is filled)
 * - Strategy-level daily profit/loss caps and fee-covered harvest logic
 * - Threaded Telegram notifications.
 */
final class MartingaleCycleManager
{
    public function __construct(
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly MarketDataProvider $market,
        private readonly MartingaleCycleRepositoryInterface $cycles,
        private readonly PositionRepositoryInterface $positions,
        private readonly PaperTrader $paperTrader,
        private readonly PositionManager $positionManager,
        private readonly LiveExecutor $live,
        private readonly PnLCalculator $pnl,
        private readonly MartingaleNotifier $notifier,
        private readonly ?TradingModeResolver $modeResolver = null,
        private readonly IndicatorCalculator $indicators = new IndicatorCalculator(),
        private readonly PositionSizer $sizer = new PositionSizer(),
    ) {
    }

    /**
     * Scan all Martingale symbols for a book: manage active cycles (SOs, caps, TP/SL)
     * and evaluate new Base Order (Step 0) entries.
     *
     * @param array<string, list<Candle>> $prefetchedCandles Optional candles keyed by SYMBOL if same timeframe
     * @return array{scanned: int, safety_orders: int, opened: int, closed: int}
     */
    public function scanBook(
        TradingProfile $profile,
        int $strategyId,
        array $prefetchedCandles = [],
        ?string $prefetchedTimeframe = null,
        bool $mirrorOnly = false
    ): array {
        $cfg = MartingaleConfig::forBook($this->config, $profile->mode);
        if (!$cfg->enabled) {
            return ['scanned' => 0, 'safety_orders' => 0, 'opened' => 0, 'closed' => 0];
        }

        $this->reconcileOrphanedCycles($cfg->mode);

        $symbols = $cfg->symbols !== [] ? $cfg->symbols : $profile->symbols;
        $symbols = array_values(array_unique(array_filter(array_map(
            static fn ($s): string => strtoupper(trim((string) $s)),
            $symbols
        ), static fn (string $s): bool => $s !== '')));

        $blacklisted = array_map('strtoupper', (array) $this->config->get('trading.blacklisted_symbols', []));
        $limit = max(60, (int) $this->config->get('market.candle_limit', 300));

        $safetyOrders = 0;
        $opened = 0;
        $closed = 0;
        $scanned = 0;

        // 1. Evaluate active cycles first (safety orders, TP/SL on closed candles, harvest/loss caps)
        foreach ($this->cycles->listActive($cfg->mode) as $cycle) {
            try {
                $candles = ($prefetchedTimeframe === $cycle->timeframe() && isset($prefetchedCandles[$cycle->symbol]))
                    ? $prefetchedCandles[$cycle->symbol]
                    : $this->market->getCandles($cycle->symbol, $cycle->timeframe(), $limit);
                $res = $this->processActiveCycleWithCandles($cycle, $candles, $cfg);
                if ($res['safety_order']) {
                    $safetyOrders++;
                }
                if ($res['closed']) {
                    $closed++;
                }
            } catch (Throwable $exception) {
                $this->logger->exception('Martingale active cycle check failed', $exception, [
                    'cycle_id' => $cycle->cycleId,
                    'symbol' => $cycle->symbol,
                    'mode' => $cfg->mode,
                ]);
            }
        }

        // Check strategy-level harvest / loss cap close across open cycles
        $closed += $this->enforceStrategyDailyCaps($cfg);

        if ($mirrorOnly) {
            return [
                'scanned' => $scanned,
                'safety_orders' => $safetyOrders,
                'opened' => $opened,
                'closed' => $closed,
            ];
        }

        // 2. Scan symbols for new Base Order (Step 0) signals
        foreach ($symbols as $symbol) {
            if (in_array($symbol, $blacklisted, true)) {
                continue;
            }

            $scanned++;
            if ($this->canOpenBaseEntry($symbol, $cfg) !== null) {
                continue;
            }

            try {
                $candles = ($prefetchedTimeframe === $cfg->timeframe && isset($prefetchedCandles[$symbol]))
                    ? $prefetchedCandles[$symbol]
                    : $this->market->getCandles($symbol, $cfg->timeframe, $limit);

                $created = $this->evaluateBaseEntry($symbol, $candles, $strategyId, $cfg);
                if ($created !== null) {
                    $opened++;
                }
            } catch (Throwable $exception) {
                $this->logger->exception('Martingale base entry scan failed', $exception, [
                    'symbol' => $symbol,
                    'mode' => $cfg->mode,
                ]);
            }
        }

        return [
            'scanned' => $scanned,
            'safety_orders' => $safetyOrders,
            'opened' => $opened,
            'closed' => $closed,
        ];
    }

    /**
     * Evaluate Safety Orders and strategy caps for all active cycles (e.g., from PositionMonitor).
     *
     * @return array{safety_orders: int, closed: int}
     */
    public function processActiveCycles(?string $mode = null): array
    {
        $modes = $mode !== null ? [$mode] : ['live', 'paper'];
        $safetyOrders = 0;
        $closed = 0;
        $limit = max(60, (int) $this->config->get('market.candle_limit', 300));

        foreach ($modes as $bookMode) {
            $this->reconcileOrphanedCycles($bookMode);
            $cfg = MartingaleConfig::forBook($this->config, $bookMode);
            foreach ($this->cycles->listActive($bookMode) as $cycle) {
                try {
                    $candles = $this->market->getCandles($cycle->symbol, $cycle->timeframe(), $limit);
                    $res = $this->processActiveCycleWithCandles($cycle, $candles, $cfg);
                    if ($res['safety_order']) {
                        $safetyOrders++;
                    }
                    if ($res['closed']) {
                        $closed++;
                    }
                } catch (Throwable $exception) {
                    $this->logger->exception('Martingale cycle monitor check failed', $exception, [
                        'cycle_id' => $cycle->cycleId,
                        'symbol' => $cycle->symbol,
                    ]);
                }
            }

            $closed += $this->enforceStrategyDailyCaps($cfg);
        }

        return ['safety_orders' => $safetyOrders, 'closed' => $closed];
    }

    /**
     * Check whether a new Base Order (Step 0) is allowed for symbol & book.
     * Returns null when allowed, or a rejection reason string.
     */
    public function canOpenBaseEntry(string $symbol, MartingaleConfig $cfg, ?int $now = null): ?string
    {
        $symbol = strtoupper(trim($symbol));
        $now ??= time();

        if (!$cfg->enabled) {
            return 'martingale_disabled';
        }

        if ($this->modeResolver !== null && $this->modeResolver->isDisabled()) {
            return 'trading_disabled_or_kill_switch';
        }

        // 2.3.1 Per-Symbol Lock: exactly one active cycle per symbol in book
        if ($this->cycles->findActiveBySymbol($symbol, $cfg->mode) !== null) {
            return 'symbol_cycle_active';
        }

        // 2.3.2 Global Concurrent Cycle Cap
        if ($this->cycles->countActive($cfg->mode) >= $cfg->maxConcurrentCycles) {
            return 'max_concurrent_cycles';
        }

        // 2.3.3 Per-Symbol Cooldown after COMPLETED
        if ($cfg->symbolCooldownMinutes > 0) {
            $lastCompleted = $this->cycles->lastCompletedAt($symbol, $cfg->mode);
            if ($lastCompleted !== null && ($now - $lastCompleted) < ($cfg->symbolCooldownMinutes * 60)) {
                return 'symbol_cooldown';
            }
        }

        // 7.2 Strategy-Level Daily Profit & Loss Caps
        $closedToday = $this->cycles->sumClosedLeveragedPercentToday($cfg->mode);
        if ($cfg->maxProfitPercent > 0.0 && $closedToday + 1e-12 >= $cfg->maxProfitPercent) {
            return 'martingale_daily_profit_cap';
        }

        if ($cfg->maxLossPercent > 0.0) {
            $openUnrealized = $this->sumOpenUnrealizedPercent($cfg->mode);
            if (($closedToday + $openUnrealized) - 1e-12 <= -$cfg->maxLossPercent) {
                return 'martingale_daily_loss_cap';
            }
        }

        return null;
    }

    /**
     * Analyze closed candles for Step 0 Base Entry and open cycle if signal + pre-flight pass.
     *
     * @param list<Candle> $candles
     */
    public function evaluateBaseEntry(
        string $symbol,
        array $candles,
        int $strategyId,
        MartingaleConfig $cfg,
        ?SymbolTradingRules $rulesOverride = null,
        ?float $availableBalanceOverride = null,
        ?int $now = null
    ): ?MartingaleCycle {
        $symbol = strtoupper(trim($symbol));
        $now ??= time();

        $block = $this->canOpenBaseEntry($symbol, $cfg, $now);
        if ($block !== null) {
            return null;
        }

        $strategy = new MartingaleStrategy($cfg->toStrategyParams(), $this->indicators);
        $result = $strategy->analyze($symbol, $cfg->timeframe, $candles);
        if (!$result->isTrade()) {
            return null;
        }

        return $this->openBaseOrderFromResult(
            $symbol,
            $result,
            $strategyId,
            $cfg,
            $rulesOverride,
            $availableBalanceOverride,
            $now
        );
    }

    /**
     * Open Step 0 Base Order from a qualified StrategyResult.
     */
    public function openBaseOrderFromResult(
        string $symbol,
        StrategyResult $result,
        int $strategyId,
        MartingaleConfig $cfg,
        ?SymbolTradingRules $rulesOverride = null,
        ?float $availableBalanceOverride = null,
        ?int $now = null
    ): ?MartingaleCycle {
        $symbol = strtoupper(trim($symbol));
        $now ??= time();
        $side = $result->direction;
        $entryPrice = (float) ($result->entry ?? 0.0);
        if ($entryPrice <= 0.0 || !in_array($side, ['LONG', 'SHORT'], true)) {
            return null;
        }

        $leverage = (int) ($result->metadata['leverage'] ?? $cfg->leverage);
        $leverage = max(1, $leverage);
        $isLive = $cfg->mode === 'live';

        $rules = $rulesOverride ?? ($isLive ? $this->live->exchangeRulesFor($symbol) : null);
        $availableUsdt = $availableBalanceOverride ?? ($isLive ? $this->live->availableBalanceUsdt() : null);

        $preFlight = MartingaleMath::validatePreFlight(
            side: $side,
            entryPrice: $entryPrice,
            leverage: $leverage,
            baseOrderSize: $cfg->baseOrderSize,
            safetyOrderSize: $cfg->safetyOrderSize,
            maxSafetyOrders: $cfg->maxSafetyOrders,
            priceDeviationPct: $cfg->priceDeviationPct,
            stepScale: $cfg->stepScale,
            volumeScale: $cfg->volumeScale,
            maxCycleAllocation: $cfg->maxCycleAllocation,
            rules: $rules,
            availableUsdt: $availableUsdt,
            checkAvailableBalance: $isLive,
            sizer: $this->sizer
        );

        if (!$preFlight['ok']) {
            $this->logger->warning('Martingale pre-flight validation rejected entry', [
                'symbol' => $symbol,
                'mode' => $cfg->mode,
                'reason' => $preFlight['reason'],
                'message' => $preFlight['message'],
                'step0_margin' => $preFlight['step0_margin'],
                'total_required_margin' => $preFlight['total_required_margin'],
                'max_cycle_allocation' => $cfg->maxCycleAllocation,
            ]);
            echo '  [Martingale] REJECTED ' . $symbol . ': ' . ($preFlight['message'] ?? $preFlight['reason']) . PHP_EOL;

            return null;
        }

        $baseMargin = $preFlight['step0_margin'];
        $fillPrice = $entryPrice;
        $quantity = MartingaleMath::fillQuantity($baseMargin, $leverage, $fillPrice);
        $tpPrice = MartingaleMath::takeProfitPrice($side, $fillPrice, $cfg->takeProfitPct);
        $slPrice = MartingaleMath::hardCycleStopLossPrice(
            $side,
            $fillPrice,
            $cfg->maxSafetyOrders,
            $cfg->priceDeviationPct,
            $cfg->stepScale,
            $cfg->cycleStopLossPct
        );

        $exchangeOrderId = null;
        $exchangeSymbol = null;
        $marginMode = null;
        $openFee = abs(ToobitFuturesCostModel::standard()->openFeeUsdt($fillPrice * $quantity));
        $tickSize = $rules !== null && $rules->tickSize > 0.0 ? $rules->tickSize : null;
        $preBreakEven = ToobitFuturesCostModel::standard()->breakEvenPrice($side, $fillPrice, $quantity, -$openFee);
        $tpPrice = $this->ensureTakeProfitClearsBreakEven($side, $tpPrice, $preBreakEven, $tickSize, $isLive && $tickSize !== null);
        $submittedTp = $tpPrice;

        if ($isLive) {
            if ($this->modeResolver !== null && !$this->modeResolver->canExecuteLiveOrders()) {
                $this->logger->warning('Martingale live open blocked: TRADING_ENABLED=true and TRADING_MODE=live required', [
                    'symbol' => $symbol,
                ]);

                return null;
            }
            if (!$this->live->hasLiveExchange()) {
                $this->logger->warning('Martingale live open skipped: exchange credentials missing', [
                    'symbol' => $symbol,
                ]);

                return null;
            }

            // On Step 0, arm exchange TP; only arm exchange SL immediately if max_safety_orders === 0.
            $exchangeSl = $cfg->maxSafetyOrders === 0 ? $slPrice : 0.0;
            $plan = new TradePlan($side, $entryPrice, $exchangeSl, $tpPrice, $result->riskReward ?? 1.0, $leverage, 0.0, 0.0, $quantity, $baseMargin);
            $order = $this->live->open($symbol, $side, $plan, true);
            if ($order === null) {
                $this->logger->warning('Martingale live base order returned null', ['symbol' => $symbol]);

                return null;
            }

            $exchangeOrderId = $order->id;
            $exchangeSymbol = isset($order->metadata['exchange_symbol']) ? (string) $order->metadata['exchange_symbol'] : null;
            $marginMode = 'ISOLATED';
            if ($order->price !== null && $order->price > 0.0) {
                $fillPrice = (float) $order->price;
            }
            $resolvedQty = (float) ($order->metadata['sized_quantity'] ?? $order->filledQuantity ?? $order->quantity ?? 0.0);
            if ($resolvedQty > 0.0) {
                $quantity = $resolvedQty;
            }
            if (isset($order->metadata['position_size']) && (float) $order->metadata['position_size'] > 0.0) {
                $baseMargin = (float) $order->metadata['position_size'];
            }

            // Recompute TP/SL from actual exchange fill price
            $tpPrice = MartingaleMath::takeProfitPrice($side, $fillPrice, $cfg->takeProfitPct);
            $slPrice = MartingaleMath::hardCycleStopLossPrice(
                $side,
                $fillPrice,
                $cfg->maxSafetyOrders,
                $cfg->priceDeviationPct,
                $cfg->stepScale,
                $cfg->cycleStopLossPct
            );
            $openFee = abs(ToobitFuturesCostModel::standard()->openFeeUsdt($fillPrice * $quantity));
        }

        $breakEvenPrice = ToobitFuturesCostModel::standard()->breakEvenPrice($side, $fillPrice, $quantity, -$openFee);
        $tpPrice = $this->ensureTakeProfitClearsBreakEven(
            $side,
            $tpPrice,
            $breakEvenPrice,
            $tickSize,
            $isLive && $tickSize !== null
        );

        $candleOpenTime = (int) ($result->metadata['candle_open_time'] ?? ($now * 1000));
        $bookPrefix = $isLive ? 'live' : 'sim';
        $experimentKey = $bookPrefix . ':martingale:' . $cfg->directionMode . ':NORMAL';
        $cycleId = 'MTG-' . strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));

        $position = $this->paperTrader->open([
            'symbol' => $symbol,
            'side' => $side,
            'timeframe' => $cfg->timeframe,
            'strategy_id' => $strategyId,
            'strategy_slug' => 'martingale',
            'confidence' => $result->confidence,
            'risk_reward' => $result->riskReward ?? 1.0,
            'leverage' => $leverage,
            'reasons' => array_merge($result->reasons, ['Cycle ' . $cycleId]),
            'candle_open_time' => $candleOpenTime,
            'entry_price' => $fillPrice,
            'stop_loss' => $slPrice,
            'take_profit' => $tpPrice,
            'current_price' => $fillPrice,
            'quantity' => $quantity,
            'position_size' => $baseMargin,
            'open_fee' => -$openFee,
            'exchange_order_id' => $exchangeOrderId,
            'exchange_symbol' => $exchangeSymbol,
            'margin_mode' => $marginMode,
            'experiment_key' => $experimentKey,
        ]);

        if ($isLive && (abs($fillPrice - $entryPrice) > 1e-12 || abs($tpPrice - $submittedTp) > 1e-12)) {
            $this->live->updateTradingStop($position, $fillPrice, $cfg->maxSafetyOrders === 0);
        }

        $cycle = $this->cycles->create([
            'cycle_id' => $cycleId,
            'symbol' => $symbol,
            'side' => $side,
            'state' => MartingaleCycle::STATE_ACTIVE,
            'step' => 0,
            'base_order_size' => $baseMargin,
            'safety_order_size' => $cfg->safetyOrderSize,
            'max_safety_orders' => $cfg->maxSafetyOrders,
            'price_deviation_pct' => $cfg->priceDeviationPct,
            'step_scale' => $cfg->stepScale,
            'volume_scale' => $cfg->volumeScale,
            'take_profit_pct' => $cfg->takeProfitPct,
            'cycle_stop_loss_pct' => $cfg->cycleStopLossPct,
            'max_cycle_allocation' => $cfg->maxCycleAllocation,
            'allocated_margin' => $baseMargin,
            'total_quantity' => $quantity,
            'weighted_avg_price' => $fillPrice,
            'base_entry_price' => $fillPrice,
            'current_take_profit' => $tpPrice,
            'cycle_stop_loss_price' => $slPrice,
            'tp_order_id' => null,
            'last_fill_price' => $fillPrice,
            'last_step_at' => $now,
            'last_step_candle_time' => $candleOpenTime,
            'active_position_id' => $position->id,
            'mode' => $cfg->mode,
            'context_data' => [
                'leverage' => $leverage,
                'timeframe' => $cfg->timeframe,
                'rsi' => $result->metadata['rsi'] ?? null,
                'atr' => $result->metadata['atr'] ?? null,
            ],
        ]);

        $msgId = $this->notifier->sendBaseOrder($cycle, $fillPrice, $quantity);
        if ($msgId !== null) {
            $this->positions->setTelegramMessageId($position->id, $msgId);
            $context = array_merge($cycle->contextData, ['telegram_message_id' => $msgId]);
            $cycle = $this->cycles->update($cycle->id, ['context_data' => $context]);
        }

        $this->logger->event('Martingale cycle opened', [
            'cycle_id' => $cycle->cycleId,
            'position_id' => $position->id,
            'symbol' => $symbol,
            'side' => $side,
            'mode' => $cfg->mode,
            'leverage' => $leverage,
            'entry_price' => $fillPrice,
            'break_even_price' => $breakEvenPrice,
            'open_fee' => -$openFee,
            'quantity' => $quantity,
            'base_margin' => $baseMargin,
            'take_profit' => $tpPrice,
            'cycle_stop_loss' => $slPrice,
        ]);

        echo sprintf(
            '  [Martingale] OPENED %s %s %s %dx entry=%s qty=%s tp=%s sl=%s',
            $cycle->cycleId,
            $symbol,
            $side,
            $leverage,
            Format::price($fillPrice),
            Format::number($quantity, 6),
            Format::price($tpPrice),
            Format::price($slPrice)
        ) . PHP_EOL;

        if ($isLive && $this->shouldMirrorLiveToPaper()) {
            $cycle = $this->mirrorLiveBaseOrderToPaper(
                $cycle,
                $position,
                $result,
                $strategyId,
                $fillPrice,
                $quantity,
                $baseMargin,
                $openFee,
                $tpPrice,
                $slPrice,
                $leverage,
                $candleOpenTime,
                $now
            );
        }

        return $cycle;
    }

    /**
     * Evaluate an active cycle against latest candles:
     * 1) Closed-candle Safety Order trigger (Anti-Wick + 1 step per bar guard)
     * 2) Take Profit or Exhausted Cycle SL check
     *
     * @param list<Candle> $candles
     * @return array{cycle: MartingaleCycle, safety_order: bool, closed: bool}
     */
    public function processActiveCycleWithCandles(
        MartingaleCycle $cycle,
        array $candles,
        ?MartingaleConfig $cfg = null,
        ?int $now = null,
        ?int $nowMs = null
    ): array {
        $now ??= time();
        $cfg ??= MartingaleConfig::forBook($this->config, $cycle->mode);

        if (!$cycle->isActive()) {
            return ['cycle' => $cycle, 'safety_order' => false, 'closed' => false];
        }

        $position = $cycle->activePositionId !== null
            ? $this->positions->find($cycle->activePositionId)
            : null;

        if ($position === null || !$position->isOpen()) {
            $completed = $this->completeCycleFromClosedPosition($cycle, $position, $now);

            return ['cycle' => $completed, 'safety_order' => false, 'closed' => true];
        }

        $closedCandles = MartingaleStrategy::closedCandles($candles, $cycle->timeframe(), $nowMs);
        if ($closedCandles === []) {
            return ['cycle' => $cycle, 'safety_order' => false, 'closed' => false];
        }

        /** @var Candle $latestClosed */
        $latestClosed = $closedCandles[array_key_last($closedCandles)];
        $safetyFilled = false;

        // Check Safety Order first if steps remain (mirrored paper cycles receive SO fills from their paired live cycle)
        $isMirroredPaper = $cycle->mode === 'paper' && !empty($cycle->contextData['mirrored_from_live_cycle_id']);
        $pairedLiveActive = false;
        if ($isMirroredPaper) {
            $liveCycle = $this->cycles->findByCycleId((string) $cycle->contextData['mirrored_from_live_cycle_id']);
            $pairedLiveActive = $liveCycle !== null && $liveCycle->isActive();
        }
        if (!$pairedLiveActive && $cycle->canAddSafetyOrder() && $this->shouldTriggerSafetyOrder($cycle, $latestClosed, $now)) {
            $updated = $this->executeSafetyOrder($cycle, $position, $latestClosed, $cfg, $now);
            if ($updated !== null) {
                $cycle = $updated;
                $position = $this->positions->find($position->id) ?? $position;
                $safetyFilled = true;
            }
        }

        // Mirrored paper stays open until the live twin closes.
        if ($pairedLiveActive) {
            return ['cycle' => $cycle, 'safety_order' => $safetyFilled, 'closed' => false];
        }

        // Check TP / Exhausted SL on latest closed candle price
        $markPrice = $latestClosed->close;
        $exitStatus = $this->evaluateCycleExitHit($cycle, $markPrice);
        if ($exitStatus !== null) {
            $cycle = $this->closeCycle($cycle, $position, $exitStatus, $markPrice, $now);

            return ['cycle' => $cycle, 'safety_order' => $safetyFilled, 'closed' => true];
        }

        return ['cycle' => $cycle, 'safety_order' => $safetyFilled, 'closed' => false];
    }

    /**
     * Evaluate TP and exhausted Hard Cycle SL against a real-time mark price tick.
     */
    public function evaluateCycleExitHit(MartingaleCycle $cycle, float $markPrice): ?string
    {
        if ($markPrice <= 0.0 || !$cycle->isActive()) {
            return null;
        }

        $tp = (float) ($cycle->currentTakeProfit ?? 0.0);
        $sl = (float) ($cycle->cycleStopLossPrice ?? 0.0);
        $side = strtoupper($cycle->side);

        if ($tp > 0.0) {
            if (($side === 'LONG' && $markPrice >= $tp) || ($side === 'SHORT' && $markPrice <= $tp)) {
                return Position::TP_HIT;
            }
        }

        // Hard Cycle Stop Loss ONLY triggers after all safety orders are exhausted (step >= max_safety_orders)
        if ($cycle->isExhausted() && $sl > 0.0) {
            if (($side === 'LONG' && $markPrice <= $sl) || ($side === 'SHORT' && $markPrice >= $sl)) {
                return Position::SL_HIT;
            }
        }

        return null;
    }

    /**
     * Anti-Wick Candle Close Confirmation Guard (Section 5.3).
     */
    public function shouldTriggerSafetyOrder(MartingaleCycle $cycle, Candle $closedCandle, ?int $now = null): bool
    {
        $now ??= time();

        if (!$cycle->canAddSafetyOrder()) {
            return false;
        }

        $target = $cycle->nextTargetPrice();
        if ($target === null || $target <= 0.0) {
            return false;
        }

        $candleTime = $closedCandle->openTime;
        // 5.3.2 One Step per Bar Guard
        if ($candleTime > 0 && $cycle->lastStepCandleTime !== null && $candleTime <= $cycle->lastStepCandleTime) {
            return false;
        }

        // 5.3.3 Fallback Time Cooldown (60s when candle timestamps unavailable)
        if ($candleTime <= 0 && $cycle->lastStepAt !== null && ($now - $cycle->lastStepAt) < 60) {
            return false;
        }

        // 5.3.1 Closed Candle Check
        $side = strtoupper($cycle->side);
        if ($side === 'LONG') {
            return $closedCandle->close <= $target;
        }

        return $closedCandle->close >= $target;
    }

    public function executeSafetyOrder(
        MartingaleCycle $cycle,
        Position $position,
        Candle $closedCandle,
        MartingaleConfig $cfg,
        ?int $now = null
    ): ?MartingaleCycle {
        $now ??= time();
        $nextStep = $cycle->step + 1;
        if ($nextStep > $cycle->maxSafetyOrders) {
            return null;
        }

        $soMargin = MartingaleMath::safetyOrderMargin(
            $cycle->safetyOrderSize,
            $cycle->volumeScale,
            $nextStep,
            $cycle->maxCycleAllocation,
            $cycle->allocatedMargin
        );
        if ($soMargin <= 1e-8) {
            $this->logger->info('Martingale safety order skipped: max cycle allocation reached', [
                'cycle_id' => $cycle->cycleId,
                'step' => $nextStep,
                'allocated_margin' => $cycle->allocatedMargin,
                'max_cycle_allocation' => $cycle->maxCycleAllocation,
            ]);

            return null;
        }

        $leverage = $cycle->leverage();
        $fillPrice = $closedCandle->close;
        $fillQty = MartingaleMath::fillQuantity($soMargin, $leverage, $fillPrice);
        $isLive = $cycle->mode === 'live' && $position->isExchangeLive();
        $soOpenFee = abs(ToobitFuturesCostModel::standard()->openFeeUsdt($fillPrice * $fillQty));

        if ($isLive) {
            if ($this->modeResolver !== null && !$this->modeResolver->canExecuteLiveOrders()) {
                return null;
            }
            $order = $this->live->addToPosition($cycle->symbol, $cycle->side, $soMargin, $leverage, $fillPrice);
            if ($order === null) {
                $this->logger->warning('Martingale live safety order failed', [
                    'cycle_id' => $cycle->cycleId,
                    'step' => $nextStep,
                ]);

                return null;
            }
            if ($order->price !== null && $order->price > 0.0) {
                $fillPrice = (float) $order->price;
            }
            $resolvedQty = (float) ($order->metadata['sized_quantity'] ?? $order->filledQuantity ?? $order->quantity ?? 0.0);
            if ($resolvedQty > 0.0) {
                $fillQty = $resolvedQty;
            }
            if (isset($order->metadata['position_size']) && (float) $order->metadata['position_size'] > 0.0) {
                $soMargin = min((float) $order->metadata['position_size'], max(0.0, $cycle->maxCycleAllocation - $cycle->allocatedMargin));
            }
            $soOpenFee = abs(ToobitFuturesCostModel::standard()->openFeeUsdt($fillPrice * $fillQty));
        }

        $newAvgEntry = MartingaleMath::weightedAvgPrice(
            $cycle->weightedAvgPrice,
            $cycle->totalQuantity,
            $fillPrice,
            $fillQty
        );
        $newTotalQty = $cycle->totalQuantity + $fillQty;
        $newAllocatedMargin = min($cycle->maxCycleAllocation, $cycle->allocatedMargin + $soMargin);
        $accumulatedOpenFee = -(abs((float) ($position->openFee ?? 0.0)) + $soOpenFee);
        $newBreakEven = ToobitFuturesCostModel::standard()->breakEvenPrice(
            $cycle->side,
            $newAvgEntry,
            $newTotalQty,
            $accumulatedOpenFee,
            (float) ($position->fundingFee ?? 0.0)
        );
        $newTakeProfit = MartingaleMath::takeProfitPrice($cycle->side, $newAvgEntry, $cycle->takeProfitPct);
        $tickSize = null;
        if ($isLive) {
            $rules = $this->live->exchangeRulesFor($cycle->symbol);
            $tickSize = $rules !== null && $rules->tickSize > 0.0 ? $rules->tickSize : null;
        }
        $newTakeProfit = $this->ensureTakeProfitClearsBreakEven(
            $cycle->side,
            $newTakeProfit,
            $newBreakEven,
            $tickSize,
            $isLive && $tickSize !== null
        );
        $this->positions->updateAveragedEntry(
            $position->id,
            $newAvgEntry,
            $newTotalQty,
            $newAllocatedMargin,
            $newTakeProfit,
            $accumulatedOpenFee
        );

        $updatedPosition = $this->positions->find($position->id) ?? $position->with([
            'entryPrice' => $newAvgEntry,
            'quantity' => $newTotalQty,
            'marginUsed' => $newAllocatedMargin,
            'takeProfit' => $newTakeProfit,
            'openFee' => $accumulatedOpenFee,
        ]);

        if ($isLive) {
            // Arm SL on exchange once safety orders are exhausted (step === max_safety_orders)
            $includeSl = $nextStep >= $cycle->maxSafetyOrders;
            $this->live->updateTradingStop($updatedPosition, $fillPrice, $includeSl);
        }

        $candleTime = $closedCandle->openTime > 0 ? $closedCandle->openTime : ($now * 1000);
        $updatedCycle = $this->cycles->update($cycle->id, [
            'state' => MartingaleCycle::STATE_AVERAGING,
            'step' => $nextStep,
            'allocated_margin' => $newAllocatedMargin,
            'total_quantity' => $newTotalQty,
            'weighted_avg_price' => $newAvgEntry,
            'current_take_profit' => $newTakeProfit,
            'last_fill_price' => $fillPrice,
            'last_step_at' => $now,
            'last_step_candle_time' => $candleTime,
        ]);

        $this->notifier->sendSafetyOrder($updatedCycle, $fillPrice, $fillQty);

        if ($isLive) {
            try {
                $this->positionManager->syncExchangeState($updatedPosition);
            } catch (Throwable) {
            }
        }

        $this->logger->event('Martingale safety order filled', [
            'cycle_id' => $updatedCycle->cycleId,
            'position_id' => $position->id,
            'symbol' => $updatedCycle->symbol,
            'step' => $nextStep,
            'max_safety_orders' => $updatedCycle->maxSafetyOrders,
            'fill_price' => $fillPrice,
            'fill_qty' => $fillQty,
            'new_avg_entry' => $newAvgEntry,
            'break_even_price' => $newBreakEven,
            'open_fee' => $accumulatedOpenFee,
            'new_take_profit' => $newTakeProfit,
            'allocated_margin' => $newAllocatedMargin,
        ]);

        echo sprintf(
            '  [Martingale] SO %d/%d %s %s fill=%s avg=%s newTP=%s margin=%.2f',
            $nextStep,
            $updatedCycle->maxSafetyOrders,
            $updatedCycle->cycleId,
            $updatedCycle->symbol,
            Format::price($fillPrice),
            Format::price($newAvgEntry),
            Format::price($newTakeProfit),
            $newAllocatedMargin
        ) . PHP_EOL;

        if ($isLive && !empty($updatedCycle->contextData['mirrored_paper_cycle_id'])) {
            $this->mirrorLiveSafetyOrderToPaper(
                $updatedCycle,
                $nextStep,
                $fillPrice,
                $fillQty,
                $soMargin,
                $soOpenFee,
                $candleTime,
                $now
            );
        }

        return $updatedCycle;
    }

    /**
     * Close cycle + underlying position and transition ACTIVE/AVERAGING -> CLOSING -> COMPLETED.
     */
    public function closeCycle(
        MartingaleCycle $cycle,
        Position $position,
        string $closeStatus,
        float $marketPrice,
        ?int $now = null,
        ?string $customNoticeTitle = null
    ): MartingaleCycle {
        $now ??= time();

        if ($cycle->state !== MartingaleCycle::STATE_CLOSING) {
            $cycle = $this->cycles->update($cycle->id, ['state' => MartingaleCycle::STATE_CLOSING]);
        }

        if ($position->isOpen()) {
            $position = $this->positionManager->close($position, $closeStatus, $marketPrice);
        }

        $exitPrice = (float) ($position->closePrice ?? $marketPrice);
        $context = array_merge($cycle->contextData, [
            'completed_at' => $now,
            'close_status' => $closeStatus,
            'close_price' => $exitPrice,
            'leveraged_pnl_percent' => $position->leveragedPnlPercent,
        ]);

        $completed = $this->cycles->update($cycle->id, [
            'state' => MartingaleCycle::STATE_COMPLETED,
            'context_data' => $context,
        ]);

        $this->notifier->sendClose($completed, $exitPrice, $closeStatus, $position, $customNoticeTitle);

        $this->logger->event('Martingale cycle completed', [
            'cycle_id' => $completed->cycleId,
            'position_id' => $position->id,
            'symbol' => $completed->symbol,
            'step' => $completed->step,
            'status' => $closeStatus,
            'close_reason' => $closeStatus,
            'exit_price' => $exitPrice,
            'leveraged_pnl_percent' => $position->leveragedPnlPercent,
        ]);

        if (strtolower($completed->mode) === 'live') {
            $this->closeMirroredPaperTwin($completed, $position, $closeStatus, $exitPrice);
        }

        return $completed;
    }

    /**
     * Called when an external actor (PositionMonitor WS/poll, manual close, exchange TP/SL) closed the position.
     */
    public function onPositionClosed(Position $position, ?string $customTitle = null): ?MartingaleCycle
    {
        if ($position->strategySlug !== 'martingale') {
            return null;
        }

        $cycle = $this->cycles->findActiveByPositionId($position->id);
        if ($cycle === null) {
            return null;
        }

        $completed = $this->completeCycleFromClosedPosition($cycle, $position, time(), $customTitle);
        if (strtolower($cycle->mode) === 'live') {
            $exit = (float) ($position->closePrice ?? $position->currentPrice);
            $this->closeMirroredPaperTwin($completed, $position, (string) ($position->status ?? Position::CLOSED), $exit);
        }

        return $completed;
    }

    /**
     * Strategy-level daily profit harvest & loss cap enforcement (Section 7.2 & 7.3).
     * Harvest strictly refuses to close losing open positions.
     */
    public function enforceStrategyDailyCaps(MartingaleConfig $cfg, ?array $markPricesBySymbol = null): int
    {
        $activeCycles = $this->cycles->listActive($cfg->mode);
        if ($activeCycles === []) {
            return 0;
        }

        $closedToday = $this->cycles->sumClosedLeveragedPercentToday($cfg->mode);
        $openPnlByCycleId = [];
        $marksByCycleId = [];
        $openPositionsByCycleId = [];

        foreach ($activeCycles as $cycle) {
            if ($this->holdsMirroredPaper($cycle)) {
                continue;
            }
            $pos = $cycle->activePositionId !== null ? $this->positions->find($cycle->activePositionId) : null;
            if ($pos === null || !$pos->isOpen()) {
                continue;
            }
            $mark = $markPricesBySymbol[$cycle->symbol] ?? (float) $pos->currentPrice;
            if ($mark <= 0.0) {
                try {
                    $mark = (float) $this->market->getTicker($cycle->symbol)->price;
                } catch (Throwable) {
                    $mark = (float) $pos->entryPrice;
                }
            }
            $marksByCycleId[$cycle->id] = $mark;
            $openPositionsByCycleId[$cycle->id] = $pos;
            $openPnlByCycleId[$cycle->id] = $this->pnl->leveragedPercent(
                $pos->side,
                $pos->entryPrice,
                $mark,
                $pos->leverage
            );
        }

        $dayNet = $closedToday + array_sum($openPnlByCycleId);
        $closedCount = 0;

        // 7.3 Harvest Logic (Close opens on profit cap — winning fee-covered positions ONLY)
        if ($cfg->profitCapCloseEnabled
            && $cfg->maxProfitPercent > 0.0
            && ($dayNet + 1e-12 >= $cfg->maxProfitPercent)
        ) {
            foreach ($activeCycles as $cycle) {
                $pos = $openPositionsByCycleId[$cycle->id] ?? null;
                if ($pos === null) {
                    continue;
                }
                $mark = $marksByCycleId[$cycle->id];
                $gross = $this->pnl->grossLeveragedPercent($pos->side, $pos->entryPrice, $mark, $pos->leverage);
                $fees = $this->pnl->feePercent($pos->side, $pos->entryPrice, $mark, $pos->leverage);
                $net = $gross - $fees;

                // Strictly refuse to close losing open positions or trades that don't cover fees
                if ($net <= 0.0 || ($gross + 1e-12) < ($fees * $cfg->profitCapCloseFeeCoverRatio)) {
                    continue;
                }

                $this->closeCycle($cycle, $pos, Position::CLOSED, $mark, null, '📤 MARTINGALE PROFIT CAP HARVEST');
                $closedCount++;
            }
        }

        // Loss Cap Close (only if explicitly enabled)
        if ($cfg->lossCapCloseEnabled
            && $cfg->maxLossPercent > 0.0
            && ($dayNet - 1e-12 <= -$cfg->maxLossPercent)
        ) {
            foreach ($activeCycles as $cycle) {
                $pos = $openPositionsByCycleId[$cycle->id] ?? null;
                if ($pos === null || !$pos->isOpen()) {
                    continue;
                }
                $mark = $marksByCycleId[$cycle->id];
                $this->closeCycle($cycle, $pos, Position::CLOSED, $mark, null, '🛑 MARTINGALE LOSS CAP CLOSE');
                $closedCount++;
            }
        }

        return $closedCount;
    }

    public function holdsMirroredPaper(MartingaleCycle $cycle): bool
    {
        if (strtolower($cycle->mode) !== 'paper') {
            return false;
        }

        $liveCycleId = trim((string) ($cycle->contextData['mirrored_from_live_cycle_id'] ?? ''));
        if ($liveCycleId === '') {
            return false;
        }

        $liveCycle = $this->cycles->findByCycleId($liveCycleId);

        return $liveCycle !== null && $liveCycle->isActive();
    }

    public function holdsMirroredPaperPosition(Position $position): bool
    {
        if ($position->isExchangeLive() || $position->strategySlug !== 'martingale') {
            return false;
        }

        $cycle = $this->cycles->findActiveByPositionId($position->id);

        return $cycle !== null && $this->holdsMirroredPaper($cycle);
    }

    private function closeMirroredPaperTwin(
        MartingaleCycle $liveCycle,
        Position $livePosition,
        string $closeStatus,
        float $exitPrice
    ): void {
        $paperCycleId = trim((string) ($liveCycle->contextData['mirrored_paper_cycle_id'] ?? ''));
        if ($paperCycleId === '') {
            return;
        }

        try {
            $paperCycle = $this->cycles->findByCycleId($paperCycleId);
            if ($paperCycle === null || !$paperCycle->isActive()) {
                return;
            }

            $paperPos = $paperCycle->activePositionId !== null
                ? $this->positions->find($paperCycle->activePositionId)
                : null;
            if ($paperPos === null || !$paperPos->isOpen()) {
                $this->completeCycleFromClosedPosition($paperCycle, $paperPos, time());

                return;
            }

            $fundingEnabled = (bool) $this->config->get('trading.enable_funding', false);
            if ($fundingEnabled && $livePosition->fundingFee !== null) {
                $paperPos = $paperPos->with(['fundingFee' => $livePosition->fundingFee]);
            }

            $status = in_array($closeStatus, [Position::TP_HIT, Position::SL_HIT, Position::CLOSED, Position::CLOSED_BY_USER], true)
                ? $closeStatus
                : Position::CLOSED;
            $closedPaper = $this->positionManager->close($paperPos, $status, $exitPrice > 0.0 ? $exitPrice : null);
            $this->completeCycleFromClosedPosition($paperCycle, $closedPaper, time());
            $this->logger->event('Martingale paper twin closed with live', [
                'book' => 'paper',
                'live_cycle_id' => $liveCycle->cycleId,
                'paper_cycle_id' => $paperCycle->cycleId,
                'live_position_id' => $livePosition->id,
                'paper_position_id' => $closedPaper->id,
                'status' => $closedPaper->status,
                'close_reason' => $status,
                'exit_price' => $closedPaper->closePrice,
            ]);
        } catch (Throwable $exception) {
            $this->logger->exception('Failed to close mirrored paper twin', $exception, [
                'live_cycle_id' => $liveCycle->cycleId,
                'paper_cycle_id' => $paperCycleId,
            ]);
        }
    }

    private function shouldMirrorLiveToPaper(): bool
    {
        $paperBookEnabled = (bool) $this->config->get('trading.paper.enabled', $this->config->get('trading.paper_enabled', false));
        if (!$paperBookEnabled) {
            return false;
        }
        if ($this->modeResolver !== null && !$this->modeResolver->canExecutePaper()) {
            return false;
        }

        return MartingaleConfig::forBook($this->config, 'paper')->enabled;
    }

    private function mirrorLiveBaseOrderToPaper(
        MartingaleCycle $liveCycle,
        Position $livePosition,
        StrategyResult $result,
        int $strategyId,
        float $fillPrice,
        float $quantity,
        float $baseMargin,
        float $openFee,
        float $tpPrice,
        float $slPrice,
        int $leverage,
        int $candleOpenTime,
        int $now
    ): MartingaleCycle {
        try {
            if ($this->cycles->findActiveBySymbol($liveCycle->symbol, 'paper') !== null) {
                $this->logger->info('Martingale paper mirror skipped: active paper cycle already exists', [
                    'symbol' => $liveCycle->symbol,
                    'live_cycle_id' => $liveCycle->cycleId,
                ]);

                return $liveCycle;
            }

            $paperCfg = MartingaleConfig::forBook($this->config, 'paper');
            $paperCycleId = 'MTG-P-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
            $experimentKey = 'sim:martingale:' . $paperCfg->directionMode . ':NORMAL';

            $paperPosition = $this->paperTrader->open([
                'symbol' => $liveCycle->symbol,
                'side' => $liveCycle->side,
                'timeframe' => $liveCycle->timeframe(),
                'strategy_id' => $strategyId,
                'strategy_slug' => 'martingale',
                'confidence' => $result->confidence,
                'risk_reward' => $result->riskReward ?? 1.0,
                'leverage' => $leverage,
                'reasons' => array_merge($result->reasons, [
                    'Cycle ' . $paperCycleId,
                    'Mirrored from live ' . $liveCycle->cycleId . ' (#' . $livePosition->id . ')',
                ]),
                'candle_open_time' => $candleOpenTime,
                'entry_price' => $fillPrice,
                'stop_loss' => $slPrice,
                'take_profit' => $tpPrice,
                'current_price' => $fillPrice,
                'quantity' => $quantity,
                'position_size' => $baseMargin,
                'open_fee' => -$openFee,
                'exchange_order_id' => null,
                'exchange_symbol' => null,
                'margin_mode' => 'ISOLATED',
                'experiment_key' => $experimentKey,
            ]);

            $paperCycle = $this->cycles->create([
                'cycle_id' => $paperCycleId,
                'symbol' => $liveCycle->symbol,
                'side' => $liveCycle->side,
                'state' => MartingaleCycle::STATE_ACTIVE,
                'step' => 0,
                'base_order_size' => $baseMargin,
                'safety_order_size' => $liveCycle->safetyOrderSize,
                'max_safety_orders' => $liveCycle->maxSafetyOrders,
                'price_deviation_pct' => $liveCycle->priceDeviationPct,
                'step_scale' => $liveCycle->stepScale,
                'volume_scale' => $liveCycle->volumeScale,
                'take_profit_pct' => $liveCycle->takeProfitPct,
                'cycle_stop_loss_pct' => $liveCycle->cycleStopLossPct,
                'max_cycle_allocation' => $liveCycle->maxCycleAllocation,
                'allocated_margin' => $baseMargin,
                'total_quantity' => $quantity,
                'weighted_avg_price' => $fillPrice,
                'base_entry_price' => $fillPrice,
                'current_take_profit' => $tpPrice,
                'cycle_stop_loss_price' => $slPrice,
                'tp_order_id' => null,
                'last_fill_price' => $fillPrice,
                'last_step_at' => $now,
                'last_step_candle_time' => $candleOpenTime,
                'active_position_id' => $paperPosition->id,
                'mode' => 'paper',
                'context_data' => [
                    'leverage' => $leverage,
                    'timeframe' => $liveCycle->timeframe(),
                    'rsi' => $result->metadata['rsi'] ?? null,
                    'atr' => $result->metadata['atr'] ?? null,
                    'mirrored_from_live_cycle_id' => $liveCycle->cycleId,
                    'mirrored_from_live_position_id' => $livePosition->id,
                ],
            ]);

            $liveCycle = $this->cycles->update($liveCycle->id, [
                'context_data' => array_merge($liveCycle->contextData, [
                    'mirrored_paper_cycle_id' => $paperCycle->cycleId,
                    'mirrored_paper_position_id' => $paperPosition->id,
                ]),
            ]);

            $paperMsgId = $this->notifier->sendThreaded(
                $liveCycle,
                $this->notifier->formatBaseOrderOpened($paperCycle, $fillPrice, $quantity)
            );
            if ($paperMsgId !== null) {
                $this->positions->setTelegramMessageId($paperPosition->id, $paperMsgId);
                $this->cycles->update($paperCycle->id, [
                    'context_data' => array_merge($paperCycle->contextData, [
                        'telegram_message_id' => $liveCycle->telegramMessageId() ?? $paperMsgId,
                    ]),
                ]);
            }

            $this->logger->event('Martingale live cycle mirrored to paper', [
                'book' => 'paper',
                'live_cycle_id' => $liveCycle->cycleId,
                'live_position_id' => $livePosition->id,
                'paper_cycle_id' => $paperCycle->cycleId,
                'paper_position_id' => $paperPosition->id,
                'symbol' => $liveCycle->symbol,
                'side' => $liveCycle->side,
                'entry_price' => $fillPrice,
                'quantity' => $quantity,
                'base_margin' => $baseMargin,
                'leverage' => $leverage,
            ]);
        } catch (Throwable $exception) {
            $this->logger->exception('Failed to mirror live Martingale cycle to paper', $exception, [
                'live_cycle_id' => $liveCycle->cycleId,
                'symbol' => $liveCycle->symbol,
            ]);
        }

        return $liveCycle;
    }

    private function mirrorLiveSafetyOrderToPaper(
        MartingaleCycle $liveCycle,
        int $nextStep,
        float $fillPrice,
        float $fillQty,
        float $soMargin,
        float $soOpenFee,
        int $candleTime,
        int $now
    ): void {
        try {
            $paperCycleId = (string) ($liveCycle->contextData['mirrored_paper_cycle_id'] ?? '');
            if ($paperCycleId === '') {
                return;
            }
            $paperCycle = $this->cycles->findByCycleId($paperCycleId);
            if ($paperCycle === null || !$paperCycle->isActive() || $paperCycle->step >= $nextStep) {
                return;
            }
            $paperPos = $paperCycle->activePositionId !== null
                ? $this->positions->find($paperCycle->activePositionId)
                : null;
            if ($paperPos === null || !$paperPos->isOpen()) {
                return;
            }

            $newAvgEntry = MartingaleMath::weightedAvgPrice(
                $paperCycle->weightedAvgPrice,
                $paperCycle->totalQuantity,
                $fillPrice,
                $fillQty
            );
            $newTotalQty = $paperCycle->totalQuantity + $fillQty;
            $newAllocatedMargin = min($paperCycle->maxCycleAllocation, $paperCycle->allocatedMargin + $soMargin);
            $accumulatedOpenFee = -(abs((float) ($paperPos->openFee ?? 0.0)) + $soOpenFee);
            $newBreakEven = ToobitFuturesCostModel::standard()->breakEvenPrice(
                $paperCycle->side,
                $newAvgEntry,
                $newTotalQty,
                $accumulatedOpenFee,
                (float) ($paperPos->fundingFee ?? 0.0)
            );
            $newTakeProfit = $this->ensureTakeProfitClearsBreakEven(
                $paperCycle->side,
                MartingaleMath::takeProfitPrice($paperCycle->side, $newAvgEntry, $paperCycle->takeProfitPct),
                $newBreakEven,
                null,
                false
            );

            $this->positions->updateAveragedEntry(
                $paperPos->id,
                $newAvgEntry,
                $newTotalQty,
                $newAllocatedMargin,
                $newTakeProfit,
                $accumulatedOpenFee
            );
            $this->cycles->update($paperCycle->id, [
                'state' => MartingaleCycle::STATE_AVERAGING,
                'step' => $nextStep,
                'allocated_margin' => $newAllocatedMargin,
                'total_quantity' => $newTotalQty,
                'weighted_avg_price' => $newAvgEntry,
                'current_take_profit' => $newTakeProfit,
                'last_fill_price' => $fillPrice,
                'last_step_at' => $now,
                'last_step_candle_time' => $candleTime,
            ]);

            $updatedPaper = $this->cycles->findByCycleId($paperCycle->cycleId) ?? $paperCycle;
            $this->notifier->sendThreaded(
                $liveCycle,
                $this->notifier->formatSafetyOrderFilled($updatedPaper, $fillPrice, $fillQty)
            );

            $this->logger->event('Martingale live safety order mirrored to paper', [
                'book' => 'paper',
                'live_cycle_id' => $liveCycle->cycleId,
                'paper_cycle_id' => $paperCycle->cycleId,
                'step' => $nextStep,
                'fill_price' => $fillPrice,
                'fill_qty' => $fillQty,
                'new_avg_entry' => $newAvgEntry,
                'new_take_profit' => $newTakeProfit,
            ]);
        } catch (Throwable $exception) {
            $this->logger->exception('Failed to mirror live Martingale safety order to paper', $exception, [
                'live_cycle_id' => $liveCycle->cycleId,
                'step' => $nextStep,
            ]);
        }
    }

    private function reconcileOrphanedCycles(string $mode): void
    {
        foreach ($this->cycles->listActive($mode) as $cycle) {
            $pos = $cycle->activePositionId !== null
                ? $this->positions->find($cycle->activePositionId)
                : null;
            if ($pos === null || !$pos->isOpen()) {
                $this->completeCycleFromClosedPosition($cycle, $pos, time());
            }
        }
    }

    private function completeCycleFromClosedPosition(
        MartingaleCycle $cycle,
        ?Position $position,
        int $now,
        ?string $customTitle = null
    ): MartingaleCycle {
        $closePrice = (float) ($position?->closePrice ?? $position?->currentPrice ?? $cycle->weightedAvgPrice);
        $closeStatus = $position?->status ?? Position::CLOSED;

        $context = array_merge($cycle->contextData, [
            'completed_at' => $now,
            'close_status' => $closeStatus,
            'close_price' => $closePrice,
            'leveraged_pnl_percent' => $position?->leveragedPnlPercent,
        ]);

        $completed = $this->cycles->update($cycle->id, [
            'state' => MartingaleCycle::STATE_COMPLETED,
            'context_data' => $context,
        ]);

        if (strtolower($completed->mode) === 'live' && $position !== null && !$position->isOpen()) {
            $this->closeMirroredPaperTwin(
                $completed,
                $position,
                (string) ($position->status ?? $closeStatus),
                $closePrice
            );
        }

        if ($position !== null && !$position->isOpen()) {
            $this->notifier->sendClose($completed, $closePrice, $closeStatus, $position, $customTitle);
        }

        return $completed;
    }

    private function sumOpenUnrealizedPercent(string $mode): float
    {
        $normalized = strtolower(trim($mode));
        $sum = 0.0;

        foreach ($this->positions->open() as $pos) {
            if ($pos->strategySlug !== 'martingale') {
                continue;
            }
            if ($normalized === 'live' && !$pos->isExchangeLive()) {
                continue;
            }
            if ($normalized === 'paper' && $pos->isExchangeLive()) {
                continue;
            }
            $mark = (float) $pos->currentPrice;
            if ($mark <= 0.0) {
                $mark = (float) $pos->entryPrice;
            }
            $sum += $this->pnl->leveragedPercent($pos->side, $pos->entryPrice, $mark, $pos->leverage);
        }

        return $sum;
    }

    private function ensureTakeProfitClearsBreakEven(
        string $side,
        float $takeProfit,
        float $breakEvenPrice,
        ?float $tickSize = null,
        bool $roundToTick = false
    ): float {
        if ($breakEvenPrice <= 0.0) {
            return $takeProfit;
        }

        $side = strtoupper(trim($side));
        $minStep = $tickSize ?? ($breakEvenPrice >= 1000.0
            ? 0.1
            : ($breakEvenPrice >= 100.0 ? 0.01 : ($breakEvenPrice >= 1.0 ? 0.0001 : 0.000001)));
        $buffer = $roundToTick
            ? max($minStep, $breakEvenPrice * 0.001)
            : max($breakEvenPrice * 0.001, 1e-12);

        if ($side === 'LONG') {
            $rounded = $roundToTick ? ToobitTradingStop::roundPrice($takeProfit, $tickSize) : $takeProfit;
            if ($takeProfit <= $breakEvenPrice || $rounded <= $breakEvenPrice) {
                if (!$roundToTick) {
                    return $breakEvenPrice + $buffer;
                }
                $adjusted = ToobitTradingStop::roundPrice($breakEvenPrice + $buffer, $tickSize);
                if ($adjusted <= $breakEvenPrice) {
                    $adjusted = ToobitTradingStop::roundPrice($breakEvenPrice + $minStep, $tickSize);
                    if ($adjusted <= $breakEvenPrice) {
                        $adjusted = $breakEvenPrice + $minStep;
                    }
                }

                return $adjusted;
            }

            return $takeProfit;
        }

        if ($side === 'SHORT') {
            $rounded = $roundToTick ? ToobitTradingStop::roundPrice($takeProfit, $tickSize) : $takeProfit;
            if ($takeProfit >= $breakEvenPrice || ($roundToTick && ($rounded >= $breakEvenPrice || $rounded <= 0.0))) {
                if (!$roundToTick) {
                    return max($breakEvenPrice * 0.5, $breakEvenPrice - $buffer);
                }
                $adjusted = ToobitTradingStop::roundPrice(max($breakEvenPrice * 0.5, $breakEvenPrice - $buffer), $tickSize);
                if ($adjusted >= $breakEvenPrice || $adjusted <= 0.0) {
                    $adjusted = ToobitTradingStop::roundPrice(max($breakEvenPrice * 0.5, $breakEvenPrice - $minStep), $tickSize);
                    if ($adjusted >= $breakEvenPrice || $adjusted <= 0.0) {
                        $adjusted = max($breakEvenPrice * 0.5, $breakEvenPrice - $minStep);
                    }
                }

                return $adjusted;
            }

            return $takeProfit;
        }

        return $takeProfit;
    }
}
