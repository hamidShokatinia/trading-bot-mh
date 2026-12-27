<?php

declare(strict_types=1);

namespace TradingBot\Strategies;

use TradingBot\Data\Candle;
use TradingBot\Strategies\NySession\NySessionClock;

/**
 * Paper NY-session setup from the SS/ICT reel:
 * mark 04:00-08:30 NY high/low, wait for a 09:30-11:00 touch,
 * take the structure shift, then enter on the next swing break.
 */
final class NySessionStrategy implements StrategyInterface
{
    use GeneratesFromAnalyze;

    public function __construct(
        private readonly array $params = [],
    ) {
    }

    public function slug(): string
    {
        return 'ny_session';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function analyze(string $symbol, string $timeframe, array $candles): StrategyResult
    {
        if (strtolower(trim($timeframe)) !== '1m') {
            return StrategyResult::none(['NY session confirms on 1m candles']);
        }

        $nowMs = isset($this->params['now_ms']) ? (int) $this->params['now_ms'] : null;
        $closed = MartingaleStrategy::closedCandles($candles, '1m', $nowMs);
        if (count($closed) < 30) {
            return StrategyResult::none(['Insufficient 1m history for the NY session']);
        }

        $last = $closed[array_key_last($closed)];
        $sessionNy = NySessionClock::at($last->openTime);
        if (!NySessionClock::isWeekday($sessionNy)) {
            return StrategyResult::none(['NY session trades weekdays only']);
        }
        if (!NySessionClock::inTradeWindow($sessionNy)) {
            return StrategyResult::none(['Outside 09:30-11:00 New York']);
        }

        $sessionDate = $sessionNy->format('Y-m-d');
        $day = [];
        foreach ($closed as $index => $candle) {
            $ny = NySessionClock::at($candle->openTime);
            if ($ny->format('Y-m-d') === $sessionDate) {
                $day[] = ['index' => $index, 'candle' => $candle, 'ny' => $ny];
            }
        }

        $range = $this->range($day);
        if ($range === null) {
            return StrategyResult::none(['04:00-08:30 NY range is not complete']);
        }

        $setup = $this->findSetup($closed, $day, $range);
        if ($setup === null) {
            return StrategyResult::none(['No NY session propulsion entry on the latest candle'], [
                'range_high' => $range['high'],
                'range_low' => $range['low'],
                'session_date' => $sessionDate,
            ]);
        }

        if ($setup['signal_index'] !== count($closed) - 1) {
            return StrategyResult::none(['NY session setup already completed earlier today']);
        }

        return new StrategyResult(
            $setup['direction'],
            90,
            $setup['reasons'],
            $setup['entry'],
            $setup['stop'],
            $setup['target'],
            $setup['rr'],
            [
                'range_high' => $range['high'],
                'range_low' => $range['low'],
                'session_date' => $sessionDate,
                'sweep_extreme' => $setup['sweep'],
                'paper_only' => true,
            ]
        );
    }

    /**
     * @param list<array{index: int, candle: Candle, ny: \DateTimeImmutable}> $day
     * @return array{high: float, low: float}|null
     */
    private function range(array $day): ?array
    {
        $high = null;
        $low = null;
        $count = 0;
        foreach ($day as $row) {
            if (!NySessionClock::inRangeWindow($row['ny'])) {
                continue;
            }
            $count++;
            $high = $high === null ? $row['candle']->high : max($high, $row['candle']->high);
            $low = $low === null ? $row['candle']->low : min($low, $row['candle']->low);
        }

        if ($count < 10 || $high === null || $low === null || $high <= $low) {
            return null;
        }

        return ['high' => $high, 'low' => $low];
    }

    /**
     * @param list<Candle> $closed
     * @param list<array{index: int, candle: Candle, ny: \DateTimeImmutable}> $day
     * @param array{high: float, low: float} $range
     * @return array{direction: string, entry: float, stop: float, target: float, rr: float, sweep: float, signal_index: int, reasons: list<string>}|null
     */
    private function findSetup(array $closed, array $day, array $range): ?array
    {
        $touchIndex = null;
        $side = null;
        foreach ($day as $row) {
            if (!NySessionClock::inTradeWindow($row['ny'])) {
                continue;
            }
            $buy = $row['candle']->high >= $range['high'];
            $sell = $row['candle']->low <= $range['low'];
            if ($buy && $sell) {
                return null;
            }
            if ($touchIndex === null && ($buy || $sell)) {
                $touchIndex = $row['index'];
                $side = $buy ? 'buy' : 'sell';
                continue;
            }
            if ($touchIndex !== null && (($side === 'buy' && $sell) || ($side === 'sell' && $buy))) {
                return null;
            }
        }

        if ($touchIndex === null || $side === null) {
            return null;
        }

        $swing = max(1, (int) ($this->params['swing_bars'] ?? 2));
        $short = $side === 'buy';
        $mssIndex = $this->firstBreak($closed, $touchIndex, $short, $swing, null);
        if ($mssIndex === null) {
            return null;
        }

        $propulsionIndex = $this->firstBreak($closed, $mssIndex, $short, $swing, $mssIndex);
        if ($propulsionIndex === null) {
            return null;
        }

        $signalNy = NySessionClock::at($closed[$propulsionIndex]->openTime);
        if (!NySessionClock::inTradeWindow($signalNy)) {
            return null;
        }

        $entry = $closed[$propulsionIndex]->close;
        $sweep = $short ? $range['high'] : $range['low'];
        for ($i = $touchIndex; $i <= $propulsionIndex; $i++) {
            $sweep = $short ? max($sweep, $closed[$i]->high) : min($sweep, $closed[$i]->low);
        }

        $buffer = max(0.0, (float) ($this->params['stop_buffer_pct'] ?? 0.02)) / 100.0;
        $stop = $short ? $sweep * (1.0 + $buffer) : $sweep * (1.0 - $buffer);
        $target = $short ? $range['low'] : $range['high'];

        if ($short && !($stop > $entry && $target < $entry)) {
            return null;
        }
        if (!$short && !($stop < $entry && $target > $entry)) {
            return null;
        }

        $risk = abs($entry - $stop);
        $reward = abs($target - $entry);
        if ($risk <= 0.0) {
            return null;
        }
        $rr = $reward / $risk;
        $minRr = max(0.0, (float) ($this->params['min_rr'] ?? 4.0));
        if ($rr + 1e-9 < $minRr) {
            return null;
        }

        $direction = $short ? StrategyResult::SHORT : StrategyResult::LONG;
        $reasons = [
            $short ? 'Buy-side liquidity touched' : 'Sell-side liquidity touched',
            'Market structure shift confirmed',
            'Propulsion block: second swing break',
            sprintf('Target opposite NY range level, RR %.2f', $rr),
        ];

        return [
            'direction' => $direction,
            'entry' => $entry,
            'stop' => $stop,
            'target' => $target,
            'rr' => $rr,
            'sweep' => $sweep,
            'signal_index' => $propulsionIndex,
            'reasons' => $reasons,
        ];
    }

    /**
     * First close beyond the latest confirmed swing after $afterIndex.
     * When $swingAfter is set, the swing itself must form after that index.
     *
     * @param list<Candle> $candles
     */
    private function firstBreak(array $candles, int $afterIndex, bool $short, int $swing, ?int $swingAfter): ?int
    {
        $n = count($candles);
        for ($i = $afterIndex + 1; $i < $n; $i++) {
            $level = $this->latestSwing($candles, $i, $short, $swing, $swingAfter);
            if ($level === null) {
                continue;
            }
            $close = $candles[$i]->close;
            if ($short && $close < $level) {
                return $i;
            }
            if (!$short && $close > $level) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param list<Candle> $candles
     */
    private function latestSwing(array $candles, int $beforeIndex, bool $short, int $swing, ?int $swingAfter): ?float
    {
        $latest = null;
        $lastPivot = $beforeIndex - $swing - 1;
        for ($pivot = $swing; $pivot <= $lastPivot; $pivot++) {
            if ($swingAfter !== null && $pivot <= $swingAfter) {
                continue;
            }
            if ($pivot + $swing >= $beforeIndex) {
                continue;
            }
            if ($short && $this->isSwingLow($candles, $pivot, $swing)) {
                $latest = $candles[$pivot]->low;
            }
            if (!$short && $this->isSwingHigh($candles, $pivot, $swing)) {
                $latest = $candles[$pivot]->high;
            }
        }

        return $latest;
    }

    /**
     * @param list<Candle> $candles
     */
    private function isSwingLow(array $candles, int $pivot, int $swing): bool
    {
        $low = $candles[$pivot]->low;
        for ($i = $pivot - $swing; $i <= $pivot + $swing; $i++) {
            if ($i === $pivot) {
                continue;
            }
            if ($candles[$i]->low <= $low) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<Candle> $candles
     */
    private function isSwingHigh(array $candles, int $pivot, int $swing): bool
    {
        $high = $candles[$pivot]->high;
        for ($i = $pivot - $swing; $i <= $pivot + $swing; $i++) {
            if ($i === $pivot) {
                continue;
            }
            if ($candles[$i]->high >= $high) {
                return false;
            }
        }

        return true;
    }
}
