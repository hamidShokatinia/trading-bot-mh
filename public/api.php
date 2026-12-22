<?php

declare(strict_types=1);

$origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
$host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
$allowedOrigins = [
    'https://shokatinia.ir',
    'http://shokatinia.ir',
    'https://www.shokatinia.ir',
    'http://localhost:3000',
    'http://127.0.0.1:3000',
    'http://localhost:8000',
    'http://127.0.0.1:8000',
];
if ($host !== '') {
    $allowedOrigins[] = 'https://' . $host;
    $allowedOrigins[] = 'http://' . $host;
}
$extraOrigins = trim((string) (getenv('DASHBOARD_ALLOWED_ORIGINS') ?: ''));
if ($extraOrigins !== '') {
    foreach (explode(',', $extraOrigins) as $extra) {
        $extra = trim($extra);
        if ($extra !== '') {
            $allowedOrigins[] = $extra;
        }
    }
}
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Dashboard-Token, X-Settings-Token, X-Dashboard-Settings-Token, Authorization');
header('Content-Type: application/json; charset=utf-8');

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    $app = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    $config = $app->config();
    $handler = $app->services()->dashboardHandler();

    // Check authorization token if DASHBOARD_TOKEN is configured
    $expectedToken = trim((string) $config->get('dashboard.token', ''));
    if ($expectedToken !== '') {
        $providedToken = trim((string) (
            $_GET['token']
            ?? $_SERVER['HTTP_X_DASHBOARD_TOKEN']
            ?? $_SERVER['REDIRECT_HTTP_X_DASHBOARD_TOKEN']
            ?? ''
        ));
        if ($providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
            http_response_code(401);
            echo json_encode(['error' => 'unauthorized', 'message' => 'Valid dashboard token required.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    $endpoint = strtolower(trim((string) ($_GET['endpoint'] ?? $_GET['action'] ?? 'state')));
    $appVersion = \TradingBot\Support\AppVersion::current();

    switch ($endpoint) {
        case 'state':
            $payload = $handler->buildPayload();
            $payload['meta']['version'] = $appVersion['version'];
            $payload['meta']['build_date'] = $appVersion['build_date'];
            $payload['meta']['changelog_count'] = 19;
            echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            break;

        case 'ai_models':
            echo json_encode([
                'ok' => false,
                'message' => 'Cursor AI agents have been removed from the platform.',
                'position_check_live_enabled' => false,
                'position_check_paper_enabled' => false,
                'models' => [],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            break;

        case 'settings_meta':
            $_GET['action'] = 'meta';
            $app->services()->dashboardSettingsHandler()->handle();
            break;

        case 'settings_unlock':
            $_GET['action'] = 'unlock';
            $app->services()->dashboardSettingsHandler()->handle();
            break;

        case 'settings_save':
            $_GET['action'] = 'save';
            $app->services()->dashboardSettingsHandler()->handle();
            break;

        case 'signals_state':
        case 'signals_save_credentials':
        case 'signals_login_start':
        case 'signals_login_code':
        case 'signals_login_2fa':
        case 'signals_logout':
        case 'signals_channel_add':
        case 'signals_channel_status':
        case 'signals_refresh':
            $_GET['signals_action'] = substr($endpoint, strlen('signals_'));
            $app->services()->dashboardSignalsHandler()->handle();
            break;

        case 'close_position':
            $_GET['action'] = 'close_position';
            $handler->handle();
            break;

        case 'panic_close':
        case 'close_all_positions':
            $_GET['action'] = 'panic_close';
            $handler->handle();
            break;

        case 'open_paper_position':
            $_GET['action'] = 'open_paper_position';
            $handler->handle();
            break;

        case 'toggle_strategy':
        case 'set_strategy_status':
        case 'add_strategy':
            $_GET['action'] = 'toggle_strategy';
            $handler->handle();
            break;

        case 'clear_strategy_history':
        case 'clear_strategy_positions':
            $_GET['action'] = 'clear_strategy_history';
            $handler->handle();
            break;

        case 'reset_fresh_start':
            $_GET['action'] = 'reset_fresh_start';
            $handler->handle();
            break;

        case 'sync_positions':
            $_GET['action'] = 'sync_positions';
            $handler->handle();
            break;

        case 'export_trades_csv':
        case 'export_positions_csv':
            $_GET['action'] = 'export_trades_csv';
            $handler->handle();
            break;

        case 'export_logs_csv':
            $_GET['action'] = 'export_logs_csv';
            $handler->handle();
            break;

        case 'toobit_assets':
            echo json_encode([
                'ok' => true,
                'data' => $handler->toobitAssets(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            break;

        case 'version':
            echo json_encode([
                'version' => $appVersion['version'] . '-react',
                'build' => $appVersion['build_dotted'],
                'engine' => 'PHP 8.1+ & React 18',
                'phase' => 'Paired Closes, Signal Watch & Auto Version',
                'changelog' => [
                    [
                        'version' => '3.8.0',
                        'date' => '2026-12-22',
                        'title' => 'Monitor Restore, Paired Live/Paper Closes, Signal Watch & Auto Version',
                        'features' => [
                            'Restored PositionMonitor transportMode so cron follow, TP/SL, and live/paper reconcile run again',
                            'Mirrored paper twins now stay open until the live pair closes, then exit at the live price with matching status and funding',
                            'Normalized Toobit trading-stop quantity for XAU and other contract-sized symbols',
                            'Regrouped dashboard configs, aligned unlock TTL to 12 hours, and restricted CORS to the dashboard origin',
                            'Unified Telegram open/SO/close copy and added a paper-only Telegram user-account signal watcher with dashboard watchlist',
                            'App version now auto-increments on every push to main and stays in sync across VERSION, API, and dashboard fallbacks'
                        ]
                    ],
                    [
                        'version' => '3.7.0',
                        'date' => '2026-12-20',
                        'title' => 'Demo Mode Removal, Live-to-Paper Mirroring & Clean Config Baseline',
                        'features' => [
                            'Removed deprecated Demo trading mode, simulator, services, tests, and database rows (migration 006_remove_demo.sql)',
                            'Mirrored live Martingale base and safety orders directly to paired paper cycles using live fill price, quantity, margin, fee, TP, and SL',
                            'Sanitized .env.example credential fields and reset repository baseline without embedded secrets'
                        ]
                    ],
                    [
                        'version' => '3.6.0',
                        'date' => '2026-12-09',
                        'title' => 'Live Trading Re-Enabled, Live Toobit Asset Telemetry & Voucher Removal',
                        'features' => [
                            'Re-enabled Live trading mode and real exchange order gates (LIVE_ENABLED, TRADING_ENABLED, TRADING_MODE=live)',
                            'Added live Toobit exchange asset telemetry, gate lock status indicators, and updated realized/unrealized PnL cards',
                            'Removed deprecated Voucher trading mode across backend execution, settings, and dashboard UI'
                        ]
                    ],
                    [
                        'version' => '3.5.0',
                        'date' => '2026-12-07',
                        'title' => 'Break-Even & Fee Parity, Live Disabled & Single Position Close',
                        'features' => [
                            'Enforced trading fee accounting and fee-adjusted Break-Even exit prices across Paper, Demo, and Live plans, monitors, and tables',
                            'Disabled Live trading mode by default across config, resolvers, executors, and UI indicators',
                            'Upgraded single active position close with dashboard token + unlocked session auth, live mark/break-even/fee telemetry preview, and accurate book/Martingale cycle handling'
                        ]
                    ],
                    [
                        'version' => '3.4.0',
                        'date' => '2026-12-06',
                        'title' => 'Hard-Coded Transaction Fees & Demo Funds Trading Mode',
                        'features' => [
                            'Hard-coded Toobit Futures transaction fees (0.0006 taker / 0.0002 maker) in source code across live, demo, and paper books for exact PnL consistency',
                            'Added TradingMode::Demo / TradingProfile::DEMO with dedicated Demo Funds tracking (DEMO_INITIAL_BALANCE, locked margin, open fees, wallet & equity)',
                            'Simulated live trading conditions in Demo mode via live OrderBook depth VWAP fills, ToobitExchangeInfo symbol filters, and ToobitTradingStop tick rounding without sending real exchange orders',
                            'Updated Dashboard, Navbar, Strategy switches, Logs, Settings Hub, and DB schema migrations (004_demo_mode.sql) with full Demo book visibility'
                        ]
                    ],
                    [
                        'version' => '3.3.0',
                        'date' => '2026-12-05',
                        'title' => 'Martingale-Only Execution, Live=Paper Config & Filter Dropdown Stacking Fix',
                        'features' => [
                            'Retired SP2L strategy from active execution, settings, and backtest while preserving historical SP2L trades for filtering',
                            'Aligned Live Martingale and risk/cap configs to match Paper and added shared candle prefetching + per-book isolation for parallel Live/Paper comparison',
                            'Fixed top navbar strategy filter dropdown z-index stacking context so it renders cleanly above KPI cards and charts'
                        ]
                    ],
                    [
                        'version' => '3.2.0',
                        'date' => '2026-12-01',
                        'title' => 'Strategy Streamlining, Side-Config Workspace, App-Load Auth & Smoothness Overhaul',
                        'features' => [
                            'Streamlined active trading catalog to Martingale DCA and SP2L Spike–2Leg while preserving retired strategy history for multi-select filtering',
                            'Added independent LIVE and PAPER activation switches per strategy (Live active for Martingale DCA only; Paper active for both)',
                            'Removed SP2L Strategy Terminal and Time + BTB tabs to simplify navigation',
                            'Refactored dashboard into a unified collapsible left sidebar with inline .env Configs list',
                            'Moved password authentication to initial app load so configs open immediately without re-prompting',
                            'Eliminated heavy GPU blur filters, isolated 1s IRST clock, memoized chart/table trees, and paginated Trade History for smooth 60fps interaction'
                        ]
                    ],
                    [
                        'version' => '3.1.0',
                        'date' => '2026-11-07',
                        'title' => 'Decommissioned AI Strategy, Removed SOL Loss Leader & Enhanced Toobit Gateway',
                        'features' => [
                            'Permanently removed standalone AI Strategy and Gemini/GapGPT neural models from system catalog and UI',
                            'Audited position ledger and removed highest-loss active symbol (SOLUSDT) from live and paper books into blacklist',
                            'Hardened Toobit client recvWindow from 5000ms to 15000ms to prevent request timestamp rejection errors',
                            'Streamlined strategy catalog to focus exclusively on verified algorithmic strategies (VShape, SP2L, Pro BTB, Combo)'
                        ]
                    ],
                    [
                        'version' => '3.0.2',
                        'date' => '2026-11-03',
                        'title' => 'Toobit Exchange Settlement Sync, Contract Multiplier Fix & Live Alignment',
                        'features' => [
                            'Fixed Toobit closed position settlement by sanitizing historyPositions parameters and adding userTrades fill fallback',
                            'Eliminated false winning reports when positions close at Stop Loss on exchange',
                            'Corrected contract multiplier scaling for futures contracts (e.g. FIL 0.1x) to prevent PnL magnification',
                            'Fixed Active Positions table to accurately display LIVE badge and real-time exchange metrics',
                            'Corrected Trade #641 historical ledger entry to reflect actual Toobit Stop Loss outcome (-12%)'
                        ]
                    ],
                    [
                        'version' => '3.0.1',
                        'date' => '2026-11-03',
                        'title' => 'Direct Execution Engine, IRST Timezone Standardization & Performance Overhaul',
                        'features' => [
                            'Completely removed AI gating and reviews for opening positions across all engines and settings',
                            'Standardized server, database, and local paper simulation timezones strictly to IRST (UTC+3:30)',
                            'Added Opened (IRST) timestamp tracking to active positions table',
                            'Implemented high-frequency WebSocket price batching & debouncing (120ms) for ultra-responsive UI',
                            'Optimized GPU layer composition, transform acceleration, and CSS backdrop-filters for smooth dashboard interactions'
                        ]
                    ],
                    [
                        'version' => '2.9.0',
                        'date' => '2026-10-31',
                        'title' => 'Daylight Saving Shift Schedule, Realized PnL Pruning & Live Mode Deployment',
                        'features' => [
                            'Updated Session & News timing schedule for November 1 (10 Aban) DST shift (London 11:30 IRST, NY 16:30 IRST, NYSE Open 18:00 IRST, US News 17:00 IRST)',
                            'Analyzed 100+ historical position logs, ranking symbols by net realized PnL and Profit Factor',
                            'Deactivated chronic losing symbols (BCH, ETH, BTC, WLD, BNB, ADA) and blacklisted underperformers',
                            'Switched trading engine to full Live Mode with 10x leverage execution pipeline on top performer TIAUSDT',
                            'Refreshed TimeAnalyzer session classifier and frontend dashboard countdown clock alignment'
                        ]
                    ],
                    [
                        'version' => '2.8.0',
                        'date' => '2026-10-17',
                        'title' => 'Time Analyzer + BTB + SP2L Strategy Engine & Live Clock Matrix',
                        'features' => [
                            'Integrated Time Analyzer with 11 Iran Time Point hourly triggers (09:30-23:30 IRST) and ±5m tolerance',
                            'Implemented Back to Break Even (BTB) 5m momentum breakout and Pro-BTB time-window alignment',
                            'Engineered SP2L 1m confirmation pipeline with multi-touch exhaustion and 1:2 R:R automated execution',
                            'Added interactive TradingView Lightweight Charts dashboard with live BTB zones, entry/SL/TP lines, and time markers',
                            'Introduced persistent real-time Iran Standard Time (IRST UTC+3:30) clock and countdown tracker in dashboard and navbar',
                            'Fixed Lightweight Charts v5 series markers compatibility (createSeriesMarkers primitive wrapper)'
                        ]
                    ],
                    [
                        'version' => '2.7.0',
                        'date' => '2026-10-14',
                        'title' => 'Strategy Catalog Streamlining & Database Log Purge',
                        'features' => [
                            'Completely removed 4 deprecated strategies: Break Even & Sweep, Breakout ATR, Trend Following, and Trend Following 2',
                            'Purged all associated database records across positions, orders, fills, trades, AI reviews, pending entries, and cursor checks',
                            'Implemented automated database cleanup routines in SchemaMigrator and provided standalone transactional cleanup SQL',
                            'Cleaned up Strategy Factory, Trading Profiles, Signal Formatter, and .env configuration schemas',
                            'Updated React dashboard analytics, filters, and strategy tables to exclusively reflect active strategies (V-Shape, SP2L, AI)',
                            'Updated backend test suite to strictly enforce strategy catalog exclusion and invalid slug rejection'
                        ]
                    ],
                    [
                        'version' => '2.6.0',
                        'date' => '2026-10-11',
                        'title' => 'Ledger Auditing, Position Sizing & Dynamic Leverage',
                        'features' => [
                            'Fixed Trade History ledger to display true Exit Price and Realized PnL with dollar profit/loss styling',
                            'Added real-time Coin Quantity and Margin visibility in the Active Positions table with precise dollar PnL streaming',
                            'Configured $1,000 USDT simulation equity with 10% ($100) maximum margin allocation per trade',
                            'Implemented dynamic confidence-based leverage scaling from min 5X to max 20X',
                            'Added top 10 market index pairs (BTC, ETH, SOL, BNB, XRP, DOGE, ADA, AVAX, LINK, SUI, XAU) for multi-symbol scanning'
                        ]
                    ],
                    [
                        'version' => '2.5.0',
                        'date' => '2026-10-06',
                        'title' => 'React 18 Terminal & In-Browser Settings Hub',
                        'features' => [
                            'Complete Dark High-Tech React 18 Single Page Application',
                            'Comprehensive .env in-browser settings manager across 17 configuration groups',
                            'Cursor AI Neural Fleet consensus visualization (Grok 4.6, Opus 5, Sonnet 4, GPT-5.6 Sol)',
                            'Sub-second Toobit WebSocket ticker streaming with green/red tick flashes',
                            'Unified /api.php gateway and zero-build cPanel deployment'
                        ]
                    ],
                    [
                        'version' => '2.4.0',
                        'date' => '2026-10-05',
                        'title' => 'Cursor 4-Model Position Checking',
                        'features' => [
                            'Multi-model agreement gate before trade execution',
                            'Cloudflare Worker integration for Cursor AI agents',
                            'Independent model estimate caching and audit logging'
                        ]
                    ],
                    [
                        'version' => '2.3.0',
                        'date' => '2026-10-02',
                        'title' => 'Funding Arbitrage & Futures Grid Engine',
                        'features' => [
                            'Added Toobit futures grid strategy',
                            'Exchange funding fee arbitrage scanner',
                            'Automatic ATR-based stop-loss and take-profit calculation'
                        ]
                    ]
                ]
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            break;

        case 'health':
            echo json_encode([
                'status' => 'ok',
                'app' => 'trading-bot',
                'version' => $appVersion['version'] . '-react',
                'env' => (string) $config->get('app.env', 'production'),
                'time' => \TradingBot\Support\AppTime::now(),
                'trading_mode' => (string) $config->get('trading.mode', 'paper'),
            ], JSON_UNESCAPED_UNICODE);
            break;

        default:
            http_response_code(400);
            echo json_encode(['error' => 'invalid_endpoint', 'endpoint' => $endpoint], JSON_UNESCAPED_UNICODE);
            break;
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'error' => 'server_error',
        'message' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
