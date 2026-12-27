<?php

declare(strict_types=1);

namespace TradingBot\Tests\Strategies;

use RuntimeException;
use TradingBot\Data\Candle;
use TradingBot\Data\MarketDataProvider;
use TradingBot\Data\OrderBook;
use TradingBot\Data\Ticker;
use TradingBot\Exchange\SymbolTradingRules;
use TradingBot\Notifications\NotificationService;
use TradingBot\Notifications\TelegramMessage;
use TradingBot\Repository\InMemoryPositionRepository;
use TradingBot\Repository\InMemoryPositionUpdateRepository;
use TradingBot\Risk\PositionSizer;
use TradingBot\Risk\RiskManager;
use TradingBot\Support\AppTime;
use TradingBot\Trading\Balance;
use TradingBot\Trading\ExchangeInterface;
use TradingBot\Trading\ExchangePosition;
use TradingBot\Trading\Order;
use TradingBot\Trading\OrderRequest;
use TradingBot\Strategies\Martingale\InMemoryMartingaleCycleRepository;
use TradingBot\Strategies\Martingale\MartingaleConfig;
use TradingBot\Strategies\Martingale\MartingaleCycle;
use TradingBot\Strategies\Martingale\MartingaleCycleManager;
use TradingBot\Strategies\Martingale\MartingaleMath;
use TradingBot\Strategies\Martingale\MartingaleNotifier;
use TradingBot\Strategies\MartingaleStrategy;
use TradingBot\Strategies\StrategyEnablement;
use TradingBot\Strategies\StrategyFactory;
use TradingBot\Strategies\StrategyResult;
use TradingBot\Support\Config;
use TradingBot\Support\Logger;
use TradingBot\Trading\LiveExecutor;
use TradingBot\Trading\OhlcResolver;
use TradingBot\Trading\PaperTrader;
use TradingBot\Trading\PnLCalculator;
use TradingBot\Trading\Position;
use TradingBot\Trading\PositionManager;
use TradingBot\Trading\ToobitFuturesCostModel;
use TradingBot\Trading\UnsupportedExchange;

final class MartingaleStrategyTest
{
    /**
     * Entrypoint for offline test runner (tests/run.php).
     *
     * @param callable(bool, string): void $assertFn
     */
    public static function run(callable $assertFn): void
    {
        $suite = new self();
        $methods = [
            'testFactoryAndCatalogRegistration',
            'testSignalGenerationLongAndShort',
            'testDynamicLeverageScalingAndLiquidationSafety',
            'testSafetyOrderMathAndBudgetCap',
            'testPreFlightInflationAllocationAndBalanceChecks',
            'testCycleFsmSafetyOrdersAntiWickAndTpRatcheting',
            'testHardStopLossOnlyEvaluatedAfterExhaustion',
            'testSymbolLockingConcurrencyCapAndCooldown',
            'testBookCapIsolationAndFeeCoveredHarvestProtection',
            'testTelegramMessageThreading',
            'testCapacityCalculatorFormula',
            'testLiveMatchesPaperDefaultsAndBooksStayIsolated',
            'testMirroredPaperCloseUsesLiveExitPrice',
            'testLiveWickReversalWaitsForExchangeTakeProfit',
        ];

        foreach ($methods as $method) {
            try {
                $suite->$method();
                $assertFn(true, 'MartingaleStrategyTest::' . $method);
            } catch (\Throwable $e) {
                $assertFn(false, 'MartingaleStrategyTest::' . $method . ' -> ' . $e->getMessage());
            }
        }
    }

    public function testFactoryAndCatalogRegistration(): void
    {
        $config = new Config([]);
        $factory = new StrategyFactory($config, new \TradingBot\Indicators\IndicatorCalculator());
        $strategy = $factory->make('martingale');

        $this->assertSame('martingale', $strategy->slug());
        $this->assertTrue(in_array('martingale', StrategyEnablement::CATALOG, true));
    }

    public function testSignalGenerationLongAndShort(): void
    {
        $strategy = new MartingaleStrategy([
            'rsi_period' => 14,
            'rsi_oversold' => 35.0,
            'rsi_overbought' => 65.0,
            'bb_period' => 20,
            'bb_stddev' => 2.0,
            'atr_period' => 14,
            'bb_filter_enabled' => true,
            'candle_confirmation' => true,
            'direction_mode' => 'ALL',
        ]);

        // Build sharp downtrend ending with a bullish reversal candle at BB lower
        $longCandles = [];
        $price = 100.0;
        for ($i = 0; $i < 24; $i++) {
            $open = $price;
            $close = $price - 0.8;
            $longCandles[] = new Candle(
                1_700_000_000_000 + ($i * 300_000),
                $open,
                $open + 0.1,
                $close - 0.1,
                $close,
                100.0,
                1_700_000_000_000 + ($i * 300_000) + 299_999
            );
            $price = $close;
        }
        // Reversal candle: low touches/pierces lower BB and closes above open
        $longCandles[] = new Candle(
            1_700_000_000_000 + (24 * 300_000),
            $price,
            $price + 0.5,
            $price - 1.5,
            $price + 0.3,
            150.0,
            1_700_000_000_000 + (24 * 300_000) + 299_999
        );

        $longRes = $strategy->analyze('BTCUSDT', '5m', $longCandles);
        $this->assertSame(StrategyResult::LONG, $longRes->direction);
        $this->assertGreaterThan(0.0, (float) $longRes->takeProfit);
        $this->assertLessThan((float) $longRes->entry, (float) $longRes->stopLoss);

        // Build sharp uptrend ending with a bearish reversal candle at BB upper
        $shortCandles = [];
        $price = 100.0;
        for ($i = 0; $i < 24; $i++) {
            $open = $price;
            $close = $price + 0.8;
            $shortCandles[] = new Candle(
                1_700_000_000_000 + ($i * 300_000),
                $open,
                $close + 0.1,
                $open - 0.1,
                $close,
                100.0,
                1_700_000_000_000 + ($i * 300_000) + 299_999
            );
            $price = $close;
        }
        $shortCandles[] = new Candle(
            1_700_000_000_000 + (24 * 300_000),
            $price,
            $price + 1.5,
            $price - 0.5,
            $price - 0.3,
            150.0,
            1_700_000_000_000 + (24 * 300_000) + 299_999
        );

        $shortRes = $strategy->analyze('BTCUSDT', '5m', $shortCandles);
        $this->assertSame(StrategyResult::SHORT, $shortRes->direction);
        $this->assertGreaterThan((float) $shortRes->entry, (float) $shortRes->stopLoss);
    }

    public function testDynamicLeverageScalingAndLiquidationSafety(): void
    {
        $entry = 100.0;
        // Cycle SL ~ 16% away -> levSafe = floor(0.85 / 0.16) = 5
        $slWide = 84.0;
        $slTight = 98.0; // SLDistance = 0.02 -> levSafe = floor(0.85 / 0.02) = 42

        // Low volatility (ATR% = 0.5%) with tight SL -> volLev = round(10 * 1.0 / 0.5) = 20 -> clamped to max 20
        $lowVolLev = MartingaleMath::computeDynamicLeverage($entry, 0.5, $slTight, true, 10, 1.0, 0.85, 2, 20);
        $this->assertSame(20, $lowVolLev);

        // High volatility meme coin (ATR% = 2.5%) -> volLev = round(10 * 1.0 / 2.5) = 4
        $highVolLev = MartingaleMath::computeDynamicLeverage($entry, 2.5, $slTight, true, 10, 1.0, 0.85, 2, 20);
        $this->assertSame(4, $highVolLev);

        // Liquidation safety buffer overrides volLev when SL is wide
        $safeBoundedLev = MartingaleMath::computeDynamicLeverage($entry, 0.5, $slWide, true, 10, 1.0, 0.85, 2, 20);
        $this->assertSame(5, $safeBoundedLev);
        $this->assertGreaterThanOrEqual(0.16 / 0.85 - 1e-9, 1.0 / $safeBoundedLev);

        // Static fallback when dynamic leverage disabled
        $staticLev = MartingaleMath::computeDynamicLeverage($entry, 2.5, $slWide, false, 10, 1.0, 0.85, 2, 15);
        $this->assertSame(10, $staticLev);
    }

    public function testSafetyOrderMathAndBudgetCap(): void
    {
        // CumDev(1) = 1.5, CumDev(2) = 1.5 + 1.5*1.3 = 3.45
        $this->assertEqualsWithDelta(1.5, MartingaleMath::cumulativeDeviationPct(1.5, 1.3, 1), 1e-6);
        $this->assertEqualsWithDelta(3.45, MartingaleMath::cumulativeDeviationPct(1.5, 1.3, 2), 1e-6);

        $pTarget1 = MartingaleMath::targetPrice('LONG', 100.0, 1.5, 1.3, 1);
        $pTarget2 = MartingaleMath::targetPrice('LONG', 100.0, 1.5, 1.3, 2);
        $this->assertEqualsWithDelta(98.5, $pTarget1, 1e-6);
        $this->assertEqualsWithDelta(96.55, $pTarget2, 1e-6);

        // Budget cap: raw SO3 = 5 * 1.2^2 = 7.2, remaining budget = 4.0 -> capped at 4.0
        $capped = MartingaleMath::safetyOrderMargin(5.0, 1.2, 3, 20.0, 16.0);
        $this->assertEqualsWithDelta(4.0, $capped, 1e-6);
    }

    public function testPreFlightInflationAllocationAndBalanceChecks(): void
    {
        // 6.1 Lot-Size Inflation: minQty = 0.01 BTC @ 100,000, lev=10 -> minMargin = 100 USDT >> max(4*2, 2+14)=16
        $btcRules = new SymbolTradingRules('BTC-SWAP-USDT', 0.01, 100.0, 0.01, 5.0, 5.0, 0.0, 0.1);
        $inflated = MartingaleMath::validatePreFlight(
            'LONG',
            100000.0,
            10,
            2.0,
            2.0,
            5,
            1.5,
            1.3,
            1.2,
            500.0,
            $btcRules,
            1000.0,
            true
        );
        $this->assertFalse($inflated['ok']);
        $this->assertSame('lot_size_inflation', $inflated['reason']);

        // 6.2 Cycle allocation exceeded: 5 + 5*(1 + 1.2 + 1.44 + 1.728 + 2.0736) = 42.208 > max_cycle_allocation=30
        $overAlloc = MartingaleMath::validatePreFlight(
            'LONG',
            100.0,
            10,
            5.0,
            5.0,
            5,
            1.5,
            1.3,
            1.2,
            30.0,
            null,
            1000.0,
            true
        );
        $this->assertFalse($overAlloc['ok']);
        $this->assertSame('cycle_allocation_exceeded', $overAlloc['reason']);

        // 6.3 Available balance insufficient in live mode
        $lowBal = MartingaleMath::validatePreFlight(
            'LONG',
            100.0,
            10,
            5.0,
            5.0,
            5,
            1.5,
            1.3,
            1.2,
            100.0,
            null,
            20.0,
            true
        );
        $this->assertFalse($lowBal['ok']);
        $this->assertSame('insufficient_available_balance', $lowBal['reason']);
    }

    public function testCycleFsmSafetyOrdersAntiWickAndTpRatcheting(): void
    {
        $harness = $this->buildHarness();
        $cfg = MartingaleConfig::forBook($harness['config'], 'paper');
        $result = new StrategyResult(
            StrategyResult::LONG,
            85,
            ['RSI oversold'],
            100.0,
            85.0,
            101.5,
            0.1,
            ['leverage' => 10, 'candle_open_time' => 1_700_000_000_000]
        );

        $cycle = $harness['manager']->openBaseOrderFromResult('ETHUSDT', $result, 1, $cfg, null, null, 1_700_000_000);
        $this->assertInstanceOf(MartingaleCycle::class, $cycle);
        $this->assertSame(MartingaleCycle::STATE_ACTIVE, $cycle->state);
        $this->assertSame(0, $cycle->step);
        $this->assertEqualsWithDelta(101.5, (float) $cycle->currentTakeProfit, 1e-6);

        // Forming candle (closeTime in future) with adverse wick MUST NOT trigger SO 1
        $futureMs = (int) (microtime(true) * 1000) + 120_000;
        $formingCandle = new Candle(1_700_000_300_000, 99.0, 99.5, 97.0, 98.0, 100.0, $futureMs);
        $resForming = $harness['manager']->processActiveCycleWithCandles($cycle, [
            new Candle(1_700_000_000_000, 100.0, 100.5, 99.5, 100.0, 100.0, 1_700_000_299_999),
            $formingCandle,
        ], $cfg, 1_700_000_350);
        $this->assertFalse($resForming['safety_order']);
        $this->assertSame(0, $resForming['cycle']->step);

        // Closed candle at 98.5 (<= target 98.5) triggers SO 1
        $closedSo1 = new Candle(1_700_000_300_000, 99.5, 99.5, 98.0, 98.5, 120.0, 1_700_000_599_999);
        $resSo1 = $harness['manager']->processActiveCycleWithCandles($cycle, [$closedSo1], $cfg, 1_700_000_600);
        $this->assertTrue($resSo1['safety_order']);
        $cycleAfterSo1 = $resSo1['cycle'];
        $this->assertSame(MartingaleCycle::STATE_AVERAGING, $cycleAfterSo1->state);
        $this->assertSame(1, $cycleAfterSo1->step);

        // Same candle timestamp cannot trigger SO 2 (One step per bar guard)
        $sameBarLower = new Candle(1_700_000_300_000, 99.5, 99.5, 95.0, 96.0, 120.0, 1_700_000_599_999);
        $this->assertFalse($harness['manager']->shouldTriggerSafetyOrder($cycleAfterSo1, $sameBarLower, 1_700_000_610));

        // Verify weighted average entry & dynamic TP ratcheted down
        $q0 = (5.0 * 10) / 100.0;
        $q1 = (5.0 * 10) / 98.5;
        $expectedAvg = (100.0 * $q0 + 98.5 * $q1) / ($q0 + $q1);
        $expectedTp = $expectedAvg * 1.015;
        $this->assertEqualsWithDelta($expectedAvg, $cycleAfterSo1->weightedAvgPrice, 1e-6);
        $this->assertEqualsWithDelta($expectedTp, (float) $cycleAfterSo1->currentTakeProfit, 1e-6);

        $pos = $harness['positions']->find((int) $cycleAfterSo1->activePositionId);
        $this->assertNotNull($pos);
        $this->assertEqualsWithDelta($expectedAvg, $pos->entryPrice, 1e-6);
        $this->assertEqualsWithDelta($expectedTp, $pos->takeProfit, 1e-6);
        $this->assertEqualsWithDelta(10.0, (float) $pos->marginUsed, 1e-6);

        // Close on ratcheted TP hit
        $tpCandle = new Candle(1_700_000_600_000, 99.0, $expectedTp + 0.2, 98.8, $expectedTp + 0.1, 100.0, 1_700_000_899_999);
        $resTp = $harness['manager']->processActiveCycleWithCandles($cycleAfterSo1, [$tpCandle], $cfg, 1_700_000_900);
        $this->assertTrue($resTp['closed']);
        $this->assertSame(MartingaleCycle::STATE_COMPLETED, $resTp['cycle']->state);
    }

    public function testHardStopLossOnlyEvaluatedAfterExhaustion(): void
    {
        $harness = $this->buildHarness([
            'strategies' => [
                'martingale' => [
                    'paper_enabled' => true,
                    'max_safety_orders' => 2,
                    'price_deviation_pct' => 2.0,
                    'step_scale' => 1.0,
                    'volume_scale' => 1.0,
                    'cycle_stop_loss_pct' => 3.0,
                    'base_order_size' => 5.0,
                    'safety_order_size' => 5.0,
                    'max_cycle_allocation' => 50.0,
                ],
            ],
        ]);
        $cfg = MartingaleConfig::forBook($harness['config'], 'paper');
        $slPrice = MartingaleMath::hardCycleStopLossPrice('LONG', 100.0, 2, 2.0, 1.0, 3.0);

        $result = new StrategyResult(
            StrategyResult::LONG,
            85,
            ['RSI oversold'],
            100.0,
            $slPrice,
            101.5,
            0.2,
            ['leverage' => 10, 'candle_open_time' => 1_700_000_000_000]
        );
        $cycle = $harness['manager']->openBaseOrderFromResult('SOLUSDT', $result, 1, $cfg, null, null, 1_700_000_000);
        $this->assertNotNull($cycle);
        $pos = $harness['positions']->find((int) $cycle->activePositionId);
        $this->assertNotNull($pos);

        // Before SO exhaustion (step=0 < max=2), mark below SL must NOT trigger SL in PositionManager or CycleManager!
        $this->assertNull($harness['manager']->evaluateCycleExitHit($cycle, $slPrice - 5.0));
        $afterTick = $harness['positionManager']->applyPrice($pos, $slPrice - 5.0, false, true);
        $this->assertTrue($afterTick->isOpen());

        // Fill SO 1 and SO 2 to exhaust steps
        $so1 = new Candle(1_700_000_300_000, 99.0, 99.0, 97.5, 98.0, 100.0, 1_700_000_599_999);
        $cycle = $harness['manager']->processActiveCycleWithCandles($cycle, [$so1], $cfg, 1_700_000_600)['cycle'];
        $so2 = new Candle(1_700_000_600_000, 97.0, 97.0, 95.5, 96.0, 100.0, 1_700_000_899_999);
        $cycle = $harness['manager']->processActiveCycleWithCandles($cycle, [$so2], $cfg, 1_700_000_900)['cycle'];
        $this->assertSame(2, $cycle->step);
        $this->assertTrue($cycle->isExhausted());

        // Now exhausted: price <= slPrice triggers SL_HIT
        $this->assertSame(Position::SL_HIT, $harness['manager']->evaluateCycleExitHit($cycle, $slPrice - 0.1));
    }

    public function testSymbolLockingConcurrencyCapAndCooldown(): void
    {
        $harness = $this->buildHarness([
            'strategies' => [
                'martingale' => [
                    'paper_enabled' => true,
                    'max_concurrent_cycles' => 1,
                    'symbol_cooldown_minutes' => 30,
                    'base_order_size' => 5.0,
                    'safety_order_size' => 5.0,
                    'max_cycle_allocation' => 50.0,
                ],
            ],
        ]);
        $cfg = MartingaleConfig::forBook($harness['config'], 'paper');
        $res = new StrategyResult(StrategyResult::LONG, 85, ['RSI'], 100.0, 85.0, 101.5, 0.2, ['leverage' => 10, 'candle_open_time' => 1_700_000_000_000]);

        $cycle = $harness['manager']->openBaseOrderFromResult('ADAUSDT', $res, 1, $cfg, null, null, 1_700_000_000);
        $this->assertNotNull($cycle);

        // Same symbol locked
        $this->assertSame('symbol_cycle_active', $harness['manager']->canOpenBaseEntry('ADAUSDT', $cfg, 1_700_000_100));
        // Different symbol blocked by max_concurrent_cycles=1
        $this->assertSame('max_concurrent_cycles', $harness['manager']->canOpenBaseEntry('XRPUSDT', $cfg, 1_700_000_100));

        // Close cycle at t=1_700_000_200
        $pos = $harness['positions']->find((int) $cycle->activePositionId);
        $this->assertNotNull($pos);
        $harness['manager']->closeCycle($cycle, $pos, Position::TP_HIT, 101.5, 1_700_000_200);

        // Different symbol now allowed
        $this->assertNull($harness['manager']->canOpenBaseEntry('XRPUSDT', $cfg, 1_700_000_300));
        // Same symbol blocked during 30m cooldown, allowed after 30m
        $this->assertSame('symbol_cooldown', $harness['manager']->canOpenBaseEntry('ADAUSDT', $cfg, 1_700_001_000));
        $this->assertNull($harness['manager']->canOpenBaseEntry('ADAUSDT', $cfg, 1_700_002_000));
    }

    public function testBookCapIsolationAndFeeCoveredHarvestProtection(): void
    {
        $harness = $this->buildHarness([
            'trading' => [
                'mode' => 'paper',
                'paper_enabled' => true,
                'max_profit_percent' => 1.7,
                'paper' => [
                    'enabled' => true,
                    'max_profit_percent' => 1.7,
                    'profit_cap_close_enabled' => true,
                    'profit_cap_close_fee_cover_ratio' => 1.0,
                    'strategies' => [
                        'martingale' => ['enabled' => true, 'direction_mode' => 'ALL', 'signal_mode' => 'NORMAL'],
                    ],
                ],
            ],
            'strategies' => [
                'martingale' => [
                    'paper_enabled' => true,
                    'ignore_book_daily_caps' => true,
                    'max_profit_percent' => 20.0,
                    'profit_cap_close_enabled' => true,
                    'base_order_size' => 5.0,
                    'safety_order_size' => 5.0,
                    'max_cycle_allocation' => 50.0,
                ],
            ],
        ]);
        $cfg = MartingaleConfig::forBook($harness['config'], 'paper');
        $profile = (new \TradingBot\Trading\TradingProfileResolver($harness['config']))->paper();

        // Simulate closed non-martingale win hitting shared book daily profit cap (5% >= 1.7%)
        $otherPos = $harness['paperTrader']->open([
            'symbol' => 'DOGEUSDT',
            'side' => 'LONG',
            'timeframe' => '5m',
            'strategy_id' => 1,
            'strategy_slug' => 'other_strategy',
            'confidence' => 85,
            'risk_reward' => 2.0,
            'leverage' => 10,
            'candle_open_time' => 1_700_000_000_000,
            'entry_price' => 1.0,
            'stop_loss' => 0.9,
            'take_profit' => 1.2,
            'current_price' => 1.0,
            'quantity' => 100.0,
            'position_size' => 10.0,
            'experiment_key' => 'sim:other_strategy:ALL:NORMAL',
        ]);
        $harness['positionManager']->close($otherPos, Position::TP_HIT, 1.2);

        // Shared RiskManager allows Martingale despite shared book cap reached
        $this->assertNull($harness['risk']->canOpenBlockReason('BTCUSDT', 'martingale', 'sim:martingale:ALL:NORMAL', $profile, 'LONG'));

        // Open two Martingale cycles: one winning (+25% leveraged), one in drawdown (-0.77%)
        $winCycle = $harness['manager']->openBaseOrderFromResult(
            'BTCUSDT',
            new StrategyResult(StrategyResult::LONG, 85, ['RSI'], 100.0, 85.0, 105.0, 0.3, ['leverage' => 10, 'candle_open_time' => 1_700_000_100_000]),
            2,
            $cfg
        );
        $loseCycle = $harness['manager']->openBaseOrderFromResult(
            'ETHUSDT',
            new StrategyResult(StrategyResult::LONG, 85, ['RSI'], 100.0, 85.0, 105.0, 0.3, ['leverage' => 10, 'candle_open_time' => 1_700_000_200_000]),
            2,
            $cfg
        );
        $this->assertNotNull($winCycle);
        $this->assertNotNull($loseCycle);

        $winPos = $harness['positions']->find((int) $winCycle->activePositionId);
        $this->assertNotNull($winPos);
        // Shared book profit-cap harvest must NOT touch Martingale positions
        $this->assertFalse($harness['risk']->shouldHarvestOpenOnProfitCap($winPos, 103.0, $harness['pnl'], [20.0], $profile));

        // Strategy-level profit harvest closes the +25% winner, strictly refuses to close the -0.77% loser!
        $harvested = $harness['manager']->enforceStrategyDailyCaps($cfg, [
            'BTCUSDT' => 102.5,   // +25% gross (> ~1.2% fees) -> net positive, harvested!
            'ETHUSDT' => 99.923,  // -0.77% drawdown -> MUST remain open!
        ]);
        $this->assertSame(1, $harvested);
        $this->assertFalse($harness['positions']->find((int) $winCycle->activePositionId)->isOpen());
        $this->assertTrue($harness['positions']->find((int) $loseCycle->activePositionId)->isOpen());
    }

    public function testTelegramMessageThreading(): void
    {
        $sent = [];
        $notifications = new class ($sent) implements NotificationService {
            private int $seq = 100;
            public function __construct(private array &$sent) {}
            public function sendMessage(string $text): TelegramMessage
            {
                $id = ++$this->seq;
                $this->sent[] = ['reply_to' => null, 'id' => $id, 'text' => $text];
                return new TelegramMessage($id, $text);
            }
            public function replyToMessage(int $messageId, string $text): TelegramMessage
            {
                $id = ++$this->seq;
                $this->sent[] = ['reply_to' => $messageId, 'id' => $id, 'text' => $text];
                return new TelegramMessage($id, $text);
            }
        };

        $harness = $this->buildHarness([], $notifications);
        $cfg = MartingaleConfig::forBook($harness['config'], 'paper');
        $res = new StrategyResult(StrategyResult::LONG, 85, ['RSI'], 100.0, 85.0, 101.5, 0.2, ['leverage' => 10, 'candle_open_time' => 1_700_000_000_000]);

        $cycle = $harness['manager']->openBaseOrderFromResult('LINKUSDT', $res, 1, $cfg, null, null, 1_700_000_000);
        $this->assertNotNull($cycle);
        $baseMsgId = $cycle->telegramMessageId();
        $this->assertSame(101, $baseMsgId);

        $so1 = new Candle(1_700_000_300_000, 99.0, 99.0, 98.0, 98.4, 100.0, 1_700_000_599_999);
        $cycle = $harness['manager']->processActiveCycleWithCandles($cycle, [$so1], $cfg, 1_700_000_600)['cycle'];

        $tp = (float) $cycle->currentTakeProfit;
        $tpCandle = new Candle(1_700_000_600_000, 99.0, $tp + 0.5, 98.5, $tp + 0.2, 100.0, 1_700_000_899_999);
        $harness['manager']->processActiveCycleWithCandles($cycle, [$tpCandle], $cfg, 1_700_000_900);

        $this->assertCount(3, $sent);
        $this->assertStringContainsString('MARTINGALE BASE ORDER OPENED', $sent[0]['text']);
        $this->assertStringContainsString('PAPER', $sent[0]['text']);
        $this->assertNull($sent[0]['reply_to']);
        $this->assertStringContainsString('MARTINGALE SAFETY ORDER FILLED', $sent[1]['text']);
        $this->assertSame(101, $sent[1]['reply_to']);
        $this->assertStringContainsString('MARTINGALE TAKE PROFIT HIT', $sent[2]['text']);
        $this->assertSame(101, $sent[2]['reply_to']);
    }

    public function testMirroredPaperCloseUsesLiveExitPrice(): void
    {
        $harness = $this->buildHarness();
        $paper = $harness['positions']->create([
            'symbol' => 'AVAXUSDT',
            'side' => 'LONG',
            'timeframe' => '5m',
            'strategy_id' => 1,
            'strategy_slug' => 'martingale',
            'confidence' => 85,
            'risk_reward' => 1.0,
            'leverage' => 5,
            'candle_open_time' => 1_700_000_000_000,
            'entry_price' => 5.8390,
            'stop_loss' => 4.9853,
            'take_profit' => 5.9268,
            'current_price' => 5.8390,
            'quantity' => 16.0,
            'position_size' => 18.69,
            'experiment_key' => 'sim:martingale:ALL:NORMAL',
        ]);
        $harness['cycles']->create([
            'cycle_id' => 'MTG-PAPER1',
            'symbol' => 'AVAXUSDT',
            'side' => 'LONG',
            'state' => MartingaleCycle::STATE_ACTIVE,
            'mode' => 'paper',
            'active_position_id' => $paper->id,
            'weighted_avg_price' => 5.8390,
            'current_take_profit' => 5.9268,
            'context_data' => ['mirrored_from_live_cycle_id' => 'MTG-LIVE1'],
        ]);

        $closed = $harness['positionManager']->close($paper, Position::TP_HIT, 5.7450);
        $this->assertEqualsWithDelta(5.7450, (float) $closed->closePrice, 1e-8);
        $this->assertSame('LOSS', $closed->result);

        $solo = $harness['positions']->create([
            'symbol' => 'XRPUSDT',
            'side' => 'LONG',
            'timeframe' => '5m',
            'strategy_id' => 1,
            'strategy_slug' => 'martingale',
            'confidence' => 85,
            'risk_reward' => 1.0,
            'leverage' => 5,
            'candle_open_time' => 1_700_000_100_000,
            'entry_price' => 1.0,
            'stop_loss' => 0.9,
            'take_profit' => 1.1,
            'current_price' => 1.0,
            'quantity' => 50.0,
            'position_size' => 10.0,
            'experiment_key' => 'sim:martingale:ALL:NORMAL',
        ]);
        $soloClosed = $harness['positionManager']->close($solo, Position::TP_HIT, 1.05);
        $this->assertEqualsWithDelta(1.1, (float) $soloClosed->closePrice, 1e-8);
        $this->assertSame('WIN', $soloClosed->result);
    }

    public function testLiveWickReversalWaitsForExchangeTakeProfit(): void
    {
        $exchange = new MartingaleLiveHoldExchange(5.0, 100.0);
        $config = new Config([
            'trading' => [
                'trading_enabled' => true,
                'trading_mode' => 'live',
                'live_enabled' => true,
                'live' => ['enabled' => true],
            ],
        ]);
        $positions = new InMemoryPositionRepository();
        $updates = new InMemoryPositionUpdateRepository();
        $cycles = new InMemoryMartingaleCycleRepository($positions);
        $pnl = new PnLCalculator(new ToobitFuturesCostModel(0.0006, 0.0002));
        $live = new LiveExecutor($config, $exchange, new Logger(sys_get_temp_dir(), false));
        $manager = new PositionManager($positions, $updates, $pnl, new OhlcResolver(), $config, $live, null, $cycles);

        $openedAt = AppTime::fromUnix(1_700_000_000);
        $livePos = $positions->create([
            'symbol' => 'AVAXUSDT',
            'side' => 'LONG',
            'timeframe' => '5m',
            'strategy_id' => 1,
            'strategy_slug' => 'martingale',
            'confidence' => 85,
            'risk_reward' => 1.0,
            'leverage' => 5,
            'candle_open_time' => 1_700_000_000_000,
            'entry_price' => 100.0,
            'stop_loss' => 90.0,
            'take_profit' => 110.0,
            'current_price' => 100.0,
            'quantity' => 5.0,
            'position_size' => 100.0,
            'exchange_order_id' => 'live-open-1',
            'experiment_key' => 'live:martingale:ALL:NORMAL',
            'opened_at' => $openedAt,
        ]);
        $cycles->create([
            'cycle_id' => 'MTG-LIVEWICK',
            'symbol' => 'AVAXUSDT',
            'side' => 'LONG',
            'state' => MartingaleCycle::STATE_ACTIVE,
            'step' => 0,
            'max_safety_orders' => 5,
            'mode' => 'live',
            'active_position_id' => $livePos->id,
        ]);

        $entryCandle = new Candle(1_700_000_000_000, 99.0, 101.0, 98.0, 100.0, 1000, 1_700_000_299_999);
        $wickCandle = new Candle(1_700_000_300_000, 100.0, 112.0, 99.0, 101.0, 1000, 1_700_000_599_999);
        $held = $manager->applyCandles($livePos, [$entryCandle, $wickCandle], 101.0, false);
        $this->assertSame(Position::OPEN, $held->status);
        $this->assertSame(0, $exchange->createOrderCalls);

        $throughCandle = new Candle(1_700_000_600_000, 101.0, 112.0, 100.5, 111.0, 1000, 1_700_000_899_999);
        $closed = $manager->applyCandles($held, [$throughCandle], 111.0, false);
        $this->assertSame(Position::TP_HIT, $closed->status);
        $this->assertSame(1, $exchange->createOrderCalls);
        $this->assertEqualsWithDelta(111.0, (float) $closed->closePrice, 1e-8);
    }

    public function testCapacityCalculatorFormula(): void
    {
        // M0=5, M_so=5, N=3, S_vol=2.0 -> Cycle = 5 + 5*(1 + 2 + 4) = 40
        // Concurrent=2 -> Total = 80
        // Available=60 -> exceeds_available=true, MaxSafeBase = 60 / ((40/5)*2) = 60 / 16 = 3.75
        $summary = MartingaleMath::capacitySummary(5.0, 5.0, 3, 2.0, 2, 60.0);
        $this->assertEqualsWithDelta(40.0, $summary['cycle_margin'], 1e-6);
        $this->assertEqualsWithDelta(80.0, $summary['total_margin'], 1e-6);
        $this->assertEqualsWithDelta(3.75, (float) $summary['max_safe_base_size'], 1e-6);
        $this->assertTrue($summary['exceeds_available']);
    }

    public function testLiveMatchesPaperDefaultsAndBooksStayIsolated(): void
    {
        $cfg = new Config([]);
        $liveCfg = MartingaleConfig::forBook($cfg, 'live');
        $paperCfg = MartingaleConfig::forBook($cfg, 'paper');

        $this->assertEqualsWithDelta($paperCfg->baseOrderSize, $liveCfg->baseOrderSize, 1e-6);
        $this->assertEqualsWithDelta($paperCfg->safetyOrderSize, $liveCfg->safetyOrderSize, 1e-6);
        $this->assertEqualsWithDelta($paperCfg->maxCycleAllocation, $liveCfg->maxCycleAllocation, 1e-6);
        $this->assertSame($paperCfg->maxConcurrentCycles, $liveCfg->maxConcurrentCycles);
        $this->assertEqualsWithDelta(5.0, $liveCfg->baseOrderSize, 1e-6);
        $this->assertEqualsWithDelta(200.0, $liveCfg->maxCycleAllocation, 1e-6);
        $this->assertSame(3, $liveCfg->maxConcurrentCycles);

        // Two books can open the exact same symbol/side/candle independently in cycles repo
        $h = $this->buildHarness();
        $candles = [];
        $price = 100.0;
        for ($i = 0; $i < 24; $i++) {
            $open = $price;
            $close = $price - 0.8;
            $candles[] = new Candle(
                1_700_000_000_000 + ($i * 300_000),
                $open,
                $open + 0.1,
                $close - 0.1,
                $close,
                100.0,
                1_700_000_000_000 + ($i * 300_000) + 299_999
            );
            $price = $close;
        }
        $candles[] = new Candle(
            1_700_000_000_000 + (24 * 300_000),
            $price,
            $price + 0.5,
            $price - 1.5,
            $price + 0.3,
            150.0,
            1_700_000_000_000 + (24 * 300_000) + 299_999
        );

        $paperCycle = $h['manager']->evaluateBaseEntry('BTCUSDT', $candles, 1, $paperCfg, null, null, 1_700_010_000);
        $this->assertNotNull($paperCycle, 'Paper book opens Martingale base entry');
        $this->assertSame('paper', $paperCycle->mode);
        $this->assertSame(1, $h['cycles']->countActive('paper'));
        $this->assertSame(0, $h['cycles']->countActive('live'));
    }

    /**
     * @return array{
     *     config: Config,
     *     positions: InMemoryPositionRepository,
     *     cycles: InMemoryMartingaleCycleRepository,
     *     paperTrader: PaperTrader,
     *     positionManager: PositionManager,
     *     risk: RiskManager,
     *     pnl: PnLCalculator,
     *     manager: MartingaleCycleManager
     * }
     */
    private function buildHarness(array $configOverrides = [], ?NotificationService $notifications = null): array
    {
        $baseConfig = [
            'trading' => [
                'mode' => 'paper',
                'trading_mode' => 'paper',
                'trading_enabled' => true,
                'live_enabled' => false,
                'paper_enabled' => true,
                'position_size' => 100.0,
                'max_open_positions' => 5,
                'max_same_side_positions' => 2,
                'futures_taker_fee_rate' => 0.0006,
                'futures_maker_fee_rate' => 0.0002,
                'profit_lock_enabled' => true,
                'paper' => [
                    'enabled' => true,
                    'max_open_positions' => 5,
                    'strategies' => [
                        'martingale' => ['enabled' => true, 'direction_mode' => 'ALL', 'signal_mode' => 'NORMAL'],
                    ],
                ],
            ],
            'strategies' => [
                'martingale' => [
                    'paper_enabled' => true,
                    'live_enabled' => false,
                    'timeframe' => '5m',
                    'base_order_size' => 5.0,
                    'safety_order_size' => 5.0,
                    'max_safety_orders' => 5,
                    'price_deviation_pct' => 1.5,
                    'step_scale' => 1.3,
                    'volume_scale' => 1.2,
                    'take_profit_pct' => 1.5,
                    'cycle_stop_loss_pct' => 3.0,
                    'max_cycle_allocation' => 200.0,
                    'max_concurrent_cycles' => 3,
                    'symbol_cooldown_minutes' => 30,
                    'ignore_book_daily_caps' => true,
                ],
            ],
        ];
        $merged = array_replace_recursive($baseConfig, $configOverrides);
        $config = new Config($merged);
        $logger = new Logger(sys_get_temp_dir(), false);
        $positions = new InMemoryPositionRepository();
        $updates = new InMemoryPositionUpdateRepository();
        $cycles = new InMemoryMartingaleCycleRepository($positions);
        $pnl = new PnLCalculator(new ToobitFuturesCostModel(0.0006, 0.0002));
        $live = new LiveExecutor($config, new UnsupportedExchange(), $logger);
        $positionManager = new PositionManager($positions, $updates, $pnl, new OhlcResolver(), $config, $live, null, $cycles);
        $paperTrader = new PaperTrader($positions);
        $risk = new RiskManager($config, $positions, new PositionSizer(), null, null, $pnl);
        $notifications ??= new \TradingBot\Notifications\NullNotificationService();
        $notifier = new MartingaleNotifier($notifications, $logger);

        $market = new class implements MarketDataProvider {
            public function getTicker(string $symbol): Ticker { return new Ticker($symbol, 100.0); }
            public function getTickers(array $symbols): array { return []; }
            public function getCandles(string $symbol, string $timeframe, int $limit): array { return []; }
            public function getOrderBook(string $symbol, int $limit = 50): OrderBook { return new OrderBook($symbol, [], []); }
        };

        $manager = new MartingaleCycleManager(
            $config,
            $logger,
            $market,
            $cycles,
            $positions,
            $paperTrader,
            $positionManager,
            $live,
            $pnl,
            $notifier
        );

        return [
            'config' => $config,
            'positions' => $positions,
            'cycles' => $cycles,
            'paperTrader' => $paperTrader,
            'positionManager' => $positionManager,
            'risk' => $risk,
            'pnl' => $pnl,
            'manager' => $manager,
        ];
    }

    private function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException($msg !== '' ? $msg : sprintf('Expected %s, got %s', var_export($expected, true), var_export($actual, true)));
        }
    }

    private function assertTrue(bool $cond, string $msg = 'Expected true'): void
    {
        if (!$cond) {
            throw new RuntimeException($msg);
        }
    }

    private function assertFalse(bool $cond, string $msg = 'Expected false'): void
    {
        if ($cond) {
            throw new RuntimeException($msg);
        }
    }

    private function assertNull(mixed $val, string $msg = 'Expected null'): void
    {
        if ($val !== null) {
            throw new RuntimeException($msg . ': got ' . var_export($val, true));
        }
    }

    private function assertNotNull(mixed $val, string $msg = 'Expected non-null'): void
    {
        if ($val === null) {
            throw new RuntimeException($msg);
        }
    }

    private function assertInstanceOf(string $class, mixed $val): void
    {
        if (!$val instanceof $class) {
            throw new RuntimeException('Expected instance of ' . $class);
        }
    }

    private function assertCount(int $expected, array $arr): void
    {
        if (count($arr) !== $expected) {
            throw new RuntimeException(sprintf('Expected count %d, got %d', $expected, count($arr)));
        }
    }

    private function assertGreaterThan(float|int $min, float|int $actual): void
    {
        if (!($actual > $min)) {
            throw new RuntimeException(sprintf('Expected %s > %s', (string) $actual, (string) $min));
        }
    }

    private function assertGreaterThanOrEqual(float|int $min, float|int $actual): void
    {
        if (!($actual >= $min)) {
            throw new RuntimeException(sprintf('Expected %s >= %s', (string) $actual, (string) $min));
        }
    }

    private function assertLessThan(float|int $max, float|int $actual): void
    {
        if (!($actual < $max)) {
            throw new RuntimeException(sprintf('Expected %s < %s', (string) $actual, (string) $max));
        }
    }

    private function assertEqualsWithDelta(float $expected, float $actual, float $delta): void
    {
        if (abs($expected - $actual) > $delta) {
            throw new RuntimeException(sprintf('Expected %s +/- %s, got %s', (string) $expected, (string) $delta, (string) $actual));
        }
    }

    private function assertStringContainsString(string $needle, string $haystack): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new RuntimeException(sprintf('Expected string to contain "%s"', $needle));
        }
    }
}

final class MartingaleLiveHoldExchange implements ExchangeInterface
{
    public int $createOrderCalls = 0;

    public function __construct(
        private readonly float $quantity,
        private readonly float $entryPrice,
    ) {
    }

    public function getBalance(): Balance
    {
        return new Balance('USDT', 10000, 10000);
    }

    public function createOrder(OrderRequest $request): Order
    {
        $this->createOrderCalls++;

        return new Order(
            'close-' . $this->createOrderCalls,
            $request->symbol,
            $request->side,
            'MARKET',
            Order::STATUS_FILLED,
            $this->quantity,
            111.0,
            $this->quantity
        );
    }

    public function cancelOrder(string $orderId): void
    {
    }

    public function getOrder(string $orderId): Order
    {
        return new Order($orderId, 'AVAXUSDT', 'LONG', 'MARKET', Order::STATUS_FILLED, $this->quantity, $this->entryPrice, $this->quantity);
    }

    public function getPosition(string $symbol): ExchangePosition
    {
        return new ExchangePosition($symbol, 'LONG', $this->quantity, $this->entryPrice, 5);
    }
}
