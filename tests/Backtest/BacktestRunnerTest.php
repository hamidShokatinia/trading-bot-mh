<?php

declare(strict_types=1);

namespace TradingBot\Tests\Backtest;

use PHPUnit\Framework\TestCase;
use TradingBot\Backtest\BacktestRunner;
use TradingBot\Data\Candle;
use TradingBot\Strategies\MarketContext;
use TradingBot\Strategies\StrategyInterface;
use TradingBot\Strategies\StrategyResult;

final class BacktestRunnerTest extends TestCase
{
    public function testWinWhenTakeProfitHit(): void
    {
        $candles = $this->flatSeries(100, 100.0);
        // Signal bar at warmup (80): entry 100, sl 99, tp 102
        // Fill next bar at 100, then TP on later bar high >= 102
        $candles[82] = $this->candle(82, 100.0, 102.5, 99.5, 102.2);

        $result = $this->runStub($candles, new FixedSignalStrategy(
            signalAtCount: BacktestRunner::WARMUP_BARS + 1,
            direction: StrategyResult::LONG,
            entry: 100.0,
            stopLoss: 99.0,
            takeProfit: 102.0,
        ));

        $trades = $result['strategies'][0]['trades'];
        $this->assertCount(1, $trades);
        $this->assertSame('WIN', $trades[0]['result']);
        $this->assertSame('take_profit', $trades[0]['exit_reason']);
        $this->assertEqualsWithDelta(2.0, $trades[0]['r_multiple'], 0.001);
    }

    public function testLossWhenStopLossHit(): void
    {
        $candles = $this->flatSeries(100, 100.0);
        $candles[82] = $this->candle(82, 100.0, 100.5, 98.5, 99.0);

        $result = $this->runStub($candles, new FixedSignalStrategy(
            signalAtCount: BacktestRunner::WARMUP_BARS + 1,
            direction: StrategyResult::LONG,
            entry: 100.0,
            stopLoss: 99.0,
            takeProfit: 102.0,
        ));

        $trades = $result['strategies'][0]['trades'];
        $this->assertCount(1, $trades);
        $this->assertSame('LOSS', $trades[0]['result']);
        $this->assertSame('stop_loss', $trades[0]['exit_reason']);
        $this->assertEqualsWithDelta(-1.0, $trades[0]['r_multiple'], 0.001);
    }

    public function testSameBarStopTakesPriorityOverTakeProfit(): void
    {
        $candles = $this->flatSeries(100, 100.0);
        // Both SL and TP touched on the exit bar
        $candles[82] = $this->candle(82, 100.0, 103.0, 98.0, 101.0);

        $result = $this->runStub($candles, new FixedSignalStrategy(
            signalAtCount: BacktestRunner::WARMUP_BARS + 1,
            direction: StrategyResult::LONG,
            entry: 100.0,
            stopLoss: 99.0,
            takeProfit: 102.0,
        ));

        $trades = $result['strategies'][0]['trades'];
        $this->assertCount(1, $trades);
        $this->assertSame('LOSS', $trades[0]['result']);
        $this->assertSame('stop_loss', $trades[0]['exit_reason']);
    }

    public function testNoSecondEntryWhilePositionOpen(): void
    {
        $candles = $this->flatSeries(120, 100.0);
        // Keep first trade open for many bars (price stays inside SL/TP)
        for ($i = 81; $i <= 100; $i++) {
            $candles[$i] = $this->candle($i, 100.0, 100.4, 99.6, 100.0);
        }
        // Eventually stop out
        $candles[101] = $this->candle(101, 100.0, 100.2, 98.5, 99.0);

        $strategy = new FixedSignalStrategy(
            signalAtCount: BacktestRunner::WARMUP_BARS + 1,
            direction: StrategyResult::LONG,
            entry: 100.0,
            stopLoss: 99.0,
            takeProfit: 102.0,
            repeatEvery: 1,
        );

        $result = $this->runStub($candles, $strategy);

        $trades = $result['strategies'][0]['trades'];
        $this->assertNotEmpty($trades);
        $this->assertSame('LOSS', $trades[0]['result']);

        // No overlapping positions: each entry is at/after the previous exit.
        for ($i = 1, $n = count($trades); $i < $n; $i++) {
            $this->assertGreaterThanOrEqual(
                $trades[$i - 1]['exit_time'],
                $trades[$i]['entry_time'],
                'A new entry must not open before the previous trade exits'
            );
        }

        // Strategy kept offering signals while flat price held the position open.
        $this->assertGreaterThan(1, $strategy->analyzeCalls);
    }

    /**
     * @param list<Candle> $candles
     * @return array<string, mixed>
     */
    private function runStub(array $candles, StrategyInterface $strategy): array
    {
        $runner = new BacktestRunner(
            null,
            null,
            null,
            static fn (
                string $symbol,
                string $timeframe,
                array $window,
                StrategyInterface $strat,
                string $slug
            ): StrategyResult => $strat->analyze($symbol, $timeframe, $window)
        );

        return $runner->simulate(
            'BTCUSDT',
            BacktestRunner::TIMEFRAME,
            $candles,
            [],
            ['stub' => $strategy],
            7
        );
    }

    /**
     * @return list<Candle>
     */
    private function flatSeries(int $count, float $price): array
    {
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = $this->candle($i, $price, $price + 0.2, $price - 0.2, $price);
        }

        return $out;
    }

    private function candle(int $index, float $open, float $high, float $low, float $close): Candle
    {
        $openTime = 1_700_000_000_000 + ($index * 300_000);

        return new Candle($openTime, $open, $high, $low, $close, 10.0, $openTime + 299_999);
    }
}

/**
 * Emits a known LONG/SHORT setup when the window length reaches signalAtCount.
 */
final class FixedSignalStrategy implements StrategyInterface
{
    public int $analyzeCalls = 0;

    public function __construct(
        private readonly int $signalAtCount,
        private readonly string $direction,
        private readonly float $entry,
        private readonly float $stopLoss,
        private readonly float $takeProfit,
        private readonly int $repeatEvery = 0,
    ) {
    }

    public function slug(): string
    {
        return 'stub';
    }

    public function analyze(string $symbol, string $timeframe, array $candles): StrategyResult
    {
        $this->analyzeCalls++;
        $count = count($candles);

        $shouldSignal = $count === $this->signalAtCount
            || ($this->repeatEvery > 0 && $count >= $this->signalAtCount && (($count - $this->signalAtCount) % $this->repeatEvery) === 0);

        if (!$shouldSignal) {
            return StrategyResult::none(['no setup']);
        }

        return new StrategyResult(
            $this->direction,
            80,
            ['fixed stub signal'],
            $this->entry,
            $this->stopLoss,
            $this->takeProfit,
            abs($this->takeProfit - $this->entry) / max(0.0000001, abs($this->entry - $this->stopLoss)),
        );
    }

    public function generate(MarketContext $ctx): array
    {
        return [];
    }
}
