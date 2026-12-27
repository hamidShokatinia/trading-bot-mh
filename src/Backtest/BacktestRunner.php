<?php

declare(strict_types=1);

namespace TradingBot\Backtest;

use TradingBot\Data\Candle;
use TradingBot\Data\ToobitHistoryStore;
use TradingBot\Signals\SignalEngine;
use TradingBot\Strategies\HigherTimeframeAware;
use TradingBot\Strategies\StrategyFactory;
use TradingBot\Strategies\StrategyInterface;
use TradingBot\Strategies\StrategyResult;

/**
 * In-memory historical replay for signal strategies (no DB / paper / live side effects).
 */
final class BacktestRunner
{
    public const ALLOWED_STRATEGIES = ['ny_session'];
    public const TIMEFRAME = '5m';
    public const NY_TIMEFRAME = '1m';
    public const NY_WINDOW_BARS = 900;
    public const STARTING_EQUITY = 10000.0;
    public const RISK_FRACTION = 0.01;
    public const WARMUP_BARS = 80;
    public const WINDOW_BARS = 250;
    public const ENTRY_TTL_BARS = 3;
    public const MIN_DAYS = 1;
    public const MAX_DAYS = 30;

    /**
     * @param (callable(string, string, array, StrategyInterface, string): StrategyResult)|null $analyzer
     */
    public function __construct(
        private readonly ?ToobitHistoryStore $history = null,
        private readonly ?StrategyFactory $factory = null,
        private readonly ?SignalEngine $signals = null,
        private readonly mixed $analyzer = null,
    ) {
    }

    /**
     * @param list<string> $strategySlugs
     * @return array<string, mixed>
     */
    public function run(string $symbol, int $days, array $strategySlugs): array
    {
        if ($this->history === null || $this->factory === null) {
            throw new \RuntimeException('BacktestRunner is missing history store or strategy factory.');
        }

        $symbol = strtoupper(trim($symbol));
        if ($symbol === '') {
            throw new \InvalidArgumentException('Symbol is required.');
        }

        $days = max(self::MIN_DAYS, min(self::MAX_DAYS, $days));
        $slugs = $this->normalizeSlugs($strategySlugs);
        $nyOnly = $slugs === ['ny_session'];
        $timeframe = $nyOnly ? self::NY_TIMEFRAME : self::TIMEFRAME;

        $candles = $this->history->history($symbol, $timeframe, $days, true);
        if (count($candles) < self::WARMUP_BARS + 5) {
            throw new \RuntimeException(
                'Not enough candle history for backtest on ' . $symbol
                . ' (need at least ' . (self::WARMUP_BARS + 5) . ' bars of ' . $timeframe . ').'
            );
        }

        $higherByTf = $nyOnly ? [] : [
            '1h' => $this->history->history($symbol, '1h', $days, true),
            '15m' => $this->history->history($symbol, '15m', $days, true),
        ];

        $strategies = [];
        foreach ($slugs as $slug) {
            $strategies[$slug] = $this->factory->make($slug);
        }

        return $this->simulate($symbol, $timeframe, $candles, $higherByTf, $strategies, $days);
    }

    /**
     * Core bar-walk used by production run() and unit tests.
     *
     * @param list<Candle> $candles5m
     * @param array<string, list<Candle>> $higherByTf
     * @param array<string, StrategyInterface> $strategies
     * @return array<string, mixed>
     */
    public function simulate(
        string $symbol,
        string $timeframe,
        array $candles5m,
        array $higherByTf,
        array $strategies,
        ?int $days = null
    ): array {
        $symbol = strtoupper(trim($symbol));
        $n = count($candles5m);
        $riskAmount = self::STARTING_EQUITY * self::RISK_FRACTION;

        $states = [];
        foreach ($strategies as $slug => $strategy) {
            $states[$slug] = [
                'strategy' => $strategy,
                'open' => null,
                'pending' => null,
                'trades' => [],
                'equity' => self::STARTING_EQUITY,
                'peak' => self::STARTING_EQUITY,
                'max_drawdown' => 0.0,
                'equity_curve' => [
                    [
                        'time' => $candles5m[0]->openTime,
                        'equity' => self::STARTING_EQUITY,
                    ],
                ],
            ];
        }

        for ($i = self::WARMUP_BARS; $i < $n; $i++) {
            $bar = $candles5m[$i];
            $closeTime = $bar->closeTime > 0 ? $bar->closeTime : $bar->openTime;

            foreach ($states as $slug => &$state) {
                if ($state['open'] !== null) {
                    $closed = $this->tryExit($state['open'], $bar);
                    if ($closed !== null) {
                        $this->recordClosedTrade($state, $closed, $riskAmount, $bar->openTime);
                        $state['open'] = null;
                    }
                }

                if ($state['open'] === null && $state['pending'] !== null) {
                    $filled = $this->tryFillPending($state['pending'], $bar, $i);
                    if ($filled === 'filled') {
                        $meta = is_array($state['pending']['metadata'] ?? null) ? $state['pending']['metadata'] : [];
                        $state['open'] = [
                            'side' => $state['pending']['side'],
                            'entry' => $state['pending']['entry'],
                            'stop_loss' => $state['pending']['stop_loss'],
                            'initial_sl' => $state['pending']['stop_loss'],
                            'take_profit' => $state['pending']['take_profit'],
                            'entry_time' => $bar->openTime,
                            'entry_index' => $i,
                            'confidence' => $state['pending']['confidence'],
                            'reasons' => $state['pending']['reasons'],
                            'metadata' => $meta,
                            'tp1_filled' => false,
                            'tp1' => (float) ($meta['tp1'] ?? $state['pending']['take_profit']),
                            'tp2' => (float) ($meta['tp2'] ?? 0.0),
                        ];
                        $state['pending'] = null;
                    } elseif ($filled === 'expired') {
                        $state['pending'] = null;
                    }
                }

                if ($state['open'] !== null || $state['pending'] !== null) {
                    continue;
                }

                $window = $this->sliceWindow($candles5m, $i, $timeframe === self::NY_TIMEFRAME ? self::NY_WINDOW_BARS : self::WINDOW_BARS);
                $this->hydrateHigherTimeframes($state['strategy'], $higherByTf, $closeTime);

                $result = $this->analyzeResult(
                    $symbol,
                    $timeframe,
                    $window,
                    $state['strategy'],
                    $slug
                );

                if (!$result->isTrade() || $result->entry === null || $result->stopLoss === null || $result->takeProfit === null) {
                    continue;
                }

                if (!$this->levelsValid($result)) {
                    continue;
                }

                $state['pending'] = [
                    'side' => $result->direction,
                    'entry' => (float) $result->entry,
                    'stop_loss' => (float) $result->stopLoss,
                    'take_profit' => (float) $result->takeProfit,
                    'signal_index' => $i,
                    'expires_at' => $i + self::ENTRY_TTL_BARS,
                    'confidence' => $result->confidence,
                    'reasons' => $result->reasons,
                    'metadata' => $result->metadata,
                ];
            }
            unset($state);
        }

        $lastBar = $candles5m[$n - 1];
        foreach ($states as $slug => &$state) {
            if ($state['open'] !== null) {
                $mark = $this->forceClose($state['open'], $lastBar);
                $this->recordClosedTrade($state, $mark, $riskAmount, $lastBar->openTime);
                $state['open'] = null;
            }
            $state['pending'] = null;
        }
        unset($state);

        $strategyPayloads = [];
        foreach ($states as $slug => $state) {
            $strategyPayloads[] = [
                'slug' => $slug,
                'metrics' => $this->computeMetrics($state['trades'], $state['equity'], $state['max_drawdown']),
                'trades' => $state['trades'],
                'equity' => $state['equity_curve'],
            ];
        }

        return [
            'ok' => true,
            'symbol' => $symbol,
            'timeframe' => $timeframe,
            'days' => $days,
            'starting_equity' => self::STARTING_EQUITY,
            'risk_fraction' => self::RISK_FRACTION,
            'candles' => array_map(static fn (Candle $c): array => $c->toArray(), $candles5m),
            'strategies' => $strategyPayloads,
        ];
    }

    /**
     * @param list<Candle> $candles
     */
    private function analyzeResult(
        string $symbol,
        string $timeframe,
        array $candles,
        StrategyInterface $strategy,
        string $slug
    ): StrategyResult {
        if (is_callable($this->analyzer)) {
            return ($this->analyzer)($symbol, $timeframe, $candles, $strategy, $slug);
        }

        if ($this->signals === null) {
            throw new \RuntimeException('BacktestRunner is missing signal engine.');
        }

        return $this->signals->analyzeOnly($symbol, $timeframe, $candles, $strategy, $slug);
    }

    /**
     * @param list<string> $strategySlugs
     * @return list<string>
     */
    private function normalizeSlugs(array $strategySlugs): array
    {
        $out = [];
        foreach ($strategySlugs as $slug) {
            $slug = strtolower(trim((string) $slug));
            if ($slug === '' || !in_array($slug, self::ALLOWED_STRATEGIES, true)) {
                continue;
            }
            if (!in_array($slug, $out, true)) {
                $out[] = $slug;
            }
        }

        if ($out === []) {
            $out = self::ALLOWED_STRATEGIES;
        }

        return $out;
    }

    /**
     * @param list<Candle> $candles
     * @return list<Candle>
     */
    private function sliceWindow(array $candles, int $endIndex, ?int $windowBars = null): array
    {
        $windowBars ??= self::WINDOW_BARS;
        $start = max(0, $endIndex - $windowBars + 1);

        return array_values(array_slice($candles, $start, $endIndex - $start + 1));
    }

    /**
     * @param array<string, list<Candle>> $higherByTf
     */
    private function hydrateHigherTimeframes(StrategyInterface $strategy, array $higherByTf, int $asOfCloseMs): void
    {
        if (!$strategy instanceof HigherTimeframeAware) {
            return;
        }

        $sliced = [];
        foreach ($higherByTf as $tf => $candles) {
            $sliced[$tf] = array_values(array_filter(
                $candles,
                static fn (Candle $c): bool => $c->openTime <= $asOfCloseMs
                    && ($c->closeTime <= 0 || $c->closeTime <= $asOfCloseMs)
            ));
        }
        $strategy->setHigherTimeframes($sliced);
    }

    private function levelsValid(StrategyResult $result): bool
    {
        $entry = (float) $result->entry;
        $sl = (float) $result->stopLoss;
        $tp = (float) $result->takeProfit;
        if ($entry <= 0.0 || $sl <= 0.0 || $tp <= 0.0) {
            return false;
        }

        if ($result->direction === StrategyResult::LONG) {
            return $sl < $entry && $tp > $entry;
        }

        if ($result->direction === StrategyResult::SHORT) {
            return $sl > $entry && $tp < $entry;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $pending
     * @return 'filled'|'expired'|'wait'
     */
    private function tryFillPending(array $pending, Candle $bar, int $barIndex): string
    {
        if ($barIndex > (int) $pending['expires_at']) {
            return 'expired';
        }

        $entry = (float) $pending['entry'];
        $side = (string) $pending['side'];

        if ($side === StrategyResult::LONG && $bar->low <= $entry) {
            return 'filled';
        }
        if ($side === StrategyResult::SHORT && $bar->high >= $entry) {
            return 'filled';
        }

        if ($barIndex === (int) $pending['expires_at']) {
            return 'expired';
        }

        return 'wait';
    }

    /**
     * @param array<string, mixed> $open
     * @return array<string, mixed>|null
     */
    private function tryExit(array &$open, Candle $bar): ?array
    {
        $side = (string) $open['side'];
        $sl = (float) $open['stop_loss'];
        $tp = (float) $open['take_profit'];
        $entry = (float) $open['entry'];
        $tp2 = (float) ($open['tp2'] ?? 0.0);
        $tp1 = (float) ($open['tp1'] ?? $tp);
        $isPartial = $tp2 > 0.0;

        if ($side === StrategyResult::LONG) {
            if ($isPartial && empty($open['tp1_filled'])) {
                $hitSl = $bar->low <= $sl;
                $hitTp1 = $bar->high >= $tp1;

                if ($hitSl && $hitTp1) {
                    // Ambiguity: stop loss priority
                    return $this->closeTrade($open, $sl, $bar->openTime, 'LOSS', 'stop_loss');
                }
                if ($hitSl) {
                    return $this->closeTrade($open, $sl, $bar->openTime, 'LOSS', 'stop_loss');
                }
                if ($hitTp1) {
                    // TP1 hit (50% filled at 1R). Move SL to breakeven (entry), target TP2
                    $open['tp1_filled'] = true;
                    $open['stop_loss'] = $entry;
                    $open['take_profit'] = $tp2;

                    // If same candle also hits TP2, close at full target (blended 1.5R)
                    if ($bar->high >= $tp2) {
                        return $this->closeTrade($open, $tp2, $bar->openTime, 'WIN', 'take_profit_2', 1.5);
                    }
                    return null; // Position remains open with SL at breakeven
                }
                return null;
            }

            if ($isPartial && !empty($open['tp1_filled'])) {
                $hitBe = $bar->low <= $sl;
                $hitTp2 = $bar->high >= $tp2;

                if ($hitBe && $hitTp2) {
                    // Same-bar ambiguity: breakeven SL takes priority
                    return $this->closeTrade($open, $sl, $bar->openTime, 'WIN', 'breakeven_after_tp1', 0.5);
                }
                if ($hitBe) {
                    return $this->closeTrade($open, $sl, $bar->openTime, 'WIN', 'breakeven_after_tp1', 0.5);
                }
                if ($hitTp2) {
                    return $this->closeTrade($open, $tp2, $bar->openTime, 'WIN', 'take_profit_2', 1.5);
                }
                return null;
            }

            $hitSl = $bar->low <= $sl;
            $hitTp = $bar->high >= $tp;
        } else {
            $hitSl = $bar->high >= $sl;
            $hitTp = $bar->low <= $tp;
        }

        if ($hitSl && $hitTp) {
            // Same-bar ambiguity: stop takes priority.
            return $this->closeTrade($open, $sl, $bar->openTime, 'LOSS', 'stop_loss');
        }
        if ($hitSl) {
            return $this->closeTrade($open, $sl, $bar->openTime, 'LOSS', 'stop_loss');
        }
        if ($hitTp) {
            return $this->closeTrade($open, $tp, $bar->openTime, 'WIN', 'take_profit');
        }

        return null;
    }

    /**
     * @param array<string, mixed> $open
     * @return array<string, mixed>
     */
    private function forceClose(array $open, Candle $bar): array
    {
        $exit = $bar->close;
        $side = (string) $open['side'];
        $entry = (float) $open['entry'];
        $initialSl = (float) ($open['initial_sl'] ?? $open['stop_loss']);

        if (!empty($open['tp1_filled'])) {
            $unrealizedR = $this->rMultiple($side, $entry, $initialSl, $exit);
            $r = 0.5 + (0.5 * $unrealizedR);
            $result = $r > 0.0 ? 'WIN' : ($r < 0.0 ? 'LOSS' : 'BREAKEVEN');
            return $this->closeTrade($open, $exit, $bar->openTime, $result, 'mark_to_close', round($r, 4));
        }

        $r = $this->rMultiple($side, $entry, $initialSl, $exit);
        $result = $r > 0.0 ? 'WIN' : ($r < 0.0 ? 'LOSS' : 'BREAKEVEN');

        return $this->closeTrade($open, $exit, $bar->openTime, $result, 'mark_to_close');
    }

    /**
     * @param array<string, mixed> $open
     * @return array<string, mixed>
     */
    private function closeTrade(array $open, float $exit, int $exitTime, string $result, string $exitReason, ?float $overrideR = null): array
    {
        $side = (string) $open['side'];
        $entry = (float) $open['entry'];
        $sl = (float) ($open['initial_sl'] ?? $open['stop_loss']);
        $r = $overrideR ?? $this->rMultiple($side, $entry, $sl, $exit);

        return [
            'side' => $side,
            'entry' => $entry,
            'exit' => $exit,
            'stop_loss' => (float) $open['stop_loss'],
            'take_profit' => (float) $open['take_profit'],
            'entry_time' => (int) $open['entry_time'],
            'exit_time' => $exitTime,
            'result' => $result,
            'exit_reason' => $exitReason,
            'r_multiple' => round($r, 4),
            'confidence' => (int) ($open['confidence'] ?? 0),
            'reasons' => is_array($open['reasons'] ?? null) ? $open['reasons'] : [],
        ];
    }

    private function rMultiple(string $side, float $entry, float $stopLoss, float $exit): float
    {
        $risk = abs($entry - $stopLoss);
        if ($risk <= 0.0) {
            return 0.0;
        }

        if ($side === StrategyResult::LONG) {
            return ($exit - $entry) / $risk;
        }

        return ($entry - $exit) / $risk;
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $trade
     */
    private function recordClosedTrade(array &$state, array $trade, float $riskAmount, int $equityTime): void
    {
        $pnl = ((float) $trade['r_multiple']) * $riskAmount;
        $trade['pnl'] = round($pnl, 4);
        $state['trades'][] = $trade;
        $state['equity'] = round($state['equity'] + $pnl, 4);
        if ($state['equity'] > $state['peak']) {
            $state['peak'] = $state['equity'];
        }
        $dd = $state['peak'] > 0.0
            ? ($state['peak'] - $state['equity']) / $state['peak']
            : 0.0;
        if ($dd > $state['max_drawdown']) {
            $state['max_drawdown'] = $dd;
        }
        $state['equity_curve'][] = [
            'time' => $equityTime,
            'equity' => $state['equity'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $trades
     * @return array<string, mixed>
     */
    private function computeMetrics(array $trades, float $finalEquity, float $maxDrawdown): array
    {
        $wins = 0;
        $losses = 0;
        $breakevens = 0;
        $grossWinR = 0.0;
        $grossLossR = 0.0;
        $totalR = 0.0;

        foreach ($trades as $trade) {
            $r = (float) ($trade['r_multiple'] ?? 0.0);
            $totalR += $r;
            $result = (string) ($trade['result'] ?? '');
            if ($result === 'WIN') {
                $wins++;
                $grossWinR += max(0.0, $r);
            } elseif ($result === 'LOSS') {
                $losses++;
                $grossLossR += abs(min(0.0, $r));
            } else {
                $breakevens++;
            }
        }

        $total = count($trades);
        $decided = $wins + $losses;
        $winRate = $decided > 0 ? ($wins / $decided) * 100.0 : 0.0;
        $profitFactor = $grossLossR > 0.0
            ? $grossWinR / $grossLossR
            : ($grossWinR > 0.0 ? INF : 0.0);

        return [
            'total_trades' => $total,
            'wins' => $wins,
            'losses' => $losses,
            'breakevens' => $breakevens,
            'win_rate' => round($winRate, 2),
            'profit_factor' => is_finite($profitFactor) ? round($profitFactor, 4) : null,
            'total_r' => round($totalR, 4),
            'total_pnl' => round($finalEquity - self::STARTING_EQUITY, 4),
            'final_equity' => round($finalEquity, 4),
            'max_drawdown' => round($maxDrawdown * 100.0, 2),
            'return_pct' => round((($finalEquity / self::STARTING_EQUITY) - 1.0) * 100.0, 2),
        ];
    }
}
