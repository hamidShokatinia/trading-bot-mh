<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use TradingBot\Ai\AiAnalyst;
use TradingBot\Ai\AiDecision;
use TradingBot\Ai\AiReviewOutcome;
use TradingBot\Ai\ConsensusAiClient;
use TradingBot\Ai\CursorAgentsClient;
use TradingBot\Ai\CursorAgentsClientInterface;
use TradingBot\Ai\CursorModelCatalog;
use TradingBot\Ai\CursorModelProbe;
use TradingBot\Ai\CursorModelSelection;
use TradingBot\Ai\CursorPositionCheckFiller;
use TradingBot\Ai\CursorPositionCheckLogger;
use TradingBot\Ai\CursorPositionChecker;
use TradingBot\Ai\CursorWorkerRequestLogger;
use TradingBot\Ai\GeminiClientInterface;
use TradingBot\Ai\GeminiInteractionsClient;
use TradingBot\Ai\GptChatCompletionsClient;
use TradingBot\Ai\InMemoryAiReviewRepository;
use TradingBot\Ai\InMemoryCursorPositionCheckRepository;
use TradingBot\Ai\InMemoryPendingEntryRepository;
use TradingBot\Ai\PendingEntryFiller;
use TradingBot\Ai\TimeframeSeconds;
use TradingBot\Data\Candle;
use TradingBot\Data\MarketDataProvider;
use TradingBot\Data\OrderBook;
use TradingBot\Data\Ticker;
use TradingBot\Exchange\ToobitTradingStop;
use TradingBot\Data\CandleAggregator;
use TradingBot\Data\KlineHistorySource;
use TradingBot\Data\ToobitHistoryStore;
use TradingBot\Indicators\ADX;
use TradingBot\Indicators\ATR;
use TradingBot\Indicators\BollingerBands;
use TradingBot\Indicators\EMA;
use TradingBot\Indicators\IndicatorCalculator;
use TradingBot\Indicators\IndicatorSnapshot;
use TradingBot\Indicators\MACD;
use TradingBot\Indicators\RSI;
use TradingBot\Notifications\NullNotificationService;
use TradingBot\Notifications\SignalFormatter;
use TradingBot\Repository\InMemoryPositionRepository;
use TradingBot\Repository\InMemoryPositionUpdateRepository;
use TradingBot\Repository\StrategyRecord;
use TradingBot\Reports\DashboardRepository;
use TradingBot\Reports\PerformanceReportRepository;
use TradingBot\Reports\TradingReportFormatter;
use TradingBot\Risk\PositionSizer;
use TradingBot\Risk\ProfitLockStop;
use TradingBot\Risk\RiskManager;
use TradingBot\Risk\TradePlan;
use TradingBot\Signals\SignalEngine;
use TradingBot\Strategies\StrategyEnablement;
use TradingBot\Strategies\StrategyFactory;
use TradingBot\Strategies\StrategyInterface;
use TradingBot\Strategies\StrategyResult;
use TradingBot\Support\AppTime;
use TradingBot\Support\Application;
use TradingBot\Support\Config;
use TradingBot\Support\DailyProfitHalt;
use TradingBot\Support\Database;
use TradingBot\Support\Env;
use TradingBot\Support\EnvFileWriter;
use TradingBot\Support\Format;
use TradingBot\Support\Helpers;
use TradingBot\Support\Logger;
use TradingBot\Support\LogViewer;
use TradingBot\Http\DashboardSettingsAuth;
use TradingBot\Exchange\ToobitSymbol;
use TradingBot\Trading\ExchangeInterface;
use TradingBot\Trading\LiveExecutor;
use TradingBot\Trading\OhlcResolver;
use TradingBot\Trading\OrderRequest;
use TradingBot\Trading\PaperTrader;
use TradingBot\Trading\PnLCalculator;
use TradingBot\Trading\Position;
use TradingBot\Trading\PositionManager;
use TradingBot\Trading\ToobitFuturesCostModel;
use TradingBot\Trading\TradingProfileResolver;
use TradingBot\Trading\UnsupportedExchange;

$passed = 0;
$failed = 0;

function tb_assert(bool $condition, string $message): void
{
    global $passed, $failed;

    if ($condition) {
        $passed++;
        echo "OK    {$message}" . PHP_EOL;
        return;
    }

    $failed++;
    echo "FAIL  {$message}" . PHP_EOL;
}

function tb_candles(array $closes, float $baseVolume = 1000.0): array
{
    $out = [];
    $t = 1_700_000_000_000;

    foreach (array_values($closes) as $i => $close) {
        $open = $i === 0 ? (float) $close : (float) $closes[$i - 1];
        $close = (float) $close;
        $high = max($open, $close) + abs($close) * 0.001;
        $low = min($open, $close) - abs($close) * 0.001;
        $volume = $baseVolume + (($i % 7 === 0) ? $baseVolume : 0);
        $out[] = new Candle($t + ($i * 300000), $open, $high, $low, $close, $volume, $t + ($i * 300000) + 299999);
    }

    return $out;
}

function tb_trend_candles(int $count, string $direction = 'up'): array
{
    $closes = [];
    $price = $direction === 'up' ? 100.0 : 300.0;

    for ($i = 0; $i < $count; $i++) {
        $drift = $direction === 'up' ? 0.8 : -0.8;
        $price = max(1.0, $price + $drift);
        $closes[] = $price;
    }

    return tb_candles($closes, 1500);
}

function tb_flat_candles(int $count): array
{
    return tb_candles(array_fill(0, $count, 100.0), 800);
}

/**
 * @return list<Candle>
 */
function tb_ny_session_candles(string $scenario): array
{
    $tz = new DateTimeZone('America/New_York');
    $start = new DateTimeImmutable('2026-12-21 04:00:00', $tz);
    $startMs = $start->getTimestamp() * 1000;
    $bars = [];
    $price = 150.0;

    for ($i = 0; $i < 390; $i++) {
        $openMs = $startMs + ($i * 60_000);
        $ny = (new DateTimeImmutable('@' . intdiv($openMs, 1000)))->setTimezone($tz);
        $minute = ((int) $ny->format('G')) * 60 + (int) $ny->format('i');
        $open = $price;
        $close = $price;
        $high = $price + 0.4;
        $low = $price - 0.4;

        if ($minute === 5 * 60) {
            $high = 200.0;
        }
        if ($minute === 6 * 60) {
            $low = 100.0;
        }

        $bars[] = new Candle($openMs, $open, $high, $low, $close, 10.0, $openMs + 59_999);
    }

    if ($scenario === 'none') {
        return $bars;
    }

    $path = $scenario === 'long'
        ? [
            [106.0, 107.0, 105.0, 106.0],
            [106.0, 107.0, 105.4, 106.2],
            [106.2, 110.0, 105.8, 108.0],
            [108.0, 108.6, 106.4, 107.0],
            [107.0, 107.4, 105.6, 106.4],
            [106.4, 106.8, 104.8, 105.6],
            [105.6, 106.0, 97.0, 100.0],
            [100.0, 103.0, 99.4, 102.0],
            [102.0, 104.2, 101.4, 103.4],
            [103.4, 112.0, 103.0, 111.0],
            [111.0, 111.6, 108.8, 110.0],
            [110.0, 111.0, 108.2, 109.2],
            [109.2, 114.5, 108.8, 113.6],
            [113.6, 113.8, 111.4, 112.2],
            [112.2, 112.6, 110.6, 111.4],
            [114.4, 115.6, 114.0, 115.2],
        ]
        : [
            [194.0, 195.0, 193.4, 194.2],
            [194.2, 195.0, 193.6, 194.0],
            [194.0, 194.4, 190.0, 191.2],
            [191.2, 193.4, 190.8, 192.6],
            [192.6, 195.2, 192.0, 194.4],
            [194.4, 197.0, 194.0, 196.2],
            [196.2, 203.0, 195.6, 199.0],
            [199.0, 199.6, 196.4, 197.2],
            [197.2, 197.8, 194.6, 195.4],
            [195.4, 195.8, 188.6, 189.0],
            [189.0, 191.4, 188.4, 190.6],
            [190.6, 191.2, 188.8, 189.8],
            [189.8, 190.2, 185.0, 186.2],
            [186.2, 188.4, 185.8, 187.6],
            [187.6, 188.8, 186.6, 188.0],
            [185.2, 185.4, 184.2, 184.5],
        ];

    $tradeStart = (new DateTimeImmutable('2026-12-21 09:30:00', $tz))->getTimestamp() * 1000;
    foreach ($path as $offset => $ohlc) {
        $openMs = $tradeStart + ($offset * 60_000);
        $index = intdiv($openMs - $startMs, 60_000);
        $bars[$index] = new Candle($openMs, $ohlc[0], $ohlc[1], $ohlc[2], $ohlc[3], 10.0, $openMs + 59_999);
    }

    $lastIndex = intdiv(($tradeStart + ((count($path) - 1) * 60_000)) - $startMs, 60_000);

    return array_slice($bars, 0, $lastIndex + 1);
}

function tb_strategy_params(): array
{
    return [
        'ema_fast' => 5,
        'ema_slow' => 10,
        'ema_trend' => 20,
        'rsi_period' => 14,
        'rsi_long_min' => 40,
        'rsi_long_max' => 100,
        'rsi_short_min' => 0,
        'rsi_short_max' => 60,
        'macd_fast' => 5,
        'macd_slow' => 13,
        'macd_signal' => 4,
        'adx_period' => 14,
        'adx_min' => 1,
        'atr_period' => 14,
        'bb_period' => 20,
        'bb_stddev' => 2.0,
        'default_leverage' => 10,
        'risk_reward' => 2.0,
        'atr_sl_multiplier' => 1.5,
        'min_signal_confidence' => 70,
    ];
}

function tb_config(array $override = []): Config
{
    $base = [
        'market' => [
            'symbols' => ['BTCUSDT', 'ETHUSDT', 'BNBUSDT', 'SOLUSDT', 'XRPUSDT', 'DOGEUSDT'],
        ],
        'trading' => [
            'mode' => 'paper',
            'live_enabled' => false,
            'paper_enabled' => true,
            'default_leverage' => 10,
            'max_open_positions' => 5,
            'min_signal_confidence' => 70,
            'risk_reward' => 2.0,
            'atr_sl_multiplier' => 1.5,
            'position_update_interval_minutes' => 0,
            'ohlc_mode' => 'CONSERVATIVE',
            'entry_timing' => 'CURRENT_CLOSE',
            'virtual_equity' => 10000.0,
            'initial_balance' => 10000.0,
            'position_size' => 100.0,
            'max_risk_percent' => 1.0,
            'risk_per_trade_percent' => 1.0,
            'sizing_mode' => 'fixed_margin',
            'one_position_per_symbol' => true,
            'paper_track_inverse' => false,
            'paper_track_signal_modes' => ['NORMAL'],
            'futures_taker_fee_rate' => 0.0006,
            'futures_maker_fee_rate' => 0.0002,
            'min_fee_reward_coverage' => 2.0,
            'profit_lock_enabled' => false,
            'profit_lock_activate_percent' => 3.0,
            'profit_lock_step_percent' => 1.0,
            'profit_lock_ratio' => 0.5,
            'max_profit_percent' => 0.0,
            'profit_cap_close_enabled' => true,
            'profit_cap_close_fee_cover_ratio' => 1.0,
            'open_position_poll_enabled' => true,
            'open_position_poll_interval_seconds' => 3,
            'open_position_poll_budget_seconds' => 55,
            'open_position_ws_enabled' => false,
            'open_position_ws_seconds' => 55,
            'live' => [
                'enabled' => false,
                'symbols' => ['BTCUSDT', 'ETHUSDT'],
                'default_leverage' => 10,
                'max_open_positions' => 5,
                'min_signal_confidence' => 70,
                'risk_reward' => 2.0,
                'atr_sl_multiplier' => 1.5,
                'position_size' => 100.0,
                'sizing_mode' => 'fixed_margin',
                'max_risk_percent' => 1.0,
                'risk_per_trade_percent' => 1.0,
                'initial_balance' => 10000.0,
                'virtual_equity' => 10000.0,
                'one_position_per_symbol' => true,
                'paper_track_inverse' => false,
                'strategies' => [
                    'martingale' => ['enabled' => false, 'direction_mode' => 'ALL', 'signal_mode' => 'NORMAL'],
                    'ny_session' => ['enabled' => false, 'direction_mode' => 'ALL', 'signal_mode' => 'NORMAL'],
                ],
            ],
            'paper' => [
                'enabled' => true,
                'symbols' => ['BTCUSDT', 'ETHUSDT', 'BNBUSDT', 'SOLUSDT', 'XRPUSDT', 'DOGEUSDT'],
                'default_leverage' => 10,
                'max_open_positions' => 5,
                'min_signal_confidence' => 70,
                'risk_reward' => 2.0,
                'atr_sl_multiplier' => 1.5,
                'position_size' => 100.0,
                'sizing_mode' => 'fixed_margin',
                'max_risk_percent' => 1.0,
                'risk_per_trade_percent' => 1.0,
                'initial_balance' => 10000.0,
                'virtual_equity' => 10000.0,
                'one_position_per_symbol' => true,
                'paper_track_inverse' => false,
                'strategies' => [
                    'martingale' => ['enabled' => true, 'direction_mode' => 'ALL', 'signal_mode' => 'NORMAL'],
                    'ny_session' => ['enabled' => true, 'direction_mode' => 'ALL', 'signal_mode' => 'NORMAL'],
                ],
            ],
        ],
        'strategies' => [
            'martingale' => ['enabled' => true, 'direction_mode' => 'ALL', 'signal_mode' => 'NORMAL'],
            'ny_session' => ['enabled' => true, 'paper_enabled' => true, 'live_enabled' => false, 'direction_mode' => 'ALL', 'signal_mode' => 'NORMAL', 'min_rr' => 4.0],
        ],
        'indicators' => tb_strategy_params(),
    ];

    $merged = array_replace_recursive($base, $override);
    $mode = strtolower((string) ($merged['trading']['mode'] ?? 'paper')) === 'live' ? 'live' : 'paper';

    if (!isset($override['trading']['live_enabled']) && !isset($override['trading']['live']['enabled'])) {
        $merged['trading']['live_enabled'] = $mode === 'live';
        $merged['trading']['live']['enabled'] = $mode === 'live';
    }
    if (!isset($override['trading']['paper_enabled']) && !isset($override['trading']['paper']['enabled'])) {
        $merged['trading']['paper_enabled'] = $mode === 'paper';
        $merged['trading']['paper']['enabled'] = $mode === 'paper';
    }

    $sharedKeys = [
        'default_leverage',
        'max_open_positions',
        'min_signal_confidence',
        'risk_reward',
        'atr_sl_multiplier',
        'position_size',
        'sizing_mode',
        'max_risk_percent',
        'risk_per_trade_percent',
        'initial_balance',
        'virtual_equity',
        'one_position_per_symbol',
        'paper_track_inverse',
        'cut_loss_enabled',
        'max_profit_percent',
        'min_profit_percent',
        'min_profit_protection_enabled',
        'max_loss_percent',
        'loss_cap_close_enabled',
        'profit_cap_close_enabled',
        'profit_cap_close_fee_cover_ratio',
        'open_position_poll_enabled',
        'open_position_poll_interval_seconds',
        'open_position_poll_budget_seconds',
        'open_position_ws_enabled',
        'open_position_ws_seconds',
    ];
    foreach (['live', 'paper'] as $book) {
        foreach ($sharedKeys as $key) {
            if (isset($override['trading'][$key]) && !isset($override['trading'][$book][$key])) {
                // Shared trading.* overrides apply to live only for daily caps (paper stays off unless paper.* set).
                if (in_array($key, [
                    'max_profit_percent',
                    'min_profit_percent',
                    'min_profit_protection_enabled',
                    'max_loss_percent',
                    'loss_cap_close_enabled',
                    'profit_cap_close_enabled',
                    'cut_loss_enabled',
                ], true) && $book === 'paper') {
                    continue;
                }
                $merged['trading'][$book][$key] = $merged['trading'][$key];
            }
        }
    }

    $merged['trading']['mode'] = ($merged['trading']['live_enabled'] ?? false) ? 'live' : 'paper';

    return new Config($merged);
}

$_ENV['TEST_HELPER_KEY'] = 'BTCUSDT, ETHUSDT, ,SOLUSDT';
tb_assert(Helpers::envList('TEST_HELPER_KEY') === ['BTCUSDT', 'ETHUSDT', 'SOLUSDT'], 'Helpers::envList splits symbols');
unset($_ENV['TEST_HELPER_KEY'], $_SERVER['TEST_HELPER_KEY']);

$config = new Config(['trading' => ['default_leverage' => 10]]);
tb_assert($config->get('trading.default_leverage') === 10, 'Config supports dot notation');

$dsn = Database::dsn([
    'host' => '127.0.0.1',
    'port' => 3306,
    'database' => 'trading_bot',
    'charset' => 'utf8mb4',
]);
tb_assert($dsn === 'mysql:host=127.0.0.1;port=3306;dbname=trading_bot;charset=utf8mb4', 'Database::dsn builds MySQL DSN');

try {
    Database::connect([
        'host' => '127.0.0.1',
        'database' => 'trading_bot',
        'username' => '',
        'password' => '',
    ]);
    tb_assert(false, 'Database::connect rejects empty username');
} catch (InvalidArgumentException) {
    tb_assert(true, 'Database::connect rejects empty username');
}

$logDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'trading-bot-logs-' . uniqid('', true);
$logger = new Logger($logDir, true);
$logger->info('Market scan started', ['symbol' => 'BTCUSDT', 'bot_token' => 'secret-value']);
$contents = file_get_contents($logger->path());
tb_assert(is_string($contents) && str_contains($contents, 'Market scan started'), 'Logger writes structured lines');
tb_assert(is_string($contents) && !str_contains($contents, 'secret-value'), 'Logger redacts secrets');

$muteDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'trading-bot-logs-mute-' . uniqid('', true);
$muteLogger = new Logger($muteDir, true);
$muteLogger->muteInfoWarningWhen(static fn (): bool => true);
$muteLogger->info('should not write');
$muteLogger->warning('should not write either');
$muteLogger->event('Position opened', ['symbol' => 'BTCUSDT', 'side' => 'LONG']);
$muteLogger->error('hard failure');
$muteContents = is_file($muteLogger->path()) ? (string) file_get_contents($muteLogger->path()) : '';
tb_assert(!str_contains($muteContents, 'should not write'), 'Muted INFO/WARNING are not written');
tb_assert(str_contains($muteContents, 'Position opened'), 'Logger event bypasses mute');
tb_assert(str_contains($muteContents, 'hard failure'), 'ERROR still writes while muted');
foreach (glob($muteDir . DIRECTORY_SEPARATOR . '*.log') ?: [] as $file) {
    unlink($file);
}
@rmdir($muteDir);

$viewerRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'trading-bot-logview-' . uniqid('', true);
$viewerLogs = $viewerRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
$viewerCron = $viewerRoot . DIRECTORY_SEPARATOR . 'cron';
mkdir($viewerLogs, 0777, true);
mkdir($viewerCron, 0777, true);
file_put_contents(
    $viewerLogs . DIRECTORY_SEPARATOR . 'app-2026-09-08.log',
    json_encode(['ts' => '2026-09-08 10:00:00', 'level' => 'INFO', 'message' => 'Market scan completed', 'context' => ['opened' => 0]], JSON_UNESCAPED_SLASHES) . "\n"
    . json_encode(['ts' => '2026-09-08 10:01:00', 'level' => 'ERROR', 'message' => 'HTTP request failed', 'context' => []], JSON_UNESCAPED_SLASHES) . "\n"
);
file_put_contents(
    $viewerCron . DIRECTORY_SEPARATOR . 'error_log',
    "[08-Sep-2026 09:57:09 Asia/Tehran] PHP Fatal error: Too many connections\n"
);
$viewer = new LogViewer($viewerRoot);
$allLogs = $viewer->recent(50, 'all', 'all');
tb_assert(count($allLogs['entries']) >= 3, 'LogViewer reads app and cron entries');
$errorOnly = $viewer->recent(50, 'ERROR', 'all');
tb_assert(count($errorOnly['entries']) >= 2, 'LogViewer filters ERROR level');
$cronOnly = $viewer->recent(50, 'all', 'cron');
tb_assert(count($cronOnly['entries']) >= 1, 'LogViewer filters cron source');
file_put_contents(
    $viewerLogs . DIRECTORY_SEPARATOR . 'live-2026-09-08.log',
    json_encode(['ts' => '2026-09-08 10:02:00', 'level' => 'INFO', 'message' => 'Live opened', 'context' => ['mode' => 'live']], JSON_UNESCAPED_SLASHES) . "\n"
);
file_put_contents(
    $viewerLogs . DIRECTORY_SEPARATOR . 'paper-2026-09-08.log',
    json_encode(['ts' => '2026-09-08 10:03:00', 'level' => 'INFO', 'message' => 'Paper opened', 'context' => ['mode' => 'paper']], JSON_UNESCAPED_SLASHES) . "\n"
);
$splitLogs = $viewer->recentSplit(50, 'all', 'app');
tb_assert(count($splitLogs['live']['entries']) >= 1, 'LogViewer split includes live book');
tb_assert(count($splitLogs['paper']['entries']) >= 1, 'LogViewer split includes paper book');
$liveOnly = $viewer->recent(50, 'all', 'app', 'all', 'live');
tb_assert(count($liveOnly['entries']) >= 1, 'LogViewer filters live book');
foreach ([$viewerLogs . DIRECTORY_SEPARATOR . 'app-2026-09-08.log', $viewerLogs . DIRECTORY_SEPARATOR . 'live-2026-09-08.log', $viewerLogs . DIRECTORY_SEPARATOR . 'paper-2026-09-08.log', $viewerCron . DIRECTORY_SEPARATOR . 'error_log'] as $file) {
    @unlink($file);
}
@rmdir($viewerLogs);
@rmdir($viewerRoot . DIRECTORY_SEPARATOR . 'storage');
@rmdir($viewerCron);
@rmdir($viewerRoot);

foreach (glob($logDir . DIRECTORY_SEPARATOR . '*.log') ?: [] as $file) {
    unlink($file);
}
rmdir($logDir);

$envFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'trading-bot-env-' . uniqid('', true) . '.env';
unset($_ENV['TB_TEST_A'], $_SERVER['TB_TEST_A']);
putenv('TB_TEST_A');
file_put_contents($envFile, "TB_TEST_A=hello\n");
Env::load($envFile);
tb_assert(($_ENV['TB_TEST_A'] ?? null) === 'hello', 'Env::load parses values');
unlink($envFile);
unset($_ENV['TB_TEST_A'], $_SERVER['TB_TEST_A']);
putenv('TB_TEST_A');

$envFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'trading-bot-env-empty-' . uniqid('', true) . '.env';
$_SERVER['TB_TEST_A'] = '';
$_ENV['TB_TEST_A'] = '';
file_put_contents($envFile, "TB_TEST_A=fromfile\n");
Env::load($envFile);
tb_assert(($_ENV['TB_TEST_A'] ?? null) === 'fromfile', 'Env::load fills empty placeholder values from .env');
unlink($envFile);
unset($_ENV['TB_TEST_A'], $_SERVER['TB_TEST_A']);
putenv('TB_TEST_A');

Application::reset();
$app = Application::boot(dirname(__DIR__));
tb_assert(in_array((string) $app->config()->get('market.provider'), ['toobit', 'binance'], true), 'Application boots config without database');
tb_assert($app->services()->exchange() instanceof ExchangeInterface, 'Exchange interface is wired');

AppTime::configureFromString('06:00');
$beforeReset = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-01-02 05:30:00', AppTime::zone());
$afterReset = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', '2026-01-02 07:00:00', AppTime::zone());
tb_assert(AppTime::calendarDay($beforeReset->getTimestamp()) === '2026-01-01', 'Trading day before reset hour stays on previous day');
tb_assert(AppTime::calendarDay($afterReset->getTimestamp()) === '2026-01-02', 'Trading day after reset hour advances');
tb_assert(AppTime::startOfDay($afterReset) === '2026-01-02 06:00:00', 'Trading day starts at configured reset time');
tb_assert(AppTime::resetTimeLabel() === '06:00', 'Reset time label matches configured value');
AppTime::configureFromString('00:00');

Application::reset();

$constants = array_fill(0, 30, 50.0);
tb_assert(abs((float) EMA::last($constants, 10) - 50.0) < 0.0001, 'EMA of flat series equals price');

$upOnly = [];
for ($i = 1; $i <= 30; $i++) {
    $upOnly[] = (float) $i;
}
$rsiUp = RSI::last($upOnly, 14);
tb_assert($rsiUp !== null && $rsiUp > 90, 'RSI approaches 100 on strong up moves');

$downOnly = [];
for ($i = 30; $i >= 1; $i--) {
    $downOnly[] = (float) $i;
}
$rsiDown = RSI::last($downOnly, 14);
tb_assert($rsiDown !== null && $rsiDown < 10, 'RSI approaches 0 on strong down moves');

$macdFlat = MACD::last($constants, 12, 26, 9);
tb_assert($macdFlat['macd'] !== null && abs($macdFlat['macd']) < 0.0001, 'MACD is near zero on flat prices');

$highs = [];
$lows = [];
$closes = [];
$price = 100.0;
for ($i = 0; $i < 40; $i++) {
    $highs[] = $price + 2;
    $lows[] = $price - 2;
    $closes[] = $price;
    $price += 0.5;
}
$atr = ATR::last($highs, $lows, $closes, 14);
tb_assert($atr !== null && $atr > 0, 'ATR is positive');

$adx = ADX::last($highs, $lows, $closes, 14);
tb_assert($adx['adx'] !== null && $adx['adx'] >= 0 && $adx['adx'] <= 100, 'ADX stays between 0 and 100');

$bb = BollingerBands::last($constants, 20, 2.0);
tb_assert($bb['middle'] !== null && abs($bb['middle'] - 50.0) < 0.0001, 'Bollinger middle equals SMA');
tb_assert($bb['upper'] !== null && $bb['lower'] !== null && $bb['upper'] >= $bb['lower'], 'Bollinger upper is above lower');

$pnl = new PnLCalculator();
tb_assert(abs($pnl->priceChangePercent('LONG', 100, 101) - 1.0) < 0.0001, 'LONG price change profit');
tb_assert(abs($pnl->leveragedPercent('LONG', 100, 101, 10) - 10.0) < 0.0001, 'LONG 10x leveraged profit');
tb_assert(abs($pnl->priceChangePercent('LONG', 100, 99) + 1.0) < 0.0001, 'LONG price change loss');
tb_assert(abs($pnl->leveragedPercent('LONG', 100, 99, 10) + 10.0) < 0.0001, 'LONG 10x leveraged loss');
tb_assert(abs($pnl->priceChangePercent('SHORT', 100, 99) - 1.0) < 0.0001, 'SHORT price change profit');
tb_assert(abs($pnl->leveragedPercent('SHORT', 100, 99, 10) - 10.0) < 0.0001, 'SHORT 10x leveraged profit');
tb_assert(abs($pnl->priceChangePercent('SHORT', 100, 101) + 1.0) < 0.0001, 'SHORT price change loss');
tb_assert(abs($pnl->leveragedPercent('SHORT', 100, 101, 10) + 10.0) < 0.0001, 'SHORT 10x leveraged loss');
tb_assert(abs($pnl->money(10.0, 100.0) - 10.0) < 0.0001, 'Fixed size profit is $10 on +10%');
tb_assert(abs($pnl->money(-15.0, 100.0) + 15.0) < 0.0001, 'Fixed size loss is -$15 on -15%');
tb_assert(Format::money(12.5) === '+$12.50', 'Format signed profit');
tb_assert(Format::money(-8.0) === '-$8.00', 'Format signed loss');
tb_assert(Format::money(100.0, 2, false) === '$100.00', 'Format unsigned size');

$fees = new ToobitFuturesCostModel(0.0006, 0.0002);
tb_assert(abs($fees->takerRate() - 0.0006) < 1e-12, 'VIP0 futures taker fee is 0.06%');
tb_assert(abs($fees->makerRate() - 0.0002) < 1e-12, 'VIP0 futures maker fee is 0.02%');
tb_assert(abs($fees->openFeeUsdt(83.226) - (-0.0499356)) < 1e-12, 'Opening fee = -(notional * taker)');
tb_assert(abs($fees->closeFeeUsdt(41.05833333333333) - (-0.024635)) < 1e-9, 'Closing fee = -(notional * taker)');
$positionPnl = $fees->positionPnlUsdt(-0.169, -0.0499356, -0.024635, -0.00266649);
tb_assert(abs($positionPnl - (-0.24623709)) < 1e-12, 'Position PnL = realized + open + close + funding');
$feePnl = new PnLCalculator($fees);
$feeSettlement = $feePnl->settlementFromPrices('LONG', 100.0, 110.0, 0.0, 10, 100.0);
tb_assert(abs($feeSettlement->realizedPnlUsdt - 100.0) < 1e-9, 'Fee model realized PnL excludes fees');
tb_assert(abs($feeSettlement->openFee - (-0.6)) < 1e-9, 'Fee model open fee on $1000 notional');
tb_assert(abs($feeSettlement->closeFee - (-0.66)) < 1e-9, 'Fee model close fee on exit notional');
tb_assert(abs($feeSettlement->positionPnlUsdt - 98.74) < 1e-9, 'Fee model position PnL nets fees');
tb_assert(abs($feePnl->leveragedFromSettlement($feeSettlement, 100.0) - 98.74) < 1e-9, 'Leveraged % = position PnL / margin');

$liveSettle = new \TradingBot\Trading\LiveSettlementBuilder($fees);
$badClose = $liveSettle->fromHistoryRow([
    'openAvgPrice' => 78191.50,
    'closeAvgPrice' => 78322.40,
    'openFee' => 0.06098937,
    'closeFee' => 61.091472,
    'realizedPnL' => 0,
    'closeTotalQty' => 1.3,
], 'LONG', 78322.40, 1.3, 10.164895, 10, 78191.50);
tb_assert(abs($badClose->closePrice - 78322.40) < 1e-6, 'Live settlement keeps exchange close avg');
tb_assert($badClose->closeFee > -0.2 && $badClose->closeFee < 0, 'Live close fee is not contract-sized');
tb_assert($badClose->realizedPnlUsdt > 0, 'Live gross PnL is a win from exchange prices');
tb_assert($badClose->positionPnlUsdt > 0, 'Live net PnL is a win after sane fees');
tb_assert($feePnl->leveragedFromSettlement($badClose, 10.164895) > 0, 'Live leveraged PnL is not -600%');
tb_assert($feePnl->leveragedFromSettlement($badClose, 10.164895) < 20, 'Live leveraged PnL stays near price*leverage');
tb_assert(abs($feePnl->leveragedPercent('LONG', 100.0, 110.0, 10) - 98.74) < 1e-9, 'percentFees matches USDT settlement');
tb_assert(abs($pnl->calculatePriceChangePercent('LONG', 100, 101) - 1.0) < 0.0001, 'canonical LONG price change profit');
tb_assert(abs($pnl->calculateLeveragedPnlPercent('LONG', 100, 101, 10) - 10.0) < 0.0001, 'canonical LONG 10x gross');
tb_assert(abs($pnl->calculateNetPnlPercent('LONG', 100, 101, 10) - 10.0) < 0.0001, 'canonical LONG 10x net zero-cost');
tb_assert(abs($pnl->calculateLeveragedPnlPercent('LONG', 100, 101, 1) - 1.0) < 0.0001, 'canonical LONG 1x gross');
tb_assert(abs($pnl->calculateNetPnlPercent('LONG', 100, 100, 10)) < 1e-12, 'canonical zero movement net');
tb_assert(abs($pnl->calculateLeveragedPnlPercent('SHORT', 100, 99, 10) - 10.0) < 0.0001, 'canonical SHORT profit gross');
tb_assert(abs($pnl->calculateLeveragedPnlPercent('SHORT', 100, 101, 10) + 10.0) < 0.0001, 'canonical SHORT loss gross');
$dogeBreak = $feePnl->breakdown('LONG', 0.06984, 0.06993, 10);
tb_assert(abs($dogeBreak['gross_leveraged_percent'] - 1.289233161) < 0.01, 'DOGE example gross ~1.29%');
tb_assert(abs($dogeBreak['net_leveraged_percent'] - 0.09) < 0.05, 'DOGE example net ~0.09% after fees');
$solBreak = $feePnl->breakdown('LONG', 75.75, 75.81, 10);
tb_assert($solBreak['net_leveraged_percent'] < 0, 'SOL tiny move is net negative after fees');
$xrpBreak = $feePnl->breakdown('LONG', 1.0064, 1.0065, 10);
tb_assert(abs($xrpBreak['net_leveraged_percent'] + 1.10) < 0.05, 'XRP tiny move nets about -1.10% after fees');

$riskConfig = tb_config();
$risk = new RiskManager($riskConfig, new InMemoryPositionRepository(), new PositionSizer());
$plan = $risk->plan('LONG', 100.0, tb_trend_candles(80, 'up'));
tb_assert($plan->stopLoss < $plan->entry, 'LONG SL is below entry');
tb_assert($plan->takeProfit > $plan->entry, 'LONG TP is above entry');
tb_assert(abs(($plan->takeProfit - $plan->entry) / ($plan->entry - $plan->stopLoss) - 2.0) < 0.0001, 'LONG risk/reward is 1:2');

$shortPlan = $risk->plan('SHORT', 100.0, tb_trend_candles(80, 'down'));
tb_assert($shortPlan->stopLoss > $shortPlan->entry, 'SHORT SL is above entry');
tb_assert($shortPlan->takeProfit < $shortPlan->entry, 'SHORT TP is below entry');

$sizer = new PositionSizer();
tb_assert(abs($sizer->quantity(10000, 1, 100, 98) - 50.0) < 0.0001, 'Position sizer uses risk distance');
tb_assert(abs($sizer->quantityForSize(100.0, 50.0, 10) - 20.0) < 0.0001, 'Fixed $100 size at 10x is 20 units');
$minSized = $sizer->ensureExchangeMinimum(5.0, 72000.0, 10, 0.001, 0.001, 10.0, 10.0);
tb_assert($minSized['quantity'] + 1e-12 >= 0.001, 'Exchange minimum raises BTC quantity to minQty');
tb_assert($minSized['notional'] + 1e-6 >= 72.0, 'Exchange minimum raises notional for BTC minQty');
tb_assert($minSized['margin'] + 1e-6 >= 7.2, 'Exchange minimum raises margin for BTC minQty');
$stepSized = $sizer->ensureExchangeMinimum(5.0, 2284.0, 10, 0.01, 0.01, 50.0, 50.0);
tb_assert(abs(fmod($stepSized['quantity'] + 1e-12, 0.01)) < 1e-8 || abs(fmod($stepSized['quantity'] + 1e-12, 0.01) - 0.01) < 1e-8, 'Exchange minimum rounds quantity to stepSize');
tb_assert($stepSized['notional'] + 1e-6 >= 50.0, 'Exchange minimum respects min notional/amount');
$contractSized = $sizer->ensureExchangeMinimum(10.0, 100000.0, 10, 1.0, 1.0, 10.0, 10.0, 0.0001);
tb_assert($contractSized['quantity'] < 0.01, 'Contract minQty is scaled by multiplier not treated as coins');
tb_assert($contractSized['notional'] < 150.0, 'Contract-scaled BTC size stays near configured notional');
$stepTrap = $sizer->ensureExchangeMinimum(10.0, 100476.48, 10, 0.1, 0.1, 10.0, 10.0, 0.0001);
tb_assert($stepTrap['notional'] < 500.0, 'Oversized lot step is retried as contracts');
$ethMargin = (0.25 * 3939.1816) / 10;
tb_assert(abs($ethMargin - 98.47954) < 0.0001, 'ETH 0.25 qty is ~98 USDT margin not 984 notional');

$calculator = new IndicatorCalculator();
$params = tb_strategy_params();

$up = tb_trend_candles(120, 'up');
$down = tb_trend_candles(120, 'down');
$flat = tb_flat_candles(80);

$strategyFactory = new StrategyFactory(tb_config(), $calculator);
foreach (['trend_following', 'trend_following_2', 'breakout', 'break_even_sweep', 'v_shape', 'btb', 'btb_sp2l', 'gold_btb', 'sp2l', 'funding_arbitrage', 'futures_grid', 'statistical_pairs', 'market_making', 'spot_grid', 'dca'] as $removedSlug) {
    tb_assert(!in_array($removedSlug, StrategyEnablement::CATALOG, true), "Disabled/removed strategy {$removedSlug} is not in active catalog");
    $threw = false;
    try {
        $strategyFactory->make($removedSlug);
    } catch (\InvalidArgumentException) {
        $threw = true;
    }
    tb_assert($threw, "StrategyFactory throws for non-catalog strategy {$removedSlug}");
}

tb_assert(StrategyEnablement::CATALOG === ['martingale', 'ny_session'], 'Active catalog contains martingale and ny_session');
tb_assert($strategyFactory->make('martingale')->slug() === 'martingale', 'Factory maps martingale');
tb_assert($strategyFactory->make('ny_session')->slug() === 'ny_session', 'Factory maps ny_session');
$voucherStrategyThrew = false;
try {
    $strategyFactory->make('voucher');
} catch (\InvalidArgumentException) {
    $voucherStrategyThrew = true;
}
tb_assert($voucherStrategyThrew, 'StrategyFactory rejects voucher as a strategy');
tb_assert(
    PerformanceReportRepository::normalizeStrategies('martingale,ny_session,voucher,v_shape,sp2l') === ['martingale', 'ny_session'],
    'Strategy filter normalizes active catalog slugs only'
);

$mtgPaper = (new TradingProfileResolver(tb_config(['trading' => ['mode' => 'paper']])))->paper();
$mtgLive = (new TradingProfileResolver(tb_config(['trading' => ['mode' => 'live']])))->live();
tb_assert(!$mtgPaper->isStrategyEnabled('sp2l'), 'SP2L is retired on paper book');
tb_assert(!$mtgLive->isStrategyEnabled('sp2l'), 'SP2L is retired on live book');

function tb_position_data(array $override = []): array
{
    static $n = 1;
    $n++;

    return array_merge([
        'symbol' => 'BTCUSDT',
        'side' => 'LONG',
        'timeframe' => '5m',
        'strategy_id' => 1,
        'confidence' => 80,
        'risk_reward' => 2.0,
        'leverage' => 10,
        'reasons' => ['test'],
        'candle_open_time' => 1_700_000_000_000 + $n,
        'entry_price' => 100.0,
        'stop_loss' => 90.0,
        'take_profit' => 110.0,
        'current_price' => 100.0,
        'status' => Position::OPEN,
        'opened_at' => AppTime::now(),
        'strategy_slug' => 'martingale',
    ], $override);
}

$positions = new InMemoryPositionRepository();
$updates = new InMemoryPositionUpdateRepository();
$engineRisk = new RiskManager($riskConfig, $positions, new PositionSizer());
$engine = new SignalEngine(
    $riskConfig,
    $positions,
    $engineRisk,
    new PaperTrader($positions),
    new LiveExecutor($riskConfig, new UnsupportedExchange(), new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-live-' . uniqid('', true), true)),
    new NullNotificationService(),
    new SignalFormatter(),
    new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-engine-' . uniqid('', true), true),
    new \TradingBot\Signals\SignalPolicyResolver($riskConfig)
);

$alwaysLong = new class implements StrategyInterface {
    public function slug(): string
    {
        return 'martingale';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function analyze(string $symbol, string $timeframe, array $candles): StrategyResult
    {
        $last = $candles[array_key_last($candles)];

        return new StrategyResult(StrategyResult::LONG, 84, ['EMA20 > EMA50', 'ADX = 28'], $last->close);
    }

    public function generate(\TradingBot\Strategies\MarketContext $ctx): array
    {
        return [];
    }
};

$first = $engine->process('BTCUSDT', '5m', $up, $alwaysLong, 1, 'martingale');
tb_assert($first instanceof Position, 'Signal engine opens position directly');
tb_assert($positions->countOpen() === 1, 'Paper trader opens virtual position');
$second = $engine->process('BTCUSDT', '5m', $up, $alwaysLong, 1, 'martingale');
tb_assert($second === null, 'Duplicate candle/direction/strategy is blocked');
$eth = $engine->process('ETHUSDT', '5m', $up, $alwaysLong, 1, 'martingale');
tb_assert($eth instanceof Position, 'Another symbol can still open a position');

$liveOnlyPositions = new InMemoryPositionRepository();
$liveOnlyConfig = tb_config(['trading' => ['mode' => 'live']]);
$liveOnlyRisk = new RiskManager($liveOnlyConfig, $liveOnlyPositions, new PositionSizer());
$liveOnlyEngine = new SignalEngine(
    $liveOnlyConfig,
    $liveOnlyPositions,
    $liveOnlyRisk,
    new PaperTrader($liveOnlyPositions),
    new LiveExecutor($liveOnlyConfig, new UnsupportedExchange(), new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-live-only-' . uniqid('', true), true)),
    new NullNotificationService(),
    new SignalFormatter(),
    new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-live-only-log-' . uniqid('', true), true),
    new \TradingBot\Signals\SignalPolicyResolver($liveOnlyConfig)
);
$liveBlocked = $liveOnlyEngine->process('SOLUSDT', '5m', $up, $alwaysLong, 1, 'martingale');
tb_assert($liveBlocked === null, 'Preferred live without exchange credentials does not open paper');
tb_assert($liveOnlyPositions->countOpen() === 0, 'No paper fallback position when live is preferred');

$alwaysOther = new class implements StrategyInterface {
    public function slug(): string
    {
        return 'martingale';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function analyze(string $symbol, string $timeframe, array $candles): StrategyResult
    {
        $last = $candles[array_key_last($candles)];

        return new StrategyResult(StrategyResult::LONG, 84, ['EMA stack'], $last->close);
    }

    public function generate(\TradingBot\Strategies\MarketContext $ctx): array
    {
        return [];
    }
};
$trendBtc = $engine->process('BTCUSDT', '5m', $up, $alwaysOther, 2, 'martingale');
tb_assert($trendBtc === null, 'Same symbol blocked under another strategy');
tb_assert($positions->countOpenByStrategy('martingale') === 2, 'Strategy open count is per strategy');
tb_assert($positions->countOpenByStrategy('martingale') === 0, 'Other strategy cannot open duplicate symbol');

$manager = new PositionManager($positions, $updates, $pnl, new OhlcResolver(), $riskConfig, new LiveExecutor($riskConfig, new UnsupportedExchange(), new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-pm-' . uniqid('', true), true)));
$openPositions = $positions->open();
$btc = $openPositions[0];
$slHit = $manager->applyPrice($btc, $btc->stopLoss - 1, false);
tb_assert($slHit->status === Position::SL_HIT, 'Position manager SL_HIT');
tb_assert($slHit->result === 'LOSS', 'SL close is a loss');

$tpPosition = $engine->process('SOLUSDT', '5m', $up, $alwaysLong, 1, 'martingale');
tb_assert($tpPosition instanceof Position, 'Third symbol opens after SL close');
$sol = $positions->find($tpPosition->id);
tb_assert($sol instanceof Position && $sol->status === Position::OPEN, 'Position manager OPEN');
$tpHit = $manager->applyPrice($sol, $sol->takeProfit + 1, false);
tb_assert($tpHit->status === Position::TP_HIT, 'Position manager TP_HIT');
tb_assert($tpHit->result === 'WIN', 'TP close is a win');

tb_assert($manager->marketExitHit('LONG', 76.33, 76.73, 85.48) === Position::SL_HIT, 'LONG market price below SL closes SL');
tb_assert($manager->marketExitHit('LONG', 86.00, 76.73, 85.48) === Position::TP_HIT, 'LONG market price above TP closes TP');
tb_assert($manager->marketExitHit('SHORT', 64670.67, 66106.19, 64949.51) === Position::TP_HIT, 'SHORT market price below TP closes TP');
tb_assert($manager->marketExitHit('SHORT', 66200.00, 66106.19, 64949.51) === Position::SL_HIT, 'SHORT market price above SL closes SL');
tb_assert($manager->marketExitHit('LONG', 80.00, 76.73, 85.48) === null, 'LONG market price inside range holds');
tb_assert($manager->inferExitStatus('SHORT', 1.0029, 1.0065, 1.0028) === Position::TP_HIT, 'SHORT exit near TP infers TP even if slightly inside');
tb_assert($manager->inferExitStatus('LONG', 85.40, 76.73, 85.48) === Position::TP_HIT, 'LONG exit near TP infers TP');
tb_assert($manager->inferExitStatus('SHORT', 1.0064, 1.0065, 1.0028) === Position::SL_HIT, 'SHORT exit near SL infers SL');
tb_assert($manager->inferExitStatus('SHORT', 1.0028, 1.0065, 1.0028) === Position::TP_HIT, 'SHORT exact TP still TP');
tb_assert($manager->liveGoneStatus('LONG', 80.00, 76.73, 85.48) === Position::CLOSED_BY_USER, 'Manual close inside SL/TP is CLOSED_BY_USER');
tb_assert($manager->liveGoneStatus('LONG', 76.33, 76.73, 85.48) === Position::SL_HIT, 'Exchange SL fill stays SL_HIT');
tb_assert($manager->liveGoneStatus('LONG', 86.00, 76.73, 85.48) === Position::TP_HIT, 'Exchange TP fill stays TP_HIT');
$notionalAsSize = new Position(99, 'BTCUSDT', 'LONG', '5m', 1, 80, 2.0, 10, [], null, 1, 7440.0, 7400.0, 7600.0, 7500.0, Position::OPEN, AppTime::now(), null, null, null, null, null, null, 'martingale', 1.4, null, null, null, null, null, null, null, null, 'live', 10414.306);
tb_assert(abs($notionalAsSize->isolatedMarginUsdt(100.0) - 1041.4306) < 0.001, 'Notional stored as position_size becomes isolated margin');
$userCloseText = (new SignalFormatter(100.0))->close($notionalAsSize->with(['status' => Position::CLOSED_BY_USER, 'result' => 'WIN', 'closedAt' => AppTime::now(), 'closePrice' => 7500.0]));
tb_assert(str_contains($userCloseText, 'CLOSED BY USER'), 'Telegram labels manual close');
$profitCapCloseText = (new SignalFormatter(100.0))->close(
    $notionalAsSize->with([
        'status' => Position::CLOSED,
        'result' => 'WIN',
        'closedAt' => AppTime::now(),
        'closePrice' => 7500.0,
        'leveragedPnlPercent' => 2.0,
    ]),
    'â†³ ðŸ“¤ DAILY PROFIT CAP CLOSE'
);
tb_assert(str_contains($profitCapCloseText, 'DAILY PROFIT CAP CLOSE'), 'Telegram labels profit cap close');

tb_assert(
    ToobitTradingStop::roundPrice(2477.81115, 0.01) === 2477.81,
    'Toobit trading stop rounds ETH-like prices to tick'
);
tb_assert(
    !ToobitTradingStop::isValid('LONG', 2477.81, 2600.0, 2477.50),
    'Long stop loss must stay below mark price'
);
tb_assert(
    ToobitTradingStop::isValid('LONG', 2470.0, 2600.0, 2477.50),
    'Long stop loss below mark is valid'
);
tb_assert(
    ToobitTradingStop::isBreached('LONG', 2477.81, 2477.50),
    'Long stop is breached when mark falls through stop'
);

$lock = new ProfitLockStop(tb_config([
    'trading' => ['profit_lock_enabled' => true],
]));
$lockAt3 = 100.0 * (1.0 + 0.03 / 10);
$lockAt35 = 100.0 * (1.0 + 0.035 / 10);
$lockAt4 = 100.0 * (1.0 + 0.04 / 10);
$slAt15 = 100.0 * (1.0 + 0.015 / 10);
$slAt2 = 100.0 * (1.0 + 0.02 / 10);
$got3 = $lock->nextStopLoss('LONG', 100.0, 90.0, $lockAt3, 10, 120.0);
tb_assert($got3 !== null && abs($got3 - $slAt15) < 1e-10, 'Profit lock at 3% sets SL to +1.5%');
tb_assert($lock->nextStopLoss('LONG', 100.0, $slAt15, $lockAt35, 10, 120.0) === null, 'Profit lock at 3.5% keeps SL');
$got4 = $lock->nextStopLoss('LONG', 100.0, $slAt15, $lockAt4, 10, 120.0);
tb_assert($got4 !== null && abs($got4 - $slAt2) < 1e-10, 'Profit lock at 4% sets SL to +2%');
$short3 = 100.0 * (1.0 - 0.03 / 10);
$shortSl = 100.0 * (1.0 - 0.015 / 10);
$gotShort = $lock->nextStopLoss('SHORT', 100.0, 110.0, $short3, 10, 80.0);
tb_assert($gotShort !== null && abs($gotShort - $shortSl) < 1e-10, 'SHORT profit lock at 3% sets SL to +1.5%');

$feePnl = new PnLCalculator(new ToobitFuturesCostModel(0.0006, 0.0002));
$feeLock = new ProfitLockStop(tb_config([
    'trading' => ['profit_lock_enabled' => true],
]), $feePnl);
tb_assert(
    $feeLock->nextStopLoss('LONG', 100.0, 90.0, $lockAt3, 10, 120.0) === null,
    'Fee-aware lock ignores gross 3% when net is below activate'
);
$netLockMark = $feePnl->exitPriceForNetLeveragedPercent('LONG', 100.0, 10, 3.0);
$netLockSl = $feePnl->exitPriceForNetLeveragedPercent('LONG', 100.0, 10, 1.5);
tb_assert($netLockMark !== null && $netLockSl !== null, 'Fee-aware exit prices resolve for net targets');
$gotFeeLock = $feeLock->nextStopLoss('LONG', 100.0, 90.0, $netLockMark, 10, 120.0);
tb_assert($gotFeeLock !== null && abs($gotFeeLock - $netLockSl) < 1e-8, 'Fee-aware lock at net 3% sets SL to net +1.5%');
tb_assert(
    $gotFeeLock !== null && abs($feePnl->leveragedPercent('LONG', 100.0, $gotFeeLock, 10) - 1.5) < 1e-6,
    'Locked SL yields about +1.5% net after fees'
);

$lockCfg = tb_config(['trading' => ['profit_lock_enabled' => true]]);
$lockManager = new PositionManager($positions, $updates, $pnl, new OhlcResolver(), $lockCfg, new LiveExecutor($lockCfg, new UnsupportedExchange(), new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-lock-' . uniqid('', true), true)));
$lockPos = $positions->create(tb_position_data([
    'symbol' => 'LINKUSDT',
    'entry_price' => 100.0,
    'stop_loss' => 90.0,
    'take_profit' => 120.0,
    'current_price' => 100.0,
    'leverage' => 10,
]));
$locked = $lockManager->applyPrice($lockPos, $lockAt4, false);
tb_assert($locked->status === Position::OPEN, 'Profit lock keeps position open while above new SL');
tb_assert(abs($locked->stopLoss - $slAt2) < 1e-10, 'applyPrice updates SL to half of floored profit');

$reverseCandle = new Candle(1_800_000_000_000, 100.4, $lockAt4, 100.05, 100.2, 1000, 1_800_000_299_999);
$lockOpen = $positions->create(tb_position_data([
    'symbol' => 'AVAXUSDT',
    'entry_price' => 100.0,
    'stop_loss' => 90.0,
    'take_profit' => 120.0,
    'current_price' => 100.0,
    'leverage' => 10,
    'opened_at' => AppTime::fromUnix(intdiv($reverseCandle->openTime, 1000) - 10),
]));
$lockHit = $lockManager->applyCandles($lockOpen, [$reverseCandle], null, false);
tb_assert($lockHit->status === Position::SL_HIT, 'Favorable wick locks SL then adverse wick closes in profit');
tb_assert($lockHit->closePrice > 100.0, 'Locked SL close stays above entry');

$liveSl = $positions->create(tb_position_data([
    'symbol' => 'ADAUSDT',
    'entry_price' => 80.0,
    'stop_loss' => 76.73,
    'take_profit' => 85.48,
    'current_price' => 80.0,
]));
$liveSlHit = $manager->applyPrice($liveSl, 76.33, false);
tb_assert($liveSlHit->status === Position::SL_HIT && $liveSlHit->closedAt !== null, 'applyPrice closes LONG on market SL');

$liveTp = $positions->create(tb_position_data([
    'symbol' => 'BTCUSDT',
    'side' => 'SHORT',
    'entry_price' => 65500.0,
    'stop_loss' => 66106.19,
    'take_profit' => 64949.51,
    'current_price' => 65500.0,
]));
$liveTpHit = $manager->applyPrice($liveTp, 64670.67, false);
tb_assert($liveTpHit->status === Position::TP_HIT && $liveTpHit->result === 'WIN', 'applyPrice closes SHORT on market TP');

$entryCandle = new Candle(1_700_000_000_000, 99.0, 101.0, 98.0, 100.0, 1000, 1_700_000_299_999);
$wickCandle = new Candle(1_700_000_300_000, 100.0, 112.0, 99.0, 101.0, 1000, 1_700_000_599_999);
$wickOpen = $positions->create(tb_position_data([
    'symbol' => 'XRPUSDT',
    'opened_at' => AppTime::fromUnix(intdiv($entryCandle->closeTime, 1000) + 1),
]));
$wickHit = $manager->applyCandles($wickOpen, [$entryCandle, $wickCandle], 101.0, false);
tb_assert($wickHit->status === Position::TP_HIT, 'Candle wick TP closes even if last price is back inside');

$missingCloseTime = new Candle(1_700_000_600_000, 100.0, 112.0, 99.0, 101.0, 1000, 1_700_000_600_000);
$missingOpen = $positions->create(tb_position_data([
    'symbol' => 'DOGEUSDT',
    'strategy_id' => 2,
    'strategy_slug' => 'martingale',
    'opened_at' => AppTime::fromUnix(intdiv($entryCandle->closeTime, 1000) + 1),
]));
$missingHit = $manager->applyCandles($missingOpen, [$missingCloseTime], 101.0, false);
tb_assert($missingHit->status === Position::TP_HIT, 'Candle without distinct closeTime still closes TP');

$six = Candle::fromKline([1_700_000_000_000, 1.0, 2.0, 0.5, 1.5, 10]);
tb_assert($six->closeTime === 1_700_000_000_000, 'Kline without closeTime uses openTime');

$limitPositions = new InMemoryPositionRepository();
$limitRisk = new RiskManager(tb_config(), $limitPositions, new PositionSizer());
$symbols = ['BTCUSDT', 'ETHUSDT', 'BNBUSDT', 'SOLUSDT', 'XRPUSDT'];
foreach ($symbols as $i => $symbol) {
    $limitPositions->create(tb_position_data([
        'symbol' => $symbol,
        'strategy_id' => 1,
        'strategy_slug' => 'martingale',
        'candle_open_time' => 1_800_000_000_000 + $i,
    ]));
}
tb_assert(!$limitRisk->canOpen('ADAUSDT', 'martingale'), 'Max 5 open positions per strategy');
tb_assert($limitRisk->canOpen('ADAUSDT', 'martingale'), 'Another strategy can open a free symbol');
tb_assert(!$limitRisk->canOpen('BTCUSDT', 'martingale'), 'Same symbol blocked within one strategy');
tb_assert(!$limitRisk->canOpen('BTCUSDT', 'martingale'), 'Same symbol blocked under another strategy');

$capRepo = new InMemoryPositionRepository();
$capRisk = new RiskManager(tb_config(['trading' => ['mode' => 'live', 'max_profit_percent' => 10.0]]), $capRepo, new PositionSizer());
tb_assert($capRisk->canOpen('ADAUSDT', 'martingale'), 'Profit cap allows opens before 10%');
$paperWin = $capRepo->create(tb_position_data(['symbol' => 'ADAUSDT']));
$capRepo->close($paperWin->id, Position::TP_HIT, 110.0, 1.0, 20.0, 'WIN', AppTime::now());
tb_assert($capRisk->canOpen('SOLUSDT', 'martingale'), 'Paper closes without exchange_order_id do not count');
$oldLive = $capRepo->create(tb_position_data(['symbol' => 'ETHUSDT', 'exchange_order_id' => 'old-1']));
$capRepo->close($oldLive->id, Position::TP_HIT, 110.0, 1.0, 20.0, 'WIN', AppTime::endOfPreviousDay());
tb_assert($capRisk->canOpen('SOLUSDT', 'martingale'), 'Live closes before today do not count');
$winA = $capRepo->create(tb_position_data(['symbol' => 'BNBUSDT', 'exchange_order_id' => 'ex-1']));
$capRepo->close($winA->id, Position::TP_HIT, 110.0, 1.0, 6.0, 'WIN', AppTime::now());
tb_assert($capRisk->canOpen('SOLUSDT', 'martingale'), 'Profit cap still allows opens under 10% today');
$winB = $capRepo->create(tb_position_data(['symbol' => 'DOGEUSDT', 'exchange_order_id' => 'ex-2']));
$capRepo->close($winB->id, Position::TP_HIT, 110.0, 1.0, 4.0, 'WIN', AppTime::now());
tb_assert(!$capRisk->canOpen('SOLUSDT', 'martingale'), 'Profit cap blocks when today live PnL reaches 10%');
$loss = $capRepo->create(tb_position_data(['symbol' => 'XRPUSDT', 'exchange_order_id' => 'ex-3']));
$capRepo->close($loss->id, Position::SL_HIT, 90.0, -1.0, -5.0, 'LOSS', AppTime::now());
tb_assert($capRisk->canOpen('SOLUSDT', 'martingale'), 'Today live net under 10% allows opens again');

$paperCapRepo = new InMemoryPositionRepository();
$paperCapRisk = new RiskManager(tb_config(['trading' => ['mode' => 'paper', 'max_profit_percent' => 10.0]]), $paperCapRepo, new PositionSizer());
$paperCapWin = $paperCapRepo->create(tb_position_data(['symbol' => 'BNBUSDT', 'experiment_key' => 'sim:paper-cap-1']));
$paperCapRepo->close($paperCapWin->id, Position::TP_HIT, 110.0, 1.0, 12.0, 'WIN', AppTime::now());
$paperCapProfile = $paperCapRisk->profile('paper');
tb_assert(!$paperCapRisk->profitCapReached($paperCapProfile), 'Paper book ignores shared max profit unless paper.* set');
tb_assert($paperCapRisk->canOpen('SOLUSDT', 'martingale'), 'Paper mode keeps opening when paper caps off');
tb_assert(!$paperCapRisk->profitCapCloseEnabled($paperCapProfile), 'Paper mode disables profit-cap harvest by default');

$paperCapOnRepo = new InMemoryPositionRepository();
$paperCapOnRisk = new RiskManager(tb_config([
    'trading' => [
        'mode' => 'paper',
        'paper' => [
            'max_profit_percent' => 10.0,
            'profit_cap_close_enabled' => true,
        ],
    ],
]), $paperCapOnRepo, new PositionSizer());
$paperCapOnWin = $paperCapOnRepo->create(tb_position_data(['symbol' => 'BNBUSDT', 'experiment_key' => 'sim:paper-cap-on']));
$paperCapOnRepo->close($paperCapOnWin->id, Position::TP_HIT, 110.0, 1.0, 12.0, 'WIN', AppTime::now());
$paperCapOnProfile = $paperCapOnRisk->profile('paper');
tb_assert($paperCapOnRisk->profitCapReached($paperCapOnProfile), 'Paper profit cap measures paper closed PnL when enabled');
tb_assert(!$paperCapOnRisk->canOpen('SOLUSDT', 'martingale'), 'Paper profit cap blocks new paper entries when enabled');
tb_assert($paperCapOnRisk->profitCapCloseEnabled($paperCapOnProfile), 'Paper profit-cap harvest enabled when paper.* set');

$minHaltPath = sys_get_temp_dir() . '/tb_min_profit_halt_' . getmypid() . '.json';
@unlink($minHaltPath);
$minHalt = new DailyProfitHalt($minHaltPath);
$minRepo = new InMemoryPositionRepository();
$minRisk = new RiskManager(tb_config([
    'trading' => [
        'mode' => 'live',
        'min_profit_percent' => 3.0,
        'min_profit_protection_enabled' => true,
    ],
]), $minRepo, new PositionSizer(), $minHalt);
$minClosed = $minRepo->create(tb_position_data([
    'symbol' => 'BNBUSDT',
    'exchange_order_id' => 'min-closed',
]));
$minRepo->close($minClosed->id, Position::TP_HIT, 110.0, 1.0, 4.0, 'WIN', AppTime::now());
$openLoser = $minRepo->create(tb_position_data([
    'symbol' => 'BTCUSDT',
    'side' => 'LONG',
    'entry_price' => 100.0,
    'current_price' => 99.0,
    'exchange_order_id' => 'min-open',
]));
tb_assert(
    $minRisk->shouldProtectMinProfit([$openLoser], [-2.0], ['BTCUSDT' => true]),
    'Min profit protection triggers on adverse losing open when day net at floor'
);
tb_assert(
    !$minRisk->shouldProtectMinProfit([$openLoser], [-2.0], ['BTCUSDT' => false]),
    'Min profit protection needs adverse market move'
);
tb_assert(
    !$minRisk->shouldProtectMinProfit([$openLoser], [1.0], ['BTCUSDT' => true]),
    'Min profit protection ignores winning opens'
);
$minRisk->activateMinProfitHalt();
tb_assert($minHalt->isActive(), 'Min profit halt file is active for today');
tb_assert(!$minRisk->canOpen('ETHUSDT', 'martingale'), 'Min profit halt blocks new entries until midnight');
$paperMinRisk = new RiskManager(tb_config([
    'trading' => [
        'mode' => 'paper',
        'min_profit_percent' => 3.0,
        'min_profit_protection_enabled' => true,
    ],
]), $minRepo, new PositionSizer(), $minHalt);
tb_assert($paperMinRisk->canOpen('ETHUSDT', 'martingale'), 'Paper mode ignores shared min profit halt for new entries');
tb_assert(!$paperMinRisk->minProfitProtectionEnabled($paperMinRisk->profile('paper')), 'Paper mode disables min profit protection by default');

$paperMinOnPath = sys_get_temp_dir() . '/tb_min_profit_halt_paper_' . getmypid() . '.json';
@unlink($paperMinOnPath);
$paperMinOnHalt = new DailyProfitHalt($paperMinOnPath);
$paperMinOnRepo = new InMemoryPositionRepository();
$paperMinClosed = $paperMinOnRepo->create(tb_position_data([
    'symbol' => 'BNBUSDT',
    'experiment_key' => 'sim:min-closed',
]));
$paperMinOnRepo->close($paperMinClosed->id, Position::TP_HIT, 110.0, 1.0, 4.0, 'WIN', AppTime::now());
$paperMinOnRisk = new RiskManager(tb_config([
    'trading' => [
        'mode' => 'paper',
        'paper' => [
            'min_profit_percent' => 3.0,
            'min_profit_protection_enabled' => true,
        ],
    ],
]), $paperMinOnRepo, new PositionSizer(), null, null, null, $paperMinOnHalt);
$paperMinOnRisk->activateMinProfitHalt($paperMinOnRisk->profile('paper'));
tb_assert(!$paperMinOnRisk->canOpen('ETHUSDT', 'martingale'), 'Paper min profit halt blocks paper entries when enabled');
@unlink($paperMinOnPath);
@unlink($minHaltPath);

$lossHaltPath = sys_get_temp_dir() . '/tb_loss_halt_' . getmypid() . '.json';
@unlink($lossHaltPath);
$lossHalt = new DailyProfitHalt($lossHaltPath);
$lossPnl = new PnLCalculator(new ToobitFuturesCostModel(0.0006, 0.0002));
$lossRepo = new InMemoryPositionRepository();
$lossRisk = new RiskManager(tb_config([
    'trading' => [
        'mode' => 'live',
        'max_loss_percent' => 4.0,
        'loss_cap_close_enabled' => true,
    ],
]), $lossRepo, new PositionSizer(), null, $lossHalt, $lossPnl);
$lossClosed = $lossRepo->create(tb_position_data([
    'symbol' => 'BNBUSDT',
    'exchange_order_id' => 'loss-closed',
]));
$lossRepo->close($lossClosed->id, Position::SL_HIT, 90.0, -1.0, -1.0, 'LOSS', AppTime::now());
tb_assert($lossRisk->canOpen('SOLUSDT', 'martingale'), 'Loss cap allows opens when day net above -4%');
$openLoserA = $lossRepo->create(tb_position_data([
    'symbol' => 'BTCUSDT',
    'side' => 'LONG',
    'entry_price' => 100.0,
    'current_price' => 99.6,
    'exchange_order_id' => 'loss-open-a',
]));
$openLoserB = $lossRepo->create(tb_position_data([
    'symbol' => 'ETHUSDT',
    'side' => 'LONG',
    'entry_price' => 100.0,
    'current_price' => 99.6,
    'exchange_order_id' => 'loss-open-b',
]));
$openNet = $lossRisk->storedOpenUnrealizedPercents();
tb_assert(count($openNet) === 2, 'Stored open unrealized includes both opens');
tb_assert(
    $lossRisk->lossCapReachedWithOpen($openNet),
    'Loss cap reached when closed plus open unrealized exceeds -4%'
);
tb_assert(!$lossRisk->canOpen('SOLUSDT', 'martingale'), 'Loss cap with open blocks new entries before halt');
tb_assert(
    $lossRisk->shouldCloseAllOnLossCap($openNet),
    'Loss cap protection should close all opens when day net at cap'
);
$lossRisk->activateLossHalt();
tb_assert($lossHalt->isActive(), 'Loss halt file is active for today');
tb_assert(!$lossRisk->canOpen('ADAUSDT', 'martingale'), 'Loss halt blocks new entries until midnight');
$paperLossRisk = new RiskManager(tb_config([
    'trading' => [
        'mode' => 'paper',
        'max_loss_percent' => 4.0,
        'loss_cap_close_enabled' => true,
    ],
]), $lossRepo, new PositionSizer(), null, $lossHalt, $lossPnl);
tb_assert($paperLossRisk->canOpen('ADAUSDT', 'martingale'), 'Paper mode keeps opening when paper loss caps off');
tb_assert(!$paperLossRisk->lossCapCloseEnabled($paperLossRisk->profile('paper')), 'Paper mode disables loss-cap forced closes by default');

$paperLossOnPath = sys_get_temp_dir() . '/tb_loss_halt_paper_' . getmypid() . '.json';
@unlink($paperLossOnPath);
$paperLossOnHalt = new DailyProfitHalt($paperLossOnPath);
$paperLossOnRepo = new InMemoryPositionRepository();
$paperLossOnRisk = new RiskManager(tb_config([
    'trading' => [
        'mode' => 'paper',
        'paper' => [
            'max_loss_percent' => 4.0,
            'loss_cap_close_enabled' => true,
        ],
    ],
]), $paperLossOnRepo, new PositionSizer(), null, null, $lossPnl, null, $paperLossOnHalt);
$paperLossClosed = $paperLossOnRepo->create(tb_position_data([
    'symbol' => 'BNBUSDT',
    'experiment_key' => 'sim:loss-closed',
]));
$paperLossOnRepo->close($paperLossClosed->id, Position::SL_HIT, 90.0, -1.0, -5.0, 'LOSS', AppTime::now());
$paperLossProfile = $paperLossOnRisk->profile('paper');
tb_assert(
    $paperLossOnRisk->lossCapReachedWithOpen([], $paperLossProfile),
    'Paper loss cap measures paper closed PnL when enabled'
);
tb_assert(!$paperLossOnRisk->canOpen('ADAUSDT', 'martingale'), 'Paper loss cap blocks new paper entries when enabled');
tb_assert($paperLossOnRisk->lossCapCloseEnabled($paperLossProfile), 'Paper loss-cap close enabled when paper.* set');
@unlink($paperLossOnPath);
@unlink($lossHaltPath);

$paperOpenOnlyRepo = new InMemoryPositionRepository();
$paperOpenOnlyRisk = new RiskManager(tb_config([
    'trading' => [
        'mode' => 'live',
        'max_loss_percent' => 4.0,
        'loss_cap_close_enabled' => true,
    ],
]), $paperOpenOnlyRepo, new PositionSizer(), null, null, $lossPnl);
$paperOpenOnlyRepo->create(tb_position_data([
    'symbol' => 'BTCUSDT',
    'side' => 'LONG',
    'entry_price' => 100.0,
    'current_price' => 90.0,
    'experiment_key' => 'sim:paper',
]));
$paperOpenOnlyRepo->create(tb_position_data([
    'symbol' => 'ETHUSDT',
    'side' => 'LONG',
    'entry_price' => 100.0,
    'current_price' => 85.0,
]));
tb_assert(
    $paperOpenOnlyRisk->storedOpenUnrealizedPercents() === [],
    'Paper/sim opens are excluded from live daily loss open unrealized'
);
tb_assert(
    !$paperOpenOnlyRisk->lossCapReachedWithOpen($paperOpenOnlyRisk->storedOpenUnrealizedPercents()),
    'Deep paper losses do not trip live daily loss cap'
);
tb_assert(
    $paperOpenOnlyRisk->canOpen('SOLUSDT', 'martingale'),
    'Live mode still opens when only paper positions are underwater'
);

$staleLossHaltPath = sys_get_temp_dir() . '/tb_stale_loss_halt_' . getmypid() . '.json';
@unlink($staleLossHaltPath);
$staleLossHalt = new DailyProfitHalt($staleLossHaltPath);
$staleLossHalt->activate();
$staleLossRisk = new RiskManager(tb_config([
    'trading' => [
        'mode' => 'live',
        'max_loss_percent' => 4.0,
        'loss_cap_close_enabled' => true,
    ],
]), new InMemoryPositionRepository(), new PositionSizer(), null, $staleLossHalt, $lossPnl);
tb_assert(
    $staleLossRisk->lossHaltActive(),
    'Loss halt stays active for the trading day even when day PnL is not at loss cap'
);
tb_assert($staleLossHalt->isActive(), 'Loss halt lock file remains after check');
tb_assert(!$staleLossRisk->canOpen('SOLUSDT', 'martingale'), 'Live stays blocked after loss halt until day reset');
@unlink($staleLossHaltPath);

$staleMinHaltPath = sys_get_temp_dir() . '/tb_stale_min_halt_' . getmypid() . '.json';
@unlink($staleMinHaltPath);
$staleMinHalt = new DailyProfitHalt($staleMinHaltPath);
$staleMinHalt->activate();
$staleMinRisk = new RiskManager(tb_config([
    'trading' => [
        'mode' => 'live',
        'min_profit_percent' => 3.0,
        'min_profit_protection_enabled' => true,
    ],
]), new InMemoryPositionRepository(), new PositionSizer(), $staleMinHalt);
tb_assert(
    !$staleMinRisk->minProfitHaltActive(),
    'Stale min-profit halt clears when live closed PnL is below floor'
);
tb_assert(!$staleMinHalt->isActive(), 'Stale min-profit halt lock file is removed');
@unlink($staleMinHaltPath);

$paperCapClosedRepo = new InMemoryPositionRepository();
$paperCapClosed = $paperCapClosedRepo->create(tb_position_data([
    'symbol' => 'BNBUSDT',
    'experiment_key' => 'sim:paper',
]));
$paperCapClosedRepo->close($paperCapClosed->id, Position::TP_HIT, 110.0, 1.0, 20.0, 'WIN', AppTime::now());
$paperProfitOnlyRisk = new RiskManager(tb_config([
    'trading' => [
        'mode' => 'live',
        'max_profit_percent' => 10.0,
    ],
]), $paperCapClosedRepo, new PositionSizer());
tb_assert(
    !$paperProfitOnlyRisk->profitCapReached(),
    'Paper/sim closed PnL does not trip live max profit block'
);
tb_assert(
    $paperProfitOnlyRisk->canOpen('SOLUSDT', 'martingale'),
    'Live opens when only paper closed PnL is above max profit'
);

$liveCapBlocksRepo = new InMemoryPositionRepository();
$liveCapBlocksRisk = new RiskManager(tb_config([
    'trading' => [
        'mode' => 'live',
        'max_profit_percent' => 10.0,
    ],
]), $liveCapBlocksRepo, new PositionSizer());
$liveCapWin = $liveCapBlocksRepo->create(tb_position_data([
    'symbol' => 'BNBUSDT',
    'exchange_order_id' => 'live-cap-win',
]));
$liveCapBlocksRepo->close($liveCapWin->id, Position::TP_HIT, 110.0, 1.0, 12.0, 'WIN', AppTime::now());
tb_assert($liveCapBlocksRisk->profitCapReached(), 'Live profit cap fixture reaches 10%');
tb_assert(!$liveCapBlocksRisk->canOpen('SOLUSDT', 'martingale'), 'Live profit cap blocks new live entries');
tb_assert($liveCapBlocksRisk->isLiveMode(), 'Live stays live after profit cap without auto-paper');
tb_assert($liveCapBlocksRisk->profitCapCloseEnabled(), 'Live profit-cap close stays enabled after cap');

$paperStillOpenRisk = new RiskManager(tb_config([
    'trading' => [
        'live_enabled' => true,
        'paper_enabled' => true,
        'live' => ['enabled' => true],
        'paper' => ['enabled' => true],
        'mode' => 'live',
        'max_profit_percent' => 10.0,
    ],
]), $liveCapBlocksRepo, new PositionSizer());
tb_assert(
    $paperStillOpenRisk->canOpen('SOLUSDT', 'martingale', 'sim:martingale:ALL:NORMAL', $paperStillOpenRisk->profile('paper')),
    'Paper book can still open while live is blocked by daily profit cap'
);

$harvestPnl = new PnLCalculator(new ToobitFuturesCostModel(0.0006, 0.0002));
$harvestRepo = new InMemoryPositionRepository();
$harvestRisk = new RiskManager(tb_config([
    'trading' => [
        'mode' => 'live',
        'max_profit_percent' => 10.0,
        'profit_cap_close_enabled' => true,
        'profit_cap_close_fee_cover_ratio' => 1.0,
    ],
]), $harvestRepo, new PositionSizer());
$harvestClosed = $harvestRepo->create(tb_position_data([
    'symbol' => 'BNBUSDT',
    'exchange_order_id' => 'harvest-closed',
]));
$harvestRepo->close($harvestClosed->id, Position::TP_HIT, 110.0, 1.0, 10.0, 'WIN', AppTime::now());
tb_assert($harvestRisk->profitCapReachedWithOpen([]), 'Closed 10% alone reaches day cap');
tb_assert($harvestRisk->profitCapReachedWithOpen([0.0]), 'Day cap still reached with flat open unrealized');
$feeCoverMark = 101.2;
tb_assert($harvestRisk->openCoversFeesForHarvest('LONG', 100.0, $feeCoverMark, 10, $harvestPnl), 'Gross that covers round-trip fees is harvestable');
tb_assert(!$harvestRisk->openCoversFeesForHarvest('LONG', 100.0, 100.05, 10, $harvestPnl), 'Tiny gross below fees is not harvestable');
$openWinner = $harvestRepo->create(tb_position_data([
    'symbol' => 'ETHUSDT',
    'side' => 'LONG',
    'entry_price' => 100.0,
    'current_price' => $feeCoverMark,
    'exchange_order_id' => 'harvest-open',
    'leverage' => 10,
]));
$winnerUnreal = $harvestPnl->leveragedPercent('LONG', 100.0, $feeCoverMark, 10);
tb_assert(
    $harvestRisk->shouldHarvestOpenOnProfitCap($openWinner, $feeCoverMark, $harvestPnl, [$winnerUnreal]),
    'Fee-covered open is harvested when day cap reached'
);
$paperHarvestOpen = $harvestRepo->create(tb_position_data([
    'symbol' => 'SOLUSDT',
    'side' => 'LONG',
    'entry_price' => 100.0,
    'current_price' => $feeCoverMark,
    'leverage' => 10,
    'experiment_key' => 'sim:paper',
]));
tb_assert(
    !$harvestRisk->shouldHarvestOpenOnProfitCap($paperHarvestOpen, $feeCoverMark, $harvestPnl, [$winnerUnreal]),
    'Paper opens are not harvested on live profit cap'
);
$openLoserMark = 99.0;
$openLoser = $harvestRepo->create(tb_position_data([
    'symbol' => 'BTCUSDT',
    'side' => 'LONG',
    'entry_price' => 100.0,
    'current_price' => $openLoserMark,
    'exchange_order_id' => 'harvest-loser',
    'leverage' => 10,
]));
$loserUnreal = $harvestPnl->leveragedPercent('LONG', 100.0, $openLoserMark, 10);
tb_assert(
    !$harvestRisk->shouldHarvestOpenOnProfitCap($openLoser, $openLoserMark, $harvestPnl, [$winnerUnreal, $loserUnreal]),
    'Losing open is not harvested on profit cap'
);
$almostRisk = new RiskManager(tb_config([
    'trading' => [
        'mode' => 'live',
        'max_profit_percent' => 10.0,
        'profit_cap_close_enabled' => true,
        'profit_cap_close_fee_cover_ratio' => 0.9,
    ],
]), $harvestRepo, new PositionSizer());
$almostMark = 100.11;
tb_assert(
    $almostRisk->openCoversFeesForHarvest('LONG', 100.0, $almostMark, 10, $harvestPnl),
    'Ratio 0.9 allows almost fee-covered opens'
);
$disabledHarvest = new RiskManager(tb_config([
    'trading' => [
        'mode' => 'live',
        'max_profit_percent' => 10.0,
        'profit_cap_close_enabled' => false,
    ],
]), $harvestRepo, new PositionSizer());
tb_assert(
    !$disabledHarvest->shouldHarvestOpenOnProfitCap($openWinner, $feeCoverMark, $harvestPnl, [$winnerUnreal]),
    'Harvest disabled leaves opens alone'
);

$underCapRepo = new InMemoryPositionRepository();
$underCapRisk = new RiskManager(tb_config([
    'trading' => [
        'mode' => 'live',
        'max_profit_percent' => 10.0,
        'profit_cap_close_enabled' => true,
    ],
]), $underCapRepo, new PositionSizer());
$underOpen = $underCapRepo->create(tb_position_data([
    'symbol' => 'SOLUSDT',
    'entry_price' => 100.0,
    'current_price' => $feeCoverMark,
    'exchange_order_id' => 'under-cap',
]));
tb_assert(
    !$underCapRisk->shouldHarvestOpenOnProfitCap($underOpen, $feeCoverMark, $harvestPnl, [1.0]),
    'Fee-covered open is not harvested before day cap'
);

$pollCfg = tb_config();
tb_assert((bool) $pollCfg->get('trading.open_position_poll_enabled') === true, 'Open position poll enabled by default');
tb_assert((int) $pollCfg->get('trading.open_position_poll_interval_seconds') === 3, 'Open position poll interval defaults to 3s');
tb_assert((int) $pollCfg->get('trading.open_position_poll_budget_seconds') === 55, 'Open position poll budget fits 60s host limit');
tb_assert((bool) $pollCfg->get('trading.open_position_ws_enabled') === false, 'Open position WebSocket disabled by default');
tb_assert((int) $pollCfg->get('trading.open_position_ws_seconds') === 55, 'Open position WebSocket duration defaults to 55s');
$pollRisk = new RiskManager($pollCfg, new InMemoryPositionRepository(), new PositionSizer());
tb_assert($pollRisk->profile('live')->openPositionPollEnabled, 'Live open position poll enabled by default');
tb_assert($pollRisk->profile('paper')->openPositionPollEnabled, 'Paper open position poll enabled by default');
tb_assert(!$pollRisk->profile('live')->openPositionWsEnabled, 'Live open position WebSocket disabled by default');
tb_assert(!$pollRisk->profile('paper')->openPositionWsEnabled, 'Paper open position WebSocket disabled by default');
tb_assert($pollRisk->profile('paper')->openPositionPollIntervalSeconds === 3, 'Paper poll interval defaults to 3s');
tb_assert($pollRisk->profile('paper')->cutLossEnabled === false, 'Paper cut loss defaults off');
tb_assert($pollRisk->profile('live')->cutLossEnabled === true, 'Live cut loss defaults on');

$formatter = new SignalFormatter(100.0);
$updateText = $formatter->update($wickHit, 2.0, 20.0, 300);
tb_assert(str_contains($updateText, 'POSITION UPDATE'), 'Telegram update uses unified header');
tb_assert(str_contains($updateText, '$100.00'), 'Telegram update includes fixed size');
tb_assert(str_contains($updateText, '+$20.00'), 'Telegram update includes dollar profit');
tb_assert(str_contains($updateText, 'Stop Loss'), 'Telegram update includes stop loss');
tb_assert(str_contains($updateText, 'Take Profit'), 'Telegram update includes take profit');
tb_assert(str_contains($updateText, 'Strategy: Martingale'), 'Telegram update includes strategy');
tb_assert(!str_contains($updateText, 'Martingale DCA'), 'Telegram update uses short Martingale label');
tb_assert(!str_contains($updateText, 'Break-Even:'), 'Telegram update omits break-even line');
tb_assert(str_contains($updateText, 'Profit: +$20.00'), 'Telegram update labels profit as Profit');
$closeText = $formatter->close($wickHit);
tb_assert(str_contains($closeText, '+$100.00'), 'Telegram close profit uses $100 size at 10x TP');
tb_assert(str_contains($closeText, 'Strategy: Martingale'), 'Telegram close includes strategy');
tb_assert(!str_contains($closeText, 'Break-Even:'), 'Telegram close omits break-even line');
$openedText = $formatter->opened($first);
tb_assert(str_contains($openedText, 'Strategy: V-Shape'), 'Telegram open includes strategy');
tb_assert(!str_contains($openedText, 'Break-Even:'), 'Telegram open omits break-even line');
tb_assert(!str_contains($openedText, 'Est. Fees'), 'Telegram open omits estimated fees line');
tb_assert(str_contains($openedText, '[PAPER]') || str_contains($openedText, '[LIVE]'), 'Telegram open includes book badge');
$closedWinNearTp = new Position(
    99,
    'XRPUSDT',
    'SHORT',
    '5m',
    1,
    80,
    2.0,
    10,
    [],
    null,
    1,
    1.0047,
    1.0065,
    1.0028,
    1.0029,
    Position::CLOSED,
    '2026-08-13 01:00:00',
    '2026-08-13 01:11:00',
    1.0029,
    0.18,
    1.8,
    'WIN',
    null,
    'martingale',
    null,
    null,
    null,
    -0.00246151,
    -0.00245710,
    0.0,
    0.00882,
    0.00390139
);
$closedWinNearTpText = $formatter->close($closedWinNearTp);
tb_assert(str_contains($closedWinNearTpText, 'TAKE PROFIT HIT'), 'CLOSED win near TP is labeled take profit');
tb_assert(!str_contains($closedWinNearTpText, 'STOP LOSS HIT'), 'CLOSED win near TP is not labeled stop loss');
tb_assert(str_contains($closedWinNearTpText, 'WIN'), 'CLOSED win near TP keeps WIN result');
tb_assert(str_contains($closedWinNearTpText, 'Profit: '), 'Telegram close includes unified profit line');

$ambiguousCandle = new Candle(1, 100, 120, 80, 110, 1000, 2);
$resolver = new OhlcResolver();
tb_assert($resolver->resolveCandle('LONG', 90, 110, $ambiguousCandle, OhlcResolver::CONSERVATIVE) === Position::SL_HIT, 'OHLC conservative prefers SL');
tb_assert($resolver->resolveCandle('LONG', 90, 110, $ambiguousCandle, OhlcResolver::OPTIMISTIC) === Position::TP_HIT, 'OHLC optimistic prefers TP');
tb_assert($resolver->resolveCandle('LONG', 90, 110, $ambiguousCandle, OhlcResolver::AMBIGUOUS) === OhlcResolver::AMBIGUOUS, 'OHLC ambiguous does not assume');

$btPositions = new InMemoryPositionRepository();
$btRisk = new RiskManager($riskConfig, $btPositions, new PositionSizer());

$agg15 = CandleAggregator::aggregate(tb_trend_candles(60, 'up'), 3);
$agg1h = CandleAggregator::aggregate(tb_trend_candles(60, 'up'), 12);
tb_assert(count($agg15) > 0 && count($agg1h) > 0, 'CandleAggregator builds higher timeframes');

$planOverrides = $btRisk->plan('LONG', 100.0, $up, null, ['atr_sl_multiplier' => 1.0, 'risk_reward' => 1.5]);
tb_assert(abs($planOverrides->riskReward - 1.5) < 0.0001, 'RiskManager accepts profile overrides');

$structuralPlan = $btRisk->plan('LONG', 100.0, $up, null, ['stop_loss' => 97.5, 'risk_reward' => 2.0]);
tb_assert(abs($structuralPlan->stopLoss - 97.5) < 1e-9, 'RiskManager uses provided structural stop');
tb_assert(abs($structuralPlan->takeProfit - 105.0) < 1e-9, 'RiskManager TP is 2R from structural stop');
tb_assert($structuralPlan->leverage === 10, 'RiskManager still controls leverage');

$feeFloorPlan = $btRisk->plan('LONG', 63145.15, $up, null, ['atr_sl_multiplier' => 0.01, 'risk_reward' => 2.0]);
$minFeeDistance = $feeFloorPlan->entry * 2.0 * 2.0 * 0.0006 / 2.0;
tb_assert($feeFloorPlan->riskDistance + 1e-6 >= $minFeeDistance, 'RiskManager widens ATR stop to cover round-trip fees');
tb_assert(abs(($feeFloorPlan->takeProfit - $feeFloorPlan->entry) / ($feeFloorPlan->entry - $feeFloorPlan->stopLoss) - 2.0) < 1e-9, 'Fee-aware plan keeps RR 1:2');
$grossRewardPct = (($feeFloorPlan->takeProfit - $feeFloorPlan->entry) / $feeFloorPlan->entry) * $feeFloorPlan->leverage * 100;
$roundTripFeePct = 2.0 * 0.0006 * $feeFloorPlan->leverage * 100;
tb_assert($grossRewardPct + 1e-6 >= $roundTripFeePct * 2.0, 'Gross TP is at least 2x round-trip fees');

$tightStructuralFailed = false;
try {
    $btRisk->plan('LONG', 100.0, $up, null, ['stop_loss' => 99.95, 'risk_reward' => 2.0]);
} catch (Throwable $exception) {
    $tightStructuralFailed = str_contains($exception->getMessage(), 'too tight');
}
tb_assert($tightStructuralFailed, 'RiskManager rejects structural stops that fees would wipe out');

$invFactory = new StrategyFactory(tb_config(), new IndicatorCalculator());
tb_assert($invFactory->make('martingale_inverse')->slug() === 'martingale', 'Factory maps martingale_inverse to MartingaleStrategy');
$invResolver = new \TradingBot\Signals\SignalPolicyResolver(tb_config());
tb_assert($invResolver->signalMode('martingale_inverse') === 'INVERSE', 'Inverse DB slug defaults to INVERSE');
tb_assert($invResolver->signalMode('martingale') === 'NORMAL', 'Base strategy signal mode stays NORMAL');
tb_assert(str_contains((new SignalFormatter(100.0))->opened((new InMemoryPositionRepository())->create(tb_position_data([
    'strategy_slug' => 'martingale',
    'experiment_key' => 'live:martingale:ALL:INVERSE',
]))), 'Strategy: Martingale'), 'Telegram labels inverse mode on base strategy');
tb_assert(Format::compactAge(84) === '1m', 'Compact age rounds up sub-minute');
tb_assert(Format::compactAge(84 * 60) === '1h 24m' || Format::compactAge(5040) === '1h 24m', 'Compact age formats hours and minutes');
tb_assert(Format::compactAge(5040) === '1h 24m', 'Compact age 1h 24m');

$reportFormatter = new TradingReportFormatter('+03:30');
$emptyChunks = $reportFormatter->buildChunks(
    [
        'total_positions' => 0,
        'open_positions' => 0,
        'closed_positions' => 0,
        'wins' => 0,
        'losses' => 0,
        'breakevens' => 0,
        'win_rate' => null,
        'unrealized_pnl' => 0.0,
        'realized_pnl' => 0.0,
        'total_pnl' => 0.0,
        'profit_factor' => null,
    ],
    [],
    [],
    [],
    []
);
tb_assert($emptyChunks !== [] && str_contains($emptyChunks[0], 'Trading Performance Report'), 'Empty trading report still builds header');

$sampleChunks = $reportFormatter->buildChunks(
    [
        'total_positions' => 3,
        'open_positions' => 1,
        'closed_positions' => 2,
        'wins' => 1,
        'losses' => 1,
        'breakevens' => 0,
        'win_rate' => 50.0,
        'unrealized_pnl' => 2.5,
        'realized_pnl' => 10.0,
        'total_pnl' => 12.5,
        'profit_factor' => 2.0,
    ],
    [[
        'strategy_id' => 1,
        'strategy' => 'Martingale DCA',
        'slug' => 'martingale',
        'total_trades' => 3,
        'open_trades' => 1,
        'wins' => 1,
        'losses' => 1,
        'breakevens' => 0,
        'win_rate' => 50.0,
        'unrealized_pnl' => 2.5,
        'realized_pnl' => 10.0,
        'total_pnl' => 12.5,
        'avg_win' => 20.0,
        'avg_loss' => -10.0,
        'profit_factor' => 2.0,
        'best_trade' => 20.0,
        'worst_trade' => -10.0,
        'avg_leverage' => 10.0,
    ]],
    [[
        'strategy_id' => 1,
        'strategy' => 'Martingale DCA',
        'slug' => 'martingale',
        'side' => 'LONG',
        'trades' => 2,
        'win_rate' => 50.0,
        'pnl' => 12.5,
    ]],
    [[
        'symbol' => 'BTCUSDT',
        'trades' => 2,
        'win_rate' => 50.0,
        'pnl' => 10.0,
    ]],
    [[
        'id' => 9,
        'symbol' => 'BTCUSDT',
        'side' => 'LONG',
        'timeframe' => '5m',
        'entry_price' => 100.0,
        'current_price' => 101.0,
        'stop_loss' => 99.0,
        'take_profit' => 102.0,
        'leverage' => 10,
        'leveraged_pnl_percent' => 10.0,
        'opened_at' => AppTime::fromUnix(time() - 3600),
        'strategy' => 'Martingale DCA',
        'strategy_slug' => 'martingale',
    ]]
);
tb_assert(str_contains($sampleChunks[0], 'Overall'), 'Trading report includes overall section');
tb_assert(str_contains(implode("\n", $sampleChunks), 'Strategy: V-Shape') || str_contains(implode("\n", $sampleChunks), 'Martingale DCA'), 'Trading report includes strategy section');
tb_assert(str_contains(implode("\n", $sampleChunks), 'Open Positions'), 'Trading report includes open positions');
tb_assert(!str_contains(implode("\n", $sampleChunks), 'signals'), 'Trading report never mentions signals');
tb_assert(!str_contains(implode("\n", $sampleChunks), 'Direction Experiments'), 'Trading report excludes experiments');

foreach ($sampleChunks as $chunk) {
    tb_assert(strlen($chunk) <= 4096, 'Trading report chunk stays within Telegram limit');
}

tb_assert(ToobitSymbol::toFutures('BTCUSDT') === 'BTC-SWAP-USDT', 'Toobit futures symbol mapping');
tb_assert(ToobitSymbol::toFutures('XAUUSDT') === 'XAU-SWAP-USDT', 'Toobit gold futures symbol mapping');
tb_assert(ToobitSymbol::toSpot('XAU-SWAP-USDT') === 'XAUUSDT', 'Toobit gold spot symbol mapping');
tb_assert(ToobitSymbol::toSpot('ETH-SWAP-USDT') === 'ETHUSDT', 'Toobit spot symbol mapping');
$paperLive = new LiveExecutor(tb_config(['trading' => ['mode' => 'paper']]), new UnsupportedExchange(), new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-live2-' . uniqid('', true), true));
tb_assert($paperLive->isLive() === false, 'Paper mode keeps live executor disabled');

$exchange = new UnsupportedExchange();
try {
    $exchange->createOrder(new OrderRequest('BTCUSDT', 'BUY', 'MARKET', 1.0));
    tb_assert(false, 'UnsupportedExchange blocks real orders');
} catch (LogicException) {
    tb_assert(true, 'UnsupportedExchange blocks real orders');
}

$record = new StrategyRecord(1, 'Martingale DCA', 'martingale', 'score', true, []);
tb_assert($record->slug === 'martingale', 'Strategy record model');

$directionPolicy = new \TradingBot\Signals\TradeDirectionPolicy();
tb_assert($directionPolicy->allows('LONG', 'ALL') && $directionPolicy->allows('SHORT', 'ALL'), 'Direction ALL allows both');
tb_assert($directionPolicy->allows('LONG', 'LONG_ONLY') && !$directionPolicy->allows('SHORT', 'LONG_ONLY'), 'Direction LONG_ONLY');
tb_assert($directionPolicy->allows('SHORT', 'SHORT_ONLY') && !$directionPolicy->allows('LONG', 'SHORT_ONLY'), 'Direction SHORT_ONLY');

$transformer = new \TradingBot\Signals\SignalModeTransformer();
$longSignal = new StrategyResult(StrategyResult::LONG, 80, ['test'], 100.0, 90.0, 120.0);
$invLong = $transformer->transform($longSignal, 'INVERSE');
tb_assert($invLong->direction === StrategyResult::SHORT, 'INVERSE turns LONG into SHORT');
tb_assert($invLong->stopLoss === null && $invLong->takeProfit === null, 'INVERSE clears SL/TP for recalculation');
$shortSignal = new StrategyResult(StrategyResult::SHORT, 80, ['test'], 100.0, 110.0, 80.0);
$invShort = $transformer->transform($shortSignal, 'INVERSE');
tb_assert($invShort->direction === StrategyResult::LONG, 'INVERSE turns SHORT into LONG');

$policyCfg = tb_config();
$resolver = new \TradingBot\Signals\SignalPolicyResolver($policyCfg);
$riskForInv = new RiskManager($policyCfg, new InMemoryPositionRepository(), new PositionSizer());
$invPlanShort = $riskForInv->plan('SHORT', 100.0, $up);
tb_assert($invPlanShort->stopLoss > $invPlanShort->entry && $invPlanShort->takeProfit < $invPlanShort->entry, 'inverted LONG (as SHORT) has SL above and TP below');
$invPlanLong = $riskForInv->plan('LONG', 100.0, $up);
tb_assert($invPlanLong->stopLoss < $invPlanLong->entry && $invPlanLong->takeProfit > $invPlanLong->entry, 'inverted SHORT (as LONG) has SL below and TP above');

$dupRepo = new InMemoryPositionRepository();
$dupRepo->create(tb_position_data([
    'symbol' => 'BTCUSDT',
    'side' => 'LONG',
    'strategy_id' => 2,
    'candle_open_time' => 9_000_000_000_001,
    'experiment_key' => 'live',
]));
tb_assert($dupRepo->existsDuplicate('BTCUSDT', '5m', 2, 9_000_000_000_001, 'LONG', 'live'), 'NORMAL vs NORMAL duplicate blocked');
tb_assert(!$dupRepo->existsDuplicate('BTCUSDT', '5m', 2, 9_000_000_000_001, 'LONG', 'live:martingale:ALL:INVERSE'), 'INVERSE has separate experiment identity');

$paperTrackCfg = tb_config([
    'trading' => [
        'paper_track_inverse' => true,
        'one_position_per_symbol' => false,
        'max_open_positions' => 5,
    ],
]);
$paperTrackRepo = new InMemoryPositionRepository();
$paperTrackRepo->create(tb_position_data([
    'symbol' => 'BTCUSDT',
    'strategy_id' => 1,
    'strategy_slug' => 'martingale',
    'experiment_key' => 'live:martingale:ALL:NORMAL',
]));
$paperTrackRisk = new RiskManager($paperTrackCfg, $paperTrackRepo, new PositionSizer());
tb_assert(!$paperTrackRisk->canOpen('BTCUSDT', 'martingale', 'live:martingale:ALL:NORMAL'), 'Paper track blocks same symbol within same mode');
tb_assert(!$paperTrackRisk->canOpen('BTCUSDT', 'martingale', 'live:martingale:ALL:NORMAL'), 'Open martingale NORMAL cannot re-enter each candle');
tb_assert($paperTrackRisk->canOpen('BTCUSDT', 'martingale', 'live:martingale:ALL:INVERSE'), 'Paper track allows inverse of same strategy');
tb_assert($paperTrackRisk->canOpen('ETHUSDT', 'martingale', 'live:martingale:ALL:NORMAL'), 'Paper track allows same mode on a free symbol');

$formatterMode = new SignalFormatter(100.0);
$modePos = $paperTrackRepo->open()[0];
tb_assert(str_contains($formatterMode->opened($modePos), 'Mode: NORMAL'), 'Telegram open includes NORMAL mode');
$invPos = $modePos->with(['experimentKey' => 'live:martingale:ALL:INVERSE']);
tb_assert(str_contains($formatterMode->opened($invPos), 'Mode: INVERSE'), 'Telegram open includes INVERSE mode');

$costs = new ToobitFuturesCostModel(0.0006, 0.0002);
$pnlModel = new PnLCalculator($costs);
$settlement = $pnlModel->settlementFromPrices('LONG', 100.0, 101.0, 50.0, 10, 500.0, 0.0);
tb_assert(abs($settlement->realizedPnlUsdt - 50.0) < 0.0001, '1 percent price move on 5000 notional is 50 USDT gross');
$accountPct = ($settlement->realizedPnlUsdt / 10000.0) * 100.0;
tb_assert(abs($accountPct - 0.5) < 0.0001, 'Account return of that trade is 0.5 percent not 10 percent');
$onMargin = ($settlement->realizedPnlUsdt / 500.0) * 100.0;
tb_assert(abs($onMargin - 10.0) < 0.0001, 'Return on margin is 10 percent and is not the account metric');

$planMargin = $btRisk->plan('LONG', 100.0, $up);
tb_assert(abs($planMargin->margin - 100.0) < 0.0001, 'Default sizing uses fixed 100 USDT margin');
tb_assert($planMargin->quantity !== null && abs($planMargin->quantity - 10.0) < 0.0001, '10x leverage turns 100 margin into 1000 notional');

$riskPlan = $btRisk->plan('LONG', 100.0, $up, null, [
    'sizing_mode' => 'risk_percent',
    'equity' => 10000.0,
    'risk_per_trade_percent' => 1.0,
]);
$slMove = abs(100.0 - $riskPlan->stopLoss) / 100.0;
$expectedNotional = 100.0 / $slMove;
tb_assert(abs(($riskPlan->quantity ?? 0) * 100.0 - $expectedNotional) < 0.01, 'Risk-percent sizing targets 1 percent account loss at SL');

$filteredLong = $resolver->apply($longSignal, 'martingale', ['direction_mode' => 'SHORT_ONLY', 'signal_mode' => 'NORMAL']);
tb_assert(!$filteredLong->isTrade(), 'LONG_ONLY filter rejects LONG when SHORT_ONLY');
$allowedLong = $resolver->apply($longSignal, 'martingale', ['direction_mode' => 'LONG_ONLY', 'signal_mode' => 'NORMAL']);
tb_assert($allowedLong->isTrade() && $allowedLong->direction === 'LONG', 'LONG_ONLY keeps LONG');

$diagDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-hist-' . uniqid('', true);
$fakeKlines = new class implements KlineHistorySource {
    /** @var Candle[] */
    public array $all = [];
    public int $calls = 0;
    public function getKlines(string $symbol, string $timeframe, int $limit, ?int $startTimeMs = null, ?int $endTimeMs = null): array
    {
        $this->calls++;
        $rows = [];
        foreach ($this->all as $candle) {
            if ($startTimeMs !== null && $candle->openTime < $startTimeMs) {
                continue;
            }
            if ($endTimeMs !== null && $candle->openTime > $endTimeMs) {
                continue;
            }
            $rows[] = $candle;
        }
        if ($endTimeMs !== null && count($rows) > $limit) {
            return array_slice($rows, -$limit);
        }

        return array_slice($rows, 0, $limit);
    }
    public function intervalMilliseconds(string $interval): int
    {
        return 300_000;
    }
};
$nowMs = 1_800_000_000_000;
$histCandles = [];
for ($i = 0; $i < 2500; $i++) {
    $open = $nowMs - ((2500 - $i) * 300_000);
    $px = 100.0 + ($i * 0.01);
    $histCandles[] = new Candle($open, $px, $px + 0.2, $px - 0.2, $px, 10.0, $open + 299_999);
}
$fakeKlines->all = $histCandles;
$store = new ToobitHistoryStore($fakeKlines, $diagDir, 0);
$store->importRaw('BTCUSDT', '5m', [
    [$histCandles[2000]->openTime, 1, 1, 1, 1, 1, $histCandles[2000]->closeTime],
    [$histCandles[2000]->openTime, 2, 2, 2, 2, 2, $histCandles[2000]->closeTime],
    [$histCandles[2100]->openTime, 3, 3, 3, 3, 3, $histCandles[2100]->closeTime],
]);
$merged = $store->load('BTCUSDT', '5m');
tb_assert(count($merged) === 2, 'history store merges duplicate open times');
$fetched = $store->history('BTCUSDT', '5m', 8, true, $nowMs);
$times = array_map(static fn (Candle $c): int => $c->openTime, $fetched);
tb_assert(count($fetched) === count(array_unique($times)), 'paginated history does not duplicate candles');
tb_assert(count($fetched) >= 2000, 'paginated Toobit history fetches multiple pages');
tb_assert($fakeKlines->calls >= 2, 'history store paginates kline requests');
foreach (glob($diagDir . DIRECTORY_SEPARATOR . '5m' . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($diagDir . DIRECTORY_SEPARATOR . '5m');
@rmdir($diagDir);

$expChunks = (new TradingReportFormatter('+03:30'))->buildChunks(
    ['total_positions' => 0, 'open_positions' => 0, 'closed_positions' => 0, 'wins' => 0, 'losses' => 0, 'breakevens' => 0, 'win_rate' => null, 'unrealized_pnl' => 0, 'realized_pnl' => 0, 'total_pnl' => 0, 'profit_factor' => null],
    [],
    [],
    [],
    []
);
tb_assert(!str_contains(implode("\n", $expChunks), 'Direction Experiments'), 'Telegram report excludes experiment section');
tb_assert(str_contains(implode("\n", $expChunks), 'LIVE / PAPER'), 'Telegram report distinguishes live performance');
$enabledOnlyChunks = (new TradingReportFormatter('+03:30'))->buildChunks(
    ['total_positions' => 0, 'open_positions' => 0, 'closed_positions' => 0, 'wins' => 0, 'losses' => 0, 'breakevens' => 0, 'win_rate' => null, 'unrealized_pnl' => 0, 'realized_pnl' => 0, 'total_pnl' => 0, 'profit_factor' => null],
    [
        ['strategy' => 'Martingale DCA', 'slug' => 'martingale', 'total_trades' => 2, 'open_trades' => 0, 'wins' => 1, 'losses' => 1, 'breakevens' => 0, 'win_rate' => 50.0, 'unrealized_pnl' => 0, 'realized_pnl' => 1, 'total_pnl' => 1, 'avg_win' => 2, 'avg_loss' => -1, 'profit_factor' => 2, 'best_trade' => 2, 'worst_trade' => -1, 'avg_leverage' => 10],
        ['strategy' => 'Trend Following', 'slug' => 'trend_following', 'total_trades' => 2, 'open_trades' => 0, 'wins' => 1, 'losses' => 1, 'breakevens' => 0, 'win_rate' => 50.0, 'unrealized_pnl' => 0, 'realized_pnl' => 1, 'total_pnl' => 1, 'avg_win' => 2, 'avg_loss' => -1, 'profit_factor' => 2, 'best_trade' => 2, 'worst_trade' => -1, 'avg_leverage' => 10],
    ],
    [],
    [],
    [],
    ['martingale']
);
$enabledOnlyText = implode("\n", $enabledOnlyChunks);
tb_assert(str_contains($enabledOnlyText, 'Martingale DCA'), 'Telegram report keeps enabled strategy');
tb_assert(!str_contains($enabledOnlyText, 'Strategy: Trend Following'), 'Telegram report hides disabled strategy blocks');

$dashboardAuth = static function (string $expected, string $provided): bool {
    if ($expected === '') {
        return true;
    }

    return $provided !== '' && hash_equals($expected, $provided);
};
tb_assert($dashboardAuth('dashboard-secret', 'dashboard-secret'), 'dashboard accepts valid token');
tb_assert(!$dashboardAuth('dashboard-secret', 'wrong-token'), 'dashboard rejects invalid token');
tb_assert($dashboardAuth('', 'anything'), 'dashboard allows access when token unset');

$envWriteFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'trading-bot-env-write-' . uniqid('', true) . '.env';
file_put_contents($envWriteFile, "POSITION_SIZE=10\nSYMBOLS=BTCUSDT # comment\n# note\n");
$envWriter = new EnvFileWriter($envWriteFile);
$read = $envWriter->readValues(['POSITION_SIZE', 'SYMBOLS', 'MISSING']);
tb_assert($read['POSITION_SIZE'] === '10', 'EnvFileWriter reads values');
tb_assert($read['SYMBOLS'] === 'BTCUSDT', 'EnvFileWriter strips inline comments');
tb_assert($read['MISSING'] === '', 'EnvFileWriter returns empty for missing keys');
$envWriter->updateValues(['POSITION_SIZE' => '18', 'NEW_KEY' => 'hello world']);
$updated = file_get_contents($envWriteFile);
tb_assert(is_string($updated) && str_contains($updated, 'POSITION_SIZE=18'), 'EnvFileWriter updates existing key');
tb_assert(is_string($updated) && str_contains($updated, 'SYMBOLS=BTCUSDT # comment'), 'EnvFileWriter preserves inline comments');
tb_assert(is_string($updated) && str_contains($updated, 'NEW_KEY="hello world"'), 'EnvFileWriter appends and quotes values');
foreach (glob(dirname($envWriteFile) . DIRECTORY_SEPARATOR . basename($envWriteFile) . '.bak.*') ?: [] as $backup) {
    unlink($backup);
}
unlink($envWriteFile);

$settingsAuth = new DashboardSettingsAuth();
tb_assert($settingsAuth->verifyPassword('secret', 'secret'), 'DashboardSettingsAuth accepts password');
tb_assert(!$settingsAuth->verifyPassword('wrong', 'secret'), 'DashboardSettingsAuth rejects password');
$settingsToken = $settingsAuth->issueToken('dash-token', 'setting-pass');
tb_assert($settingsAuth->verifyToken($settingsToken, 'dash-token', 'setting-pass'), 'DashboardSettingsAuth verifies token');
tb_assert(!$settingsAuth->verifyToken($settingsToken, 'dash-token', 'wrong-pass'), 'DashboardSettingsAuth rejects token with wrong secret');

$validAi = AiDecision::fromArray([
    'decision' => 'APPROVE',
    'side' => 'LONG',
    'entry_price' => 100,
    'stop_loss' => 95,
    'take_profit' => 110,
    'confidence' => 80,
    'labels' => ['htf_aligned'],
    'rationale' => 'ok',
]);
tb_assert($validAi instanceof AiDecision && $validAi->isApprove(), 'AiDecision parses APPROVE');
tb_assert(AiDecision::fromArray([
    'decision' => 'APPROVE',
    'side' => 'LONG',
    'entry_price' => 100,
    'stop_loss' => 105,
    'take_profit' => 110,
    'confidence' => 80,
    'labels' => [],
    'rationale' => 'bad levels',
]) === null, 'AiDecision rejects invalid LONG levels');
tb_assert(TimeframeSeconds::of('15m') === 900, 'TimeframeSeconds maps 15m');
tb_assert(
    GeminiInteractionsClient::resolveEndpoint('https://generativelanguage.googleapis.com/v1beta')
        === 'https://generativelanguage.googleapis.com/v1beta/interactions',
    'Gemini base URL appends /interactions'
);
tb_assert(
    GeminiInteractionsClient::resolveEndpoint('https://generativelanguage.googleapis.com/v1beta/interactions')
        === 'https://generativelanguage.googleapis.com/v1beta/interactions',
    'Gemini full interactions URL is kept'
);
tb_assert(
    GeminiInteractionsClient::resolveEndpoint('https://ai.one-developer.ir')
        === 'https://ai.one-developer.ir/interactions',
    'AI proxy base URL appends /interactions'
);
tb_assert(
    GptChatCompletionsClient::resolveEndpoint('https://api.gapgpt.app')
        === 'https://api.gapgpt.app/v1/chat/completions',
    'GPT root URL appends /v1/chat/completions'
);
tb_assert(
    GptChatCompletionsClient::resolveEndpoint('https://api.gapgpt.app/v1')
        === 'https://api.gapgpt.app/v1/chat/completions',
    'GPT /v1 URL appends /chat/completions'
);
tb_assert(
    GptChatCompletionsClient::resolveEndpoint('https://api.gapgpt.app/v1/chat/completions')
        === 'https://api.gapgpt.app/v1/chat/completions',
    'GPT full chat/completions URL is kept'
);
tb_assert(
    GptChatCompletionsClient::extractOutputText([
        'choices' => [
            ['message' => ['content' => '{"decision":"APPROVE"}']],
        ],
    ]) === '{"decision":"APPROVE"}',
    'GPT extracts plain JSON content'
);
tb_assert(
    GptChatCompletionsClient::extractOutputText([
        'choices' => [
            ['message' => ['content' => "```json\n{\"decision\":\"WAIT\"}\n```"]],
        ],
    ]) === '{"decision":"WAIT"}',
    'GPT strips markdown fences from content'
);

$consensusLog = new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-consensus-' . uniqid('', true), true);
$agreeA = new class implements GeminiClientInterface {
    public function enabled(): bool
    {
        return true;
    }
    public function reviewTrade(string $systemInstruction, string $userInput, array $responseSchema): array
    {
        $parsed = [
            'decision' => 'APPROVE',
            'side' => 'LONG',
            'entry_price' => 100.0,
            'stop_loss' => 95.0,
            'take_profit' => 110.0,
            'confidence' => 80,
            'labels' => ['a'],
            'rationale' => 'gemini ok',
        ];

        return [
            'interaction_id' => 'g1',
            'text' => json_encode($parsed),
            'parsed' => $parsed,
            'raw' => ['id' => 'g1'],
        ];
    }
};
$agreeB = new class implements GeminiClientInterface {
    public function enabled(): bool
    {
        return true;
    }
    public function reviewTrade(string $systemInstruction, string $userInput, array $responseSchema): array
    {
        $parsed = [
            'decision' => 'APPROVE',
            'side' => 'LONG',
            'entry_price' => 110.0,
            'stop_loss' => 105.0,
            'take_profit' => 120.0,
            'confidence' => 90,
            'labels' => ['b'],
            'rationale' => 'gpt ok',
        ];

        return [
            'interaction_id' => 'p1',
            'text' => json_encode($parsed),
            'parsed' => $parsed,
            'raw' => ['id' => 'p1'],
        ];
    }
};
$consensusAgree = new ConsensusAiClient($consensusLog, $agreeA, $agreeB);
$agreeOut = $consensusAgree->reviewTrade('sys', 'user', []);
tb_assert(($agreeOut['parsed']['decision'] ?? null) === 'APPROVE', 'Consensus agrees APPROVE');
tb_assert(($agreeOut['parsed']['side'] ?? null) === 'LONG', 'Consensus agrees LONG');
tb_assert((float) ($agreeOut['parsed']['entry_price'] ?? 0) === 105.0, 'Consensus averages entry_price');
tb_assert((int) ($agreeOut['parsed']['confidence'] ?? 0) === 85, 'Consensus averages confidence');

$disagreeSide = new class implements GeminiClientInterface {
    public function enabled(): bool
    {
        return true;
    }
    public function reviewTrade(string $systemInstruction, string $userInput, array $responseSchema): array
    {
        $parsed = [
            'decision' => 'APPROVE',
            'direction' => 'SHORT',
            'entry_min' => 100.0,
            'entry_max' => 102.0,
            'stop_loss' => 110.0,
            'take_profit_1' => 90.0,
            'take_profit_2' => 85.0,
            'take_profit_3' => 80.0,
            'leverage' => '10',
            'timeframe' => '15m',
            'rationale' => 'short',
        ];

        return [
            'interaction_id' => 's1',
            'text' => json_encode($parsed),
            'parsed' => $parsed,
            'raw' => ['id' => 's1'],
        ];
    }
};
$consensusDisagree = new ConsensusAiClient($consensusLog, $agreeA, $disagreeSide);
$disagreeOut = $consensusDisagree->reviewTrade('sys', 'user', []);
tb_assert(($disagreeOut['parsed']['decision'] ?? null) === 'REJECT', 'Consensus rejects on side mismatch');
tb_assert(($disagreeOut['parsed']['rationale'] ?? null) === 'providers_disagree', 'Consensus disagree rationale');

$failing = new class implements GeminiClientInterface {
    public function enabled(): bool
    {
        return true;
    }
    public function reviewTrade(string $systemInstruction, string $userInput, array $responseSchema): array
    {
        throw new RuntimeException('boom');
    }
};
$consensusError = new ConsensusAiClient($consensusLog, $agreeA, $failing);
$errorOut = $consensusError->reviewTrade('sys', 'user', []);
tb_assert(($errorOut['parsed']['decision'] ?? null) === 'REJECT', 'Consensus rejects on provider error');
tb_assert(($errorOut['parsed']['rationale'] ?? null) === 'provider_error', 'Consensus error rationale');

$fakeGemini = new class implements GeminiClientInterface {
    public int $calls = 0;
    public ?array $next = null;
    public function enabled(): bool
    {
        return true;
    }
    public function reviewTrade(string $systemInstruction, string $userInput, array $responseSchema): array
    {
        $this->calls++;
        $parsed = $this->next ?? [
            'decision' => 'APPROVE',
            'side' => 'LONG',
            'entry_price' => 100.0,
            'stop_loss' => 95.0,
            'take_profit' => 110.0,
            'confidence' => 88,
            'labels' => ['ai_ok'],
            'rationale' => 'approved by stub',
        ];
        return [
            'interaction_id' => 'stub-' . $this->calls,
            'text' => json_encode($parsed, JSON_UNESCAPED_UNICODE),
            'parsed' => $parsed,
            'raw' => ['id' => 'stub-' . $this->calls],
        ];
    }
};

$aiReviews = new InMemoryAiReviewRepository();
$aiPending = new InMemoryPendingEntryRepository();
$aiCfg = tb_config([
    'ai' => [
        'enabled' => true,
        'live_enabled' => true,
        'paper_enabled' => true,
        'fail_mode' => 'reject',
        'max_calls_per_hour' => 30,
        'min_seconds_between_calls' => 0,
        'pending_max_candles' => 3,
        'prompt_candle_limit' => 20,
    ],
]);
$aiLog = new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-ai-' . uniqid('', true), true);
$aiAnalyst = new AiAnalyst(
    $aiCfg,
    $aiLog,
    $fakeGemini,
    $aiReviews,
    $aiPending,
    new IndicatorCalculator()
);
$aiPlan = (new RiskManager($aiCfg, new InMemoryPositionRepository(), new PositionSizer()))->plan('LONG', 100.0, $up);
$aiResult = new StrategyResult(StrategyResult::LONG, 84, ['EMA stack'], 100.0);
$firstReview = $aiAnalyst->review('BTCUSDT', '5m', $up, $aiResult, $aiPlan, 1, 'martingale', 'sim:martingale:ALL:NORMAL');
tb_assert($firstReview->action === AiReviewOutcome::APPROVE, 'AI analyst APPROVE opens path');
tb_assert($fakeGemini->calls === 1, 'AI analyst makes one Gemini call');
$secondReview = $aiAnalyst->review('BTCUSDT', '5m', $up, $aiResult, $aiPlan, 1, 'martingale', 'sim:martingale:ALL:NORMAL');
tb_assert($secondReview->cached === true && $fakeGemini->calls === 1, 'AI fingerprint cache skips second Gemini call');

$fakeGemini->next = [
    'decision' => 'REJECT',
    'side' => 'LONG',
    'entry_price' => 100.0,
    'stop_loss' => 95.0,
    'take_profit' => 110.0,
    'confidence' => 10,
    'labels' => ['weak'],
    'rationale' => 'reject',
];
$rejectReview = $aiAnalyst->review('ETHUSDT', '5m', $up, $aiResult, $aiPlan, 1, 'martingale', 'sim:martingale:ALL:NORMAL');
tb_assert($rejectReview->shouldReject(), 'AI analyst REJECT skips trade');

$fakeGemini->next = [
    'decision' => 'WAIT',
    'side' => 'LONG',
    'entry_price' => 98.0,
    'stop_loss' => 94.0,
    'take_profit' => 108.0,
    'confidence' => 70,
    'labels' => ['wait_pullback'],
    'rationale' => 'wait for better entry',
];
$waitCandles = $up;
$waitLast = $waitCandles[array_key_last($waitCandles)];
$waitReview = $aiAnalyst->review('SOLUSDT', '5m', $waitCandles, $aiResult, $aiPlan, 1, 'martingale', 'sim:martingale:ALL:NORMAL');
tb_assert($waitReview->shouldWait(), 'AI analyst WAIT defers entry');
$waitFp = AiAnalyst::fingerprint('SOLUSDT', '5m', 1, $waitLast->openTime, 'sim:martingale:ALL:NORMAL');
$aiAnalyst->createPendingFromOutcome(
    $waitReview,
    $waitFp,
    'SOLUSDT',
    '5m',
    1,
    'martingale',
    'sim:martingale:ALL:NORMAL',
    $waitLast->openTime,
    $aiResult,
    $aiPlan,
    ['EMA stack']
);
tb_assert($aiPending->findPendingByFingerprint($waitFp) !== null, 'AI pending entry is stored');

$aiPosRepo = new InMemoryPositionRepository();
$aiEngine = new SignalEngine(
    $aiCfg,
    $aiPosRepo,
    new RiskManager($aiCfg, $aiPosRepo, new PositionSizer()),
    new PaperTrader($aiPosRepo),
    new LiveExecutor($aiCfg, new UnsupportedExchange(), $aiLog),
    new NullNotificationService(),
    new SignalFormatter(),
    $aiLog,
    new \TradingBot\Signals\SignalPolicyResolver($aiCfg),
    $aiAnalyst
);
$filler = new PendingEntryFiller($aiPending, $aiEngine, $aiLog);
$paperProfile = (new TradingProfileResolver($aiCfg))->paper();
$filled = $filler->process($paperProfile, ['SOLUSDT' => 97.5]);
tb_assert($filled === 1 && $aiPosRepo->countOpen() === 1, 'Pending filler opens when price touches AI entry');

$expiredPending = new InMemoryPendingEntryRepository();
$expiredPending->create([
    'review_id' => 1,
    'fingerprint' => 'X|5m|1|1|sim:x',
    'symbol' => 'XRPUSDT',
    'timeframe' => '5m',
    'strategy_id' => 1,
    'strategy_slug' => 'martingale',
    'experiment_key' => 'sim:martingale:ALL:NORMAL',
    'candle_open_time' => 1,
    'side' => 'LONG',
    'entry_price' => 1.0,
    'stop_loss' => 0.9,
    'take_profit' => 1.2,
    'confidence' => 70,
    'risk_reward' => 2.0,
    'leverage' => 10,
    'reasons' => [],
    'labels' => [],
    'expires_at' => AppTime::fromUnix(time() - 10),
]);
$expireFiller = new PendingEntryFiller($expiredPending, $aiEngine, $aiLog);
tb_assert($expireFiller->process($paperProfile, ['XRPUSDT' => 0.95]) === 0, 'Expired pending entries are not filled');
tb_assert($expiredPending->listPending('sim') === [], 'Expired pending removed from pending list');

$failGemini = new class implements GeminiClientInterface {
    public function enabled(): bool
    {
        return true;
    }
    public function reviewTrade(string $systemInstruction, string $userInput, array $responseSchema): array
    {
        throw new RuntimeException('boom');
    }
};
$failReviews = new InMemoryAiReviewRepository();
$failAnalyst = new AiAnalyst(
    tb_config(['ai' => [
        'enabled' => true,
        'paper_enabled' => true,
        'fail_mode' => 'reject',
        'max_calls_per_hour' => 30,
        'min_seconds_between_calls' => 0,
        'pending_max_candles' => 3,
        'prompt_candle_limit' => 20,
    ]]),
    $aiLog,
    $failGemini,
    $failReviews,
    new InMemoryPendingEntryRepository(),
    new IndicatorCalculator()
);
$failOut = $failAnalyst->review('BNBUSDT', '5m', $up, $aiResult, $aiPlan, 1, 'martingale', 'sim:martingale:ALL:NORMAL');
tb_assert($failOut->shouldReject(), 'AI fail-closed rejects when Gemini throws');

$passAnalyst = new AiAnalyst(
    tb_config(['ai' => [
        'enabled' => true,
        'paper_enabled' => true,
        'fail_mode' => 'pass',
        'max_calls_per_hour' => 30,
        'min_seconds_between_calls' => 0,
        'pending_max_candles' => 3,
        'prompt_candle_limit' => 20,
    ]]),
    $aiLog,
    $failGemini,
    new InMemoryAiReviewRepository(),
    new InMemoryPendingEntryRepository(),
    new IndicatorCalculator()
);
$passOut = $passAnalyst->review('ADAUSDT', '5m', $up, $aiResult, $aiPlan, 1, 'martingale', 'sim:martingale:ALL:NORMAL');
tb_assert($passOut->action === AiReviewOutcome::BYPASS, 'AI fail-open bypasses gate');

$disabledAnalyst = new AiAnalyst(
    tb_config(['ai' => ['enabled' => false]]),
    $aiLog,
    $fakeGemini,
    new InMemoryAiReviewRepository(),
    new InMemoryPendingEntryRepository(),
    new IndicatorCalculator()
);
$beforeCalls = $fakeGemini->calls;
$disabledOut = $disabledAnalyst->review('DOGEUSDT', '5m', $up, $aiResult, $aiPlan, 1, 'martingale', 'sim:martingale:ALL:NORMAL');
tb_assert($disabledOut->action === AiReviewOutcome::BYPASS && $fakeGemini->calls === $beforeCalls, 'Disabled AI skips Gemini');

// --- Cursor 4-model position check ---
$fakeCursorClient = new class implements CursorAgentsClientInterface {
    /** @var array<string, array{status: string, result: string}> */
    public array $runs = [];
    public int $creates = 0;
    /** @var list<string> */
    public array $createLabels = [];

    public function enabled(): bool
    {
        return true;
    }

    public function createAgent(
        string $modelId,
        string $name,
        string $promptText,
        string $modelLabel = '',
        ?string $logKey = null
    ): array {
        unset($promptText, $logKey);
        $this->creates++;
        $this->createLabels[] = $modelLabel;
        $agentId = 'agent-' . $this->creates;
        $runId = 'run-' . $this->creates;
        $this->runs[$agentId . '|' . $runId] = [
            'status' => 'CREATING',
            'result' => '',
        ];

        return [
            'agent_id' => $agentId,
            'run_id' => $runId,
            'status' => 'CREATING',
            'raw' => ['model' => $modelId, 'name' => $name, 'model_label' => $modelLabel],
        ];
    }

    public function getRun(
        string $agentId,
        string $runId,
        string $modelLabel = '',
        ?string $logKey = null
    ): array {
        unset($modelLabel, $logKey);
        $key = $agentId . '|' . $runId;
        $row = $this->runs[$key] ?? ['status' => 'ERROR', 'result' => ''];

        return [
            'status' => $row['status'],
            'result' => $row['result'] !== '' ? $row['result'] : null,
            'duration_ms' => 10,
            'raw' => ['status' => $row['status'], 'result' => $row['result']],
        ];
    }

    public function listModels(?string $logKey = null): array
    {
        unset($logKey);

        return [
            ['id' => 'cursor-grok-4.6-high-fast', 'display_name' => 'Grok', 'aliases' => []],
            ['id' => 'claude-opus-5-thinking-high', 'display_name' => 'Opus', 'aliases' => []],
            ['id' => 'gpt-5.6-sol', 'display_name' => 'GPT-5.6 Sol', 'aliases' => []],
            ['id' => 'claude-4-sonnet', 'display_name' => 'Sonnet 4', 'aliases' => []],
        ];
    }

    public function finishAll(string $decision = 'APPROVE'): void
    {
        $i = 0;
        foreach ($this->runs as $key => $row) {
            $i++;
            $this->runs[$key] = [
                'status' => 'FINISHED',
                'result' => json_encode([
                    'decision' => $decision,
                    'side' => 'LONG',
                    'entry' => 100 + $i,
                    'sl' => 95,
                    'tp' => 110,
                    'confidence' => 70 + $i,
                    'rationale' => 'model-' . $i,
                ], JSON_UNESCAPED_SLASHES) ?: '',
            ];
        }
    }

    public function finishLabel(string $label, string $decision = 'APPROVE'): void
    {
        foreach ($this->createLabels as $index => $createdLabel) {
            if ($createdLabel !== $label) {
                continue;
            }
            $n = $index + 1;
            $key = 'agent-' . $n . '|run-' . $n;
            if (!isset($this->runs[$key])) {
                return;
            }
            $this->runs[$key] = [
                'status' => 'FINISHED',
                'result' => json_encode([
                    'decision' => $decision,
                    'side' => 'LONG',
                    'entry' => 100 + $n,
                    'sl' => 95,
                    'tp' => 110,
                    'confidence' => 70 + $n,
                    'rationale' => 'model-' . $label,
                ], JSON_UNESCAPED_SLASHES) ?: '',
            ];

            return;
        }
    }
};

$cursorLogRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-cursor-' . uniqid('', true);
mkdir($cursorLogRoot, 0777, true);
$cursorCfg = tb_config([
    'cursor_position_check' => [
        'enabled' => true,
        'live_enabled' => false,
        'paper_enabled' => true,
        'fail_mode' => 'reject',
        'expire_minutes' => 20,
        'log_dir' => 'logs/cursor-position-check',
        'models' => [
            'grok' => 'grok-test',
            'opus' => 'opus-test',
            'gpt56-sol' => 'gpt56-test',
            'sonnet4' => 'sonnet-test',
        ],
    ],
    'trading' => [
        'paper_enabled' => true,
        'live_enabled' => false,
        'mode' => 'paper',
        'position_size' => 100,
    ],
]);
$cursorRepo = new InMemoryCursorPositionCheckRepository();
$cursorFileLogger = new CursorPositionCheckLogger($cursorLogRoot, 'logs/cursor-position-check');
$cursorChecker = new CursorPositionChecker(
    $cursorCfg,
    $aiLog,
    $fakeCursorClient,
    $cursorRepo,
    $cursorFileLogger
);
$cursorPosRepo = new InMemoryPositionRepository();
$cursorEngine = new SignalEngine(
    $cursorCfg,
    $cursorPosRepo,
    new RiskManager($cursorCfg, $cursorPosRepo, new PositionSizer()),
    new PaperTrader($cursorPosRepo),
    new LiveExecutor($cursorCfg, new UnsupportedExchange(), $aiLog),
    new NullNotificationService(),
    new SignalFormatter(),
    $aiLog,
    new \TradingBot\Signals\SignalPolicyResolver($cursorCfg),
    null,
    null,
    null,
    null,
    null,
    $cursorChecker
);
$cursorPaper = (new TradingProfileResolver($cursorCfg))->paper();
$cursorLast = $up[array_key_last($up)];
$cursorChecker->holdAndLaunch(
    'BTCUSDT',
    '5m',
    1,
    'martingale',
    'LONG',
    84,
    ['EMA stack'],
    $cursorLast->openTime,
    $aiPlan,
    100.0,
    95.0,
    110.0,
    'sim',
    'sim:martingale:ALL:NORMAL',
    ['ai_reviewed' => false],
    $cursorPaper
);
tb_assert($fakeCursorClient->creates === 0, 'Cursor check defers agent create (no inline launch)');
$cursorFp = CursorPositionChecker::fingerprint(
    'BTCUSDT',
    '5m',
    1,
    $cursorLast->openTime,
    'sim:martingale:ALL:NORMAL',
    'paper'
);
tb_assert($cursorRepo->findByFingerprint($cursorFp) !== null, 'Cursor check row persisted');
tb_assert(is_file($cursorFileLogger->checkDir($cursorFp) . DIRECTORY_SEPARATOR . 'signal.json'), 'Cursor signal.json written separately');
$cursorRow = $cursorRepo->findByFingerprint($cursorFp);
tb_assert(
    is_array($cursorRow)
    && ($cursorRow['models']['grok']['status'] ?? '') === 'PENDING_CREATE',
    'Cursor models queued as PENDING_CREATE'
);
$cursorFiller = new CursorPositionCheckFiller($cursorChecker, $cursorEngine, $aiLog);
tb_assert($cursorFiller->process($cursorPaper) === 0, 'Cursor holds while creating first agent');
tb_assert($fakeCursorClient->creates === 1, 'Cursor filler creates one agent per cycle');
tb_assert($fakeCursorClient->createLabels === ['grok'], 'First deferred create is grok');
foreach (array_keys($cursorRow['models'] ?? []) as $label) {
    tb_assert(
        !is_file($cursorFileLogger->modelDir($cursorFp, (string) $label) . DIRECTORY_SEPARATOR . 'create.json'),
        'Worker create logs are not under position dir: ' . $label
    );
}
tb_assert($cursorPosRepo->countOpen() === 0, 'No position before any Cursor estimate');

$fakeCursorClient->finishLabel('grok', 'APPROVE');
$openedGrok = $cursorFiller->process($cursorPaper);
tb_assert($openedGrok === 1 && $cursorPosRepo->countOpen() === 1, 'Cursor opens as soon as first model responds');
tb_assert($fakeCursorClient->creates === 2, 'Second filler cycle creates next agent');
$grokPos = $cursorPosRepo->open()[0] ?? null;
tb_assert(
    $grokPos !== null && str_contains((string) $grokPos->experimentKey, ':cursor:grok'),
    'First Cursor open uses per-model experiment key'
);

$fakeCursorClient->finishLabel('opus', 'APPROVE');
$openedOpus = $cursorFiller->process($cursorPaper);
tb_assert($openedOpus === 1 && $cursorPosRepo->countOpen() === 2, 'Second Cursor model opens its own position');
tb_assert($fakeCursorClient->creates === 3, 'Third filler cycle creates next agent');

$fakeCursorClient->finishAll('APPROVE');
// Drain remaining creates + opens (gpt56-sol + sonnet4)
$openedRest = 0;
$openedRest += $cursorFiller->process($cursorPaper);
$fakeCursorClient->finishAll('APPROVE');
$openedRest += $cursorFiller->process($cursorPaper);
tb_assert($fakeCursorClient->creates === 4, 'All four Cursor agents eventually created');
tb_assert($cursorPosRepo->countOpen() === 4, 'Each Cursor model opens independently (4 total)');
tb_assert($openedRest >= 2, 'Remaining Cursor models opened after deferred creates');
$openedCheck = $cursorRepo->findByFingerprint($cursorFp);
tb_assert(($openedCheck['status'] ?? '') === 'OPENED', 'Cursor check marked OPENED after all models resolved');
$cursorKeys = [];
foreach ($cursorPosRepo->open() as $pos) {
    $cursorKeys[] = (string) $pos->experimentKey;
}
tb_assert(count(array_unique($cursorKeys)) === 4, 'Four distinct Cursor experiment keys');
foreach (array_keys($openedCheck['models'] ?? []) as $label) {
    $est = $cursorFileLogger->read($cursorFp, 'estimates/' . $label . '.json');
    tb_assert(is_array($est) && isset($est['entry']), 'Independent estimate logged for ' . $label);
}
$entries = [];
foreach (array_keys($openedCheck['models'] ?? []) as $label) {
    $est = $cursorFileLogger->read($cursorFp, 'estimates/' . $label . '.json');
    $entries[] = $est['entry'] ?? null;
}
tb_assert(count(array_unique($entries)) === 4, 'Cursor estimates stay independent (not merged)');
tb_assert(RiskManager::isCursorExperimentKey('sim:martingale:ALL:NORMAL:cursor:grok'), 'Cursor experiment key helper matches');
tb_assert(!RiskManager::isCursorExperimentKey('sim:martingale:ALL:NORMAL'), 'Non-cursor experiment key helper rejects');

// REJECT / WAIT must not open; APPROVE may use model-corrected levels.
$rejectClient = new class implements CursorAgentsClientInterface {
    public int $creates = 0;
    /** @var array<string, array{status: string, result: ?string, duration_ms: ?int}> */
    public array $runs = [];

    public function enabled(): bool
    {
        return true;
    }

    public function createAgent(
        string $modelId,
        string $name,
        string $promptText,
        string $modelLabel = '',
        ?string $logKey = null
    ): array {
        unset($modelId, $name, $promptText, $logKey);
        $this->creates++;
        $agentId = 'rej-agent-' . $this->creates;
        $runId = 'rej-run-' . $this->creates;
        $decision = match ($modelLabel) {
            'grok' => 'REJECT',
            'opus' => 'WAIT',
            'gpt56-sol' => 'APPROVE',
            default => 'APPROVE',
        };
        $side = $modelLabel === 'gpt56-sol' ? 'SHORT' : 'LONG';
        $this->runs[$agentId . '|' . $runId] = [
            'status' => 'FINISHED',
            'result' => json_encode([
                'decision' => $decision,
                'side' => $side,
                'entry' => $side === 'SHORT' ? 99.0 : 101.0,
                'sl' => $side === 'SHORT' ? 102.0 : 95.0,
                'tp' => $side === 'SHORT' ? 90.0 : 110.0,
                'confidence' => 80,
                'rationale' => 'decision-' . $decision,
            ], JSON_UNESCAPED_SLASHES) ?: '',
            'duration_ms' => 10,
        ];

        return [
            'agent_id' => $agentId,
            'run_id' => $runId,
            'status' => 'CREATING',
            'raw' => [],
        ];
    }

    public function getRun(
        string $agentId,
        string $runId,
        string $modelLabel = '',
        ?string $logKey = null
    ): array {
        unset($modelLabel, $logKey);
        $key = $agentId . '|' . $runId;
        $row = $this->runs[$key] ?? ['status' => 'RUNNING', 'result' => null, 'duration_ms' => null];

        return [
            'status' => (string) $row['status'],
            'result' => $row['result'] ?? null,
            'duration_ms' => $row['duration_ms'] ?? null,
            'raw' => $row,
        ];
    }

    public function listModels(?string $logKey = null): array
    {
        unset($logKey);

        return [];
    }
};
$rejectLogRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-cursor-reject-' . uniqid('', true);
mkdir($rejectLogRoot, 0777, true);
$rejectRepo = new InMemoryCursorPositionCheckRepository();
$rejectChecker = new CursorPositionChecker(
    $cursorCfg,
    $aiLog,
    $rejectClient,
    $rejectRepo,
    new CursorPositionCheckLogger($rejectLogRoot, 'logs/cursor-position-check')
);
$rejectPosRepo = new InMemoryPositionRepository();
$rejectEngine = new SignalEngine(
    $cursorCfg,
    $rejectPosRepo,
    new RiskManager($cursorCfg, $rejectPosRepo, new PositionSizer()),
    new PaperTrader($rejectPosRepo),
    new LiveExecutor($cursorCfg, new UnsupportedExchange(), $aiLog),
    new NullNotificationService(),
    new SignalFormatter(),
    $aiLog,
    new \TradingBot\Signals\SignalPolicyResolver($cursorCfg),
    null,
    null,
    null,
    null,
    null,
    $rejectChecker
);
$rejectFiller = new CursorPositionCheckFiller($rejectChecker, $rejectEngine, $aiLog);
$rejectChecker->holdAndLaunch(
    'BTCUSDT',
    '5m',
    1,
    'martingale',
    'LONG',
    84,
    ['EMA stack'],
    $cursorLast->openTime + 50,
    $aiPlan,
    100.0,
    95.0,
    110.0,
    'sim',
    'sim:martingale:ALL:NORMAL:reject',
    [],
    $cursorPaper
);
for ($i = 0; $i < 5; $i++) {
    $rejectFiller->process($cursorPaper);
}
tb_assert($rejectClient->creates === 4, 'Reject/Wait test created all agents');
tb_assert($rejectPosRepo->countOpen() === 2, 'Only APPROVE models open (REJECT/WAIT skipped)');
$rejectFp = CursorPositionChecker::fingerprint(
    'BTCUSDT',
    '5m',
    1,
    $cursorLast->openTime + 50,
    'sim:martingale:ALL:NORMAL:reject',
    'paper'
);
$rejectRow = $rejectRepo->findByFingerprint($rejectFp);
tb_assert(($rejectRow['models']['grok']['open_skipped'] ?? '') === 'rejected', 'REJECT model skipped open');
tb_assert(($rejectRow['models']['opus']['open_skipped'] ?? '') === 'wait', 'WAIT model skipped open');
$approvePos = null;
foreach ($rejectPosRepo->open() as $pos) {
    if (str_contains((string) $pos->experimentKey, ':cursor:gpt56-sol')) {
        $approvePos = $pos;
        break;
    }
}
tb_assert($approvePos !== null && $approvePos->side === 'SHORT', 'APPROVE model may override strategy side');
tb_assert(abs((float) $approvePos->entryPrice - 99.0) < 0.01, 'APPROVE model uses its own entry');

$workerLogRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-cursor-worker-' . uniqid('', true);
mkdir($workerLogRoot, 0777, true);
$workerSysLogDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-cursor-syslog-' . uniqid('', true);
mkdir($workerSysLogDir, 0777, true);
$workerSysLogger = new Logger($workerSysLogDir, true);
$workerReqLogger = new CursorWorkerRequestLogger($workerLogRoot, 'logs/cursor-worker');
$workerClient = new CursorAgentsClient(
    $workerSysLogger,
    'https://127.0.0.1:9',
    '',
    '',
    1,
    $workerReqLogger
);
try {
    $workerClient->createAgent('grok-test', 'smoke-grok', 'ping', 'grok', 'abcd1234deadbeef');
    tb_assert(false, 'Cursor worker client should fail against closed port');
} catch (Throwable) {
    tb_assert(true, 'Cursor worker client fails closed port after logging request');
}
$grokReqFiles = glob($workerReqLogger->modelDir('grok') . DIRECTORY_SEPARATOR . '*_create.request.json') ?: [];
$grokRespFiles = glob($workerReqLogger->modelDir('grok') . DIRECTORY_SEPARATOR . '*_create.response.json') ?: [];
tb_assert(count($grokReqFiles) === 1, 'Worker request log written under logs/cursor-worker/grok');
tb_assert(count($grokRespFiles) === 1, 'Worker response log written under logs/cursor-worker/grok');
tb_assert(!is_dir($workerReqLogger->modelDir('opus')), 'Worker logs stay separated by model (no opus dir yet)');
$workerSysFiles = glob($workerSysLogDir . DIRECTORY_SEPARATOR . 'app-*.log') ?: [];
tb_assert(count($workerSysFiles) === 1, 'Cursor worker writes system log file');
$workerSysRaw = (string) file_get_contents($workerSysFiles[0]);
tb_assert(str_contains($workerSysRaw, 'Cursor worker request'), 'System log includes Cursor worker request');
tb_assert(str_contains($workerSysRaw, 'Cursor worker response'), 'System log includes Cursor worker response');
tb_assert(str_contains($workerSysRaw, '"label":"cursor_worker"') || str_contains($workerSysRaw, '"label": "cursor_worker"'), 'System log labels cursor_worker');
tb_assert(str_contains($workerSysRaw, 'grok'), 'System log includes model label');
tb_assert(!str_contains($workerSysRaw, '"text":"ping"'), 'System log omits full prompt body');

$dashboardHandlerSrc = file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Http' . DIRECTORY_SEPARATOR . 'DashboardHandler.php');
tb_assert(
    is_string($dashboardHandlerSrc) && str_contains($dashboardHandlerSrc, 'id="settings-btn"')
        && !str_contains($dashboardHandlerSrc, 'settings-btn" type="button" class="icon-btn" title="Settings / ØªÙ†Ø¸ÛŒÙ…Ø§Øª" aria-label="Settings"{$settingsHidden}'),
    'Settings button HTML is not gated by settingsHidden'
);
$dashboardJsSrc = file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'dashboard.js');
tb_assert(
    is_string($dashboardJsSrc)
        && str_contains($dashboardJsSrc, 'openSettingsNotConfigured')
        && str_contains($dashboardJsSrc, 'btn.hidden = false'),
    'Dashboard JS always shows settings gear and explains missing password'
);
$emptyPassCfg = tb_config(['dashboard' => ['setting_pass' => '', 'token' => '', 'refresh_seconds' => 30]]);
tb_assert(trim((string) $emptyPassCfg->get('dashboard.setting_pass', '')) === '', 'Empty setting_pass still disables unlock API');

$expireRepo = new InMemoryCursorPositionCheckRepository();
$expireClient = new class implements CursorAgentsClientInterface {
    public function enabled(): bool
    {
        return true;
    }
    public function createAgent(
        string $modelId,
        string $name,
        string $promptText,
        string $modelLabel = '',
        ?string $logKey = null
    ): array {
        return ['agent_id' => 'a1', 'run_id' => 'r1', 'status' => 'CREATING', 'raw' => []];
    }
    public function getRun(
        string $agentId,
        string $runId,
        string $modelLabel = '',
        ?string $logKey = null
    ): array {
        return ['status' => 'CREATING', 'result' => null, 'duration_ms' => null, 'raw' => []];
    }
    public function listModels(?string $logKey = null): array
    {
        unset($logKey);

        return [];
    }
};
$expireCfg = tb_config([
    'cursor_position_check' => [
        'enabled' => true,
        'paper_enabled' => true,
        'fail_mode' => 'reject',
        'expire_minutes' => 20,
        'models' => [
            'grok' => 'g', 'opus' => 'o', 'gpt56-sol' => 'p', 'sonnet4' => 's',
        ],
    ],
    'trading' => ['paper_enabled' => true, 'live_enabled' => false, 'mode' => 'paper', 'position_size' => 100],
]);
$expireChecker = new CursorPositionChecker(
    $expireCfg,
    $aiLog,
    $expireClient,
    $expireRepo,
    new CursorPositionCheckLogger($cursorLogRoot, 'logs/cursor-expire')
);
$expireId = $expireRepo->create([
    'fingerprint' => 'expire-fp',
    'book' => 'paper',
    'symbol' => 'ETHUSDT',
    'timeframe' => '5m',
    'strategy_id' => 1,
    'strategy_slug' => 'martingale',
    'experiment_key' => 'sim:martingale:ALL:NORMAL',
    'candle_open_time' => 99,
    'signal' => [
        'symbol' => 'ETHUSDT',
        'timeframe' => '5m',
        'strategy_id' => 1,
        'strategy_slug' => 'martingale',
        'side' => 'LONG',
        'confidence' => 80,
        'reasons' => [],
        'candle_open_time' => 99,
        'entry' => 100,
        'stop_loss' => 95,
        'take_profit' => 110,
        'risk_reward' => 2,
        'leverage' => 10,
        'execution_mode' => 'sim',
        'experiment_key' => 'sim:martingale:ALL:NORMAL',
        'ai_meta' => [],
    ],
    'models' => [],
    'expires_at' => AppTime::fromUnix(time() - 30),
]);
$expirePosRepo = new InMemoryPositionRepository();
$expireEngine = new SignalEngine(
    $expireCfg,
    $expirePosRepo,
    new RiskManager($expireCfg, $expirePosRepo, new PositionSizer()),
    new PaperTrader($expirePosRepo),
    new LiveExecutor($expireCfg, new UnsupportedExchange(), $aiLog),
    new NullNotificationService(),
    new SignalFormatter(),
    $aiLog,
    new \TradingBot\Signals\SignalPolicyResolver($expireCfg),
    null,
    null,
    null,
    null,
    null,
    $expireChecker
);
$expireFiller = new CursorPositionCheckFiller($expireChecker, $expireEngine, $aiLog);
tb_assert($expireFiller->process($cursorPaper) === 0, 'Cursor expire reject skips open');
tb_assert(($expireRepo->findById($expireId)['status'] ?? '') === 'EXPIRED', 'Cursor check marked expired');
tb_assert($expirePosRepo->countOpen() === 0, 'Cursor expire reject opens nothing');

$passExpireRepo = new InMemoryCursorPositionCheckRepository();
$passExpireCfg = tb_config([
    'cursor_position_check' => [
        'enabled' => true,
        'paper_enabled' => true,
        'fail_mode' => 'pass',
        'expire_minutes' => 20,
        'models' => [
            'grok' => 'g', 'opus' => 'o', 'gpt56-sol' => 'p', 'sonnet4' => 's',
        ],
    ],
    'trading' => ['paper_enabled' => true, 'live_enabled' => false, 'mode' => 'paper', 'position_size' => 100],
]);
$passExpireChecker = new CursorPositionChecker(
    $passExpireCfg,
    $aiLog,
    $expireClient,
    $passExpireRepo,
    new CursorPositionCheckLogger($cursorLogRoot, 'logs/cursor-pass')
);
$passExpireId = $passExpireRepo->create([
    'fingerprint' => 'pass-expire-fp',
    'book' => 'paper',
    'symbol' => 'ETHUSDT',
    'timeframe' => '5m',
    'strategy_id' => 1,
    'strategy_slug' => 'martingale',
    'experiment_key' => 'sim:martingale:ALL:NORMAL',
    'candle_open_time' => 100,
    'signal' => [
        'symbol' => 'ETHUSDT',
        'timeframe' => '5m',
        'strategy_id' => 1,
        'strategy_slug' => 'martingale',
        'side' => 'LONG',
        'confidence' => 80,
        'reasons' => [],
        'candle_open_time' => 100,
        'entry' => 100,
        'stop_loss' => 95,
        'take_profit' => 110,
        'risk_reward' => 2,
        'leverage' => 10,
        'execution_mode' => 'sim',
        'experiment_key' => 'sim:martingale:ALL:NORMAL',
        'ai_meta' => [],
    ],
    'models' => [
        'grok' => ['label' => 'grok', 'status' => 'PENDING_CREATE', 'estimate' => null],
        'opus' => ['label' => 'opus', 'status' => 'PENDING_CREATE', 'estimate' => null],
        'gpt56-sol' => ['label' => 'gpt56-sol', 'status' => 'PENDING_CREATE', 'estimate' => null],
        'sonnet4' => ['label' => 'sonnet4', 'status' => 'PENDING_CREATE', 'estimate' => null],
    ],
    'expires_at' => AppTime::fromUnix(time() - 30),
]);
$passExpirePosRepo = new InMemoryPositionRepository();
$passExpireEngine = new SignalEngine(
    $passExpireCfg,
    $passExpirePosRepo,
    new RiskManager($passExpireCfg, $passExpirePosRepo, new PositionSizer()),
    new PaperTrader($passExpirePosRepo),
    new LiveExecutor($passExpireCfg, new UnsupportedExchange(), $aiLog),
    new NullNotificationService(),
    new SignalFormatter(),
    $aiLog,
    new \TradingBot\Signals\SignalPolicyResolver($passExpireCfg),
    null,
    null,
    null,
    null,
    null,
    $passExpireChecker
);
$passExpireFiller = new CursorPositionCheckFiller($passExpireChecker, $passExpireEngine, $aiLog);
tb_assert($passExpireFiller->process($cursorPaper) === 4, 'Cursor expire pass opens one position per model');
tb_assert($passExpirePosRepo->countOpen() === 4, 'Cursor fail_mode=pass opens per model on expire');
tb_assert(($passExpireRepo->findById($passExpireId)['status'] ?? '') === 'OPENED', 'Cursor pass-on-expire marks OPENED');

// Per-model enablement: disabled models are skipped; ready when remaining respond.
$partialClient = new class implements CursorAgentsClientInterface {
    public int $creates = 0;
    /** @var list<string> */
    public array $createLabels = [];
    /** @var array<string, array{status: string, result: string}> */
    private array $runs = [];

    public function enabled(): bool
    {
        return true;
    }

    public function createAgent(
        string $modelId,
        string $name,
        string $promptText,
        string $modelLabel = '',
        ?string $logKey = null
    ): array {
        unset($promptText, $logKey);
        $this->creates++;
        $label = $modelLabel !== '' ? $modelLabel : $modelId;
        $this->createLabels[] = $label;
        $agentId = 'agent-' . $label;
        $runId = 'run-' . $label;
        $this->runs[$agentId . '|' . $runId] = ['status' => 'RUNNING', 'result' => ''];

        return ['agent_id' => $agentId, 'run_id' => $runId, 'status' => 'CREATING'];
    }

    public function getRun(string $agentId, string $runId, string $modelLabel = '', ?string $logKey = null): array
    {
        unset($modelLabel, $logKey);
        $key = $agentId . '|' . $runId;
        $row = $this->runs[$key] ?? ['status' => 'ERROR', 'result' => ''];

        return [
            'status' => $row['status'],
            'result' => $row['result'],
            'duration_ms' => 10,
        ];
    }

    public function listModels(?string $logKey = null): array
    {
        unset($logKey);

        return [];
    }

    public function finishAll(string $decision = 'APPROVE'): void
    {
        foreach ($this->runs as $key => $row) {
            $this->runs[$key] = [
                'status' => 'FINISHED',
                'result' => json_encode([
                    'decision' => $decision,
                    'side' => 'LONG',
                    'entry' => 100,
                    'sl' => 95,
                    'tp' => 110,
                    'confidence' => 70,
                    'rationale' => 'ok',
                ], JSON_UNESCAPED_SLASHES) ?: '',
            ];
        }
    }
};
$partialLogRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-cursor-partial-' . uniqid('', true);
mkdir($partialLogRoot, 0777, true);
$partialCfg = tb_config([
    'cursor_position_check' => [
        'enabled' => true,
        'paper_enabled' => true,
        'fail_mode' => 'reject',
        'expire_minutes' => 20,
        'log_dir' => 'logs/cursor-position-check',
        'models' => [
            'grok' => ['id' => 'grok-test', 'enabled' => true, 'live_enabled' => true, 'paper_enabled' => true],
            'opus' => ['id' => 'opus-test', 'enabled' => true, 'live_enabled' => true, 'paper_enabled' => false],
            'gpt56-sol' => ['id' => 'gpt56-test', 'enabled' => true, 'live_enabled' => true, 'paper_enabled' => true],
            'sonnet4' => ['id' => 'sonnet-test', 'enabled' => false, 'live_enabled' => false, 'paper_enabled' => false],
        ],
    ],
    'trading' => ['paper_enabled' => true, 'live_enabled' => false, 'mode' => 'paper', 'position_size' => 100],
]);
$partialRepo = new InMemoryCursorPositionCheckRepository();
$partialChecker = new CursorPositionChecker(
    $partialCfg,
    $aiLog,
    $partialClient,
    $partialRepo,
    new CursorPositionCheckLogger($partialLogRoot, 'logs/cursor-position-check')
);
tb_assert($partialChecker->isEnabled($cursorPaper), 'Cursor still enabled when some models on');
$partialChecker->holdAndLaunch(
    'BTCUSDT',
    '5m',
    1,
    'martingale',
    'LONG',
    84,
    ['EMA stack'],
    $cursorLast->openTime + 1,
    $aiPlan,
    100.0,
    95.0,
    110.0,
    'sim',
    'sim:martingale:ALL:NORMAL:partial',
    [],
    $cursorPaper
);
tb_assert($partialClient->creates === 0, 'Partial Cursor check defers creates');
$partialFp = CursorPositionChecker::fingerprint(
    'BTCUSDT',
    '5m',
    1,
    $cursorLast->openTime + 1,
    'sim:martingale:ALL:NORMAL:partial',
    'paper'
);
$partialRow = $partialRepo->findByFingerprint($partialFp);
tb_assert(is_array($partialRow) && count($partialRow['models']) === 2, 'Pending check stores only enabled models');
$partialPoll1 = $partialChecker->pollCheck($partialRow);
tb_assert($partialClient->creates === 1, 'First poll creates one paper-enabled model');
$partialRow = $partialRepo->findByFingerprint($partialFp);
$partialPoll2 = $partialChecker->pollCheck($partialRow);
tb_assert($partialClient->creates === 1, 'Second poll does not create while first agent is in flight');
$partialClient->finishAll('APPROVE');
$partialRow = $partialRepo->findByFingerprint($partialFp);
$partialPoll3 = $partialChecker->pollCheck($partialRow);
tb_assert($partialClient->creates === 2, 'Next model created only after prior finishes');
tb_assert($partialClient->createLabels === ['grok', 'gpt56-sol'], 'Only paper-enabled Cursor models launched');
$partialClient->finishAll('APPROVE');
$partialRow = $partialRepo->findByFingerprint($partialFp);
$partialPoll = $partialChecker->pollCheck($partialRow);
tb_assert($partialPoll['ready'] === true, 'Ready when remaining enabled models respond');
unset($partialPoll1, $partialPoll2, $partialPoll3);

$allOffCfg = tb_config([
    'cursor_position_check' => [
        'enabled' => true,
        'paper_enabled' => true,
        'models' => [
            'grok' => ['id' => 'g', 'enabled' => false, 'live_enabled' => false, 'paper_enabled' => false],
            'opus' => ['id' => 'o', 'enabled' => false, 'live_enabled' => false, 'paper_enabled' => false],
            'gpt56-sol' => ['id' => 'p', 'enabled' => false, 'live_enabled' => false, 'paper_enabled' => false],
            'sonnet4' => ['id' => 's', 'enabled' => false, 'live_enabled' => false, 'paper_enabled' => false],
        ],
    ],
]);
$allOffChecker = new CursorPositionChecker(
    $allOffCfg,
    $aiLog,
    $partialClient,
    new InMemoryCursorPositionCheckRepository(),
    new CursorPositionCheckLogger($partialLogRoot, 'logs/cursor-off')
);
tb_assert(!$allOffChecker->isEnabled($cursorPaper), 'Cursor disabled when every model is off');

tb_assert(
    PerformanceReportRepository::normalizeStrategy('cursor_grok') === 'cursor_grok',
    'normalizeStrategy accepts cursor_grok'
);
tb_assert(
    PerformanceReportRepository::normalizeStrategy('not_a_strategy') === 'all',
    'normalizeStrategy rejects unknown slugs'
);
$metaCfg = tb_config([
    'cursor_position_check' => [
        'models' => [
            'grok' => ['id' => 'g', 'enabled' => true, 'live_enabled' => false, 'paper_enabled' => true],
            'opus' => ['id' => 'o', 'enabled' => true, 'live_enabled' => true, 'paper_enabled' => true],
            'gpt56-sol' => ['id' => 'p', 'enabled' => true, 'live_enabled' => true, 'paper_enabled' => true],
            'sonnet4' => ['id' => 's', 'enabled' => true, 'live_enabled' => true, 'paper_enabled' => false],
        ],
    ],
    'strategies' => [
        'martingale' => ['enabled' => true],
        'martingale' => ['enabled' => true],
        'ai' => ['enabled' => false],
    ],
]);
$metaRepo = new DashboardRepository(new PDO('sqlite::memory:'), $metaCfg);
$metaRows = $metaRepo->strategiesMeta();
$metaSlugs = array_column($metaRows, 'slug');
foreach (CursorModelCatalog::slugs() as $cursorSlug) {
    tb_assert(in_array($cursorSlug, $metaSlugs, true), 'strategiesMeta includes ' . $cursorSlug);
}
$grokMeta = null;
foreach ($metaRows as $row) {
    if (($row['slug'] ?? '') === 'cursor_grok') {
        $grokMeta = $row;
        break;
    }
}
tb_assert(($grokMeta['kind'] ?? '') === 'cursor_model', 'cursor_grok meta kind is cursor_model');
tb_assert(($grokMeta['paper_enabled'] ?? false) === true && ($grokMeta['live_enabled'] ?? true) === false, 'cursor_grok live/paper flags from config');

$cursorViewerRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-cursor-viewer-' . uniqid('', true);
$cursorViewerCheck = $cursorViewerRoot . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'cursor-position-check' . DIRECTORY_SEPARATOR . 'fpabc' . DIRECTORY_SEPARATOR . 'estimates';
mkdir($cursorViewerCheck, 0777, true);
file_put_contents(
    $cursorViewerCheck . DIRECTORY_SEPARATOR . 'grok.json',
    json_encode(['decision' => 'APPROVE', 'entry' => 100, 'book' => 'paper'], JSON_PRETTY_PRINT)
);
$cursorViewerWorker = $cursorViewerRoot . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'cursor-worker' . DIRECTORY_SEPARATOR . 'opus';
mkdir($cursorViewerWorker, 0777, true);
file_put_contents(
    $cursorViewerWorker . DIRECTORY_SEPARATOR . '1_create.request.json',
    json_encode(['method' => 'POST', 'url' => '/v1/agents', 'book' => 'paper'], JSON_PRETTY_PRINT)
);
$cursorViewer = new LogViewer($cursorViewerRoot, 'logs/cursor-position-check', 'logs/cursor-worker');
$cursorViewerAll = $cursorViewer->recent(50, 'all', 'app', 'all');
tb_assert(count($cursorViewerAll['entries']) >= 2, 'LogViewer discovers Cursor JSON artifacts');
$cursorViewerGrok = $cursorViewer->recent(50, 'all', 'app', 'cursor_model:grok');
tb_assert(count($cursorViewerGrok['entries']) >= 1, 'LogViewer filters Cursor Grok model logs');
$cursorViewerCheckLabel = $cursorViewer->recent(50, 'all', 'app', 'cursor_position_check');
tb_assert(count($cursorViewerCheckLabel['entries']) >= 1, 'LogViewer filters cursor_position_check label');

$schema = GeminiInteractionsClient::tradeReviewSchema();
tb_assert(($schema['properties']['decision']['enum'][0] ?? '') === 'APPROVE', 'Gemini schema includes APPROVE');

$aiOpenedText = (new SignalFormatter(100.0))->opened($aiPosRepo->open()[0]);
tb_assert(str_contains($aiOpenedText, 'AI:'), 'Telegram open mentions AI when reviewed');

$aiLogViewerRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'trading-bot-ailog-' . uniqid('', true);
$aiViewerLogs = $aiLogViewerRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
mkdir($aiViewerLogs, 0777, true);
file_put_contents(
    $aiViewerLogs . DIRECTORY_SEPARATOR . 'app-2026-09-10.log',
    json_encode(['ts' => '2026-09-10 10:00:00', 'level' => 'INFO', 'message' => 'AI analyst decision', 'context' => ['label' => 'ai_analyst', 'ai_decision' => 'APPROVE']], JSON_UNESCAPED_SLASHES) . "\n"
    . json_encode(['ts' => '2026-09-10 10:01:00', 'level' => 'INFO', 'message' => 'Market scan completed', 'context' => []], JSON_UNESCAPED_SLASHES) . "\n"
);
$aiViewer = new LogViewer($aiLogViewerRoot);
$aiOnly = $aiViewer->recent(50, 'all', 'app', 'ai_analyst');
tb_assert(count($aiOnly['entries']) === 1, 'LogViewer filters ai_analyst label');
foreach (glob($aiViewerLogs . DIRECTORY_SEPARATOR . '*.log') ?: [] as $file) {
    @unlink($file);
}
@rmdir($aiViewerLogs);
@rmdir($aiLogViewerRoot . DIRECTORY_SEPARATOR . 'storage');
@rmdir($aiLogViewerRoot);

try {
    $ticker = $app = null;
    Application::reset();
    $booted = Application::boot(dirname(__DIR__));
    $ticker = $booted->services()->marketData()->getTicker('BTCUSDT');
    tb_assert($ticker->price > 0, 'Toobit public ticker');
    Application::reset();
} catch (Throwable $exception) {
    echo 'SKIP  Toobit public ticker (' . $exception->getMessage() . ')' . PHP_EOL;
    Application::reset();
}

// --- Paper trading architecture safety (v1) ---
{
    $locksDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb_off_kill_' . bin2hex(random_bytes(3));
    @mkdir($locksDir, 0777, true);

    $makeBundle = static function (array $trading) use ($locksDir): array {
        $cfg = new Config(['trading' => $trading]);
        $kill = new \TradingBot\Trading\KillSwitch($locksDir, $cfg);
        $resolver = new \TradingBot\Trading\TradingModeResolver($cfg, $kill);
        $logger = new Logger(sys_get_temp_dir(), false);
        $spy = new class implements \TradingBot\Trading\ExchangeInterface {
            public int $createOrderCalls = 0;
            public int $cancelOrderCalls = 0;
            public function getBalance(): \TradingBot\Trading\Balance
            {
                return new \TradingBot\Trading\Balance('USDT', 10000, 10000);
            }
            public function createOrder(\TradingBot\Trading\OrderRequest $request): \TradingBot\Trading\Order
            {
                $this->createOrderCalls++;
                throw new RuntimeException('live createOrder must not be called');
            }
            public function cancelOrder(string $orderId): void
            {
                $this->cancelOrderCalls++;
                throw new RuntimeException('live cancelOrder must not be called');
            }
            public function getOrder(string $orderId): \TradingBot\Trading\Order
            {
                return new \TradingBot\Trading\Order($orderId, 'BTCUSDT', 'BUY', 'MARKET', 'NEW', 0.0);
            }
            public function getPosition(string $symbol): \TradingBot\Trading\ExchangePosition
            {
                return new \TradingBot\Trading\ExchangePosition($symbol, 'FLAT', 0.0, 0.0, 1);
            }
        };
        $ledger = new \TradingBot\Repository\InMemoryPaperLedgerRepository(10000.0);
        $positions = new InMemoryPositionRepository();
        $risk = new RiskManager($cfg, $positions, new PositionSizer());
        $sim = new \TradingBot\Trading\Paper\PaperFillSimulator($cfg);
        $portfolio = new \TradingBot\Trading\Paper\PaperPortfolioService($ledger, $cfg);
        $paperExec = new \TradingBot\Trading\Execution\PaperOrderExecutor($sim, $resolver);
        $liveWrapped = new LiveExecutor($cfg, $spy, $logger);
        $liveExec = new \TradingBot\Trading\Execution\LiveOrderExecutor($resolver, $liveWrapped, $logger);
        $factory = new \TradingBot\Trading\Execution\OrderExecutorFactory(
            $resolver,
            $paperExec,
            $liveExec,
            new \TradingBot\Trading\Execution\NullOrderExecutor()
        );
        $orders = new \TradingBot\Trading\OrderManager($factory, $risk, $ledger, $portfolio, $resolver, $logger);

        return compact('cfg', 'resolver', 'risk', 'orders', 'portfolio', 'ledger', 'spy', 'liveWrapped', 'sim');
    };

    $sampleOrder = static function (array $over = []): \TradingBot\Trading\Order {
        return new \TradingBot\Trading\Order(
            id: 'ord_' . bin2hex(random_bytes(3)),
            symbol: 'BTCUSDT',
            side: 'BUY',
            type: \TradingBot\Trading\Order::TYPE_MARKET,
            status: \TradingBot\Trading\Order::STATUS_NEW,
            quantity: (float) ($over['quantity'] ?? 0.01),
            price: (float) ($over['price'] ?? 100),
            filledQuantity: 0.0,
            metadata: $over['metadata'] ?? ['mark_price' => 100.0],
            requestedPrice: (float) ($over['requestedPrice'] ?? 100),
            leverage: (int) ($over['leverage'] ?? 2),
            strategy: 'martingale',
            mode: 'paper',
        );
    };

    $defaults = [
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
    ];

    $b = $makeBundle(array_merge($defaults, [
        'trading_mode' => 'disabled',
        'trading_enabled' => false,
        'mode' => 'disabled',
    ]));
    $r = $b['orders']->submit($sampleOrder());
    tb_assert($r->status === \TradingBot\Trading\Order::STATUS_REJECTED, 'disabled mode never executes orders');
    tb_assert($b['spy']->createOrderCalls === 0, 'disabled mode never calls createOrder');

    $b = $makeBundle(array_merge($defaults, [
        'trading_mode' => 'paper',
        'trading_enabled' => false,
        'mode' => 'paper',
    ]));
    $r = $b['orders']->submit($sampleOrder(['metadata' => ['mark_price' => 100.0]]));
    tb_assert(in_array($r->status, ['FILLED', 'PARTIAL', 'NEW'], true), 'paper mode executes via paper executor');
    tb_assert($b['spy']->createOrderCalls === 0, 'paper mode never calls live createOrder');
    tb_assert($b['spy']->cancelOrderCalls === 0, 'paper mode never calls live cancelOrder');

    $b = $makeBundle(array_merge($defaults, [
        'trading_mode' => 'live',
        'trading_enabled' => false,
        'mode' => 'live',
        'live_enabled' => true,
    ]));
    tb_assert($b['resolver']->canExecuteLiveOrders() === false, 'live mode requires TRADING_ENABLED=true');
    $opened = $b['liveWrapped']->open('BTCUSDT', 'LONG', new TradePlan('LONG', 100, 90, 120, 2, 2, 10, 5, 0.1, 10), true);
    tb_assert($opened === null, 'LiveExecutor open blocked without TRADING_ENABLED');
    tb_assert($b['spy']->createOrderCalls === 0, 'no live createOrder without enablement');

    $b = $makeBundle(array_merge($defaults, [
        'trading_mode' => 'paper',
        'max_total_exposure' => 0.10,
    ]));
    $block = $b['risk']->validateOrder(
        $sampleOrder(['quantity' => 100, 'requestedPrice' => 100, 'price' => 100]),
        new \TradingBot\Trading\Portfolio(10000, 10000, 10000, 10000)
    );
    tb_assert($block !== null && $block['reason'] === 'max_total_exposure', 'risk rejects oversized orders');

    $block = $b['risk']->validateOrder(
        $sampleOrder(),
        new \TradingBot\Trading\Portfolio(9800, 9800, 10000, 10000)
    );
    $b2 = $makeBundle(array_merge($defaults, ['max_daily_loss' => 0.015, 'max_drawdown' => 1.0]));
    $block = $b2['risk']->validateOrder(
        $sampleOrder(),
        new \TradingBot\Trading\Portfolio(9800, 9800, 10000, 10000)
    );
    tb_assert($block !== null && $block['reason'] === 'max_daily_loss', 'max daily loss stops new trades');

    $b3 = $makeBundle(array_merge($defaults, ['max_daily_loss' => 1.0, 'max_drawdown' => 0.05]));
    $block = $b3['risk']->validateOrder(
        $sampleOrder(),
        new \TradingBot\Trading\Portfolio(9400, 9400, 10000, 9400)
    );
    tb_assert($block !== null && $block['reason'] === 'max_drawdown', 'max drawdown stops new trades');

    $cfg = new Config(['trading' => $defaults]);
    $ledger = new \TradingBot\Repository\InMemoryPaperLedgerRepository(10000.0);
    $portfolioSvc = new \TradingBot\Trading\Paper\PaperPortfolioService($ledger, $cfg);
    $sim = new \TradingBot\Trading\Paper\PaperFillSimulator($cfg);
    $ord = $sampleOrder(['quantity' => 1.0, 'requestedPrice' => 100.0, 'price' => 100.0, 'leverage' => 2]);
    $simResult = $sim->simulate($ord, 100.0);
    tb_assert($simResult !== null, 'paper fill simulator returns fill');
    $fill = $simResult['fills'][0];
    tb_assert($fill->fee < 0, 'fees are negative (cost)');
    tb_assert($fill->slippage > 0, 'slippage is included');
    $cashBefore = $portfolioSvc->current()->cash;
    $portfolioSvc->applyFill($simResult['order'], $fill);
    tb_assert($portfolioSvc->current()->cash < $cashBefore, 'paper balance updates correctly');

    $trade = $portfolioSvc->recordClosedTrade(
        'martingale',
        'BTCUSDT',
        'LONG',
        1.0,
        100.0,
        100.02,
        abs($fill->fee),
        $fill->slippage,
        -0.5,
        10.0
    );
    $expectedNet = 10.0 - abs($fill->fee) - $fill->slippage - 0.5;
    tb_assert(abs($trade->netPnl - $expectedNet) < 1e-9, 'fees+slippage+funding included in PnL');
    tb_assert(count($ledger->trades()) === 1, 'trade audit recorded');

    $eqBefore = $portfolioSvc->current()->equity;
    $portfolioSvc->applyFunding(-1.0, 'BTCUSDT', null, 'martingale', 0.0001, 100.0, 1.0);
    tb_assert(abs($portfolioSvc->current()->equity - ($eqBefore - 1.0)) < 1e-9, 'funding included in equity');

    $b = $makeBundle($defaults);
    $exec = $b['orders']->submit($sampleOrder([
        'quantity' => 0.01,
        'requestedPrice' => 50000,
        'price' => 50000,
        'metadata' => ['mark_price' => 50000],
    ]));
    tb_assert($exec->status === 'FILLED', 'positions/exposure update via filled paper order');
    tb_assert($b['portfolio']->current()->totalExposure > 0, 'positions update correctly (exposure)');

    $mode = \TradingBot\Trading\TradingMode::fromEnv(null);
    tb_assert($mode === \TradingBot\Trading\TradingMode::Paper, 'default TRADING_MODE is paper');

    @unlink($locksDir . DIRECTORY_SEPARATOR . 'emergency_stop');
    @rmdir($locksDir);
}

// Cursor Model Probe: live sample â†’ models â†’ estimates, zero positions opened.
$probeLogRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-cursor-probe-' . uniqid('', true);
mkdir($probeLogRoot, 0777, true);
$probeCfg = tb_config([
    'market' => [
        'symbols' => ['BTCUSDT', 'ETHUSDT'],
        'timeframes' => ['1m', '5m', '15m', '1h'],
        'default_timeframe' => '5m',
    ],
    'cursor_position_check' => [
        'enabled' => true,
        'paper_enabled' => true,
        'models' => [
            'grok' => ['id' => 'grok-test', 'enabled' => true, 'live_enabled' => true, 'paper_enabled' => true],
            'opus' => ['id' => 'opus-test', 'enabled' => true, 'live_enabled' => true, 'paper_enabled' => true],
            'gpt56-sol' => ['id' => 'gpt56-test', 'enabled' => false, 'live_enabled' => false, 'paper_enabled' => false],
            'sonnet4' => ['id' => 'sonnet-test', 'enabled' => false, 'live_enabled' => false, 'paper_enabled' => false],
        ],
    ],
    'trading' => ['paper_enabled' => true, 'live_enabled' => false, 'mode' => 'paper', 'position_size' => 100],
]);
$probeClient = new class implements CursorAgentsClientInterface {
    public int $creates = 0;
    /** @var array<string, array{status: string, result: string}> */
    private array $runs = [];

    public function enabled(): bool
    {
        return true;
    }

    public function createAgent(
        string $modelId,
        string $name,
        string $promptText,
        string $modelLabel = '',
        ?string $logKey = null
    ): array {
        unset($promptText, $logKey, $name);
        $this->creates++;
        $label = $modelLabel !== '' ? $modelLabel : $modelId;
        $agentId = 'probe-agent-' . $label;
        $runId = 'probe-run-' . $label;
        $this->runs[$agentId . '|' . $runId] = ['status' => 'RUNNING', 'result' => ''];

        return ['agent_id' => $agentId, 'run_id' => $runId, 'status' => 'CREATING', 'raw' => []];
    }

    public function getRun(string $agentId, string $runId, string $modelLabel = '', ?string $logKey = null): array
    {
        unset($modelLabel, $logKey);
        $key = $agentId . '|' . $runId;
        $row = $this->runs[$key] ?? ['status' => 'ERROR', 'result' => ''];

        return [
            'status' => $row['status'],
            'result' => $row['result'],
            'duration_ms' => 12,
            'raw' => [],
        ];
    }

    public function listModels(?string $logKey = null): array
    {
        unset($logKey);

        return [
            ['id' => 'grok-test', 'display_name' => 'Grok Test', 'aliases' => []],
            ['id' => 'opus-test', 'display_name' => 'Opus Test', 'aliases' => ['opus-alias']],
        ];
    }

    public function finishAll(string $decision = 'APPROVE'): void
    {
        foreach ($this->runs as $key => $row) {
            $this->runs[$key] = [
                'status' => 'FINISHED',
                'result' => json_encode([
                    'decision' => $decision,
                    'side' => 'LONG',
                    'entry' => 101.5,
                    'sl' => 95.0,
                    'tp' => 110.0,
                    'confidence' => 77,
                    'rationale' => 'probe-ok',
                ], JSON_UNESCAPED_SLASHES) ?: '',
            ];
        }
    }
};
$probeMarket = new class($up) implements MarketDataProvider {
    /** @param list<Candle> $candles */
    public function __construct(private readonly array $candles)
    {
    }

    public function getTicker(string $symbol): Ticker
    {
        return new Ticker($symbol, 100.0, 1.0);
    }

    public function getTickers(array $symbols): array
    {
        $out = [];
        foreach ($symbols as $symbol) {
            $out[(string) $symbol] = $this->getTicker((string) $symbol);
        }

        return $out;
    }

    public function getCandles(string $symbol, string $timeframe, int $limit, ?int $startTimeMs = null): array
    {
        unset($symbol, $timeframe, $startTimeMs);

        return array_slice($this->candles, -$limit);
    }

    public function getOrderBook(string $symbol, int $limit = 50): OrderBook
    {
        unset($limit);

        return new OrderBook($symbol, [['price' => 99.0, 'size' => 1.0]], [['price' => 101.0, 'size' => 1.0]]);
    }
};
$probeChecker = new CursorPositionChecker(
    $probeCfg,
    $aiLog,
    $probeClient,
    new InMemoryCursorPositionCheckRepository(),
    new CursorPositionCheckLogger($probeLogRoot, 'logs/cursor-position-check')
);
$probePosRepo = new InMemoryPositionRepository();
$probeService = new CursorModelProbe(
    $probeCfg,
    $aiLog,
    $probeMarket,
    $probeChecker,
    $probeClient,
    $probeLogRoot
);
$probePaper = (new TradingProfileResolver($probeCfg))->paper();
$probeMeta = $probeService->meta($probePaper);
tb_assert($probeMeta['client_enabled'] === true, 'Cursor probe meta reports client enabled');
tb_assert($probeMeta['models'] === ['grok', 'opus'], 'Cursor probe meta lists paper-enabled models only');
$probeStart = $probeService->start('BTCUSDT', '5m', $probePaper);
tb_assert($probeClient->creates === 0, 'Cursor probe start does not block on agent create');
tb_assert(($probeStart['probe_id'] ?? '') !== '', 'Cursor probe returns probe_id');
tb_assert(($probeStart['signal']['symbol'] ?? '') === 'BTCUSDT', 'Cursor probe signal uses requested symbol');
tb_assert(!in_array(($probeStart['signal']['side'] ?? null), ['LONG', 'SHORT'], true), 'Cursor probe does not pre-select side');
tb_assert(isset($probeStart['signal']['last_price']), 'Cursor probe includes last_price');
tb_assert(($probeStart['signal']['experiment_key'] ?? '') === 'dashboard:cursor_probe', 'Cursor probe uses probe experiment key');
tb_assert(($probeStart['models']['grok']['status'] ?? '') === 'PENDING_CREATE', 'Cursor probe queues grok for later create');
tb_assert(($probeStart['ready'] ?? true) === false, 'Cursor probe not ready before models finish');
tb_assert($probePosRepo->countOpen() === 0, 'Cursor probe start opens zero positions');
$probePollCreate1 = $probeService->poll((string) $probeStart['probe_id']);
tb_assert($probeClient->creates === 1, 'Cursor probe poll creates one agent at a time');
$probePollCreate2 = $probeService->poll((string) $probeStart['probe_id']);
tb_assert($probeClient->creates === 1, 'Cursor probe does not create second model while first is in flight');
tb_assert(($probePollCreate2['models']['opus']['status'] ?? '') === 'PENDING_CREATE', 'Second model stays PENDING_CREATE during single-flight');
$probeClient->finishAll('APPROVE');
$probePollAfterFirst = $probeService->poll((string) $probeStart['probe_id']);
tb_assert(($probePollAfterFirst['models']['grok']['decision'] ?? '') === 'APPROVE', 'First model resolves before second create');
tb_assert($probeClient->creates === 2, 'Cursor probe creates next model only after prior finishes');
$probeClient->finishAll('APPROVE');
$probePoll = $probeService->poll((string) $probeStart['probe_id']);
tb_assert(($probePoll['ready'] ?? false) === true, 'Cursor probe ready after models finish');
tb_assert(($probePoll['models']['grok']['decision'] ?? '') === 'APPROVE', 'Cursor probe grok estimate parsed');
tb_assert(($probePoll['models']['opus']['decision'] ?? '') === 'APPROVE', 'Cursor probe opus estimate parsed');
tb_assert(($probePoll['models']['grok']['rationale'] ?? '') === 'probe-ok', 'Cursor probe rationale surfaced');
tb_assert($probePosRepo->countOpen() === 0, 'Cursor probe poll opens zero positions');
tb_assert(
    is_file($probeLogRoot . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'cursor-probe' . DIRECTORY_SEPARATOR . $probeStart['probe_id'] . '.json'),
    'Cursor probe state file written'
);
unset($probePollCreate1, $probePollCreate2, $probePollAfterFirst);

// Retryable create timeout stays PENDING_CREATE with cooldown (attempts not burned on every poll).
$retryClient = new class implements CursorAgentsClientInterface {
    public int $creates = 0;

    public function enabled(): bool
    {
        return true;
    }

    public function createAgent(
        string $modelId,
        string $name,
        string $promptText,
        string $modelLabel = '',
        ?string $logKey = null
    ): array {
        unset($modelId, $name, $promptText, $modelLabel, $logKey);
        $this->creates++;
        throw new RuntimeException(
            'HTTP 504: Upstream timed out (retryable)',
            504
        );
    }

    public function getRun(
        string $agentId,
        string $runId,
        string $modelLabel = '',
        ?string $logKey = null
    ): array {
        unset($agentId, $runId, $modelLabel, $logKey);
        throw new RuntimeException('should not poll');
    }

    public function listModels(?string $logKey = null): array
    {
        unset($logKey);

        return [];
    }
};
$retryLogRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-cursor-retry-' . uniqid('', true);
mkdir($retryLogRoot, 0777, true);
$retryChecker = new CursorPositionChecker(
    $probeCfg,
    $aiLog,
    $retryClient,
    new InMemoryCursorPositionCheckRepository(),
    new CursorPositionCheckLogger($retryLogRoot, 'logs/cursor-position-check')
);
$retryProbe = new CursorModelProbe(
    $probeCfg,
    $aiLog,
    $probeMarket,
    $retryChecker,
    $retryClient,
    $retryLogRoot
);
$retryStart = $retryProbe->start('BTCUSDT', '5m', $probePaper);
$retryId = (string) $retryStart['probe_id'];
$retryPoll1 = $retryProbe->poll($retryId);
tb_assert(($retryPoll1['models']['grok']['status'] ?? '') === 'PENDING_CREATE', 'Timeout keeps PENDING_CREATE on attempt 1');
tb_assert(($retryPoll1['models']['grok']['create_attempts'] ?? 0) === 1, 'Create attempt counted');
tb_assert(($retryPoll1['models']['grok']['next_create_at'] ?? null) !== null, 'Timeout sets next_create_at cooldown');
$retryPoll2 = $retryProbe->poll($retryId);
tb_assert(($retryPoll2['models']['grok']['create_attempts'] ?? 0) === 1, 'Cooldown poll does not burn another attempt');
tb_assert($retryClient->creates === 1, 'Create not retried before next_create_at');
tb_assert(($retryPoll2['ready'] ?? true) === false, 'Backoff waiting is not ready');

// Force cooldown elapsed by rewriting probe state next_create_at into the past.
$retryStatePath = $retryLogRoot . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'cursor-probe' . DIRECTORY_SEPARATOR . $retryId . '.json';
$retryState = json_decode((string) file_get_contents($retryStatePath), true);
tb_assert(is_array($retryState), 'Retry probe state readable');
$retryState['models']['grok']['next_create_at'] = '2000-01-01 00:00:00';
file_put_contents($retryStatePath, json_encode($retryState, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$retryPoll3 = $retryProbe->poll($retryId);
tb_assert(($retryPoll3['models']['grok']['create_attempts'] ?? 0) === 2, 'Create retries after cooldown');
tb_assert($retryClient->creates === 2, 'Second create after cooldown elapsed');
tb_assert(CursorAgentsClient::isRetryableError(new RuntimeException('timed out', 28)), 'isRetryableError detects timeout');
tb_assert(
    CursorAgentsClient::isConcurrencyLimitError(
        new RuntimeException('HTTP 400: Upgrade to Ultra to run more Cloud Agents simultaneously', 400)
    ),
    'isConcurrencyLimitError detects Ultra plan limit'
);
tb_assert(
    CursorAgentsClient::isRetryableError(
        new RuntimeException('HTTP 400: Upgrade to Ultra to run more Cloud Agents simultaneously', 400)
    ),
    'Ultra concurrency 400 is retryable'
);
tb_assert(CursorAgentsClient::createBackoffSeconds(1) === 30, 'Backoff schedule starts at 30s');
tb_assert(CursorAgentsClient::createBackoffSeconds(2) === 60, 'Backoff schedule step 2 is 60s');
tb_assert(CursorAgentsClient::createBackoffSeconds(3) === 120, 'Backoff schedule step 3 is 120s');

// Concurrency 400 â†’ stays PENDING_CREATE with future next_create_at (not immediate CREATE_FAILED).
$ultraClient = new class implements CursorAgentsClientInterface {
    public int $creates = 0;

    public function enabled(): bool
    {
        return true;
    }

    public function createAgent(
        string $modelId,
        string $name,
        string $promptText,
        string $modelLabel = '',
        ?string $logKey = null
    ): array {
        unset($modelId, $name, $promptText, $modelLabel, $logKey);
        $this->creates++;
        throw new RuntimeException(
            'HTTP 400: Upgrade to Ultra to run more Cloud Agents simultaneously',
            400
        );
    }

    public function getRun(
        string $agentId,
        string $runId,
        string $modelLabel = '',
        ?string $logKey = null
    ): array {
        unset($agentId, $runId, $modelLabel, $logKey);
        throw new RuntimeException('should not poll');
    }

    public function listModels(?string $logKey = null): array
    {
        unset($logKey);

        return [];
    }
};
$ultraLogRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-cursor-ultra-' . uniqid('', true);
mkdir($ultraLogRoot, 0777, true);
$ultraChecker = new CursorPositionChecker(
    $probeCfg,
    $aiLog,
    $ultraClient,
    new InMemoryCursorPositionCheckRepository(),
    new CursorPositionCheckLogger($ultraLogRoot, 'logs/cursor-position-check')
);
$ultraProbe = new CursorModelProbe(
    $probeCfg,
    $aiLog,
    $probeMarket,
    $ultraChecker,
    $ultraClient,
    $ultraLogRoot
);
$ultraStart = $ultraProbe->start('BTCUSDT', '5m', $probePaper);
$ultraId = (string) $ultraStart['probe_id'];
$ultraPoll = $ultraProbe->poll($ultraId);
tb_assert(($ultraPoll['models']['grok']['status'] ?? '') === 'PENDING_CREATE', 'Ultra 400 keeps PENDING_CREATE');
tb_assert(($ultraPoll['models']['grok']['next_create_at'] ?? null) !== null, 'Ultra 400 sets next_create_at');
tb_assert(($ultraPoll['models']['grok']['status'] ?? '') !== 'CREATE_FAILED', 'Ultra 400 is not immediate CREATE_FAILED');
tb_assert(($ultraPoll['ready'] ?? true) === false, 'Ultra backoff is not ready');

tb_assert(CursorModelSelection::isDirectCloudId('grok-4.6'), 'Direct cloud id recognized');
tb_assert(!CursorModelSelection::isDirectCloudId('cursor-grok-4.6-high-fast'), 'IDE slug is not direct cloud id');
tb_assert(CursorModelCatalog::isAutoDefaultId('default'), 'default id is auto/default sentinel');
tb_assert(CursorModelCatalog::isAutoDefaultId('auto'), 'auto id is auto/default sentinel');
tb_assert(CursorModelCatalog::slugForLabel('auto') === 'cursor_auto', 'auto label maps to cursor_auto slug');
tb_assert(PerformanceReportRepository::normalizeStrategy('cursor_auto') === 'cursor_auto', 'normalizeStrategy accepts cursor_auto');

$autoProbeCfg = tb_config([
    'cursor_position_check' => [
        'enabled' => true,
        'paper_enabled' => true,
        'models' => [
            'auto' => ['id' => 'default', 'enabled' => true, 'live_enabled' => false, 'paper_enabled' => true],
            'grok' => ['id' => 'grok-test', 'enabled' => true, 'live_enabled' => true, 'paper_enabled' => true],
            'opus' => ['id' => 'opus-test', 'enabled' => false, 'live_enabled' => false, 'paper_enabled' => false],
            'gpt56-sol' => ['id' => 'gpt56-test', 'enabled' => false, 'live_enabled' => false, 'paper_enabled' => false],
            'sonnet4' => ['id' => 'sonnet-test', 'enabled' => false, 'live_enabled' => false, 'paper_enabled' => false],
        ],
    ],
    'market' => [
        'symbols' => ['BTCUSDT'],
        'timeframes' => ['5m'],
        'default_timeframe' => '5m',
    ],
    'trading' => ['paper_enabled' => true, 'live_enabled' => false, 'mode' => 'paper', 'position_size' => 100],
]);
$autoCreateBodies = [];
$autoClient = new class($autoCreateBodies) implements CursorAgentsClientInterface {
    /** @param list<array<string, mixed>> $bodies */
    public function __construct(private array &$bodies)
    {
    }

    public function enabled(): bool
    {
        return true;
    }

    public function createAgent(
        string $modelId,
        string $name,
        string $promptText,
        string $modelLabel = '',
        ?string $logKey = null
    ): array {
        unset($name, $promptText, $logKey);
        // Real client omits model for auto; this fake records the intended selection.
        $this->bodies[] = [
            'model_id' => $modelId,
            'model_label' => $modelLabel,
            'omit_model' => CursorModelCatalog::isAutoDefaultId($modelId) || strtolower($modelLabel) === 'auto',
        ];

        return [
            'agent_id' => 'auto-agent-' . count($this->bodies),
            'run_id' => 'auto-run-' . count($this->bodies),
            'status' => 'CREATING',
            'raw' => [],
        ];
    }

    public function getRun(
        string $agentId,
        string $runId,
        string $modelLabel = '',
        ?string $logKey = null
    ): array {
        unset($agentId, $runId, $modelLabel, $logKey);

        return [
            'status' => 'FINISHED',
            'result' => json_encode([
                'decision' => 'WAIT',
                'side' => 'WAIT',
                'entry' => null,
                'sl' => null,
                'tp' => null,
                'confidence' => 40,
                'rationale' => 'auto-default',
            ], JSON_UNESCAPED_SLASHES) ?: '',
            'duration_ms' => 5,
            'raw' => [],
        ];
    }

    public function listModels(?string $logKey = null): array
    {
        unset($logKey);

        return [];
    }
};
$autoLogRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-cursor-auto-' . uniqid('', true);
mkdir($autoLogRoot, 0777, true);
$autoChecker = new CursorPositionChecker(
    $autoProbeCfg,
    $aiLog,
    $autoClient,
    new InMemoryCursorPositionCheckRepository(),
    new CursorPositionCheckLogger($autoLogRoot, 'logs/cursor-position-check')
);
$autoProbe = new CursorModelProbe(
    $autoProbeCfg,
    $aiLog,
    $probeMarket,
    $autoChecker,
    $autoClient,
    $autoLogRoot
);
$autoMeta = $autoProbe->meta($probePaper);
tb_assert($autoMeta['models'] === ['auto', 'grok'], 'Probe meta lists auto before explicit models');
$autoStart = $autoProbe->start('BTCUSDT', '5m', $probePaper);
tb_assert(isset($autoStart['models']['auto']), 'Probe queues auto/default model');
$autoProbe->poll((string) $autoStart['probe_id']);
tb_assert(($autoCreateBodies[0]['omit_model'] ?? false) === true, 'Auto create omits explicit model id');
tb_assert(($autoCreateBodies[0]['model_label'] ?? '') === 'auto', 'First create is auto label');

// Nested Cursor API error bodies must not stringify to "Array".
$nestedErr = CursorAgentsClient::formatApiErrorMessage(
    ['error' => ['message' => 'model_not_found', 'code' => 'invalid_model']],
    '{"error":{"message":"model_not_found","code":"invalid_model"}}'
);
tb_assert(
    str_contains($nestedErr, 'model_not_found') && !str_contains($nestedErr, 'Array'),
    'formatApiErrorMessage extracts nested error.message'
);
$nestedOnly = CursorAgentsClient::formatApiErrorMessage(
    ['error' => ['type' => 'invalid_request', 'detail' => 'bad model id']],
    ''
);
tb_assert(
    str_contains($nestedOnly, 'invalid_request') && !str_contains(strtolower($nestedOnly), 'array'),
    'formatApiErrorMessage json-encodes nested error without Array cast'
);
$stringErr = CursorAgentsClient::formatApiErrorMessage(['error' => 'plain failure'], '');
tb_assert($stringErr === 'plain failure', 'formatApiErrorMessage keeps string error');
$msgErr = CursorAgentsClient::formatApiErrorMessage(['message' => 'top-level message'], '');
tb_assert($msgErr === 'top-level message', 'formatApiErrorMessage uses top-level message');

$promptText = $probeChecker->buildPrompt([
    'symbol' => 'ETHUSDT',
    'side' => 'LONG',
    'entry' => 2500,
    'stop_loss' => 2450,
    'take_profit' => 2600,
]);
tb_assert(str_contains($promptText, 'ONLY one JSON object'), 'buildPrompt requires JSON-only reply');
tb_assert(str_contains($promptText, 'APPROVE|REJECT|WAIT'), 'buildPrompt lists decision enums');
tb_assert(str_contains($promptText, 'Do not open trades'), 'buildPrompt forbids opening trades');
tb_assert(str_contains($promptText, 'ETHUSDT'), 'buildPrompt includes signal snapshot');
tb_assert(str_contains($promptText, 'correct side'), 'buildPrompt allows correcting side');

$indepPrompt = $probeChecker->buildIndependentAnalysisPrompt([
    'symbol' => 'ETHUSDT',
    'last_price' => 2569.98,
    'timeframe' => '15m',
]);
tb_assert(str_contains($indepPrompt, 'No side was pre-selected'), 'Independent prompt has no forced side');
tb_assert(str_contains($indepPrompt, 'LONG|SHORT|WAIT'), 'Independent prompt allows WAIT side');
tb_assert(str_contains($indepPrompt, '2569.98'), 'Independent prompt includes last price');

$normalizedModels = CursorAgentsClient::normalizeModelsResponse([
    'items' => [
        ['id' => 'claude-4-sonnet-thinking', 'displayName' => 'Claude 4 Sonnet Thinking', 'aliases' => ['claude-4-sonnet']],
        ['id' => 'gpt-5.6-sol', 'displayName' => 'GPT 5.6 Sol'],
    ],
]);
tb_assert(count($normalizedModels) === 2, 'normalizeModelsResponse parses v1 items');
tb_assert($normalizedModels[0]['id'] === 'claude-4-sonnet-thinking', 'normalizeModelsResponse keeps model id');
tb_assert(in_array('claude-4-sonnet', $normalizedModels[0]['aliases'], true), 'normalizeModelsResponse keeps aliases');
$legacyModels = CursorAgentsClient::normalizeModelsResponse([
    'models' => ['a-model', 'b-model'],
]);
tb_assert(count($legacyModels) === 2 && $legacyModels[0]['id'] === 'a-model', 'normalizeModelsResponse parses legacy models list');
tb_assert(($normalizedModels[0]['parameters'] ?? []) === [] && ($normalizedModels[0]['variants'] ?? []) === [], 'normalizeModelsResponse includes empty parameter/variant lists');

$catalogModels = CursorAgentsClient::normalizeModelsResponse([
    'items' => [[
        'id' => 'grok-4.6',
        'displayName' => 'Cursor Grok 4.6',
        'parameters' => [
            ['id' => 'effort', 'values' => [['value' => 'high'], ['value' => 'medium']]],
            ['id' => 'fast', 'values' => [['value' => 'true'], ['value' => 'false']]],
        ],
        'variants' => [[
            'displayName' => 'Cursor Grok 4.6',
            'isDefault' => true,
            'params' => [
                ['id' => 'effort', 'value' => 'high'],
                ['id' => 'fast', 'value' => 'true'],
            ],
        ]],
    ]],
]);
tb_assert($catalogModels[0]['parameters'][0]['id'] === 'effort', 'normalizeModelsResponse keeps parameter ids');
tb_assert($catalogModels[0]['variants'][0]['is_default'] === true, 'normalizeModelsResponse keeps default variant');

$grokResolved = CursorModelSelection::resolve('cursor-grok-4.6-high-fast', $catalogModels);
tb_assert($grokResolved['id'] === 'grok-4.6', 'resolve maps IDE grok slug to catalog id grok-4.6');
tb_assert(
    ($grokResolved['params'][0]['id'] ?? '') === 'effort'
        && ($grokResolved['params'][0]['value'] ?? '') === 'high'
        && ($grokResolved['params'][1]['id'] ?? '') === 'fast'
        && ($grokResolved['params'][1]['value'] ?? '') === 'true',
    'resolve maps grok high-fast params from catalog variant'
);
tb_assert(CursorModelSelection::isAvailable('cursor-grok-4.6-high-fast', $catalogModels), 'grok composite slug is available via catalog variant');

$opusHeuristic = CursorModelSelection::resolve('claude-opus-5-thinking-high', []);
tb_assert($opusHeuristic['id'] === 'claude-opus-5', 'heuristic maps opus slug to claude-opus-5');
tb_assert(
    ($opusHeuristic['params'][0]['id'] ?? '') === 'thinking'
        && ($opusHeuristic['params'][0]['value'] ?? '') === 'true'
        && ($opusHeuristic['params'][1]['id'] ?? '') === 'effort'
        && ($opusHeuristic['params'][1]['value'] ?? '') === 'high',
    'heuristic maps opus thinking + high effort params'
);

$sonnetHeuristic = CursorModelSelection::resolve('claude-4-sonnet', []);
tb_assert($sonnetHeuristic['id'] === 'claude-sonnet-4', 'heuristic maps sonnet slug to claude-sonnet-4');

$gptResolved = CursorModelSelection::resolve('gpt-5.6-sol', []);
tb_assert($gptResolved['id'] === 'gpt-5.6-sol' && $gptResolved['params'] === [], 'gpt-5.6-sol stays a base id');

$sonnetCatalog = [[
    'id' => 'claude-sonnet-4',
    'display_name' => 'Claude Sonnet 4',
    'aliases' => ['sonnet', 'sonnet-4'],
    'parameters' => [
        ['id' => 'thinking', 'values' => ['false', 'true']],
        ['id' => 'context', 'values' => ['200k']],
    ],
    'variants' => [
        ['display_name' => 'Claude Sonnet 4', 'is_default' => true, 'params' => [
            ['id' => 'thinking', 'value' => 'false'],
            ['id' => 'context', 'value' => '200k'],
        ]],
        ['display_name' => 'Claude Sonnet 4', 'is_default' => false, 'params' => [
            ['id' => 'thinking', 'value' => 'true'],
            ['id' => 'context', 'value' => '200k'],
        ]],
    ],
]];
$sonnetFromCatalog = CursorModelSelection::resolve('claude-4-sonnet', $sonnetCatalog);
tb_assert($sonnetFromCatalog['id'] === 'claude-sonnet-4', 'catalog token match maps claude-4-sonnet to claude-sonnet-4');

$opusCatalog = [[
    'id' => 'claude-opus-5',
    'display_name' => 'Claude Opus 5',
    'aliases' => ['opus', 'opus-5'],
    'parameters' => [
        ['id' => 'thinking', 'values' => ['false', 'true']],
        ['id' => 'effort', 'values' => ['low', 'medium', 'high']],
        ['id' => 'fast', 'values' => ['false', 'true']],
    ],
    'variants' => [[
        'display_name' => 'Claude Opus 5',
        'is_default' => true,
        'params' => [
            ['id' => 'thinking', 'value' => 'true'],
            ['id' => 'effort', 'value' => 'high'],
            ['id' => 'fast', 'value' => 'false'],
        ],
    ]],
]];
$opusFromCatalog = CursorModelSelection::resolve('claude-opus-5-thinking-high', $opusCatalog);
tb_assert($opusFromCatalog['id'] === 'claude-opus-5', 'catalog maps opus thinking-high to claude-opus-5');
tb_assert(($opusFromCatalog['params'][0]['id'] ?? '') === 'thinking', 'opus catalog variant keeps thinking param');

$apiModels = $probeService->listApiModels($probePaper);
tb_assert(count($apiModels['models']) === 2, 'listApiModels returns API models');
tb_assert(($apiModels['configured_status']['grok']['available'] ?? false) === true, 'listApiModels marks configured grok available');
tb_assert(($apiModels['configured_status']['opus']['available'] ?? false) === true, 'listApiModels marks configured opus available');

tb_assert(method_exists(\TradingBot\Scan\PositionMonitor::class, 'transportMode'), 'PositionMonitor defines transportMode');
$monitorRef = new ReflectionClass(\TradingBot\Scan\PositionMonitor::class);
$monitor = $monitorRef->newInstanceWithoutConstructor();
$transportMode = $monitorRef->getMethod('transportMode');
$transportMode->setAccessible(true);
$liveWsProfile = new \TradingBot\Trading\TradingProfile(
    'live',
    true,
    ['BTCUSDT'],
    10,
    10,
    75,
    2.5,
    1.4,
    100.0,
    'fixed_margin',
    0.0,
    0.0,
    38.0,
    1000.0,
    true,
    false,
    [],
    false,
    0.0,
    0.0,
    false,
    0.0,
    false,
    false,
    1.0,
    true,
    3,
    55,
    true,
    57
);
tb_assert($transportMode->invoke($monitor, $liveWsProfile) === 'ws', 'enabled WS profile uses ws transport');
$paperPollProfile = new \TradingBot\Trading\TradingProfile(
    'paper',
    true,
    ['BTCUSDT'],
    10,
    10,
    75,
    2.5,
    1.4,
    100.0,
    'fixed_margin',
    0.0,
    0.0,
    1000.0,
    1000.0,
    true,
    false,
    [],
    false,
    0.0,
    0.0,
    false,
    0.0,
    false,
    false,
    1.0,
    true,
    3,
    55,
    false,
    57
);
tb_assert($transportMode->invoke($monitor, $paperPollProfile) === 'poll', 'poll-only profile uses poll transport');
$disabledProfile = new \TradingBot\Trading\TradingProfile(
    'live',
    false,
    ['BTCUSDT'],
    10,
    10,
    75,
    2.5,
    1.4,
    100.0,
    'fixed_margin',
    0.0,
    0.0,
    38.0,
    1000.0,
    true,
    false,
    []
);
tb_assert($transportMode->invoke($monitor, $disabledProfile) === 'off', 'disabled profile transport is off');
$followBudget = $monitorRef->getMethod('followBudgetSeconds');
$followBudget->setAccessible(true);
tb_assert($followBudget->invoke($monitor, $liveWsProfile, $paperPollProfile) === 57, 'follow budget uses WS seconds without fatal');

$appVersion = \TradingBot\Support\AppVersion::current(dirname(__DIR__));
tb_assert(preg_match('/^\d+\.\d+\.\d+$/', $appVersion['version']) === 1, 'VERSION file exposes dotted app version');

$parser = new \TradingBot\Telegram\TelegramSignalParser();
$parsedLong = $parser->parse("BTCUSDT LONG\nEntry: 95000\nTP1: 96500\nSL: 94000");
tb_assert(is_array($parsedLong) && $parsedLong['symbol'] === 'BTCUSDT' && $parsedLong['side'] === 'LONG', 'signal parser reads BTC long');
tb_assert(($parsedLong['entry'] ?? null) === 95000.0 && ($parsedLong['take_profit'] ?? null) === 96500.0 && ($parsedLong['stop_loss'] ?? null) === 94000.0, 'signal parser reads entry/tp/sl');
$parsedShort = $parser->parse('#ETH SHORT Entry 3500 TP 3400 SL 3600');
tb_assert(is_array($parsedShort) && $parsedShort['symbol'] === 'ETHUSDT' && $parsedShort['side'] === 'SHORT', 'signal parser reads hashed short');
tb_assert($parser->parse('gm everyone') === null, 'signal parser ignores non-signal chatter');

tb_assert(method_exists(\TradingBot\Trading\PositionManager::class, 'holdsMirroredPaperUntilLiveClose'), 'PositionManager can hold mirrored paper until live close');
tb_assert(method_exists(\TradingBot\Strategies\Martingale\MartingaleCycleManager::class, 'holdsMirroredPaper'), 'cycle manager can hold mirrored paper cycles');
tb_assert(method_exists(\TradingBot\Trading\LiveExecutor::class, 'normalizeTradingStopQuantity'), 'LiveExecutor normalizes trading-stop quantity');
tb_assert((new \TradingBot\Http\DashboardSettingsAuth())->ttlSeconds() === 43200, 'settings token TTL is 12 hours');
$layout = \TradingBot\Notifications\TelegramEventLayout::render([
    'book' => 'LIVE',
    'event' => 'MARTINGALE BASE ORDER OPENED',
    'symbol' => 'XRPUSDT',
    'side' => 'LONG',
    'leverage' => 10,
    'entry' => 1.23,
]);
tb_assert(str_contains($layout, '[LIVE]') && str_contains($layout, 'XRPUSDT'), 'telegram layout includes book and symbol');
tb_assert(str_contains($layout, '⚡') && str_contains($layout, '🟢'), 'telegram layout includes book and event icons');
$dailyStatus = (new \TradingBot\Reports\DailyStatusFormatter())->render(
    '2026-12-22',
    ['closed_count' => 3, 'wins' => 2, 'losses' => 1, 'realized_usdt_sum' => 4.5, 'open_count' => 1, 'open_pnl_usdt' => 0.8, 'equity' => 56.3],
    ['closed_count' => 5, 'wins' => 3, 'losses' => 2, 'realized_usdt_sum' => -1.2, 'open_count' => 2, 'open_pnl_usdt' => -0.4, 'equity' => 998.4]
);
tb_assert(str_contains($dailyStatus, '[LIVE]') && str_contains($dailyStatus, '[PAPER]'), 'midnight status includes live and paper books');
tb_assert(str_contains($dailyStatus, '2026-12-22') && str_contains($dailyStatus, 'Realized:'), 'midnight status includes day and realized pnl');

$nyPaper = (new TradingProfileResolver(tb_config(['trading' => ['mode' => 'paper']])))->paper();
$nyLive = (new TradingProfileResolver(tb_config([
    'trading' => [
        'mode' => 'live',
        'live' => ['enabled' => true],
        'paper' => ['enabled' => true],
    ],
])))->live();
tb_assert($nyPaper->isStrategyEnabled('ny_session'), 'NY session is enabled on the paper book');
tb_assert(!$nyLive->isStrategyEnabled('ny_session'), 'NY session stays disabled on the live book');
tb_assert(\TradingBot\Backtest\BacktestRunner::ALLOWED_STRATEGIES === ['ny_session'], 'Backtest allow-list includes ny_session');

$nyShort = tb_ny_session_candles('short');
$nyLong = tb_ny_session_candles('long');
$nyFlat = tb_ny_session_candles('none');
$nyStrategy = new \TradingBot\Strategies\NySessionStrategy(['min_rr' => 4.0, 'swing_bars' => 2, 'stop_buffer_pct' => 0.02]);
$nyShortResult = $nyStrategy->analyze('BTCUSDT', '1m', $nyShort);
$nyLongResult = $nyStrategy->analyze('BTCUSDT', '1m', $nyLong);
$nyNoneResult = $nyStrategy->analyze('BTCUSDT', '1m', $nyFlat);
tb_assert($nyShortResult->direction === 'SHORT', 'NY session short fires after buy-side sweep, shift, and second low break');
tb_assert($nyShortResult->stopLoss > $nyShortResult->entry && $nyShortResult->takeProfit < $nyShortResult->entry, 'NY session short stop is above entry and target is the range low');
tb_assert(($nyShortResult->riskReward ?? 0) >= 4.0, 'NY session short meets minimum RR 4');
tb_assert($nyLongResult->direction === 'LONG', 'NY session long fires after sell-side sweep, shift, and second high break');
tb_assert($nyLongResult->stopLoss < $nyLongResult->entry && $nyLongResult->takeProfit > $nyLongResult->entry, 'NY session long stop is below entry and target is the range high');
tb_assert(($nyLongResult->riskReward ?? 0) >= 4.0, 'NY session long meets minimum RR 4');
tb_assert($nyNoneResult->direction === 'NONE', 'NY session stays flat when neither range side is touched');
tb_assert($nyStrategy->analyze('BTCUSDT', '15m', $nyShort)->direction === 'NONE', 'NY session ignores non-1m candles');

$nyGuardPositions = new InMemoryPositionRepository();
$nyGuardConfig = tb_config(['trading' => ['mode' => 'paper']]);
$nyGuardEngine = new SignalEngine(
    $nyGuardConfig,
    $nyGuardPositions,
    new RiskManager($nyGuardConfig, $nyGuardPositions, new PositionSizer()),
    new PaperTrader($nyGuardPositions),
    new LiveExecutor($nyGuardConfig, new UnsupportedExchange(), new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-ny-live-' . uniqid('', true), true)),
    new NullNotificationService(),
    new SignalFormatter(),
    new Logger(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tb-ny-engine-' . uniqid('', true), true),
    new \TradingBot\Signals\SignalPolicyResolver($nyGuardConfig)
);
$nySignal = new class implements StrategyInterface {
    public function slug(): string { return 'ny_session'; }
    public function version(): string { return '1.0.0'; }
    public function analyze(string $symbol, string $timeframe, array $candles): StrategyResult
    {
        $last = $candles[array_key_last($candles)];
        return new StrategyResult(StrategyResult::SHORT, 90, ['ny'], $last->close, $last->close + 2.0, $last->close - 12.0, 6.0);
    }
    public function generate(\TradingBot\Strategies\MarketContext $ctx): array { return []; }
};
$nyNoProfile = $nyGuardEngine->process('BTCUSDT', '1m', $nyShort, $nySignal, 2, 'ny_session');
tb_assert($nyNoProfile === null, 'NY session refuses execution without a paper profile');
$nyLiveProfile = (new TradingProfileResolver(tb_config([
    'trading' => ['mode' => 'live', 'live' => ['enabled' => true]],
])))->live();
$nyLiveOpen = $nyGuardEngine->process('BTCUSDT', '1m', $nyShort, $nySignal, 2, 'ny_session', null, $nyLiveProfile);
tb_assert($nyLiveOpen === null, 'NY session refuses a live profile');
tb_assert($nyGuardPositions->countOpen() === 0, 'NY session live refusal opens nothing');
$nyPaperOpen = $nyGuardEngine->process('BTCUSDT', '1m', $nyShort, $nySignal, 2, 'ny_session', null, $nyPaper);
tb_assert($nyPaperOpen instanceof Position, 'NY session opens on the paper book');
tb_assert($nyPaperOpen !== null && str_starts_with((string) $nyPaperOpen->experimentKey, 'sim:'), 'NY session paper fill uses a sim experiment key');

// Martingale DCA Strategy Test Suite
\TradingBot\Tests\Strategies\MartingaleStrategyTest::run('tb_assert');

echo PHP_EOL . "Passed: {$passed}" . PHP_EOL . "Failed: {$failed}" . PHP_EOL;

exit($failed === 0 ? 0 : 1);
