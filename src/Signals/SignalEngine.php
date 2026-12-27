<?php

declare(strict_types=1);

namespace TradingBot\Signals;

use TradingBot\Ai\AiAnalyst;
use TradingBot\Ai\AiDecision;
use TradingBot\Ai\AiReviewOutcome;
use TradingBot\Ai\AiReviewRepositoryInterface;
use TradingBot\Ai\PendingEntryRepositoryInterface;
use TradingBot\Data\Candle;
use TradingBot\Notifications\NotificationService;
use TradingBot\Notifications\SignalFormatter;
use TradingBot\Repository\DuplicatePositionException;
use TradingBot\Repository\PositionRepositoryInterface;
use TradingBot\Risk\RiskManager;
use TradingBot\Risk\TradePlan;
use TradingBot\Strategies\StrategyFactory;
use TradingBot\Strategies\StrategyInterface;
use TradingBot\Strategies\StrategyResult;
use TradingBot\Support\AppTime;
use TradingBot\Support\Config;
use TradingBot\Support\Logger;
use TradingBot\Trading\LiveExecutor;
use TradingBot\Trading\OrderManager;
use TradingBot\Trading\PaperTrader;
use TradingBot\Trading\Position;
use TradingBot\Trading\ToobitFuturesCostModel;
use TradingBot\Trading\TradingModeResolver;
use TradingBot\Trading\TradingProfile;

final class SignalEngine
{
    public function __construct(
        private readonly Config $config,
        private readonly PositionRepositoryInterface $positions,
        private readonly RiskManager $risk,
        private readonly PaperTrader $paper,
        private readonly LiveExecutor $live,
        private readonly NotificationService $notifications,
        private readonly SignalFormatter $formatter,
        private readonly Logger $logger,
        private readonly SignalPolicyResolver $policy = new SignalPolicyResolver(new Config([])),
        private readonly ?AiAnalyst $aiAnalyst = null,
        private readonly ?AiReviewRepositoryInterface $aiReviews = null,
        private readonly ?PendingEntryRepositoryInterface $pendingEntries = null,
        private readonly ?OrderManager $orderManager = null,
        private readonly ?TradingModeResolver $modeResolver = null,
    ) {
    }

    public function process(
        string $symbol,
        string $timeframe,
        array $candles,
        StrategyInterface $strategy,
        int $strategyId,
        string $strategySlug,
        ?array $policyOverride = null,
        ?TradingProfile $profile = null
    ): ?Position {
        if ($candles === []) {
            return null;
        }

        if ($strategySlug === 'ny_session' && ($profile === null || !$profile->isPaper())) {
            $this->logger->event('Signal skipped: ny_session is paper-only', [
                'symbol' => strtoupper($symbol),
                'strategy' => $strategySlug,
                'mode' => $profile?->mode,
            ]);

            return null;
        }

        $last = $candles[array_key_last($candles)];

        if (!$last instanceof Candle) {
            return null;
        }

        if ($profile !== null) {
            $policyOverride = array_merge($profile->policyOverride($strategySlug), $policyOverride ?? []);
        }

        $raw = $strategy->analyze($symbol, $timeframe, $candles);
        $result = $this->policy->apply($raw, $strategySlug, $policyOverride);
        $minConfidence = $profile?->minSignalConfidence ?? $this->minConfidenceFor($strategySlug);

        if (!$result->isTrade() || $result->confidence < $minConfidence) {
            return null;
        }

        $executionMode = $this->policy->executionMode($policyOverride);
        $experimentKey = $this->policy->experimentKey($strategySlug, $policyOverride);

        if ($strategyId < 1) {
            $this->logger->event('Signal skipped: invalid strategy id', [
                'symbol' => $symbol,
                'strategy' => $strategySlug,
                'strategy_id' => $strategyId,
            ]);
            return null;
        }

        if (!$this->risk->canOpen($symbol, $strategySlug, $experimentKey, $profile, $result->direction)) {
            $block = $this->risk->canOpenBlockReason($symbol, $strategySlug, $experimentKey, $profile, $result->direction);
            $this->logger->event('Signal skipped: risk canOpen blocked', array_merge([
                'label' => StrategyFactory::baseSlug($strategySlug) === 'ai' ? 'ai_strategy' : null,
                'symbol' => strtoupper($symbol),
                'strategy' => $strategySlug,
                'mode' => $profile?->mode,
                'experiment_key' => $experimentKey,
                'block_reason' => $block['reason'] ?? 'unknown',
            ], is_array($block['context'] ?? null) ? $block['context'] : []));
            return null;
        }

        if ($this->positions->existsDuplicate(
            $symbol,
            $timeframe,
            $strategyId,
            $last->openTime,
            $result->direction,
            $experimentKey
        )) {
            $this->logger->event('Signal skipped: duplicate candle signal', [
                'label' => StrategyFactory::baseSlug($strategySlug) === 'ai' ? 'ai_strategy' : null,
                'symbol' => strtoupper($symbol),
                'strategy' => $strategySlug,
                'experiment_key' => $experimentKey,
            ]);
            return null;
        }

        try {
            $overrides = array_merge(
                $profile?->planOverrides() ?? [],
                $this->planOverrides($strategySlug, $result),
                ['symbol' => $symbol]
            );
            $planEntry = $result->entry ?? $last->close;
            $plan = $this->risk->plan($result->direction, $planEntry, $candles, null, $overrides);
        } catch (\Throwable $exception) {
            $this->logger->exception('Risk plan failed', $exception, ['symbol' => $symbol]);
            return null;
        }

        $aiMeta = [
            'ai_reviewed' => false,
            'ai_decision' => null,
            'ai_adjusted' => false,
            'ai_labels' => [],
            'ai_rationale' => null,
            'ai_review_id' => null,
        ];
        $side = $result->direction;
        $entry = $plan->entry;
        $stopLoss = $plan->stopLoss;
        $takeProfit = $plan->takeProfit;
        $confidence = $result->confidence;
        $reasons = $result->reasons;

        // AI analyst position checking removed per user request: execute open directly without AI hold/review gate.
        return $this->executeOpen(
            $symbol,
            $timeframe,
            $strategyId,
            $strategySlug,
            $side,
            $confidence,
            $reasons,
            $last->openTime,
            $plan,
            $entry,
            $stopLoss,
            $takeProfit,
            $executionMode,
            $experimentKey,
            $aiMeta
        );
    }



    /**
     * @param array<string, mixed> $entry
     */
    public function openFromPending(array $entry, float $fillPrice, ?TradingProfile $profile = null): ?Position
    {
        $symbol = strtoupper((string) ($entry['symbol'] ?? ''));
        $timeframe = (string) ($entry['timeframe'] ?? '');
        $strategyId = (int) ($entry['strategy_id'] ?? 0);
        $strategySlug = (string) ($entry['strategy_slug'] ?? 'unknown');
        $side = (string) ($entry['side'] ?? '');
        $experimentKey = (string) ($entry['experiment_key'] ?? 'live');
        $stopLoss = (float) ($entry['stop_loss'] ?? 0);
        $takeProfit = (float) ($entry['take_profit'] ?? 0);
        $confidence = (int) ($entry['confidence'] ?? 0);
        $riskReward = (float) ($entry['risk_reward'] ?? 2.0);
        $leverage = (int) ($entry['leverage'] ?? 10);
        $reasons = is_array($entry['reasons'] ?? null) ? $entry['reasons'] : [];

        if ($symbol === '' || $timeframe === '' || $strategyId < 1 || !in_array($side, ['LONG', 'SHORT'], true)) {
            return null;
        }

        if ($strategySlug === 'ny_session' && ($profile === null || !$profile->isPaper())) {
            $this->logger->event('Pending entry skipped: ny_session is paper-only', [
                'symbol' => $symbol,
                'strategy' => $strategySlug,
                'mode' => $profile?->mode,
            ]);

            return null;
        }

        if (!$this->risk->canOpen($symbol, $strategySlug, $experimentKey, $profile, $side)) {
            return null;
        }

        $candleOpenTime = (int) ($entry['candle_open_time'] ?? 0);
        if ($candleOpenTime > 0 && $this->positions->existsDuplicate(
            $symbol,
            $timeframe,
            $strategyId,
            $candleOpenTime,
            $side,
            $experimentKey
        )) {
            return null;
        }

        $breakEvenPrice = ToobitFuturesCostModel::standard()->breakEvenPrice($side, $fillPrice);
        if ($takeProfit > 0.0 && $breakEvenPrice > 0.0) {
            $minBuffer = max($breakEvenPrice * 0.001, 1e-12);
            if ($side === 'LONG' && $takeProfit <= $breakEvenPrice) {
                $takeProfit = $breakEvenPrice + $minBuffer;
            } elseif ($side === 'SHORT' && $takeProfit >= $breakEvenPrice) {
                $takeProfit = max($breakEvenPrice * 0.5, $breakEvenPrice - $minBuffer);
            }
        }

        $distance = abs($fillPrice - $stopLoss);
        $riskReward = $distance > 0.0 && $takeProfit > 0.0 ? abs($takeProfit - $fillPrice) / $distance : $riskReward;
        $plan = new TradePlan(
            $side,
            $fillPrice,
            $stopLoss,
            $takeProfit,
            $riskReward,
            $leverage,
            $distance,
            0.0,
            isset($entry['quantity']) ? (float) $entry['quantity'] : null,
            isset($entry['position_size']) ? (float) $entry['position_size'] : 0.0
        );

        $executionMode = str_starts_with($experimentKey, 'sim:')
            ? 'sim'
            : ($profile?->mode === 'live' ? 'live' : 'sim');

        return $this->executeOpen(
            $symbol,
            $timeframe,
            $strategyId,
            $strategySlug,
            $side,
            $confidence,
            $reasons,
            $candleOpenTime > 0 ? $candleOpenTime : (int) (microtime(true) * 1000),
            $plan,
            $fillPrice,
            $stopLoss,
            $takeProfit,
            $executionMode,
            $experimentKey,
            [
                'ai_reviewed' => true,
                'ai_decision' => AiDecision::WAIT,
                'ai_adjusted' => true,
                'ai_labels' => is_array($entry['labels'] ?? null) ? $entry['labels'] : [],
                'ai_rationale' => $entry['rationale'] ?? null,
                'ai_review_id' => isset($entry['review_id']) ? (int) $entry['review_id'] : null,
                'take_profit_2' => isset($entry['take_profit_2']) ? (float) $entry['take_profit_2'] : null,
                'take_profit_3' => isset($entry['take_profit_3']) ? (float) $entry['take_profit_3'] : null,
            ]
        );
    }

    public function analyzeOnly(
        string $symbol,
        string $timeframe,
        array $candles,
        StrategyInterface $strategy,
        ?string $strategySlug = null,
        ?array $policyOverride = null
    ): StrategyResult {
        $raw = $strategy->analyze($symbol, $timeframe, $candles);
        $slug = $strategySlug ?? $strategy->slug();

        return $this->policy->apply($raw, $slug, $policyOverride);
    }

    /**
     * @param array<string, mixed> $aiMeta
     * @param list<string> $reasons
     */
    private function executeOpen(
        string $symbol,
        string $timeframe,
        int $strategyId,
        string $strategySlug,
        string $side,
        int $confidence,
        array $reasons,
        int $candleOpenTime,
        TradePlan $plan,
        float $entry,
        float $stopLoss,
        float $takeProfit,
        ?string $executionMode,
        string $experimentKey,
        array $aiMeta
    ): ?Position {
        $exchangeOrderId = null;
        $exchangeSymbol = null;
        $quantity = $plan->quantity;
        $marginMode = null;
        $openFee = null;
        $configuredSize = $this->config->get('trading.position_size', 100.0);
        if ($plan->margin > 0) {
            $positionSize = $plan->margin;
        } else {
            $positionSize = (float) $configuredSize;
        }

        $adjustedPlan = $this->planWithLevels($side, $entry, $stopLoss, $takeProfit, $plan);

        try {
            $order = null;
            $preferLive = $this->risk->liveEnabled();
            $effectivePaper = $executionMode === 'sim'
                || ($executionMode === null && !$preferLive);

            $liveAllowed = $this->modeResolver?->canExecuteLiveOrders()
                ?? false;

            if ($this->modeResolver?->isDisabled()) {
                $this->logger->warning('Open blocked: trading disabled or kill switch', [
                    'symbol' => $symbol,
                    'strategy' => $strategySlug,
                ]);
                echo '  OPEN SKIPPED: trading disabled or kill switch' . PHP_EOL;
                return null;
            }

            if ($executionMode === 'sim' || ($executionMode === null && $effectivePaper)) {
                $order = null;
                if ($entry > 0.0 && ($quantity ?? 0.0) > 0.0) {
                    $openFee = -abs(ToobitFuturesCostModel::standard()->openFeeUsdt($entry * (float) $quantity));
                }
            } elseif (($executionMode === 'live' || ($executionMode === null && $preferLive)) && $liveAllowed) {
                if (!$this->live->hasLiveExchange()) {
                    $this->logger->warning('Live execution requested but exchange credentials missing', [
                        'symbol' => $symbol,
                        'strategy' => $strategySlug,
                    ]);
                    echo '  LIVE OPEN SKIPPED: missing API credentials' . PHP_EOL;
                    return null;
                }
                $order = $this->live->open(strtoupper($symbol), $side, $adjustedPlan, true);
                if ($order === null) {
                    $this->logger->warning('Forced live open returned null', [
                        'symbol' => $symbol,
                        'strategy' => $strategySlug,
                    ]);
                    echo '  LIVE OPEN FAILED: exchange returned null' . PHP_EOL;
                    return null;
                }
            } elseif ($executionMode === 'live' || ($executionMode === null && $preferLive)) {
                $this->logger->warning('Live open blocked: requires TRADING_ENABLED=true and TRADING_MODE=live', [
                    'symbol' => $symbol,
                    'strategy' => $strategySlug,
                    'status' => $this->modeResolver?->status(),
                ]);
                echo '  LIVE OPEN BLOCKED: TRADING_ENABLED=true AND TRADING_MODE=live required' . PHP_EOL;
                // Fall through to paper persistence when paper path is allowed.
                $order = null;
                if (!($this->modeResolver?->canExecutePaper() ?? $effectivePaper)) {
                    return null;
                }
            } else {
                // Legacy fallback: never call live unless dual gate passes.
                $order = null;
            }

            if ($order !== null) {
                $exchangeOrderId = $order->id;
                $exchangeSymbol = (string) ($order->metadata['exchange_symbol'] ?? null);
                $resolvedQty = (float) ($order->metadata['sized_quantity'] ?? $order->filledQuantity ?? $order->quantity ?? 0);
                if ($resolvedQty > 0) {
                    $quantity = $resolvedQty;
                }
                if ($order->price !== null && $order->price > 0) {
                    $entry = $order->price;
                }
                if (isset($order->metadata['position_size']) && (float) $order->metadata['position_size'] > 0) {
                    $positionSize = (float) $order->metadata['position_size'];
                }
                if (isset($order->metadata['effective_take_profit']) && (float) $order->metadata['effective_take_profit'] > 0.0) {
                    $takeProfit = (float) $order->metadata['effective_take_profit'];
                }
                if ($entry > 0.0 && (float) ($quantity ?? 0.0) > 0.0) {
                    $openFee = -abs(ToobitFuturesCostModel::standard()->openFeeUsdt($entry * (float) $quantity));
                }
                $marginMode = 'ISOLATED';
                echo '  LIVE ORDER ' . $order->side
                    . ' id=' . $order->id
                    . ' status=' . $order->status
                    . ' qty=' . $quantity
                    . ' entry=' . $entry
                    . ' size=' . $positionSize
                    . PHP_EOL;
            }
        } catch (\Throwable $exception) {
            $this->logger->exception('Live open failed', $exception, [
                'symbol' => $symbol,
                'strategy' => $strategySlug,
            ]);
            echo '  LIVE OPEN FAILED: ' . $exception->getMessage() . PHP_EOL;
            return null;
        }

        try {
            $position = $this->paper->open([
                'symbol' => strtoupper($symbol),
                'side' => $side,
                'timeframe' => $timeframe,
                'strategy_id' => $strategyId,
                'confidence' => $confidence,
                'risk_reward' => $adjustedPlan->riskReward,
                'leverage' => $adjustedPlan->leverage,
                'reasons' => $reasons,
                'candle_open_time' => $candleOpenTime,
                'entry_price' => $entry,
                'stop_loss' => $stopLoss,
                'take_profit' => $takeProfit,
                'take_profit_2' => isset($aiMeta['take_profit_2']) && (float) $aiMeta['take_profit_2'] > 0
                    ? (float) $aiMeta['take_profit_2']
                    : null,
                'take_profit_3' => isset($aiMeta['take_profit_3']) && (float) $aiMeta['take_profit_3'] > 0
                    ? (float) $aiMeta['take_profit_3']
                    : null,
                'current_price' => $entry,
                'strategy_slug' => $strategySlug,
                'quantity' => $quantity,
                'open_fee' => $openFee,
                'exchange_order_id' => $exchangeOrderId,
                'exchange_symbol' => $exchangeSymbol,
                'margin_mode' => $marginMode,
                'experiment_key' => $experimentKey,
                'position_size' => $positionSize,
                'ai_reviewed' => !empty($aiMeta['ai_reviewed']),
                'ai_decision' => $aiMeta['ai_decision'] ?? null,
                'ai_adjusted' => !empty($aiMeta['ai_adjusted']),
                'ai_labels' => $aiMeta['ai_labels'] ?? [],
                'ai_rationale' => $aiMeta['ai_rationale'] ?? null,
                'ai_review_id' => $aiMeta['ai_review_id'] ?? null,
            ]);
        } catch (DuplicatePositionException) {
            return null;
        }

        try {
            $message = $this->notifications->sendMessage($this->formatter->opened($position));
            $this->positions->setTelegramMessageId($position->id, $message->id);
            $position = $position->withTelegramMessageId($message->id);
        } catch (\Throwable $exception) {
            $this->logger->exception('Telegram signal failed', $exception, ['symbol' => $symbol]);
            echo '  TELEGRAM FAILED: ' . $exception->getMessage() . PHP_EOL;
        }

        $modeLabel = $executionMode ?? ($this->risk->isPaperMode() ? 'paper' : 'live');
        $breakEvenPrice = ToobitFuturesCostModel::standard()->breakEvenPrice(
            $position->side,
            $position->entryPrice,
            (float) ($position->quantity ?? 0.0),
            $position->openFee,
            (float) ($position->fundingFee ?? 0.0)
        );
        $this->logger->event('Position opened', [
            'position_id' => $position->id,
            'symbol' => $position->symbol,
            'side' => $position->side,
            'entry_price' => $position->entryPrice,
            'break_even_price' => $breakEvenPrice,
            'open_fee' => $position->openFee,
            'stop_loss' => $position->stopLoss,
            'take_profit' => $position->takeProfit,
            'leverage' => $position->leverage,
            'quantity' => $position->quantity,
            'margin' => $positionSize,
            'confidence' => $position->confidence,
            'strategy' => $strategySlug,
            'timeframe' => $position->timeframe,
            'experiment_key' => $experimentKey,
            'mode' => $modeLabel,
            'exchange_order_id' => $exchangeOrderId,
            'exchange_symbol' => $exchangeSymbol,
            'label' => !empty($aiMeta['ai_reviewed']) ? 'ai_analyst' : null,
            'ai_decision' => $aiMeta['ai_decision'] ?? null,
            'ai_labels' => $aiMeta['ai_labels'] ?? [],
            'ai_adjusted' => !empty($aiMeta['ai_adjusted']),
        ]);

        return $position;
    }

    private function planWithLevels(
        string $side,
        float $entry,
        float $stopLoss,
        float $takeProfit,
        TradePlan $base
    ): TradePlan {
        $distance = abs($entry - $stopLoss);
        $rr = $distance > 0 ? abs($takeProfit - $entry) / $distance : $base->riskReward;

        return new TradePlan(
            $side,
            $entry,
            $stopLoss,
            $takeProfit,
            $rr,
            $base->leverage,
            $distance,
            $base->atr,
            $base->quantity,
            $base->margin
        );
    }

    private function minConfidenceFor(string $strategySlug): int
    {
        $strategyConfig = (array) $this->config->get('strategies.' . $strategySlug, []);
        if (isset($strategyConfig['min_signal_confidence']) && is_numeric($strategyConfig['min_signal_confidence'])) {
            return (int) $strategyConfig['min_signal_confidence'];
        }

        return (int) $this->config->get('trading.min_signal_confidence', 70);
    }

    /**
     * @return array<string, mixed>
     */
    private function planOverrides(string $strategySlug, StrategyResult $result): array
    {
        $overrides = [];
        $overrides['confidence'] = $result->confidence;
        if ($result->riskReward !== null) {
            $overrides['risk_reward'] = $result->riskReward;
        }
        if ($result->stopLoss !== null) {
            $overrides['stop_loss'] = $result->stopLoss;
        }
        if ($result->takeProfit !== null) {
            $overrides['take_profit'] = $result->takeProfit;
        }
        if (isset($result->metadata['atr_sl_multiplier'])) {
            $overrides['atr_sl_multiplier'] = (float) $result->metadata['atr_sl_multiplier'];
        }
        if (isset($result->metadata['leverage']) && is_numeric($result->metadata['leverage'])) {
            $overrides['default_leverage'] = (int) $result->metadata['leverage'];
        }

        $strategyConfig = (array) $this->config->get('strategies.' . $strategySlug, []);
        if (isset($strategyConfig['position_size']) && is_numeric($strategyConfig['position_size'])) {
            $overrides['position_size'] = (float) $strategyConfig['position_size'];
        }
        if (isset($strategyConfig['leverage']) && is_numeric($strategyConfig['leverage'])
            && !isset($overrides['default_leverage'])
        ) {
            $overrides['default_leverage'] = (int) $strategyConfig['leverage'];
        }
        if (isset($strategyConfig['atr_sl_multiplier']) && is_numeric($strategyConfig['atr_sl_multiplier'])
            && !isset($overrides['atr_sl_multiplier'])
        ) {
            $overrides['atr_sl_multiplier'] = (float) $strategyConfig['atr_sl_multiplier'];
        }
        if (isset($strategyConfig['risk_reward']) && is_numeric($strategyConfig['risk_reward'])
            && !isset($overrides['risk_reward'])
        ) {
            $overrides['risk_reward'] = (float) $strategyConfig['risk_reward'];
        }

        return $overrides;
    }
}
