<?php

declare(strict_types=1);

namespace TradingBot\Http;

use Throwable;
use TradingBot\Data\MarketDataProvider;
use TradingBot\Exchange\ToobitTradingStop;
use TradingBot\Notifications\NotificationService;
use TradingBot\Notifications\SignalFormatter;
use TradingBot\Reports\DashboardRepository;
use TradingBot\Reports\PerformanceReportRepository;
use TradingBot\Repository\PositionRepositoryInterface;
use TradingBot\Repository\PositionUpdateRepositoryInterface;
use TradingBot\Support\AppTime;
use TradingBot\Support\Application;
use TradingBot\Support\Config;
use TradingBot\Support\LogViewer;
use TradingBot\Trading\ExchangeInterface;
use TradingBot\Trading\Position;
use TradingBot\Trading\PositionManager;
use TradingBot\Trading\ToobitFuturesCostModel;
use TradingBot\Trading\TradingProfileResolver;
use TradingBot\Trading\UnsupportedExchange;

final class DashboardHandler
{
    public function __construct(
        private readonly Application $app,
        private readonly Config $config,
        private readonly PerformanceReportRepository $performance,
        private readonly DashboardRepository $dashboard,
        private readonly ExchangeInterface $exchange,
        private readonly LogViewer $logs,
        private readonly PositionRepositoryInterface $positions,
        private readonly PositionManager $positionManager,
        private readonly NotificationService $notifications,
        private readonly SignalFormatter $formatter,
        private readonly PositionUpdateRepositoryInterface $updates,
        private readonly MarketDataProvider $market,
        private readonly DashboardSettingsAuth $settingsAuth = new DashboardSettingsAuth(),
    ) {
    }

    public function handle(): void
    {
        if (!$this->isAuthorized()) {
            $this->respondUnauthorized();

            return;
        }

        $action = strtolower(trim((string) ($_GET['action'] ?? '')));
        if ($action === 'close_position') {
            $this->handleClosePosition();

            return;
        }
        if ($action === 'panic_close' || $action === 'close_all_positions') {
            $this->handlePanicCloseAll();

            return;
        }
        if ($action === 'open_paper_position') {
            $this->handleOpenPaperPosition();

            return;
        }
        if ($action === 'toggle_strategy' || $action === 'set_strategy_status' || $action === 'add_strategy') {
            $this->handleToggleStrategy();

            return;
        }
        if ($action === 'clear_strategy_history' || $action === 'clear_strategy_positions') {
            $this->handleClearStrategyHistory();

            return;
        }
        if ($action === 'reset_fresh_start') {
            $this->handleResetFreshStart();

            return;
        }
        if ($action === 'sync_positions') {
            $this->handleSyncPositions();

            return;
        }
        if ($action === 'export_trades_csv' || $action === 'export_positions_csv') {
            $this->handleExportTradesCsv();

            return;
        }
        if ($action === 'export_logs_csv') {
            $this->handleExportLogsCsv();

            return;
        }

        $format = strtolower(trim((string) ($_GET['format'] ?? '')));

        try {
            $payload = $this->buildPayload();

            if ($format === 'json') {
                $this->respondJson($payload);

                return;
            }

            $this->respondHtml($payload);
        } catch (Throwable $exception) {
            $this->app->logger()->exception('Dashboard failed', $exception);

            if ($format === 'json') {
                http_response_code(500);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['error' => 'dashboard_unavailable'], JSON_UNESCAPED_UNICODE);

                return;
            }

            http_response_code(500);
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><html><body style="background:#0a0e17;color:#f5f7fb;font-family:sans-serif;padding:2rem"><h1>Dashboard unavailable</h1><p>Database connection failed.</p></body></html>';
        }
    }

    private function handleClosePosition(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'method_not_allowed'], JSON_UNESCAPED_UNICODE);

            return;
        }

        $raw = file_get_contents('php://input');
        $body = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($body)) {
            $body = [];
        }

        $positionId = (int) ($body['position_id'] ?? 0);

        if (!$this->authorizeSettingsOrPassword($body)) {
            return;
        }

        if ($positionId < 1) {
            http_response_code(400);
            echo json_encode(['error' => 'invalid_position_id'], JSON_UNESCAPED_UNICODE);

            return;
        }

        $position = $this->positions->find($positionId);
        if ($position === null || !$position->isOpen()) {
            http_response_code(404);
            echo json_encode(['error' => 'position_not_open'], JSON_UNESCAPED_UNICODE);

            return;
        }

        if ($this->positionManager->holdsMirroredPaperUntilLiveClose($position)) {
            http_response_code(409);
            echo json_encode([
                'error' => 'paired_paper_held',
                'message' => 'This paper twin stays open until its live pair closes. Close the live position instead.',
            ], JSON_UNESCAPED_UNICODE);

            return;
        }

        try {
            $mark = (float) $position->currentPrice;
            if ($mark <= 0.0) {
                $mark = (float) $position->entryPrice;
            }
            try {
                $ticker = $this->market->getTicker($position->symbol);
                if ((float) $ticker->price > 0) {
                    $mark = (float) $ticker->price;
                }
            } catch (Throwable) {
                // keep position mark
            }

            $closed = $this->positionManager->close($position, Position::CLOSED, $mark);
            $cycleHandledNotice = false;
            if ($closed->strategySlug === 'martingale') {
                try {
                    $cycleHandledNotice = $this->app->services()->martingaleCycleManager()->onPositionClosed($closed, '↳ 📤 FORCE CLOSE') !== null;
                } catch (Throwable) {
                }
            }
            $text = $this->formatter->close($closed, '↳ 📤 FORCE CLOSE');
            $telegramId = null;
            if (!$cycleHandledNotice) {
                try {
                    if ($closed->telegramMessageId) {
                        $message = $this->notifications->replyToMessage($closed->telegramMessageId, $text);
                    } else {
                        $message = $this->notifications->sendMessage($text);
                    }
                    $telegramId = $message->id;
                } catch (Throwable $exception) {
                    $this->app->logger()->exception('Force-close telegram failed', $exception, [
                        'position_id' => $closed->id,
                    ]);
                }
            }

            $this->updates->create([
                'position_id' => $closed->id,
                'price' => (float) $closed->closePrice,
                'price_change_percent' => (float) $closed->pnlPercent,
                'leveraged_pnl_percent' => (float) $closed->leveragedPnlPercent,
                'telegram_message_id' => $telegramId,
            ]);

            $bookMode = $closed->book() === 'sim' ? 'paper' : $closed->book();
            $breakEvenPrice = ToobitFuturesCostModel::standard()->breakEvenPrice(
                $closed->side,
                $closed->entryPrice,
                (float) ($closed->quantity ?? 0.0),
                $closed->openFee,
                (float) ($closed->fundingFee ?? 0.0)
            );

            $this->app->logger()->event('Position force-closed from dashboard', [
                'position_id' => $closed->id,
                'symbol' => $closed->symbol,
                'side' => $closed->side,
                'close_price' => $closed->closePrice,
                'break_even_price' => $breakEvenPrice,
                'open_fee' => $closed->openFee,
                'close_fee' => $closed->closeFee,
                'funding_fee' => $closed->fundingFee,
                'position_pnl_usdt' => $closed->positionPnlUsdt,
                'leveraged_pnl_percent' => $closed->leveragedPnlPercent,
                'mode' => $bookMode,
                'book' => $bookMode,
            ]);

            http_response_code(200);
            echo json_encode([
                'ok' => true,
                'position_id' => $closed->id,
                'symbol' => $closed->symbol,
                'side' => $closed->side,
                'mode' => $bookMode,
                'status' => $closed->status,
                'result' => $closed->result,
                'close_price' => $closed->closePrice,
                'break_even_price' => $breakEvenPrice,
                'open_fee' => $closed->openFee,
                'close_fee' => $closed->closeFee,
                'funding_fee' => $closed->fundingFee,
                'realized_pnl_usdt' => $closed->realizedPnlUsdt,
                'position_pnl_usdt' => $closed->positionPnlUsdt,
                'leveraged_pnl_percent' => $closed->leveragedPnlPercent,
                'closed_at' => $closed->closedAt,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $exception) {
            $this->app->logger()->exception('Dashboard force-close failed', $exception, [
                'position_id' => $positionId,
            ]);
            http_response_code(500);
            echo json_encode(['error' => 'close_failed', 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    private function handlePanicCloseAll(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'method_not_allowed'], JSON_UNESCAPED_UNICODE);

            return;
        }

        $raw = file_get_contents('php://input');
        $body = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($body)) {
            $body = [];
        }

        $password = trim((string) ($body['password'] ?? ''));
        $expectedPass = trim((string) $this->config->get('dashboard.setting_pass', ''));

        if ($expectedPass === '') {
            http_response_code(400);
            echo json_encode(['error' => 'settings_password_not_configured'], JSON_UNESCAPED_UNICODE);

            return;
        }

        if (!$this->settingsAuth->verifyPassword($password, $expectedPass)) {
            http_response_code(403);
            echo json_encode(['error' => 'invalid_password'], JSON_UNESCAPED_UNICODE);

            return;
        }

        $openPositions = $this->positions->open();
        if ($openPositions === []) {
            http_response_code(200);
            echo json_encode([
                'ok' => true,
                'closed_count' => 0,
                'message' => 'No active positions to close.',
                'positions' => [],
            ], JSON_UNESCAPED_UNICODE);

            return;
        }

        $closedList = [];
        $errors = [];

        foreach ($openPositions as $position) {
            try {
                $mark = (float) $position->currentPrice;
                if ($mark <= 0.0) {
                    $mark = (float) $position->entryPrice;
                }
                try {
                    $ticker = $this->market->getTicker($position->symbol);
                    if ((float) $ticker->price > 0) {
                        $mark = (float) $ticker->price;
                    }
                } catch (Throwable) {
                    // keep mark
                }

                $closed = $this->positionManager->close($position, Position::CLOSED, $mark);
                $cycleHandledNotice = false;
                if ($closed->strategySlug === 'martingale') {
                    try {
                        $cycleHandledNotice = $this->app->services()->martingaleCycleManager()->onPositionClosed($closed, '↳ 🚨 PANIC CLOSE ALL') !== null;
                    } catch (Throwable) {
                    }
                }
                $text = $this->formatter->close($closed, '↳ 🚨 PANIC CLOSE ALL');
                $telegramId = null;
                if (!$cycleHandledNotice) {
                    try {
                        if ($closed->telegramMessageId) {
                            $message = $this->notifications->replyToMessage($closed->telegramMessageId, $text);
                        } else {
                            $message = $this->notifications->sendMessage($text);
                        }
                        $telegramId = $message->id;
                    } catch (Throwable $e) {
                        $this->app->logger()->exception('Panic-close telegram failed', $e, [
                            'position_id' => $closed->id,
                        ]);
                    }
                }

                $this->updates->create([
                    'position_id' => $closed->id,
                    'price' => (float) $closed->closePrice,
                    'price_change_percent' => (float) $closed->pnlPercent,
                    'leveraged_pnl_percent' => (float) $closed->leveragedPnlPercent,
                    'telegram_message_id' => $telegramId,
                ]);

                $closedList[] = [
                    'id' => $closed->id,
                    'symbol' => $closed->symbol,
                    'side' => $closed->side,
                    'close_price' => $closed->closePrice,
                    'leveraged_pnl_percent' => $closed->leveragedPnlPercent,
                ];
            } catch (Throwable $ex) {
                $errors[] = [
                    'id' => $position->id,
                    'error' => $ex->getMessage(),
                ];
                $this->app->logger()->exception('Panic close failed for position', $ex, [
                    'position_id' => $position->id,
                ]);
            }
        }

        $count = count($closedList);
        $this->app->logger()->event('PANIC CLOSE ALL executed from dashboard', [
            'closed_count' => $count,
            'errors_count' => count($errors),
        ]);

        try {
            $this->notifications->sendMessage(
                sprintf("🚨 <b>EMERGENCY PANIC CLOSE EXECUTED</b>\nLiquidated <b>%d</b> active position(s) at current market rates.", $count)
            );
        } catch (Throwable) {}

        http_response_code(200);
        echo json_encode([
            'ok' => true,
            'closed_count' => $count,
            'positions' => $closedList,
            'errors' => $errors,
            'message' => sprintf('Emergency panic close completed: %d position(s) liquidated.', $count),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function handleOpenPaperPosition(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'method_not_allowed'], JSON_UNESCAPED_UNICODE);

            return;
        }

        $raw = file_get_contents('php://input');
        $body = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($body)) {
            $body = [];
        }

        $symbol = strtoupper(trim((string) ($body['symbol'] ?? 'BTCUSDT')));
        $side = strtoupper(trim((string) ($body['side'] ?? 'LONG')));
        if ($side !== 'LONG' && $side !== 'SHORT') {
            http_response_code(400);
            echo json_encode(['error' => 'invalid_side', 'message' => 'Side must be LONG or SHORT'], JSON_UNESCAPED_UNICODE);

            return;
        }

        $entryPrice = (float) ($body['entry_price'] ?? 0);
        if ($entryPrice <= 0) {
            try {
                $entryPrice = (float) $this->market->getTicker($symbol)->price;
            } catch (Throwable) {
                $entryPrice = 0.0;
            }
        }
        if ($entryPrice <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'invalid_entry_price', 'message' => 'Valid entry price required'], JSON_UNESCAPED_UNICODE);

            return;
        }

        $stopLoss = (float) ($body['stop_loss'] ?? $body['sl'] ?? 0);
        $takeProfit = (float) ($body['take_profit'] ?? $body['tp'] ?? 0);
        $strategySlug = strtolower(trim((string) ($body['strategy_slug'] ?? $body['strategy'] ?? 'martingale')));
        if ($strategySlug === '') {
            $strategySlug = 'martingale';
        }
        $leverage = max(1, min(100, (int) ($body['leverage'] ?? 10)));
        // Asset management: max $100 per position
        $positionSize = min(100.0, max(5.0, (float) ($body['position_size'] ?? $body['margin'] ?? 100.0)));
        $confidence = (int) ($body['confidence'] ?? 85);
        $riskReward = (float) ($body['risk_reward'] ?? 2.0);
        $timeframe = trim((string) ($body['timeframe'] ?? '5m'));
        $book = 'paper';
        $targetBookLabel = 'Paper';

        // Avoid opening when there is an open position for that symbol in the paper book
        $openPositions = $this->positions->open();
        foreach ($openPositions as $openPos) {
            if ($openPos->isExchangeLive()) {
                continue;
            }
            if (strtoupper($openPos->symbol) === $symbol) {
                http_response_code(400);
                echo json_encode([
                    'ok' => false,
                    'error' => 'one_position_per_symbol',
                    'message' => "An open {$targetBookLabel} position already exists for {$symbol} (ID: {$openPos->id})",
                ], JSON_UNESCAPED_UNICODE);

                return;
            }
        }

        $quantity = (float) ($body['quantity'] ?? 0);
        if ($quantity <= 0) {
            $notional = $positionSize * $leverage;
            $quantity = round($notional / $entryPrice, 6);
        }

        if ($stopLoss <= 0) {
            $stopLoss = $side === 'LONG' ? round($entryPrice * 0.985, 4) : round($entryPrice * 1.015, 4);
        }
        if ($takeProfit <= 0) {
            $risk = abs($entryPrice - $stopLoss);
            $takeProfit = $side === 'LONG' ? round($entryPrice + ($riskReward * $risk), 4) : round($entryPrice - ($riskReward * $risk), 4);
        }

        $openFee = -abs(ToobitFuturesCostModel::standard()->openFeeUsdt($entryPrice * $quantity));

        $breakEvenPrice = ToobitFuturesCostModel::standard()->breakEvenPrice(
            $side,
            $entryPrice,
            $quantity,
            $openFee
        );
        if ($breakEvenPrice > 0.0) {
            $minStep = $breakEvenPrice >= 1000.0
                ? 0.1
                : ($breakEvenPrice >= 100.0 ? 0.01 : ($breakEvenPrice >= 1.0 ? 0.0001 : 0.000001));
            $buffer = max($breakEvenPrice * 0.001, 1e-12);

            if ($side === 'LONG' && $takeProfit <= $breakEvenPrice) {
                $takeProfit = $breakEvenPrice + $buffer;
            } elseif ($side === 'SHORT' && $takeProfit >= $breakEvenPrice) {
                $takeProfit = max($breakEvenPrice * 0.5, $breakEvenPrice - $buffer);
            }
        }

        $strategyId = 1;
        try {
            $stratRepo = $this->app->services()->strategyRepository();
            $stratRecord = $stratRepo->findBySlug($strategySlug);
            if ($stratRecord !== null) {
                $strategyId = $stratRecord->id;
            }
        } catch (Throwable) {
            $strategyId = 1;
        }

        $reasons = is_array($body['reasons'] ?? null) ? $body['reasons'] : [
            'strategy' => strtoupper($strategySlug),
            'trigger' => $body['trigger_type'] ?? 'dashboard_manual_entry',
            'rr' => '1:' . $riskReward,
        ];

        try {
            $paperTrader = $this->app->services()->paperTrader();
            $position = $paperTrader->open([
                'symbol' => $symbol,
                'side' => $side,
                'timeframe' => $timeframe,
                'strategy_id' => $strategyId,
                'strategy_slug' => $strategySlug,
                'confidence' => $confidence,
                'risk_reward' => $riskReward,
                'leverage' => $leverage,
                'reasons' => $reasons,
                'candle_open_time' => time(),
                'entry_price' => $entryPrice,
                'stop_loss' => $stopLoss,
                'take_profit' => $takeProfit,
                'current_price' => $entryPrice,
                'quantity' => $quantity,
                'position_size' => $positionSize,
                'open_fee' => $openFee,
                'margin_mode' => 'ISOLATED',
                'experiment_key' => 'sim:' . $strategySlug . ':ALL:NORMAL',
            ]);

            $breakEvenPrice = ToobitFuturesCostModel::standard()->breakEvenPrice(
                $position->side,
                $position->entryPrice,
                (float) ($position->quantity ?? 0.0),
                $position->openFee,
                (float) ($position->fundingFee ?? 0.0)
            );
            $bookKey = 'paper';

            $this->app->logger()->event($targetBookLabel . ' position opened via dashboard', [
                'position_id' => $position->id,
                'symbol' => $symbol,
                'side' => $side,
                'entry_price' => $entryPrice,
                'break_even_price' => $breakEvenPrice,
                'stop_loss' => $stopLoss,
                'take_profit' => $takeProfit,
                'quantity' => $quantity,
                'position_size' => $positionSize,
                'open_fee' => $openFee,
                'strategy' => $strategySlug,
                'book' => $bookKey,
                'mode' => $bookKey,
            ]);

            http_response_code(200);
            echo json_encode([
                'ok' => true,
                'message' => $targetBookLabel . ' position opened successfully',
                'position' => [
                    'id' => $position->id,
                    'symbol' => $position->symbol,
                    'side' => $position->side,
                    'leverage' => $position->leverage,
                    'quantity' => $position->quantity,
                    'position_size' => $position->marginUsed,
                    'entry_price' => $position->entryPrice,
                    'break_even_price' => $breakEvenPrice,
                    'open_fee' => $position->openFee,
                    'stop_loss' => $position->stopLoss,
                    'take_profit' => $position->takeProfit,
                    'current_price' => $position->currentPrice,
                    'status' => $position->status,
                    'strategy' => strtoupper($strategySlug),
                    'strategy_slug' => $strategySlug,
                    'mode' => $bookKey,
                    'opened_at' => $position->openedAt,
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $e) {
            http_response_code(500);
            echo json_encode([
                'error' => 'failed_to_open_position',
                'message' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
        }
    }

    public function handleToggleStrategy(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'method_not_allowed'], JSON_UNESCAPED_UNICODE);

            return;
        }

        $raw = file_get_contents('php://input');
        $body = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($body)) {
            $body = [];
        }

        $slug = strtolower(trim((string) ($body['slug'] ?? '')));
        if ($slug === '' || !in_array($slug, \TradingBot\Strategies\StrategyEnablement::CATALOG, true)) {
            http_response_code(400);
            echo json_encode(['error' => 'invalid_strategy_slug', 'slug' => $slug], JSON_UNESCAPED_UNICODE);

            return;
        }

        $enabled = filter_var($body['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $book = strtolower(trim((string) ($body['book'] ?? 'all')));
        if (!in_array($book, ['live', 'paper', 'all'], true)) {
            $book = 'all';
        }

        $upperSlug = strtoupper(str_replace('-', '_', $slug));
        $valStr = $enabled ? 'true' : 'false';
        $liveEnabled = $this->app->services()->tradingProfileResolver()->live()->isStrategyEnabled($slug);
        $paperEnabled = $this->app->services()->tradingProfileResolver()->paper()->isStrategyEnabled($slug);

        if ($book === 'live') {
            $liveEnabled = $enabled;
        } elseif ($book === 'paper') {
            $paperEnabled = $enabled;
        } else {
            $liveEnabled = $enabled;
            $paperEnabled = $enabled;
        }
        $anyEnabled = $liveEnabled || $paperEnabled;

        // Sync to .env file
        try {
            $envPath = $this->app->root() . DIRECTORY_SEPARATOR . '.env';
            if (is_file($envPath) && is_writable($envPath)) {
                $writer = new \TradingBot\Support\EnvFileWriter($envPath);
                $changes = [];
                if ($book === 'live' || $book === 'all') {
                    $changes['LIVE_' . $upperSlug . '_ENABLED'] = $valStr;
                }
                if ($book === 'paper' || $book === 'all') {
                    $changes['PAPER_' . $upperSlug . '_ENABLED'] = $valStr;
                }
                $changes[$upperSlug . '_ENABLED'] = $anyEnabled ? 'true' : 'false';
                $writer->updateValues($changes);
            }
        } catch (\Throwable) {
        }

        $pdo = null;
        try {
            $pdo = $this->app->db();
        } catch (\Throwable) {
            $pdo = null;
        }

        if ($pdo instanceof \PDO) {
            try {
                // Update strategies table (remains 1 if either live or paper book is enabled)
                $stmt = $pdo->prepare('UPDATE strategies SET enabled = :enabled, updated_at = CURRENT_TIMESTAMP WHERE slug = :slug');
                $stmt->execute([
                    'enabled' => $anyEnabled ? 1 : 0,
                    'slug' => $slug,
                ]);

                // Ensure row exists if not updated
                if ($stmt->rowCount() === 0) {
                    $insertStmt = $pdo->prepare(
                        'INSERT INTO strategies (name, slug, description, enabled, configuration_json)
                         VALUES (:name, :slug, :description, :enabled, JSON_OBJECT())
                         ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), updated_at = CURRENT_TIMESTAMP'
                    );
                    $labels = [
                        'martingale' => 'Martingale DCA',
                        'ny_session' => 'NY Session',
                    ];
                    $name = $labels[$slug] ?? ucwords(str_replace('_', ' ', $slug));
                    $insertStmt->execute([
                        'name' => $name,
                        'slug' => $slug,
                        'description' => 'Configured execution strategy',
                        'enabled' => $anyEnabled ? 1 : 0,
                    ]);
                }

                // Update strategy_configurations table
                try {
                    $stmtCfg = $pdo->prepare(
                        'INSERT INTO strategy_configurations (strategy_slug, enabled, configuration_json)
                         VALUES (:slug, :enabled, JSON_OBJECT())
                         ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), updated_at = CURRENT_TIMESTAMP'
                    );
                    $stmtCfg->execute([
                        'slug' => $slug,
                        'enabled' => $anyEnabled ? 1 : 0,
                    ]);
                } catch (\Throwable) {
                }
            } catch (\Throwable $e) {
                $this->app->logger()->warning('Database update for strategy status failed', ['slug' => $slug, 'error' => $e->getMessage()]);
            }
        }

        $this->app->logger()->event('Strategy status updated from dashboard', [
            'slug' => $slug,
            'book' => $book,
            'enabled' => $enabled,
            'live_enabled' => $liveEnabled,
            'paper_enabled' => $paperEnabled,
        ]);

        http_response_code(200);
        echo json_encode([
            'ok' => true,
            'slug' => $slug,
            'book' => $book,
            'enabled' => $anyEnabled,
            'live_enabled' => $liveEnabled,
            'paper_enabled' => $paperEnabled,
            'message' => sprintf(
                'Strategy %s (%s) is now %s.',
                $slug,
                strtoupper($book),
                $enabled ? 'enabled' : 'disabled'
            ),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function handleResetFreshStart(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'method_not_allowed'], JSON_UNESCAPED_UNICODE);

            return;
        }

        $raw = file_get_contents('php://input');
        $body = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($body)) {
            $body = [];
        }

        $pass = (string) ($body['password'] ?? $body['settings_password'] ?? '');
        $expected = trim((string) $this->config->get('dashboard.setting_pass', ''));
        if ($expected === '' || !hash_equals($expected, $pass)) {
            http_response_code(403);
            echo json_encode(['error' => 'forbidden', 'message' => 'Settings password required'], JSON_UNESCAPED_UNICODE);

            return;
        }

        try {
            $result = (new \TradingBot\Support\FreshStartReset(
                $this->app->db(),
                $this->app->root(),
                1000.0
            ))->run();
            $this->app->logger()->event('Fresh start reset from dashboard', $result);
            http_response_code(200);
            echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['error' => 'reset_failed', 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public function handleClearStrategyHistory(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'method_not_allowed'], JSON_UNESCAPED_UNICODE);

            return;
        }

        $raw = file_get_contents('php://input');
        $body = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($body)) {
            $body = [];
        }

        $slug = strtolower(trim((string) ($body['slug'] ?? '')));
        if ($slug === '') {
            http_response_code(400);
            echo json_encode(['error' => 'missing_strategy_slug'], JSON_UNESCAPED_UNICODE);

            return;
        }

        $target = strtolower(trim((string) ($body['target'] ?? 'all')));
        if (!in_array($target, ['all', 'open', 'closed'], true)) {
            $target = 'all';
        }

        $pdo = null;
        try {
            $pdo = $this->app->db();
        } catch (\Throwable) {
            $pdo = null;
        }

        $deletedPositions = 0;
        $deletedTrades = 0;

        if ($pdo instanceof \PDO) {
            try {
                // Find strategy row
                $stmtStrat = $pdo->prepare('SELECT id, name, slug FROM strategies WHERE slug = :slug LIMIT 1');
                $stmtStrat->execute(['slug' => $slug]);
                $stratRow = $stmtStrat->fetch(\PDO::FETCH_ASSOC);
                $strategyId = $stratRow ? (int) $stratRow['id'] : null;
                $stratName = $stratRow ? (string) $stratRow['name'] : $slug;

                // Find position IDs to delete
                $posIds = [];
                if ($strategyId !== null) {
                    $statusFilter = match ($target) {
                        'open' => "status = 'OPEN'",
                        'closed' => "status <> 'OPEN'",
                        default => "1 = 1",
                    };
                    $stmtPos = $pdo->prepare("SELECT id FROM positions WHERE strategy_id = :strategy_id AND {$statusFilter}");
                    $stmtPos->execute(['strategy_id' => $strategyId]);
                    $posIds = $stmtPos->fetchAll(\PDO::FETCH_COLUMN) ?: [];
                }

                if ($posIds !== []) {
                    $placeholders = implode(',', array_fill(0, count($posIds), '?'));

                    // 1. Delete position updates
                    $stmtDelUp = $pdo->prepare("DELETE FROM position_updates WHERE position_id IN ({$placeholders})");
                    $stmtDelUp->execute($posIds);

                    // 2. Delete fills for orders linked to these positions
                    try {
                        $stmtDelFills = $pdo->prepare(
                            "DELETE FROM fills WHERE order_id IN (
                                SELECT id FROM orders WHERE position_id IN ({$placeholders}) OR strategy = ?
                            )"
                        );
                        $stmtDelFills->execute(array_merge($posIds, [$slug]));
                    } catch (\Throwable) {}

                    // 3. Delete orders
                    try {
                        $stmtDelOrders = $pdo->prepare(
                            "DELETE FROM orders WHERE position_id IN ({$placeholders}) OR strategy = ?"
                        );
                        $stmtDelOrders->execute(array_merge($posIds, [$slug]));
                    } catch (\Throwable) {}

                    // 4. Delete trades linked to these positions
                    try {
                        $stmtDelTrades = $pdo->prepare(
                            "DELETE FROM trades WHERE position_id IN ({$placeholders}) OR strategy = ? OR strategy = ?"
                        );
                        $stmtDelTrades->execute(array_merge($posIds, [$slug, $stratName]));
                        $deletedTrades += $stmtDelTrades->rowCount();
                    } catch (\Throwable) {}

                    // 5. Delete cursor checks and ai entries if any
                    try {
                        $stmtDelCursor = $pdo->prepare("DELETE FROM cursor_position_checks WHERE strategy_id = ? OR strategy_slug = ?");
                        $stmtDelCursor->execute([$strategyId, $slug]);
                    } catch (\Throwable) {}

                    try {
                        $stmtDelAiPending = $pdo->prepare("DELETE FROM ai_pending_entries WHERE strategy_id = ? OR strategy_slug = ?");
                        $stmtDelAiPending->execute([$strategyId, $slug]);
                    } catch (\Throwable) {}

                    // 6. Delete positions
                    $stmtDelPos = $pdo->prepare("DELETE FROM positions WHERE id IN ({$placeholders})");
                    $stmtDelPos->execute($posIds);
                    $deletedPositions = count($posIds);
                }

                // If target is all or closed, also delete any orphaned trades matching strategy slug or name
                if ($target === 'all' || $target === 'closed') {
                    try {
                        $stmtTradesAll = $pdo->prepare('DELETE FROM trades WHERE strategy = :slug OR strategy = :name');
                        $stmtTradesAll->execute(['slug' => $slug, 'name' => $stratName]);
                        $deletedTrades += $stmtTradesAll->rowCount();
                    } catch (\Throwable) {}
                }
            } catch (\Throwable $e) {
                $this->app->logger()->error('Failed to clear strategy history', ['slug' => $slug, 'error' => $e->getMessage()]);
                http_response_code(500);
                echo json_encode(['error' => 'db_clear_failed', 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);

                return;
            }
        }

        $this->app->logger()->event('Strategy history cleared from dashboard', [
            'slug' => $slug,
            'target' => $target,
            'deleted_positions' => $deletedPositions,
            'deleted_trades' => $deletedTrades,
        ]);

        http_response_code(200);
        echo json_encode([
            'ok' => true,
            'slug' => $slug,
            'target' => $target,
            'deleted_positions' => $deletedPositions,
            'deleted_trades' => $deletedTrades,
            'message' => "Successfully cleared {$target} history for strategy '{$slug}'.",
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function handleExportTradesCsv(): void
    {
        @set_time_limit(180);
        $mode = PerformanceReportRepository::normalizeMode((string) ($_GET['mode'] ?? 'all'));
        $strategy = PerformanceReportRepository::normalizeStrategy((string) ($_GET['strategy'] ?? 'all'));
        $limit = max(10, min(50000, (int) ($_GET['limit'] ?? 10000)));

        $trades = $this->dashboard->recentTrades($limit, $mode, $strategy);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="trade_positions_history_' . date('Y-m-d_His') . '.csv"');
        header('Pragma: no-cache');
        header('Expires: 0');

        // UTF-8 BOM for Microsoft Excel
        echo "\xEF\xBB\xBF";

        $out = fopen('php://output', 'w');
        if ($out === false) {
            exit;
        }

        fputcsv($out, [
            'Position ID',
            'Asset / Symbol',
            'Side',
            'Status',
            'Outcome (Win/Loss)',
            'Leverage',
            'Entry Price ($)',
            'Break-Even Price ($)',
            'Exit Price ($)',
            'Stop Loss ($)',
            'Take Profit ($)',
            'Risk:Reward (R:R)',
            'Gross PnL ($)',
            'Open Fee ($)',
            'Close Fee ($)',
            'Funding Fee ($)',
            'Total Fees ($)',
            'Net Realized PnL ($)',
            'Leveraged PnL (%)',
            'Position Margin ($)',
            'Coin Quantity',
            'Opened At (Time)',
            'Closed At (Time)',
            'Holding Duration',
            'Duration (Seconds)',
            'Strategy',
            'Close Reason',
            'Execution Book',
            'AI Decision',
            'AI Rationale',
        ]);

        foreach ($trades as $t) {
            $entry = (float) ($t['entry_price'] ?? 0);
            $breakEven = (float) ($t['break_even_price'] ?? 0);
            $exit = (float) ($t['exit_price'] ?? $t['close_price'] ?? $entry);
            $sl = isset($t['stop_loss']) && (float) $t['stop_loss'] > 0 ? (float) $t['stop_loss'] : null;
            $tp = isset($t['take_profit']) && (float) $t['take_profit'] > 0 ? (float) $t['take_profit'] : null;
            $grossUsd = (float) ($t['gross_pnl_usdt'] ?? $t['realized_pnl_usdt'] ?? $t['pnl'] ?? 0);
            $openFeeUsd = (float) ($t['open_fee'] ?? 0);
            $closeFeeUsd = (float) ($t['close_fee'] ?? 0);
            $fundingFeeUsd = (float) ($t['funding_fee'] ?? 0);
            $totalFeesUsd = (float) ($t['total_fees'] ?? ($openFeeUsd + $closeFeeUsd + $fundingFeeUsd));
            $pnlUsd = (float) ($t['net_pnl_usdt'] ?? $t['realized_pnl_usdt'] ?? $t['pnl'] ?? 0);
            $pnlPct = (float) ($t['leveraged_pnl_percent'] ?? $t['pnl_percent'] ?? 0);

            $result = strtoupper((string) ($t['result'] ?? ''));
            if ($result === '' || $result === 'MANUAL') {
                $result = $pnlUsd > 0.05 ? 'WIN' : ($pnlUsd < -0.05 ? 'LOSS' : 'BREAKEVEN');
            }

            $rr = '—';
            if ($entry > 0 && $sl !== null && $tp !== null) {
                $isLong = strtoupper((string) ($t['side'] ?? '')) === 'LONG';
                $risk = $isLong ? ($entry - $sl) : ($sl - $entry);
                $reward = $isLong ? ($tp - $entry) : ($entry - $tp);
                if ($risk > 0 && $reward > 0) {
                    $rr = '1:' . number_format($reward / $risk, 2);
                }
            } elseif (isset($t['risk_reward']) && (float) $t['risk_reward'] > 0) {
                $rr = '1:' . number_format((float) $t['risk_reward'], 2);
            }

            $posMargin = (float) ($t['position_size'] ?? 0);
            $qty = (float) ($t['quantity'] ?? $t['size'] ?? 0);
            $lev = (int) ($t['leverage'] ?? 1);
            $effectiveMargin = $posMargin > 0 ? $posMargin : ($qty > 0 && $entry > 0 ? ($qty * $entry / max(1, $lev)) : 100.0);

            $modeLabel = match (strtolower((string) ($t['mode'] ?? ''))) {
                'live' => 'Live',
                default => !empty($t['is_live']) ? 'Live' : 'Paper',
            };

            fputcsv($out, [
                '#' . ($t['id'] ?? 0),
                (string) ($t['symbol'] ?? ''),
                strtoupper((string) ($t['side'] ?? '')),
                (string) ($t['status'] ?? 'CLOSED'),
                $result,
                $lev . 'x',
                $entry > 0 ? number_format($entry, 4, '.', '') : '0.0000',
                $breakEven > 0 ? number_format($breakEven, 6, '.', '') : '—',
                $exit > 0 ? number_format($exit, 4, '.', '') : '0.0000',
                $sl !== null ? number_format($sl, 4, '.', '') : '—',
                $tp !== null ? number_format($tp, 4, '.', '') : '—',
                $rr,
                ($grossUsd >= 0 ? '+' : '') . number_format($grossUsd, 4, '.', ''),
                number_format($openFeeUsd, 4, '.', ''),
                number_format($closeFeeUsd, 4, '.', ''),
                number_format($fundingFeeUsd, 4, '.', ''),
                number_format($totalFeesUsd, 4, '.', ''),
                ($pnlUsd >= 0 ? '+' : '') . number_format($pnlUsd, 4, '.', ''),
                ($pnlPct >= 0 ? '+' : '') . number_format($pnlPct, 2, '.', '') . '%',
                number_format($effectiveMargin, 2, '.', ''),
                $qty > 0 ? (string) $qty : '—',
                (string) ($t['opened_at'] ?? ''),
                (string) ($t['closed_at'] ?? ''),
                (string) ($t['duration_formatted'] ?? '—'),
                $t['duration_seconds'] !== null ? (string) $t['duration_seconds'] : '—',
                (string) ($t['strategy'] ?? 'Default'),
                (string) ($t['close_reason'] ?? 'MANUAL'),
                $modeLabel,
                (string) ($t['ai_decision'] ?? '—'),
                (string) ($t['ai_rationale'] ?? '—'),
            ]);
        }

        fclose($out);
        exit;
    }

    public function handleExportLogsCsv(): void
    {
        @set_time_limit(180);
        $limit = max(10, min(5000, (int) ($_GET['limit'] ?? 500)));
        $level = (string) ($_GET['level'] ?? 'all');
        $source = (string) ($_GET['source'] ?? 'all');
        $label = (string) ($_GET['label'] ?? 'all');
        $book = (string) ($_GET['book'] ?? 'all');

        $logData = $this->logs->recent($limit, $level, $source, $label, $book);
        $entries = $logData['entries'] ?? [];

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="system_runtime_logs_' . date('Y-m-d_His') . '.csv"');
        header('Pragma: no-cache');
        header('Expires: 0');

        echo "\xEF\xBB\xBF";

        $out = fopen('php://output', 'w');
        if ($out === false) {
            exit;
        }

        fputcsv($out, [
            'Timestamp',
            'Execution Book',
            'Log Level',
            'Event Message',
            'Source / Component',
            'Context Telemetry (JSON)',
        ]);

        foreach ($entries as $e) {
            $context = !empty($e['context']) ? json_encode($e['context'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '';
            fputcsv($out, [
                (string) ($e['time'] ?? $e['ts'] ?? 'NOW'),
                strtoupper((string) ($e['book'] ?? 'shared')),
                strtoupper((string) ($e['level'] ?? 'INFO')),
                (string) (is_string($e['message'] ?? null) ? $e['message'] : json_encode($e['message'] ?? '')),
                (string) ($e['file'] ?? $e['source'] ?? '—'),
                $context,
            ]);
        }

        fclose($out);
        exit;
    }
    private function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        $body = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];

        return is_array($body) ? $body : [];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function requireSettingsPassword(array $body): bool
    {
        $password = trim((string) ($body['password'] ?? ''));
        $expectedPass = trim((string) $this->config->get('dashboard.setting_pass', ''));

        if ($expectedPass === '') {
            http_response_code(400);
            echo json_encode(['error' => 'settings_password_not_configured'], JSON_UNESCAPED_UNICODE);

            return false;
        }

        if (!$this->settingsAuth->verifyPassword($password, $expectedPass)) {
            http_response_code(403);
            echo json_encode(['error' => 'invalid_password'], JSON_UNESCAPED_UNICODE);

            return false;
        }

        return true;
    }

    /**
     * Authorizes a single-position close using either the active unlocked settings token
     * (issued at app load) or an explicit dashboard settings password in the request body.
     *
     * @param array<string, mixed> $body
     */
    private function authorizeSettingsOrPassword(array $body): bool
    {
        $expectedPass = trim((string) $this->config->get('dashboard.setting_pass', ''));
        if ($expectedPass === '') {
            http_response_code(400);
            echo json_encode(['error' => 'settings_password_not_configured'], JSON_UNESCAPED_UNICODE);

            return false;
        }

        $settingsToken = trim((string) (
            $_SERVER['HTTP_X_SETTINGS_TOKEN']
            ?? $_SERVER['REDIRECT_HTTP_X_SETTINGS_TOKEN']
            ?? $_SERVER['HTTP_X_DASHBOARD_SETTINGS_TOKEN']
            ?? $_SERVER['REDIRECT_HTTP_X_DASHBOARD_SETTINGS_TOKEN']
            ?? $body['settings_token']
            ?? ''
        ));
        if ($settingsToken !== '' && $this->settingsAuth->verifyToken(
            $settingsToken,
            trim((string) $this->config->get('dashboard.token', '')),
            $expectedPass
        )) {
            return true;
        }

        $password = trim((string) ($body['password'] ?? ''));
        if ($this->settingsAuth->verifyPassword($password, $expectedPass)) {
            return true;
        }

        http_response_code(403);
        echo json_encode([
            'error' => $settingsToken !== '' ? 'settings_locked' : 'invalid_password',
            'message' => $settingsToken !== ''
                ? 'Settings session expired. Enter your settings password or re-unlock the terminal.'
                : 'Invalid settings authorization password.',
        ], JSON_UNESCAPED_UNICODE);

        return false;
    }

    public function isAuthorized(): bool
    {
        $expected = trim((string) $this->config->get('dashboard.token', ''));

        if ($expected === '') {
            return true;
        }

        $provided = trim((string) (
            $_GET['token']
            ?? $_SERVER['HTTP_X_DASHBOARD_TOKEN']
            ?? $_SERVER['REDIRECT_HTTP_X_DASHBOARD_TOKEN']
            ?? ''
        ));

        return $provided !== '' && hash_equals($expected, $provided);
    }

    public function buildPayload(): array
    {
        $refreshSeconds = (int) $this->config->get('dashboard.refresh_seconds', 30);
        $maxProfitPercent = (float) $this->config->get('trading.max_profit_percent', 10.0);
        $mode = PerformanceReportRepository::normalizeMode((string) ($_GET['mode'] ?? 'all'));
        $strategyParam = trim((string) ($_GET['strategy'] ?? ''));
        if ($strategyParam === '') {
            $fromList = array_values(array_filter(array_map('trim', explode(',', (string) ($_GET['strategies'] ?? '')))));
            $strategyParam = $fromList !== [] ? implode(',', $fromList) : 'all';
        }
        $strategy = PerformanceReportRepository::normalizeStrategy($strategyParam);
        $tradeLimit = max(50, min(2000, (int) ($_GET['trade_limit'] ?? 300)));
        $settingPass = trim((string) $this->config->get('dashboard.setting_pass', ''));

        $forceSync = in_array(strtolower(trim((string) ($_GET['sync'] ?? ''))), ['1', 'true', 'yes'], true);
        $this->syncLivePositions($forceSync);

        $openPositions = $this->enrichOpenPositionsWithLiveMarks(
            $this->performance->openPositions($mode, $strategy)
        );
        $overall = $this->performance->overall($mode, $strategy);
        $openUnrealizedUsdt = 0.0;
        $openUnrealizedPct = 0.0;
        foreach ($openPositions as $openRow) {
            $openUnrealizedUsdt += (float) ($openRow['unrealized_gross_usdt'] ?? $openRow['unrealized_net_usdt'] ?? 0.0);
            $openUnrealizedPct += (float) ($openRow['leveraged_pnl_percent'] ?? 0.0);
        }
        $overall['unrealized_pnl_usdt'] = round($openUnrealizedUsdt, 4);
        if ($openPositions !== []) {
            $overall['unrealized_pnl'] = round($openUnrealizedPct, 4);
        }

        return [
            'generated_at' => AppTime::now(),
            'meta' => [
                'env' => (string) $this->config->get('app.env', 'production'),
                'trading_mode' => (string) $this->config->get('trading.mode', 'paper'),
                'trading_enabled' => (bool) $this->config->get('trading.trading_enabled', false),
                'live_enabled' => (bool) $this->config->get('trading.live.enabled', $this->config->get('trading.live_enabled', false)),
                'live_orders_ready' => $this->app->services()->tradingModeResolver()->canExecuteLiveOrders(),
                'kill_switch' => $this->app->services()->tradingModeResolver()->killSwitchActive(),
                'paper_enabled' => (bool) $this->config->get('trading.paper.enabled', $this->config->get('trading.paper_enabled', false)),
                'day_reset_time' => AppTime::resetTimeLabel(),
                'data_mode' => $mode,
                'strategy_filter' => $strategy,
                'refresh_seconds' => max(10, min(300, $refreshSeconds)),
                'max_profit_percent' => $maxProfitPercent,
                'websocket_url' => (string) $this->config->get(
                    'market.websocket_url',
                    'wss://stream.toobit.com/quote/ws/v1'
                ),
                'futures_taker_fee_rate' => ToobitFuturesCostModel::TAKER_FEE_RATE,
                'futures_maker_fee_rate' => ToobitFuturesCostModel::MAKER_FEE_RATE,
                'position_size' => (float) $this->config->get('trading.position_size', 100.0),
                'symbols' => $this->config->get('market.symbols', []),
                'live_symbols' => $this->config->get('trading.live.symbols', $this->config->get('market.symbols', [])),
                'paper_symbols' => $this->config->get('trading.paper.symbols', $this->config->get('market.symbols', [])),
                'default_timeframe' => (string) $this->config->get('market.default_timeframe', '5m'),
                'settings_enabled' => $settingPass !== '',
                'extra_system_logs' => (bool) $this->config->get('app.extra_system_logs', false),
            ],
            'overall' => $overall,
            'strategies' => $this->performance->byStrategy($mode, $strategy),
            'directions' => $this->performance->byStrategyDirection($mode, $strategy),
            'symbols' => $this->performance->bySymbol(12, 6, $mode, $strategy),
            'open_positions' => $openPositions,
            'recent_trades' => $this->dashboard->recentTrades($tradeLimit, $mode, $strategy),
            'daily_pnl' => $this->dashboard->dailyPnl(30, $mode, $strategy),
            'today_live' => $this->dashboard->todayBookStats('live', $strategy),
            'today_paper' => $this->dashboard->todayBookStats('sim', $strategy),
            'balances' => $this->buildBalances(),
            'strategies_meta' => $this->dashboard->strategiesMeta(),
            'activity' => $this->dashboard->activityFeed(14, $mode, $strategy),
            'ai_reviews' => [],
            'logs' => $this->buildLogs(),
        ];
    }

    private function handleSyncPositions(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        $summary = $this->syncLivePositions(true);

        http_response_code(200);
        echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array{ok: bool, synced: int, closed: int, imported: int, skipped?: bool}
     */
    private function syncLivePositions(bool $force = false): array
    {
        $stampPath = $this->app->root() . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'live_positions_sync.ts';
        if (!$force && is_file($stampPath)) {
            $last = (int) trim((string) @file_get_contents($stampPath));
            if ($last > 0 && (time() - $last) < 10) {
                return ['ok' => true, 'synced' => 0, 'closed' => 0, 'imported' => 0, 'skipped' => true];
            }
        }

        try {
            $strategyId = 1;
            try {
                $strat = $this->app->services()->strategyRepository()->findBySlug('martingale');
                if ($strat !== null && $strat->id > 0) {
                    $strategyId = $strat->id;
                }
            } catch (Throwable) {
            }

            $summary = $this->positionManager->reconcileLivePositions($strategyId, 'martingale');
            @mkdir(dirname($stampPath), 0775, true);
            @file_put_contents($stampPath, (string) time());

            if (($summary['imported'] ?? 0) > 0 || ($summary['closed'] ?? 0) > 0) {
                $this->app->logger()->event('Dashboard reconciled live exchange positions', $summary);
            }

            return $summary;
        } catch (Throwable $exception) {
            $this->app->logger()->exception('Dashboard live position sync failed', $exception);

            return ['ok' => false, 'synced' => 0, 'closed' => 0, 'imported' => 0];
        }
    }

    /**
     * Enrich open position rows with fresh uncached Toobit market marks and live exchange unrealizedPnL.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function enrichOpenPositionsWithLiveMarks(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }

        $symbols = [];
        $hasLive = false;
        foreach ($rows as $row) {
            $sym = strtoupper(trim((string) ($row['symbol'] ?? '')));
            if ($sym !== '') {
                $symbols[$sym] = $sym;
            }
            if (!empty($row['is_live'])) {
                $hasLive = true;
            }
        }

        $freshTickers = [];
        if ($symbols !== []) {
            $symbolList = array_values($symbols);
            try {
                $freshTickers = $this->app->services()->toobitMarket()->getTickers($symbolList);
            } catch (Throwable) {
                try {
                    $freshTickers = $this->market->getTickers($symbolList);
                } catch (Throwable) {
                    $freshTickers = [];
                }
            }
        }

        $liveByKey = [];
        if ($hasLive) {
            try {
                $exList = $this->app->services()->liveExecutor()->allExchangePositions();
                if (is_array($exList)) {
                    foreach ($exList as $exPos) {
                        if ($exPos->quantity <= 0.0) {
                            continue;
                        }
                        $key = strtoupper($exPos->symbol) . '|' . strtoupper($exPos->side);
                        $liveByKey[$key] = $exPos;
                    }
                }
            } catch (Throwable) {
            }
        }

        $costs = ToobitFuturesCostModel::standard();

        foreach ($rows as &$row) {
            $sym = strtoupper(trim((string) ($row['symbol'] ?? '')));
            $side = strtoupper(trim((string) ($row['side'] ?? 'LONG')));
            $entryPrice = (float) ($row['entry_price'] ?? 0.0);
            $qty = (float) ($row['quantity'] ?? 0.0);
            $leverage = max(1, (int) ($row['leverage'] ?? 1));
            $margin = (float) ($row['position_size'] ?? 0.0);
            if ($margin <= 0.0 && $entryPrice > 0.0 && $qty > 0.0) {
                $margin = ($entryPrice * $qty) / $leverage;
            }

            $exPos = !empty($row['is_live']) ? ($liveByKey["{$sym}|{$side}"] ?? null) : null;
            $exUnrealized = $exPos?->unrealizedPnl;
            $exMark = ($exPos !== null && isset($exPos->metadata['mark_price']) && is_numeric($exPos->metadata['mark_price']))
                ? (float) $exPos->metadata['mark_price']
                : 0.0;
            $tickerPrice = isset($freshTickers[$sym]) ? (float) $freshTickers[$sym]->price : 0.0;

            $markPrice = $exMark > 0.0
                ? $exMark
                : ($tickerPrice > 0.0 ? $tickerPrice : (float) ($row['current_price'] ?? $entryPrice));

            $row['mark_price'] = $markPrice;
            if ($markPrice > 0.0) {
                $row['current_price'] = $markPrice;
            }
            $row['exchange_unrealized_pnl'] = $exUnrealized !== null ? round($exUnrealized, 4) : null;

            $grossCalc = ($entryPrice > 0.0 && $markPrice > 0.0 && $qty > 0.0)
                ? $costs->realizedPnlUsdt($side, $entryPrice, $markPrice, $qty)
                : (float) ($row['unrealized_gross_usdt'] ?? 0.0);
            $grossUsdt = $exUnrealized !== null ? $exUnrealized : $grossCalc;

            $openFee = isset($row['open_fee']) ? -abs((float) $row['open_fee']) : $costs->openFeeUsdt($entryPrice * $qty);
            $estCloseFee = ($markPrice > 0.0 && $qty > 0.0) ? $costs->closeFeeUsdt($markPrice * $qty) : 0.0;
            $fundingFee = (float) ($row['funding_fee'] ?? 0.0);
            $totalFees = $openFee + $estCloseFee + $fundingFee;
            $netUsdt = $costs->positionPnlUsdt($grossUsdt, $openFee, $estCloseFee, $fundingFee);

            $row['estimated_close_fee'] = round($estCloseFee, 6);
            $row['total_fees'] = round($totalFees, 6);
            $row['unrealized_gross_usdt'] = round($grossUsdt, 4);
            $row['unrealized_net_usdt'] = round($netUsdt, 4);
            if ($margin > 0.0) {
                $row['leveraged_pnl_percent'] = round(($grossUsdt / $margin) * 100.0, 4);
            }
        }
        unset($row);

        return $rows;
    }

    private function buildLogs(): array
    {
        $limit = (int) ($_GET['log_limit'] ?? 80);
        $level = (string) ($_GET['log_level'] ?? 'all');
        $source = (string) ($_GET['log_source'] ?? 'all');
        $label = (string) ($_GET['log_label'] ?? 'all');

        return $this->logs->recentSplit($limit, $level, $source, $label);
    }

    private function buildBalances(): array
    {
        $paperInitial = (float) $this->config->get(
            'trading.paper.initial_balance',
            $this->config->get(
                'trading.paper_initial_balance',
                $this->config->get('trading.paper.virtual_equity', $this->config->get('trading.initial_balance', 1000.0))
            )
        );
        if ($paperInitial <= 0) {
            $paperInitial = 1000.0;
        }
        $paper = $this->dashboard->paperEquity($paperInitial);
        $cash = round(((float) ($paper['initial_balance'] ?? 0)) + ((float) ($paper['closed_pnl_usdt'] ?? 0)), 4);

        $liveFlag = (bool) $this->config->get('trading.live.enabled', $this->config->get('trading.live_enabled', false));
        $tradingMode = strtolower((string) $this->config->get('trading.trading_mode', $this->config->get('trading.mode', 'paper')));
        $killSwitchActive = $this->app->services()->tradingModeResolver()->killSwitchActive();
        $liveBookActive = $liveFlag && $tradingMode !== 'disabled' && !$killSwitchActive;
        $liveOrdersReady = $this->app->services()->tradingModeResolver()->canExecuteLiveOrders();

        $liveBalance = $this->liveExchangeBalance();
        $liveBalance['live_enabled'] = $liveBookActive;
        $liveBalance['disabled'] = !$liveBookActive && !($liveBalance['available'] ?? false);
        $liveBalance['orders_enabled'] = $liveOrdersReady;

        return [
            'live' => $liveBalance,
            'paper' => array_merge($paper, [
                'available' => true,
                'asset' => 'USDT',
                'available_usdt' => $cash,
                'total_usdt' => (float) ($paper['equity'] ?? $cash),
                'unrealized_pnl' => (float) ($paper['open_pnl_usdt'] ?? 0),
                'margin_balance' => (float) ($paper['equity'] ?? $cash),
            ]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toobitAssets(): array
    {
        return [];
    }

    private function liveExchangeBalance(): array
    {
        if ($this->exchange instanceof UnsupportedExchange) {
            return [
                'available' => false,
                'asset' => 'USDT',
                'available_usdt' => null,
                'total_usdt' => null,
                'error' => 'Toobit API key/secret are not configured.',
            ];
        }

        try {
            $balance = $this->exchange->getBalance();

            return [
                'available' => true,
                'asset' => $balance->asset,
                'available_usdt' => round($balance->available, 4),
                'total_usdt' => round($balance->total, 4),
                'available_balance' => round($balance->available, 4),
                'wallet_balance' => round($balance->total, 4),
                'margin_balance' => round($balance->total, 4),
                'error' => null,
            ];
        } catch (Throwable $exception) {
            return [
                'available' => false,
                'asset' => 'USDT',
                'available_usdt' => null,
                'total_usdt' => null,
                'error' => $exception->getMessage(),
            ];
        }
    }

    private function respondUnauthorized(): void
    {
        http_response_code(401);
        header('Content-Type: text/html; charset=utf-8');
        echo <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Trading Bot Dashboard</title>
<style>
*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0a0e17;color:#eef2ff;font-family:system-ui,sans-serif;padding:1.5rem}
.card{width:min(420px,100%);padding:2rem;border-radius:20px;background:rgba(255,255,255,.04);border:1px solid rgba(255,255,255,.08);box-shadow:0 24px 80px rgba(0,0,0,.35)}
h1{margin:0 0 .5rem;font-size:1.4rem}p{margin:0 0 1rem;color:#94a3b8;line-height:1.5}
input{width:100%;padding:.85rem 1rem;border-radius:12px;border:1px solid rgba(255,255,255,.12);background:rgba(0,0,0,.25);color:#fff}
button{margin-top:1rem;width:100%;padding:.85rem;border:0;border-radius:12px;background:linear-gradient(135deg,#14b8a6,#6366f1);color:#fff;font-weight:600;cursor:pointer}
</style>
</head>
<body>
<form class="card" method="get">
<h1>Dashboard Access</h1>
<p>Enter your dashboard token to continue.</p>
<input type="password" name="token" placeholder="Dashboard token" required autofocus>
<button type="submit">Open Dashboard</button>
</form>
</body>
</html>
HTML;
    }

    private function respondJson(array $payload): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        echo $json === false ? '{"error":"encode_failed"}' : $json;
    }

    private function respondHtml(array $payload): void
    {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');

        $initial = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $token = htmlspecialchars(trim((string) ($_GET['token'] ?? '')), ENT_QUOTES, 'UTF-8');
        $assetBase = 'assets';
        $assetDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets';
        $jsVer = is_file($assetDir . DIRECTORY_SEPARATOR . 'dashboard.js')
            ? (string) filemtime($assetDir . DIRECTORY_SEPARATOR . 'dashboard.js')
            : '1';
        $cssVer = is_file($assetDir . DIRECTORY_SEPARATOR . 'dashboard.css')
            ? (string) filemtime($assetDir . DIRECTORY_SEPARATOR . 'dashboard.css')
            : '1';
        $strategyFilter = PerformanceReportRepository::normalizeStrategy(
            (string) (($payload['meta']['strategy_filter'] ?? 'all'))
        );
        $strategyOptions = '<option value="all"' . ($strategyFilter === 'all' ? ' selected' : '') . '>All strategies</option>';
        foreach (($payload['strategies_meta'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $slug = htmlspecialchars((string) ($row['slug'] ?? ''), ENT_QUOTES, 'UTF-8');
            $name = htmlspecialchars((string) ($row['name'] ?? $slug), ENT_QUOTES, 'UTF-8');
            if ($slug === '') {
                continue;
            }
            $label = $name . (empty($row['enabled']) ? ' (off)' : '');
            $selected = $strategyFilter === (string) ($row['slug'] ?? '') ? ' selected' : '';
            $strategyOptions .= '<option value="' . $slug . '"' . $selected . '>' . $label . '</option>';
        }

        echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Trading Bot Dashboard</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:ital,opsz,wght@0,9..40,400;0,9..40,500;0,9..40,600;0,9..40,700;1,9..40,400&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="{$assetBase}/dashboard.css?v={$cssVer}">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js" defer></script>
<script defer src="{$assetBase}/dashboard.js?v={$jsVer}"></script>
</head>
<body>
<div class="bg-grid"></div>
<div class="bg-glow bg-glow-a"></div>
<div class="bg-glow bg-glow-b"></div>
<div id="app" class="app-shell">
<header class="topbar">
<div class="brand">
<div class="brand-mark">TB</div>
<div>
<h1>Trading Command Center</h1>
<p class="subtitle">Live performance from your database</p>
</div>
</div>
<div class="topbar-actions">
<div id="data-mode-filter" class="mode-filter" role="group" aria-label="Data mode filter">
<button type="button" class="mode-btn" data-mode="all">All</button>
<button type="button" class="mode-btn" data-mode="live">Live</button>
<button type="button" class="mode-btn" data-mode="sim">Sim</button>
</div>
<label class="strategy-filter" for="strategy-filter">
<span class="muted">Strategy</span>
<select id="strategy-filter" aria-label="Strategy filter">
{$strategyOptions}
</select>
</label>
<span id="mode-badge" class="badge"></span>
<span id="updated-at" class="muted"></span>
<button id="settings-btn" type="button" class="icon-btn" title="Settings / تنظیمات" aria-label="Settings">
<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 15.5a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7Z" stroke="currentColor" stroke-width="1.7"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.604.852.997 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1Z" stroke="currentColor" stroke-width="1.7"/></svg>
</button>
<button id="refresh-btn" type="button" class="ghost-btn">Refresh</button>
</div>
</header>
<section id="balance-stats" class="hero-grid hero-grid-balances"></section>
<section id="hero-stats" class="hero-grid"></section>
<section class="panel-grid">
<div class="panel panel-wide">
<div class="panel-head"><h2>Equity Curve</h2><span class="muted">30-day cumulative leveraged PnL %</span></div>
<div class="chart-wrap"><canvas id="equity-chart"></canvas></div>
</div>
<div class="panel">
<div class="panel-head"><h2>Strategy Mix</h2><span class="muted">Realized PnL by strategy</span></div>
<div class="chart-wrap chart-wrap-donut"><canvas id="strategy-chart"></canvas></div>
</div>
</section>
<section class="panel panel-full">
<div class="panel-head"><h2>Open Positions</h2><span id="open-count" class="pill"></span><span id="open-live" class="pill live-pill" hidden>LIVE</span></div>
<div id="open-positions" class="table-scroll"></div>
</section>
<section class="panel panel-full">
<div class="panel-head"><h2>Strategy Leaderboard</h2></div>
<div id="strategy-board" class="table-scroll"></div>
</section>
<section class="panel-grid">
<div class="panel">
<div class="panel-head"><h2>Symbol Performance</h2></div>
<div id="symbol-board" class="symbol-grid"></div>
</div>
<div class="panel">
<div class="panel-head"><h2>Activity Feed</h2></div>
<div id="activity-feed" class="feed"></div>
</div>
</section>
<section class="panel">
<div class="panel-head"><h2>AI Reviews</h2></div>
<div id="ai-reviews" class="table-scroll"></div>
</section>
<section class="panel">
<div class="panel-head"><h2>Cursor Model Probe</h2><span class="muted">Independent per-model analysis (no trades)</span></div>
<div class="cursor-probe-controls">
<label for="cursor-probe-symbol"><span class="muted">Symbol</span>
<select id="cursor-probe-symbol" aria-label="Probe symbol"></select>
</label>
<label for="cursor-probe-timeframe"><span class="muted">TF</span>
<select id="cursor-probe-timeframe" aria-label="Probe timeframe"></select>
</label>
<button type="button" class="ghost-btn" id="cursor-probe-run">Run probe</button>
</div>
<div id="cursor-api-models" class="cursor-api-models muted">Loading Cursor API models…</div>
<div id="cursor-probe-status" class="muted cursor-probe-status"></div>
<div id="cursor-probe-results" class="cursor-probe-results"></div>
</section>
<section class="panel">
<div class="panel-head"><h2>Cursor Checks</h2><span class="muted">Per-model review of strategy signals</span></div>
<div id="cursor-checks" class="table-scroll"></div>
</section>
<section class="panel">
<div class="panel-head panel-head-trades">
<h2>Recent Closed Trades</h2>
<div class="trades-toolbar">
<label class="trades-per-page" for="trades-ai-filter">
<span class="muted">AI</span>
<select id="trades-ai-filter" aria-label="AI trade filter">
<option value="all" selected>All</option>
<option value="ai">AI-touched</option>
<option value="non_ai">Non-AI</option>
</select>
</label>
<label class="trades-per-page" for="trades-per-page">
<span class="muted">Per page</span>
<select id="trades-per-page" aria-label="Trades per page">
<option value="10" selected>10</option>
<option value="20">20</option>
<option value="50">50</option>
<option value="all">ALL</option>
</select>
</label>
<div class="trades-pager" id="trades-pager" hidden>
<button type="button" id="trades-prev" class="ghost-btn" aria-label="Previous page">Prev</button>
<span id="trades-page-label" class="muted"></span>
<button type="button" id="trades-next" class="ghost-btn" aria-label="Next page">Next</button>
</div>
</div>
</div>
<div id="recent-trades" class="table-scroll"></div>
</section>
<section class="panel panel-logs">
<div class="panel-head">
<h2>System Logs</h2>
<div class="log-filters" id="log-filters">
<select id="log-level" aria-label="Log level">
<option value="all">All levels</option>
<option value="ERROR">Errors</option>
<option value="WARNING">Warnings</option>
<option value="INFO">Info</option>
</select>
<select id="log-source" aria-label="Log source">
<option value="all">App + Cron</option>
<option value="app">App logs</option>
<option value="cron">Cron / PHP errors</option>
</select>
<select id="log-label" aria-label="Log label">
<option value="all">All labels</option>
<option value="open_position_ws">Open position WS</option>
<option value="ai_strategy">Ai strategy</option>
<option value="ai_analyst">AI analyst</option>
<option value="cursor_position_check">Cursor check</option>
<option value="cursor_worker">Cursor worker</option>
<option value="cursor_model:grok">Cursor Grok</option>
<option value="cursor_model:opus">Cursor Opus</option>
<option value="cursor_model:gpt56-sol">Cursor GPT-5.6 Sol</option>
<option value="cursor_model:sonnet4">Cursor Sonnet 4</option>
<option value="non_ai">Non-AI</option>
</select>
<button type="button" id="log-refresh-btn" class="ghost-btn">Reload logs</button>
</div>
</div>
<p class="muted log-hint">Live and paper write to separate log files. Shared filters apply to both streams. Enable Extra system logs in Settings to keep verbose cron INFO after daily caps.</p>
<div class="panel-grid panel-grid-logs">
<div class="log-book">
<div class="panel-head"><h2>Live logs</h2><span id="live-logs-count" class="pill"></span></div>
<div id="live-logs" class="log-stream"></div>
</div>
<div class="log-book">
<div class="panel-head"><h2>Paper logs</h2><span id="paper-logs-count" class="pill"></span></div>
<div id="paper-logs" class="log-stream"></div>
</div>
</div>
</section>
</div>
<div id="settings-modal-root"></div>
<script id="dashboard-bootstrap" type="application/json">{$initial}</script>
<script>window.__DASHBOARD_TOKEN__ = "{$token}";</script>
</body>
</html>
HTML;
    }
}
