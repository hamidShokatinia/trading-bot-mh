<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use Throwable;
use TradingBot\Data\Candle;
use TradingBot\Indicators\IndicatorCalculator;
use TradingBot\Risk\TradePlan;
use TradingBot\Strategies\StrategyResult;
use TradingBot\Support\AppTime;
use TradingBot\Support\Config;
use TradingBot\Support\Logger;
use TradingBot\Trading\TradingProfile;

final class AiAnalyst
{
    public function __construct(
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly GeminiClientInterface $client,
        private readonly AiReviewRepositoryInterface $reviews,
        private readonly PendingEntryRepositoryInterface $pending,
        private readonly IndicatorCalculator $indicators,
    ) {
    }

    public function isEnabled(?TradingProfile $profile = null): bool
    {
        return false;
    }

    /**
     * @param list<Candle> $candles
     */
    public function review(
        string $symbol,
        string $timeframe,
        array $candles,
        StrategyResult $result,
        TradePlan $plan,
        int $strategyId,
        string $strategySlug,
        string $experimentKey,
        ?TradingProfile $profile = null
    ): AiReviewOutcome {
        if (!$this->isEnabled($profile) || $candles === []) {
            return AiReviewOutcome::bypass();
        }

        $last = $candles[array_key_last($candles)];
        if (!$last instanceof Candle) {
            return AiReviewOutcome::bypass();
        }

        $fingerprint = self::fingerprint(
            $symbol,
            $timeframe,
            $strategyId,
            $last->openTime,
            $experimentKey
        );

        $cached = $this->reviews->findByFingerprint($fingerprint);
        if ($cached !== null) {
            return $this->outcomeFromStored($cached, $result->direction, $plan, true);
        }

        if (!$this->withinBudget()) {
            return $this->failOutcome(
                $fingerprint,
                $symbol,
                $timeframe,
                $strategyId,
                $experimentKey,
                $last->openTime,
                $result,
                $plan,
                'AI call budget exceeded'
            );
        }

        try {
            $decision = $this->callGemini($symbol, $timeframe, $candles, $result, $plan, $strategySlug);
        } catch (Throwable $exception) {
            $this->logger->exception('AI analyst call failed', $exception, [
                'label' => 'ai_analyst',
                'symbol' => $symbol,
                'strategy' => $strategySlug,
                'fingerprint' => $fingerprint,
            ]);

            return $this->failOutcome(
                $fingerprint,
                $symbol,
                $timeframe,
                $strategyId,
                $experimentKey,
                $last->openTime,
                $result,
                $plan,
                'AI call failed: ' . $exception->getMessage()
            );
        }

        $reviewId = $this->persistDecision(
            $fingerprint,
            $symbol,
            $timeframe,
            $strategyId,
            $experimentKey,
            $last->openTime,
            $result,
            $plan,
            $decision
        );

        $this->logger->event('AI analyst decision', [
            'label' => 'ai_analyst',
            'ai_decision' => $decision->decision,
            'ai_labels' => $decision->labels,
            'ai_adjusted' => $this->isAdjusted($result->direction, $plan, $decision),
            'fingerprint' => $fingerprint,
            'cached' => false,
            'symbol' => strtoupper($symbol),
            'strategy' => $strategySlug,
            'side' => $decision->side,
            'review_id' => $reviewId,
        ]);

        return $this->outcomeFromDecision($decision, $reviewId, $result->direction, $plan, false);
    }

    public function createPendingFromOutcome(
        AiReviewOutcome $outcome,
        string $fingerprint,
        string $symbol,
        string $timeframe,
        int $strategyId,
        string $strategySlug,
        string $experimentKey,
        int $candleOpenTime,
        StrategyResult $result,
        TradePlan $plan,
        array $reasons
    ): void {
        if (!$outcome->shouldWait() || $outcome->decision === null || $outcome->reviewId === null) {
            return;
        }

        if ($this->pending->findPendingByFingerprint($fingerprint) !== null) {
            return;
        }

        $decision = $outcome->decision;
        $maxCandles = max(1, (int) $this->config->get('ai.pending_max_candles', 3));
        $expiresAt = AppTime::fromUnix(time() + ($maxCandles * TimeframeSeconds::of($timeframe)));

        $this->pending->create([
            'review_id' => $outcome->reviewId,
            'fingerprint' => $fingerprint,
            'symbol' => strtoupper($symbol),
            'timeframe' => $timeframe,
            'strategy_id' => $strategyId,
            'strategy_slug' => $strategySlug,
            'experiment_key' => $experimentKey,
            'candle_open_time' => $candleOpenTime,
            'side' => $decision->side,
            'entry_price' => $decision->entryPrice,
            'stop_loss' => $decision->stopLoss,
            'take_profit' => $decision->takeProfit,
            'confidence' => $decision->confidence > 0 ? $decision->confidence : $result->confidence,
            'risk_reward' => $plan->riskReward,
            'leverage' => $plan->leverage,
            'quantity' => $plan->quantity,
            'position_size' => $plan->margin,
            'reasons' => $reasons,
            'labels' => $decision->labels,
            'rationale' => $decision->rationale,
            'expires_at' => $expiresAt,
        ]);

        $this->logger->event('AI pending entry created', [
            'label' => 'ai_analyst',
            'ai_decision' => AiDecision::WAIT,
            'ai_labels' => $decision->labels,
            'fingerprint' => $fingerprint,
            'symbol' => strtoupper($symbol),
            'entry_price' => $decision->entryPrice,
            'expires_at' => $expiresAt,
        ]);
    }

    public static function fingerprint(
        string $symbol,
        string $timeframe,
        int $strategyId,
        int $candleOpenTime,
        string $experimentKey
    ): string {
        return strtoupper($symbol) . '|' . $timeframe . '|' . $strategyId . '|' . $candleOpenTime . '|' . $experimentKey;
    }

    /**
     * @param list<Candle> $candles
     */
    private function callGemini(
        string $symbol,
        string $timeframe,
        array $candles,
        StrategyResult $result,
        TradePlan $plan,
        string $strategySlug
    ): AiDecision {
        $limit = max(10, min(80, (int) $this->config->get('ai.prompt_candle_limit', 40)));
        $slice = array_slice($candles, -$limit);
        $snapshot = $this->indicators->snapshot($candles, (array) $this->config->get('indicators', []));

        $bars = [];
        foreach ($slice as $candle) {
            if (!$candle instanceof Candle) {
                continue;
            }
            $bars[] = [
                't' => $candle->openTime,
                'o' => $candle->open,
                'h' => $candle->high,
                'l' => $candle->low,
                'c' => $candle->close,
                'v' => $candle->volume,
            ];
        }

        $payload = [
            'symbol' => strtoupper($symbol),
            'timeframe' => $timeframe,
            'strategy' => $strategySlug,
            'strategy_signal' => [
                'side' => $result->direction,
                'confidence' => $result->confidence,
                'reasons' => $result->reasons,
            ],
            'proposed_plan' => [
                'entry' => $plan->entry,
                'stop_loss' => $plan->stopLoss,
                'take_profit' => $plan->takeProfit,
                'risk_reward' => $plan->riskReward,
                'leverage' => $plan->leverage,
            ],
            'indicators' => $snapshot === null ? null : [
                'ema_fast' => $snapshot->emaFast,
                'ema_slow' => $snapshot->emaSlow,
                'ema_trend' => $snapshot->emaTrend,
                'rsi' => $snapshot->rsi,
                'macd' => $snapshot->macd,
                'macd_signal' => $snapshot->macdSignal,
                'atr' => $snapshot->atr,
                'adx' => $snapshot->adx,
                'trend' => $snapshot->trend,
            ],
            'candles' => $bars,
        ];

        $system = 'You are a crypto futures trade analyst. Review the proposed strategy entry. '
            . 'Decide APPROVE (enter now), REJECT (skip), or WAIT (better limit entry). '
            . 'You may flip LONG/SHORT and rewrite entry/stop_loss/take_profit. '
            . 'Keep rationale under 240 chars. Use short labels like overextended, htf_aligned, weak_volume. '
            . 'For LONG: stop_loss < entry < take_profit. For SHORT: take_profit < entry < stop_loss.';

        $user = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($user === false) {
            throw new \RuntimeException('Unable to encode AI prompt payload.');
        }

        $response = $this->client->reviewTrade(
            $system,
            $user,
            GeminiInteractionsClient::tradeReviewSchema()
        );

        $parsed = $response['parsed'];
        if (!is_array($parsed)) {
            throw new \RuntimeException('AI response was not valid JSON schema payload.');
        }

        $decision = AiDecision::fromArray(
            $parsed,
            $response['interaction_id'],
            $response['raw']
        );
        if ($decision === null) {
            throw new \RuntimeException('AI response failed validation.');
        }

        return $decision;
    }

    private function withinBudget(): bool
    {
        $maxPerHour = max(1, (int) $this->config->get('ai.max_calls_per_hour', 30));
        $minGap = max(0, (int) $this->config->get('ai.min_seconds_between_calls', 5));
        $since = AppTime::fromUnix(time() - 3600);
        if ($this->reviews->countApiCallsSince($since) >= $maxPerHour) {
            return false;
        }

        $last = $this->reviews->lastApiCallAt();
        if ($last !== null && $minGap > 0) {
            $lastUnix = AppTime::toUnix($last);
            if ($lastUnix > 0 && (time() - $lastUnix) < $minGap) {
                return false;
            }
        }

        return true;
    }

    private function failMode(): string
    {
        $mode = strtolower(trim((string) $this->config->get('ai.fail_mode', 'reject')));

        return $mode === 'pass' ? 'pass' : 'reject';
    }

    private function failOutcome(
        string $fingerprint,
        string $symbol,
        string $timeframe,
        int $strategyId,
        string $experimentKey,
        int $candleOpenTime,
        StrategyResult $result,
        TradePlan $plan,
        string $reason
    ): AiReviewOutcome {
        if ($this->failMode() === 'pass') {
            $this->logger->warning('AI analyst fail-open', [
                'label' => 'ai_analyst',
                'fingerprint' => $fingerprint,
                'reason' => $reason,
            ]);

            return AiReviewOutcome::bypass();
        }

        $decision = new AiDecision(
            AiDecision::REJECT,
            $result->direction,
            $plan->entry,
            $plan->stopLoss,
            $plan->takeProfit,
            0,
            ['ai_fail'],
            substr($reason, 0, 240)
        );

        $existing = $this->reviews->findByFingerprint($fingerprint);
        if ($existing !== null) {
            return $this->outcomeFromStored($existing, $result->direction, $plan, true);
        }

        $reviewId = $this->persistDecision(
            $fingerprint,
            $symbol,
            $timeframe,
            $strategyId,
            $experimentKey,
            $candleOpenTime,
            $result,
            $plan,
            $decision
        );

        $this->logger->event('AI analyst rejected (fail-closed)', [
            'label' => 'ai_analyst',
            'ai_decision' => AiDecision::REJECT,
            'ai_labels' => ['ai_fail'],
            'fingerprint' => $fingerprint,
            'cached' => false,
            'reason' => $reason,
        ]);

        return new AiReviewOutcome(AiReviewOutcome::REJECT, $decision, false, $reviewId, false);
    }

    private function persistDecision(
        string $fingerprint,
        string $symbol,
        string $timeframe,
        int $strategyId,
        string $experimentKey,
        int $candleOpenTime,
        StrategyResult $result,
        TradePlan $plan,
        AiDecision $decision
    ): int {
        return $this->reviews->create([
            'fingerprint' => $fingerprint,
            'symbol' => strtoupper($symbol),
            'timeframe' => $timeframe,
            'strategy_id' => $strategyId,
            'experiment_key' => $experimentKey,
            'candle_open_time' => $candleOpenTime,
            'strategy_side' => $result->direction,
            'strategy_entry' => $plan->entry,
            'strategy_stop_loss' => $plan->stopLoss,
            'strategy_take_profit' => $plan->takeProfit,
            'ai_decision' => $decision->decision,
            'ai_side' => $decision->side,
            'ai_entry' => $decision->entryPrice,
            'ai_stop_loss' => $decision->stopLoss,
            'ai_take_profit' => $decision->takeProfit,
            'ai_confidence' => $decision->confidence,
            'labels' => $decision->labels,
            'rationale' => $decision->rationale,
            'interaction_id' => $decision->interactionId,
            'raw_response' => $decision->rawResponse,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function outcomeFromStored(array $row, string $strategySide, TradePlan $plan, bool $cached): AiReviewOutcome
    {
        $decision = new AiDecision(
            (string) $row['ai_decision'],
            (string) $row['ai_side'],
            (float) $row['ai_entry'],
            (float) $row['ai_stop_loss'],
            (float) $row['ai_take_profit'],
            (int) $row['ai_confidence'],
            is_array($row['labels'] ?? null) ? $row['labels'] : [],
            (string) ($row['rationale'] ?? ''),
            isset($row['interaction_id']) ? (string) $row['interaction_id'] : null
        );

        $this->logger->info('AI analyst cache hit', [
            'label' => 'ai_analyst',
            'ai_decision' => $decision->decision,
            'ai_labels' => $decision->labels,
            'fingerprint' => (string) $row['fingerprint'],
            'cached' => true,
        ]);

        return $this->outcomeFromDecision(
            $decision,
            (int) $row['id'],
            $strategySide,
            $plan,
            $cached
        );
    }

    private function outcomeFromDecision(
        AiDecision $decision,
        int $reviewId,
        string $strategySide,
        TradePlan $plan,
        bool $cached
    ): AiReviewOutcome {
        $adjusted = $this->isAdjusted($strategySide, $plan, $decision);
        $action = match ($decision->decision) {
            AiDecision::APPROVE => AiReviewOutcome::APPROVE,
            AiDecision::WAIT => AiReviewOutcome::WAIT,
            default => AiReviewOutcome::REJECT,
        };

        return new AiReviewOutcome($action, $decision, $cached, $reviewId, $adjusted);
    }

    private function isAdjusted(string $strategySide, TradePlan $plan, AiDecision $decision): bool
    {
        if ($decision->side !== $strategySide) {
            return true;
        }

        $eps = max(abs($plan->entry) * 1e-6, 1e-8);

        return abs($decision->entryPrice - $plan->entry) > $eps
            || abs($decision->stopLoss - $plan->stopLoss) > $eps
            || abs($decision->takeProfit - $plan->takeProfit) > $eps;
    }
}
