<?php

declare(strict_types=1);

namespace TradingBot\Tests\Trading;

use PHPUnit\Framework\TestCase;
use TradingBot\Repository\InMemoryPaperLedgerRepository;
use TradingBot\Repository\InMemoryPositionRepository;
use TradingBot\Risk\PositionSizer;
use TradingBot\Risk\RiskManager;
use TradingBot\Support\Config;
use TradingBot\Support\Logger;
use TradingBot\Trading\Balance;
use TradingBot\Trading\ExchangeInterface;
use TradingBot\Trading\ExchangePosition;
use TradingBot\Trading\Execution\LiveOrderExecutor;
use TradingBot\Trading\Execution\NullOrderExecutor;
use TradingBot\Trading\Execution\OrderExecutorFactory;
use TradingBot\Trading\Execution\PaperOrderExecutor;
use TradingBot\Trading\Fill;
use TradingBot\Trading\KillSwitch;
use TradingBot\Trading\LiveExecutor;
use TradingBot\Trading\Order;
use TradingBot\Trading\OrderManager;
use TradingBot\Trading\OrderRequest;
use TradingBot\Trading\Paper\PaperFillSimulator;
use TradingBot\Trading\Paper\PaperPortfolioService;
use TradingBot\Trading\PnLCalculator;
use TradingBot\Trading\Portfolio;
use TradingBot\Trading\ToobitFuturesCostModel;
use TradingBot\Trading\TradingMode;
use TradingBot\Trading\TradingModeResolver;

final class PaperTradingSafetyTest extends TestCase
{
    private string $locksDir;

    protected function setUp(): void
    {
        $this->locksDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb_kill_' . bin2hex(random_bytes(4));
        mkdir($this->locksDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $path = $this->locksDir . DIRECTORY_SEPARATOR . KillSwitch::FILENAME;
        if (is_file($path)) {
            @unlink($path);
        }
        @rmdir($this->locksDir);
    }

    public function testDisabledModeNeverExecutesOrders(): void
    {
        $spy = new SpyExchange();
        $bundle = $this->bundle([
            'trading' => [
                'trading_mode' => 'disabled',
                'trading_enabled' => false,
                'mode' => 'disabled',
                'paper_maker_fee' => 0.0002,
                'paper_taker_fee' => 0.0006,
                'paper_slippage_bps' => 2,
                'max_total_exposure' => 0.50,
                'max_symbol_exposure' => 0.10,
                'max_strategy_exposure' => 0.20,
                'max_daily_loss' => 0.015,
                'max_drawdown' => 0.05,
                'max_leverage' => 2,
                'max_simultaneous_trades' => 20,
            ],
        ], $spy);

        $order = $this->sampleOrder();
        $result = $bundle['orders']->submit($order);

        $this->assertSame(Order::STATUS_REJECTED, $result->status);
        $this->assertSame(0, $spy->createOrderCalls);
        $this->assertSame(0, $spy->cancelOrderCalls);
    }

    public function testPaperModeNeverCallsLiveExchangeOrderEndpoints(): void
    {
        $spy = new SpyExchange();
        $bundle = $this->bundle([
            'trading' => [
                'trading_mode' => 'paper',
                'trading_enabled' => false,
                'mode' => 'paper',
                'paper_maker_fee' => 0.0002,
                'paper_taker_fee' => 0.0006,
                'paper_slippage_bps' => 2,
                'max_total_exposure' => 5.0,
                'max_symbol_exposure' => 5.0,
                'max_strategy_exposure' => 5.0,
                'max_daily_loss' => 1.0,
                'max_drawdown' => 1.0,
                'max_leverage' => 10,
                'max_simultaneous_trades' => 100,
            ],
        ], $spy);

        $order = $this->sampleOrder(['metadata' => ['mark_price' => 100.0]]);
        $result = $bundle['orders']->submit($order);

        $this->assertContains($result->status, [Order::STATUS_FILLED, Order::STATUS_PARTIAL, Order::STATUS_NEW]);
        $this->assertSame(0, $spy->createOrderCalls);
        $this->assertSame(0, $spy->cancelOrderCalls);
        $this->assertSame('paper', $bundle['orders']->executor()->name());
    }

    public function testLiveModeRequiresExplicitEnablement(): void
    {
        $spy = new SpyExchange();
        $bundle = $this->bundle([
            'trading' => [
                'trading_mode' => 'live',
                'trading_enabled' => false,
                'mode' => 'live',
                'live_enabled' => true,
                'paper_maker_fee' => 0.0002,
                'paper_taker_fee' => 0.0006,
                'paper_slippage_bps' => 2,
                'max_total_exposure' => 5.0,
                'max_symbol_exposure' => 5.0,
                'max_strategy_exposure' => 5.0,
                'max_daily_loss' => 1.0,
                'max_drawdown' => 1.0,
                'max_leverage' => 10,
                'max_simultaneous_trades' => 100,
            ],
        ], $spy);

        $this->assertFalse($bundle['resolver']->canExecuteLiveOrders());
        $liveExec = new LiveExecutor($bundle['config'], $spy, $bundle['logger']);
        $this->assertNull($liveExec->open('BTCUSDT', 'LONG', new \TradingBot\Risk\TradePlan(
            'LONG', 100, 90, 120, 2, 2, 10, 5, 0.1, 10
        ), true));
        $this->assertSame(0, $spy->createOrderCalls);

        $result = $bundle['liveExecutor']->submit($this->sampleOrder());
        $this->assertSame(Order::STATUS_REJECTED, $result->status);
        $this->assertSame(0, $spy->createOrderCalls);
    }

    public function testRiskManagerRejectsOversizedOrders(): void
    {
        $bundle = $this->bundle([
            'trading' => [
                'trading_mode' => 'paper',
                'trading_enabled' => false,
                'max_total_exposure' => 0.10,
                'max_symbol_exposure' => 0.10,
                'max_strategy_exposure' => 0.10,
                'max_daily_loss' => 1.0,
                'max_drawdown' => 1.0,
                'max_leverage' => 2,
                'max_simultaneous_trades' => 20,
                'paper_maker_fee' => 0.0002,
                'paper_taker_fee' => 0.0006,
                'paper_slippage_bps' => 2,
            ],
        ]);

        $portfolio = new Portfolio(10000, 10000, 10000, 10000);
        $order = $this->sampleOrder([
            'quantity' => 100,
            'requestedPrice' => 100,
            'price' => 100,
            'leverage' => 2,
        ]);
        // notional 10000 = 100% of equity > 10%
        $block = $bundle['risk']->validateOrder($order, $portfolio);
        $this->assertNotNull($block);
        $this->assertSame('max_total_exposure', $block['reason']);
    }

    public function testMaxDailyLossStopsNewTrades(): void
    {
        $bundle = $this->bundle([
            'trading' => [
                'trading_mode' => 'paper',
                'max_daily_loss' => 0.015,
                'max_drawdown' => 1.0,
                'max_total_exposure' => 5.0,
                'max_symbol_exposure' => 5.0,
                'max_strategy_exposure' => 5.0,
                'max_leverage' => 10,
                'max_simultaneous_trades' => 20,
                'paper_maker_fee' => 0.0002,
                'paper_taker_fee' => 0.0006,
                'paper_slippage_bps' => 2,
            ],
        ]);

        $portfolio = new Portfolio(
            cash: 9800,
            equity: 9800,
            peakEquity: 10000,
            startingDayEquity: 10000,
        );
        // daily loss = 2% > 1.5%
        $this->assertGreaterThanOrEqual(0.015, $portfolio->dailyLossFraction());
        $block = $bundle['risk']->validateOrder($this->sampleOrder(), $portfolio);
        $this->assertNotNull($block);
        $this->assertSame('max_daily_loss', $block['reason']);
    }

    public function testMaxDrawdownStopsNewTrades(): void
    {
        $bundle = $this->bundle([
            'trading' => [
                'trading_mode' => 'paper',
                'max_daily_loss' => 1.0,
                'max_drawdown' => 0.05,
                'max_total_exposure' => 5.0,
                'max_symbol_exposure' => 5.0,
                'max_strategy_exposure' => 5.0,
                'max_leverage' => 10,
                'max_simultaneous_trades' => 20,
                'paper_maker_fee' => 0.0002,
                'paper_taker_fee' => 0.0006,
                'paper_slippage_bps' => 2,
            ],
        ]);

        $portfolio = new Portfolio(
            cash: 9400,
            equity: 9400,
            peakEquity: 10000,
            startingDayEquity: 9400,
        );
        $this->assertGreaterThanOrEqual(0.05, $portfolio->drawdown());
        $block = $bundle['risk']->validateOrder($this->sampleOrder(), $portfolio);
        $this->assertNotNull($block);
        $this->assertSame('max_drawdown', $block['reason']);
    }

    public function testFeesSlippageFundingIncludedInPnlAndBalanceUpdates(): void
    {
        $ledger = new InMemoryPaperLedgerRepository(10000.0, 'USDT');
        $config = new Config([
            'trading' => [
                'paper_maker_fee' => 0.0002,
                'paper_taker_fee' => 0.0006,
                'paper_slippage_bps' => 2,
                'paper_currency' => 'USDT',
            ],
        ]);
        $portfolio = new PaperPortfolioService($ledger, $config);

        $order = $this->sampleOrder([
            'quantity' => 1.0,
            'requestedPrice' => 100.0,
            'price' => 100.0,
            'leverage' => 2,
            'metadata' => ['mark_price' => 100.0],
        ]);
        $sim = new PaperFillSimulator($config);
        $result = $sim->simulate($order, 100.0);
        $this->assertNotNull($result);
        $fill = $result['fills'][0];
        $this->assertInstanceOf(Fill::class, $fill);
        $this->assertLessThan(0.0, $fill->fee);
        $this->assertGreaterThan(0.0, $fill->slippage);

        $before = $portfolio->current()->cash;
        $portfolio->applyFill($result['order'], $fill);
        $afterFill = $portfolio->current()->cash;
        $this->assertLessThan($before, $afterFill);

        $trade = $portfolio->recordClosedTrade(
            strategy: 'funding_arbitrage',
            symbol: 'BTCUSDT',
            side: 'LONG',
            quantity: 1.0,
            requestedPrice: 100.0,
            fillPrice: 100.02,
            fees: abs($fill->fee),
            slippage: $fill->slippage,
            funding: -0.5,
            grossPnl: 10.0,
        );
        $this->assertEqualsWithDelta(10.0 - abs($fill->fee) - $fill->slippage - 0.5, $trade->netPnl, 1e-9);
        $this->assertNotEmpty($ledger->trades());

        $equityBefore = $portfolio->current()->equity;
        $portfolio->applyFunding(-1.25, 'BTCUSDT', 1, 'funding_arbitrage', 0.0001, 100.0, 1.0);
        $this->assertEqualsWithDelta($equityBefore - 1.25, $portfolio->current()->equity, 1e-9);
        $this->assertNotEmpty($ledger->fundingPayments());
    }

    public function testPositionsUpdateCorrectlyViaPaperFill(): void
    {
        $bundle = $this->bundle([
            'trading' => [
                'trading_mode' => 'paper',
                'trading_enabled' => false,
                'max_total_exposure' => 5.0,
                'max_symbol_exposure' => 5.0,
                'max_strategy_exposure' => 5.0,
                'max_daily_loss' => 1.0,
                'max_drawdown' => 1.0,
                'max_leverage' => 10,
                'max_simultaneous_trades' => 100,
                'paper_maker_fee' => 0.0002,
                'paper_taker_fee' => 0.0006,
                'paper_slippage_bps' => 2,
            ],
        ]);

        $order = $this->sampleOrder([
            'quantity' => 0.01,
            'requestedPrice' => 50000,
            'price' => 50000,
            'leverage' => 2,
            'metadata' => ['mark_price' => 50000],
        ]);
        $executed = $bundle['orders']->submit($order);
        $this->assertSame(Order::STATUS_FILLED, $executed->status);
        $this->assertNotNull($executed->fillPrice);
        $this->assertGreaterThan(50000, $executed->fillPrice); // buy slippage up
        $p = $bundle['portfolio']->current();
        $this->assertGreaterThan(0.0, $p->totalExposure);
        $this->assertArrayHasKey('BTCUSDT', $p->symbolExposure);
    }

    public function testTradingModeEnumDefaults(): void
    {
        $this->assertSame(TradingMode::Paper, TradingMode::fromEnv(null));
        $this->assertSame(TradingMode::Paper, TradingMode::fromEnv('unknown'));
        $this->assertSame(TradingMode::Disabled, TradingMode::fromEnv('disabled'));
        $this->assertSame(TradingMode::Live, TradingMode::fromEnv('live'));
        $this->assertFalse(TradingMode::Live->allowsLiveOrders(false));
        $this->assertTrue(TradingMode::Live->allowsLiveOrders(true));
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function bundle(array $config, ?SpyExchange $spy = null): array
    {
        $spy ??= new SpyExchange();
        $cfg = new Config($config);
        $kill = new KillSwitch($this->locksDir, $cfg);
        $resolver = new TradingModeResolver($cfg, $kill);
        $logger = new Logger(sys_get_temp_dir(), false);
        $ledger = new InMemoryPaperLedgerRepository(10000.0);
        $positions = new InMemoryPositionRepository();
        $risk = new RiskManager($cfg, $positions, new PositionSizer());
        $sim = new PaperFillSimulator($cfg);
        $portfolio = new PaperPortfolioService($ledger, $cfg);
        $paperExec = new PaperOrderExecutor($sim, $resolver);
        $liveWrapped = new LiveExecutor($cfg, $spy, $logger);
        $liveExec = new LiveOrderExecutor($resolver, $liveWrapped, $logger);
        $factory = new OrderExecutorFactory($resolver, $paperExec, $liveExec, new NullOrderExecutor());
        $orders = new OrderManager($factory, $risk, $ledger, $portfolio, $resolver, $logger);

        return [
            'config' => $cfg,
            'resolver' => $resolver,
            'risk' => $risk,
            'orders' => $orders,
            'portfolio' => $portfolio,
            'ledger' => $ledger,
            'logger' => $logger,
            'liveExecutor' => $liveExec,
            'spy' => $spy,
        ];
    }

    /** @param array<string, mixed> $overrides */
    private function sampleOrder(array $overrides = []): Order
    {
        $base = [
            'id' => 'ord_test_' . bin2hex(random_bytes(3)),
            'symbol' => 'BTCUSDT',
            'side' => 'BUY',
            'type' => Order::TYPE_MARKET,
            'status' => Order::STATUS_NEW,
            'quantity' => 0.01,
            'price' => 100.0,
            'filledQuantity' => 0.0,
            'metadata' => ['mark_price' => 100.0],
            'requestedPrice' => 100.0,
            'leverage' => 2,
            'strategy' => 'martingale',
            'mode' => 'paper',
        ];
        $data = array_merge($base, $overrides);

        return new Order(
            id: $data['id'],
            symbol: $data['symbol'],
            side: $data['side'],
            type: $data['type'],
            status: $data['status'],
            quantity: $data['quantity'],
            price: $data['price'],
            filledQuantity: $data['filledQuantity'],
            metadata: $data['metadata'],
            requestedPrice: $data['requestedPrice'],
            leverage: $data['leverage'],
            strategy: $data['strategy'],
            mode: $data['mode'],
        );
    }
}

final class SpyExchange implements ExchangeInterface
{
    public int $createOrderCalls = 0;
    public int $cancelOrderCalls = 0;

    public function getBalance(): Balance
    {
        return new Balance('USDT', 10000, 10000);
    }

    public function createOrder(OrderRequest $request): Order
    {
        $this->createOrderCalls++;
        throw new \RuntimeException('SpyExchange createOrder must not be called in paper/disabled tests');
    }

    public function cancelOrder(string $orderId): void
    {
        $this->cancelOrderCalls++;
        throw new \RuntimeException('SpyExchange cancelOrder must not be called in paper/disabled tests');
    }

    public function getOrder(string $orderId): Order
    {
        return new Order($orderId, 'BTCUSDT', 'BUY', 'MARKET', 'NEW', 0.0);
    }

    public function getPosition(string $symbol): ExchangePosition
    {
        return new ExchangePosition($symbol, 'FLAT', 0.0, 0.0, 1);
    }
}
