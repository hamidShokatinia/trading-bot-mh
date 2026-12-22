<?php

declare(strict_types=1);

namespace TradingBot\Support;

use TradingBot\Ai\AiAnalyst;
use TradingBot\Ai\AiReviewRepository;
use TradingBot\Ai\ConsensusAiClient;
use TradingBot\Ai\CursorAgentsClient;
use TradingBot\Ai\CursorAgentsClientInterface;
use TradingBot\Ai\CursorPositionCheckFiller;
use TradingBot\Ai\CursorPositionCheckLogger;
use TradingBot\Ai\CursorPositionCheckRepository;
use TradingBot\Ai\CursorPositionChecker;
use TradingBot\Ai\CursorModelProbe;
use TradingBot\Ai\CursorWorkerRequestLogger;
use TradingBot\Ai\GeminiClientInterface;
use TradingBot\Ai\GeminiInteractionsClient;
use TradingBot\Ai\GptChatCompletionsClient;
use TradingBot\Ai\PendingEntryFiller;
use TradingBot\Ai\PendingEntryRepository;
use TradingBot\Backtest\BacktestRunner;
use TradingBot\Data\BinanceMarketDataProvider;
use TradingBot\Data\ToobitHistoryStore;
use TradingBot\Data\ToobitMarketDataProvider;
use TradingBot\Data\CachedMarketDataProvider;
use TradingBot\Data\FileMarketCache;
use TradingBot\Data\MarketDataProvider;
use TradingBot\Data\ToobitQuoteWebsocket;
use TradingBot\Indicators\IndicatorCalculator;
use TradingBot\Notifications\NotificationService;
use TradingBot\Notifications\NullNotificationService;
use TradingBot\Notifications\SignalFormatter;
use TradingBot\Notifications\TelegramBot;
use TradingBot\Repository\PositionRepository;
use TradingBot\Repository\PositionRepositoryInterface;
use TradingBot\Repository\PositionUpdateRepository;
use TradingBot\Repository\PositionUpdateRepositoryInterface;
use TradingBot\Repository\StrategyRepository;
use TradingBot\Repository\StrategyRepositoryInterface;
use TradingBot\Http\DashboardHandler;
use TradingBot\Http\DashboardSettingsAuth;
use TradingBot\Http\DashboardSettingsHandler;
use TradingBot\Http\DashboardSettingsPageHandler;
use TradingBot\Http\DashboardSignalsHandler;
use TradingBot\Telegram\TelegramSignalParser;
use TradingBot\Telegram\TelegramSignalRepository;
use TradingBot\Telegram\TelegramSignalWatcher;
use TradingBot\Telegram\TelegramUserClient;
use TradingBot\Reports\DailyStatusFormatter;
use TradingBot\Reports\DailyStatusService;
use TradingBot\Reports\DashboardRepository;
use TradingBot\Reports\PerformanceReportRepository;
use TradingBot\Reports\TradingReportFormatter;
use TradingBot\Reports\TradingReportService;
use TradingBot\Risk\PositionSizer;
use TradingBot\Risk\RiskManager;
use TradingBot\Scan\MarketScanner;
use TradingBot\Scan\PositionMonitor;
use TradingBot\Signals\SignalEngine;
use TradingBot\Signals\SignalPolicyResolver;
use TradingBot\Strategies\Martingale\MartingaleCycleManager;
use TradingBot\Strategies\Martingale\MartingaleCycleRepository;
use TradingBot\Strategies\Martingale\MartingaleCycleRepositoryInterface;
use TradingBot\Strategies\Martingale\MartingaleNotifier;
use TradingBot\Strategies\StrategyFactory;
use TradingBot\Exchange\ToobitExchangeInfo;
use TradingBot\Exchange\ToobitFuturesExchange;
use TradingBot\Exchange\ToobitPrivateClient;
use TradingBot\Trading\ExchangeInterface;
use TradingBot\Trading\Execution\LiveOrderExecutor;
use TradingBot\Trading\Execution\NullOrderExecutor;
use TradingBot\Trading\Execution\OrderExecutorFactory;
use TradingBot\Trading\Execution\PaperOrderExecutor;
use TradingBot\Trading\KillSwitch;
use TradingBot\Trading\LiveExecutor;
use TradingBot\Trading\LiveSettlementBuilder;
use TradingBot\Trading\OhlcResolver;
use TradingBot\Trading\OrderManager;
use TradingBot\Trading\Paper\PaperFillSimulator;
use TradingBot\Trading\Paper\PaperPortfolioService;
use TradingBot\Trading\Paper\PaperTradingEngine;
use TradingBot\Trading\PaperTrader;
use TradingBot\Trading\PnLCalculator;
use TradingBot\Trading\PositionManager;
use TradingBot\Trading\ToobitFuturesCostModel;
use TradingBot\Trading\TradingModeResolver;
use TradingBot\Trading\UnsupportedExchange;
use TradingBot\Repository\PaperLedgerRepository;
use TradingBot\Repository\PaperLedgerRepositoryInterface;

final class Container
{
    private array $shared = [];

    public function __construct(private readonly Application $app)
    {
    }

    public function config(): Config
    {
        return $this->app->config();
    }

    public function logger(): Logger
    {
        return $this->app->logger();
    }

    public function http(): HttpClient
    {
        return $this->once('http', fn (): HttpClient => new HttpClient(
            $this->logger(),
            (int) $this->config()->get('market.http_timeout_seconds', 10),
            (int) $this->config()->get('market.http_retries', 2),
        ));
    }

    public function cronLock(): CronLock
    {
        return $this->once('cron_lock', fn (): CronLock => new CronLock(
            $this->app->root() . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'locks'
        ));
    }

    public function marketData(): MarketDataProvider
    {
        return $this->once('market_data', function (): MarketDataProvider {
            $provider = strtolower((string) $this->config()->get('market.provider', 'toobit'));
            $inner = $provider === 'binance'
                ? new BinanceMarketDataProvider(
                    $this->http(),
                    $this->logger(),
                    (string) $this->config()->get('market.binance_base_url', 'https://api.binance.com')
                )
                : new ToobitMarketDataProvider(
                    $this->http(),
                    $this->logger(),
                    (string) $this->config()->get('market.base_url', 'https://api.toobit.com')
                );

            return new CachedMarketDataProvider(
                $inner,
                new FileMarketCache($this->app->root() . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache'),
                (int) $this->config()->get('market.cache_ttl_seconds', 20)
            );
        });
    }

    public function notifications(): NotificationService
    {
        return $this->once('notifications', function (): NotificationService {
            $token = (string) $this->config()->get('telegram.bot_token', '');
            $chatId = (string) $this->config()->get('telegram.chat_id', '');

            if ($token === '' || $chatId === '') {
                $this->logger()->warning('Telegram credentials missing; notifications are disabled');
                return new NullNotificationService();
            }

            return new TelegramBot(
                $this->http(),
                $this->logger(),
                $token,
                $chatId,
                (string) $this->config()->get('telegram.parse_mode', 'HTML'),
                (string) $this->config()->get('telegram.api_url', 'https://telegram.one-developer.ir/sendMessage')
            );
        });
    }

    public function strategyRepository(): StrategyRepositoryInterface
    {
        return $this->once('strategy_repository', fn (): StrategyRepositoryInterface => new StrategyRepository(
            $this->app->db(),
            $this->config()
        ));
    }

    public function positionRepository(): PositionRepositoryInterface
    {
        return $this->once('position_repository', fn (): PositionRepositoryInterface => new PositionRepository($this->app->db()));
    }

    public function positionUpdateRepository(): PositionUpdateRepositoryInterface
    {
        return $this->once('position_update_repository', fn (): PositionUpdateRepositoryInterface => new PositionUpdateRepository($this->app->db()));
    }

    public function indicatorCalculator(): IndicatorCalculator
    {
        return $this->once('indicator_calculator', fn (): IndicatorCalculator => new IndicatorCalculator());
    }

    public function strategyFactory(): StrategyFactory
    {
        return $this->once('strategy_factory', fn (): StrategyFactory => new StrategyFactory(
            $this->config(),
            $this->indicatorCalculator(),
        ));
    }

    public function pnl(): PnLCalculator
    {
        return $this->once('pnl', function (): PnLCalculator {
            return new PnLCalculator(ToobitFuturesCostModel::standard());
        });
    }

    public function ohlc(): OhlcResolver
    {
        return $this->once('ohlc', fn (): OhlcResolver => new OhlcResolver());
    }

    public function riskManager(): RiskManager
    {
        return $this->once('risk', function (): RiskManager {
            $risk = new RiskManager(
                $this->config(),
                $this->positionRepository(),
                new PositionSizer(),
                new DailyProfitHalt(
                    $this->app->root() . DIRECTORY_SEPARATOR . 'storage'
                    . DIRECTORY_SEPARATOR . 'locks' . DIRECTORY_SEPARATOR . 'min_profit_halt.json'
                ),
                new DailyProfitHalt(
                    $this->app->root() . DIRECTORY_SEPARATOR . 'storage'
                    . DIRECTORY_SEPARATOR . 'locks' . DIRECTORY_SEPARATOR . 'daily_loss_halt.json'
                ),
                $this->pnl(),
                new DailyProfitHalt(
                    $this->app->root() . DIRECTORY_SEPARATOR . 'storage'
                    . DIRECTORY_SEPARATOR . 'locks' . DIRECTORY_SEPARATOR . 'min_profit_halt_paper.json'
                ),
                new DailyProfitHalt(
                    $this->app->root() . DIRECTORY_SEPARATOR . 'storage'
                    . DIRECTORY_SEPARATOR . 'locks' . DIRECTORY_SEPARATOR . 'daily_loss_halt_paper.json'
                )
            );

            $config = $this->config();
            $this->logger()->muteInfoWarningWhen(
                static function () use ($risk, $config): bool {
                    if ((bool) $config->get('app.extra_system_logs', false)) {
                        return false;
                    }

                    return $risk->shouldMuteInfoWarningLogs();
                }
            );

            return $risk;
        });
    }

    public function paperTrader(): PaperTrader
    {
        return $this->once('paper', fn (): PaperTrader => new PaperTrader($this->positionRepository()));
    }

    public function positionManager(): PositionManager
    {
        return $this->once('position_manager', fn (): PositionManager => new PositionManager(
            $this->positionRepository(),
            $this->positionUpdateRepository(),
            $this->pnl(),
            $this->ohlc(),
            $this->config(),
            $this->liveExecutor(),
            null,
            $this->martingaleCycleRepository()
        ));
    }

    public function martingaleCycleRepository(): MartingaleCycleRepositoryInterface
    {
        return $this->once(
            'martingale_cycle_repository',
            fn (): MartingaleCycleRepositoryInterface => new MartingaleCycleRepository($this->app->db())
        );
    }

    public function martingaleNotifier(): MartingaleNotifier
    {
        return $this->once(
            'martingale_notifier',
            fn (): MartingaleNotifier => new MartingaleNotifier(
                $this->notifications(),
                $this->logger()
            )
        );
    }

    public function martingaleCycleManager(): MartingaleCycleManager
    {
        return $this->once(
            'martingale_cycle_manager',
            fn (): MartingaleCycleManager => new MartingaleCycleManager(
                $this->config(),
                $this->logger(),
                $this->marketData(),
                $this->martingaleCycleRepository(),
                $this->positionRepository(),
                $this->paperTrader(),
                $this->positionManager(),
                $this->liveExecutor(),
                $this->pnl(),
                $this->martingaleNotifier(),
                $this->tradingModeResolver(),
                $this->indicatorCalculator(),
                new PositionSizer()
            )
        );
    }

    public function liveExecutor(): LiveExecutor
    {
        return $this->once('live_executor', fn (): LiveExecutor => new LiveExecutor(
            $this->config(),
            $this->exchange(),
            $this->logger(),
            $this->toobitExchangeInfo(),
            new PositionSizer()
        ));
    }

    public function killSwitch(): KillSwitch
    {
        return $this->once('kill_switch', fn (): KillSwitch => new KillSwitch(
            $this->app->root() . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'locks',
            $this->config()
        ));
    }

    public function tradingModeResolver(): TradingModeResolver
    {
        return $this->once(
            'trading_mode_resolver',
            fn (): TradingModeResolver => new TradingModeResolver($this->config(), $this->killSwitch())
        );
    }

    public function paperLedger(): PaperLedgerRepositoryInterface
    {
        return $this->once('paper_ledger', fn (): PaperLedgerRepositoryInterface => new PaperLedgerRepository($this->app->db()));
    }

    public function paperFillSimulator(): PaperFillSimulator
    {
        return $this->once('paper_fill_simulator', fn (): PaperFillSimulator => new PaperFillSimulator($this->config()));
    }

    public function paperPortfolioService(): PaperPortfolioService
    {
        return $this->once(
            'paper_portfolio_service',
            fn (): PaperPortfolioService => new PaperPortfolioService($this->paperLedger(), $this->config())
        );
    }

    public function paperOrderExecutor(): PaperOrderExecutor
    {
        return $this->once(
            'paper_order_executor',
            fn (): PaperOrderExecutor => new PaperOrderExecutor(
                $this->paperFillSimulator(),
                $this->tradingModeResolver()
            )
        );
    }

    public function liveOrderExecutor(): LiveOrderExecutor
    {
        return $this->once(
            'live_order_executor',
            fn (): LiveOrderExecutor => new LiveOrderExecutor(
                $this->tradingModeResolver(),
                $this->liveExecutor(),
                $this->logger()
            )
        );
    }

    public function nullOrderExecutor(): NullOrderExecutor
    {
        return $this->once('null_order_executor', fn (): NullOrderExecutor => new NullOrderExecutor());
    }

    public function orderExecutorFactory(): OrderExecutorFactory
    {
        return $this->once(
            'order_executor_factory',
            fn (): OrderExecutorFactory => new OrderExecutorFactory(
                $this->tradingModeResolver(),
                $this->paperOrderExecutor(),
                $this->liveOrderExecutor(),
                $this->nullOrderExecutor()
            )
        );
    }

    public function orderManager(): OrderManager
    {
        return $this->once('order_manager', fn (): OrderManager => new OrderManager(
            $this->orderExecutorFactory(),
            $this->riskManager(),
            $this->paperLedger(),
            $this->paperPortfolioService(),
            $this->tradingModeResolver(),
            $this->logger()
        ));
    }

    public function paperTradingEngine(): PaperTradingEngine
    {
        return $this->once('paper_trading_engine', fn (): PaperTradingEngine => new PaperTradingEngine(
            $this->config(),
            $this->orderManager(),
            $this->paperOrderExecutor(),
            $this->paperPortfolioService(),
            $this->paperLedger(),
            $this->positionRepository(),
            $this->marketData(),
            $this->tradingModeResolver(),
            $this->killSwitch(),
            $this->logger(),
            $this->paperFillSimulator()
        ));
    }

    public function toobitExchangeInfo(): ToobitExchangeInfo
    {
        return $this->once('toobit_exchange_info', fn (): ToobitExchangeInfo => new ToobitExchangeInfo(
            $this->http(),
            $this->logger(),
            (string) $this->config()->get('market.base_url', 'https://api.toobit.com')
        ));
    }

    public function signalFormatter(): SignalFormatter
    {
        return $this->once('signal_formatter', fn (): SignalFormatter => new SignalFormatter(
            (float) $this->config()->get('trading.position_size', 100.0),
            $this->pnl()
        ));
    }

    public function geminiClient(): GeminiClientInterface
    {
        return $this->once('gemini_client', function (): GeminiClientInterface {
            $provider = strtolower(trim((string) $this->config()->get('ai.provider', 'gemini')));
            $timeout = (int) $this->config()->get('ai.timeout_seconds', 30);

            $gemini = new GeminiInteractionsClient(
                $this->logger(),
                (string) $this->config()->get('ai.api_key', ''),
                (string) $this->config()->get('ai.model', 'gemini-3.8-flash'),
                $timeout,
                (string) $this->config()->get('ai.base_url', 'https://ai.one-developer.ir'),
                (string) $this->config()->get('ai.puter_token', ''),
                (string) $this->config()->get('ai.puter_model', 'gpt-5.6-luna')
            );

            $gpt = new GptChatCompletionsClient(
                $this->logger(),
                (string) $this->config()->get('ai.gpt_api_key', ''),
                (string) $this->config()->get('ai.gpt_model', 'gpt-4o'),
                $timeout,
                (string) $this->config()->get('ai.gpt_base_url', 'https://api.gapgpt.app/v1/chat/completions')
            );

            if ($provider === 'gpt') {
                return $gpt;
            }

            if ($provider === 'both') {
                $geminiOn = $gemini->enabled();
                $gptOn = $gpt->enabled();

                if ($geminiOn && !$gptOn) {
                    $this->logger()->info('AI_PROVIDER=both falling back to single provider', [
                        'label' => 'ai_provider',
                        'provider' => 'gemini',
                    ]);

                    return $gemini;
                }

                if ($gptOn && !$geminiOn) {
                    $this->logger()->info('AI_PROVIDER=both falling back to single provider', [
                        'label' => 'ai_provider',
                        'provider' => 'gpt',
                    ]);

                    return $gpt;
                }

                return new ConsensusAiClient($this->logger(), $gemini, $gpt, 'gemini', 'gpt');
            }

            return $gemini;
        });
    }

    public function aiReviewRepository(): AiReviewRepository
    {
        return $this->once(
            'ai_review_repository',
            fn (): AiReviewRepository => new AiReviewRepository($this->app->db())
        );
    }

    public function pendingEntryRepository(): PendingEntryRepository
    {
        return $this->once(
            'pending_entry_repository',
            fn (): PendingEntryRepository => new PendingEntryRepository($this->app->db())
        );
    }

    public function aiAnalyst(): AiAnalyst
    {
        return $this->once('ai_analyst', fn (): AiAnalyst => new AiAnalyst(
            $this->config(),
            $this->logger(),
            $this->geminiClient(),
            $this->aiReviewRepository(),
            $this->pendingEntryRepository(),
            $this->indicatorCalculator()
        ));
    }

    public function pendingEntryFiller(): PendingEntryFiller
    {
        return $this->once('pending_entry_filler', fn (): PendingEntryFiller => new PendingEntryFiller(
            $this->pendingEntryRepository(),
            $this->signalEngine(),
            $this->logger()
        ));
    }

    public function cursorWorkerRequestLogger(): CursorWorkerRequestLogger
    {
        return $this->once(
            'cursor_worker_request_logger',
            fn (): CursorWorkerRequestLogger => new CursorWorkerRequestLogger(
                $this->app->root(),
                (string) $this->config()->get('cursor_position_check.worker_log_dir', 'logs/cursor-worker')
            )
        );
    }

    public function cursorAgentsClient(): CursorAgentsClientInterface
    {
        return $this->once('cursor_agents_client', fn (): CursorAgentsClientInterface => new CursorAgentsClient(
            $this->logger(),
            (string) $this->config()->get('cursor_position_check.api_base', ''),
            (string) $this->config()->get('cursor_position_check.api_key', ''),
            (string) $this->config()->get('cursor_position_check.proxy_secret', ''),
            (int) $this->config()->get('cursor_position_check.timeout_seconds', 300),
            $this->cursorWorkerRequestLogger()
        ));
    }

    public function cursorPositionCheckRepository(): CursorPositionCheckRepository
    {
        return $this->once(
            'cursor_position_check_repository',
            fn (): CursorPositionCheckRepository => new CursorPositionCheckRepository($this->app->db())
        );
    }

    public function cursorPositionCheckLogger(): CursorPositionCheckLogger
    {
        return $this->once(
            'cursor_position_check_logger',
            fn (): CursorPositionCheckLogger => new CursorPositionCheckLogger(
                $this->app->root(),
                (string) $this->config()->get('cursor_position_check.log_dir', 'logs/cursor-position-check')
            )
        );
    }

    public function geminiSpecificClient(): GeminiInteractionsClient
    {
        return $this->once('gemini_specific_client', fn (): GeminiInteractionsClient => new GeminiInteractionsClient(
            $this->logger(),
            (string) $this->config()->get('ai.api_key', ''),
            (string) $this->config()->get('ai.model', 'gemini-3.8-flash'),
            (int) $this->config()->get('ai.timeout_seconds', 30),
            (string) $this->config()->get('ai.base_url', 'https://ai.one-developer.ir'),
            (string) $this->config()->get('ai.puter_token', ''),
            (string) $this->config()->get('ai.puter_model', 'gpt-5.6-luna')
        ));
    }

    public function gapGptSpecificClient(): GptChatCompletionsClient
    {
        return $this->once('gap_gpt_specific_client', fn (): GptChatCompletionsClient => new GptChatCompletionsClient(
            $this->logger(),
            (string) $this->config()->get('ai.gpt_api_key', ''),
            (string) $this->config()->get('ai.gpt_model', 'gpt-4o'),
            (int) $this->config()->get('ai.timeout_seconds', 30),
            (string) $this->config()->get('ai.gpt_base_url', 'https://api.gapgpt.app/v1/chat/completions')
        ));
    }

    public function cursorPositionChecker(): CursorPositionChecker
    {
        return $this->once('cursor_position_checker', fn (): CursorPositionChecker => new CursorPositionChecker(
            $this->config(),
            $this->logger(),
            $this->cursorAgentsClient(),
            $this->cursorPositionCheckRepository(),
            $this->cursorPositionCheckLogger(),
            $this->geminiSpecificClient(),
            $this->gapGptSpecificClient()
        ));
    }

    public function cursorPositionCheckFiller(): CursorPositionCheckFiller
    {
        return $this->once(
            'cursor_position_check_filler',
            fn (): CursorPositionCheckFiller => new CursorPositionCheckFiller(
                $this->cursorPositionChecker(),
                $this->signalEngine(),
                $this->logger()
            )
        );
    }

    public function cursorModelProbe(): CursorModelProbe
    {
        return $this->once('cursor_model_probe', fn (): CursorModelProbe => new CursorModelProbe(
            $this->config(),
            $this->logger(),
            $this->marketData(),
            $this->cursorPositionChecker(),
            $this->cursorAgentsClient(),
            $this->app->root()
        ));
    }

    public function signalEngine(): SignalEngine
    {
        return $this->once('signal_engine', fn (): SignalEngine => new SignalEngine(
            $this->config(),
            $this->positionRepository(),
            $this->riskManager(),
            $this->paperTrader(),
            $this->liveExecutor(),
            $this->notifications(),
            $this->signalFormatter(),
            $this->logger(),
            $this->signalPolicyResolver(),
            $this->aiAnalyst(),
            $this->aiReviewRepository(),
            $this->pendingEntryRepository(),
            $this->orderManager(),
            $this->tradingModeResolver()
        ));
    }

    public function signalPolicyResolver(): SignalPolicyResolver
    {
        return $this->once(
            'signal_policy_resolver',
            fn (): SignalPolicyResolver => new SignalPolicyResolver($this->config())
        );
    }

    public function marketScanner(): MarketScanner
    {
        return $this->once('market_scanner', fn (): MarketScanner => new MarketScanner(
            $this->config(),
            $this->logger(),
            $this->cronLock(),
            $this->marketData(),
            $this->strategyRepository(),
            $this->strategyFactory(),
            $this->signalEngine(),
            $this->indicatorCalculator(),
            $this->positionRepository(),
            $this->riskManager(),
            $this->pendingEntryFiller(),
            $this->orderManager(),
            $this->martingaleCycleManager()
        ));
    }

    public function toobitQuoteWebsocket(): ToobitQuoteWebsocket
    {
        return $this->once(
            'toobit_quote_websocket',
            fn (): ToobitQuoteWebsocket => new ToobitQuoteWebsocket(
                $this->config(),
                $this->logger()
            )
        );
    }

    public function positionMonitor(): PositionMonitor
    {
        return $this->once('position_monitor', fn (): PositionMonitor => new PositionMonitor(
            $this->config(),
            $this->logger(),
            $this->cronLock(),
            $this->marketData(),
            $this->positionRepository(),
            $this->positionUpdateRepository(),
            $this->positionManager(),
            $this->notifications(),
            $this->signalFormatter(),
            $this->pnl(),
            $this->riskManager(),
            $this->toobitQuoteWebsocket(),
            $this->martingaleCycleManager()
        ));
    }

    public function performanceReportRepository(): PerformanceReportRepository
    {
        return $this->once(
            'performance_report_repository',
            fn (): PerformanceReportRepository => new PerformanceReportRepository($this->app->db(), $this->config())
        );
    }

    public function dashboardRepository(): DashboardRepository
    {
        return $this->once(
            'dashboard_repository',
            fn (): DashboardRepository => new DashboardRepository($this->app->db(), $this->config())
        );
    }

    public function logViewer(): LogViewer
    {
        return $this->once('log_viewer', fn (): LogViewer => new LogViewer(
            $this->app->root(),
            (string) $this->config()->get('cursor_position_check.log_dir', 'logs/cursor-position-check'),
            (string) $this->config()->get('cursor_position_check.worker_log_dir', 'logs/cursor-worker')
        ));
    }

    public function dashboardHandler(): DashboardHandler
    {
        return $this->once('dashboard_handler', fn (): DashboardHandler => new DashboardHandler(
            $this->app,
            $this->config(),
            $this->performanceReportRepository(),
            $this->dashboardRepository(),
            $this->exchange(),
            $this->logViewer(),
            $this->positionRepository(),
            $this->positionManager(),
            $this->notifications(),
            $this->signalFormatter(),
            $this->positionUpdateRepository(),
            $this->marketData(),
            new DashboardSettingsAuth()
        ));
    }

    public function dashboardSettingsHandler(): DashboardSettingsHandler
    {
        return $this->once('dashboard_settings_handler', fn (): DashboardSettingsHandler => new DashboardSettingsHandler(
            $this->app,
            $this->config(),
            $this->dashboardHandler(),
            new DashboardSettingsAuth(),
            $this->app->root() . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'dashboard_settings.php'
        ));
    }

    public function telegramUserClient(): TelegramUserClient
    {
        return $this->once(
            'telegram_user_client',
            fn (): TelegramUserClient => new TelegramUserClient($this->app->root(), $this->config())
        );
    }

    public function telegramSignalRepository(): TelegramSignalRepository
    {
        return $this->once(
            'telegram_signal_repository',
            fn (): TelegramSignalRepository => new TelegramSignalRepository($this->app->db())
        );
    }

    public function telegramSignalWatcher(): TelegramSignalWatcher
    {
        return $this->once(
            'telegram_signal_watcher',
            fn (): TelegramSignalWatcher => new TelegramSignalWatcher(
                $this->config(),
                $this->logger(),
                $this->telegramUserClient(),
                $this->telegramSignalRepository(),
                new TelegramSignalParser(),
                $this->strategyRepository(),
                $this->positionRepository(),
                $this->paperTrader(),
                $this->marketData(),
                $this->notifications(),
                $this->signalFormatter()
            )
        );
    }

    public function dashboardSignalsHandler(): DashboardSignalsHandler
    {
        return $this->once(
            'dashboard_signals_handler',
            fn (): DashboardSignalsHandler => new DashboardSignalsHandler(
                $this->app,
                $this->config(),
                $this->dashboardHandler(),
                new DashboardSettingsAuth(),
                $this->telegramUserClient(),
                $this->telegramSignalRepository(),
                $this->telegramSignalWatcher()
            )
        );
    }

    public function dashboardSettingsPageHandler(): DashboardSettingsPageHandler
    {
        return $this->once('dashboard_settings_page_handler', fn (): DashboardSettingsPageHandler => new DashboardSettingsPageHandler(
            $this->config(),
            $this->dashboardHandler(),
            new DashboardSettingsAuth()
        ));
    }

    public function tradingReportFormatter(): TradingReportFormatter
    {
        return $this->once(
            'trading_report_formatter',
            fn (): TradingReportFormatter => new TradingReportFormatter('+03:30')
        );
    }

    public function tradingReportService(): TradingReportService
    {
        return $this->once('trading_report_service', fn (): TradingReportService => new TradingReportService(
            $this->performanceReportRepository(),
            $this->tradingReportFormatter(),
            $this->notifications(),
            $this->logger(),
            $this->cronLock(),
            $this->strategyRepository()
        ));
    }

    public function dailyStatusFormatter(): DailyStatusFormatter
    {
        return $this->once('daily_status_formatter', fn (): DailyStatusFormatter => new DailyStatusFormatter());
    }

    public function dailyStatusService(): DailyStatusService
    {
        return $this->once('daily_status_service', fn (): DailyStatusService => new DailyStatusService(
            $this->app->root(),
            $this->config(),
            $this->dashboardRepository(),
            $this->dailyStatusFormatter(),
            $this->notifications(),
            $this->logger(),
            $this->cronLock()
        ));
    }

    public function toobitMarket(): ToobitMarketDataProvider
    {
        return $this->once('toobit_market', function (): ToobitMarketDataProvider {
            $http = new HttpClient(
                $this->logger(),
                max(20, (int) $this->config()->get('market.http_timeout_seconds', 10)),
                max(1, (int) $this->config()->get('market.http_retries', 2)),
            );

            return new ToobitMarketDataProvider(
                $http,
                $this->logger(),
                (string) $this->config()->get('market.base_url', 'https://api.toobit.com')
            );
        });
    }

    public function toobitHistoryStore(): ToobitHistoryStore
    {
        return $this->once('toobit_history', fn (): ToobitHistoryStore => new ToobitHistoryStore(
            $this->toobitMarket(),
            $this->app->root() . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'market',
            (int) $this->config()->get('market.history_pause_microseconds', 150000)
        ));
    }

    public function backtestRunner(): BacktestRunner
    {
        return $this->once('backtest_runner', fn (): BacktestRunner => new BacktestRunner(
            $this->toobitHistoryStore(),
            $this->strategyFactory(),
            $this->signalEngine()
        ));
    }

    public function exchange(): ExchangeInterface
    {
        return $this->once('exchange', function (): ExchangeInterface {
            $apiKey = trim((string) $this->config()->get('toobit.api_key', ''));
            $apiSecret = trim((string) $this->config()->get('toobit.api_secret', ''));

            if ($apiKey === '' || $apiSecret === '') {
                return new UnsupportedExchange();
            }

            $costs = ToobitFuturesCostModel::standard();

            return new ToobitFuturesExchange(
                new ToobitPrivateClient(
                    $this->logger(),
                    $apiKey,
                    $apiSecret,
                    (string) $this->config()->get('market.base_url', 'https://api.toobit.com'),
                    (int) $this->config()->get('market.http_timeout_seconds', 15),
                ),
                $this->logger(),
                $costs,
                new LiveSettlementBuilder($costs)
            );
        });
    }

    private function once(string $key, callable $factory): mixed
    {
        if (!array_key_exists($key, $this->shared)) {
            $this->shared[$key] = $factory();
        }

        return $this->shared[$key];
    }
}
