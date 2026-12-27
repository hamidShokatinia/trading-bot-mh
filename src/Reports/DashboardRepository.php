<?php

declare(strict_types=1);

namespace TradingBot\Reports;

use PDO;
use TradingBot\Ai\CursorModelCatalog;
use TradingBot\Ai\CursorPositionCheckRepository;
use TradingBot\Strategies\StrategyEnablement;
use TradingBot\Support\AppTime;
use TradingBot\Support\Config;
use TradingBot\Trading\ToobitFuturesCostModel;

final class DashboardRepository
{
    private readonly StrategyEnablement $enablement;
    private readonly Config $config;
    private ?CursorPositionCheckRepository $cursorChecks = null;

    public function __construct(
        private readonly PDO $pdo,
        Config|StrategyEnablement|null $configOrEnablement = null,
    ) {
        if ($configOrEnablement instanceof StrategyEnablement) {
            $this->enablement = $configOrEnablement;
            $this->config = new Config([]);
        } elseif ($configOrEnablement instanceof Config) {
            $this->enablement = new StrategyEnablement($configOrEnablement, $this->pdo);
            $this->config = $configOrEnablement;
        } else {
            $this->config = new Config([]);
            $this->enablement = new StrategyEnablement($this->config, $this->pdo);
        }
    }

    public function recentTrades(int $limit = 30, string $mode = 'all', string $strategy = 'all'): array
    {
        $limit = max(1, min(2000, $limit));
        $mode = PerformanceReportRepository::normalizeMode($mode);
        $strategy = PerformanceReportRepository::normalizeStrategy($strategy);
        $modeSql = $this->executionModeSql($mode);
        $strategySql = $this->strategySlugSql($strategy);
        $cursorSql = $this->cursorPositionFilterSql($strategy, 'p');
        $sql = <<<SQL
SELECT
    p.id,
    p.symbol,
    p.side,
    p.timeframe,
    p.status,
    p.result,
    COALESCE(p.leveraged_pnl_percent, 0) AS leveraged_pnl_percent,
    p.realized_pnl_usdt,
    p.position_pnl_usdt,
    p.open_fee,
    p.close_fee,
    p.funding_fee,
    p.leverage,
    p.risk_reward,
    p.entry_price,
    p.close_price,
    p.current_price,
    p.stop_loss,
    p.take_profit,
    p.quantity,
    p.position_size,
    p.closed_at,
    p.created_at,
    p.experiment_key,
    CASE
        WHEN p.exchange_order_id IS NOT NULL AND p.exchange_order_id <> '' AND LOWER(COALESCE(p.experiment_key, '')) NOT LIKE 'sim:%' THEN 'live'
        ELSE 'paper'
    END AS mode,
    CASE
        WHEN p.exchange_order_id IS NOT NULL AND p.exchange_order_id <> '' AND LOWER(COALESCE(p.experiment_key, '')) NOT LIKE 'sim:%' THEN 1
        ELSE 0
    END AS is_live,
    COALESCE(p.ai_reviewed, 0) AS ai_reviewed,
    p.ai_decision,
    COALESCE(p.ai_adjusted, 0) AS ai_adjusted,
    p.ai_labels_json,
    p.ai_rationale,
    s.name AS strategy,
    s.slug AS strategy_slug
FROM positions p
INNER JOIN strategies s
    ON s.id = p.strategy_id
WHERE p.status <> 'OPEN'
{$strategySql}
{$cursorSql}
{$modeSql}
ORDER BY COALESCE(p.closed_at, p.updated_at) DESC, p.id DESC
LIMIT {$limit}
SQL;

        $stmt = $this->pdo->query($sql);
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);

        $costs = ToobitFuturesCostModel::standard();

        return array_map(static function (array $row) use ($costs): array {
            $labels = [];
            if (!empty($row['ai_labels_json'])) {
                $decoded = json_decode((string) $row['ai_labels_json'], true);
                $labels = is_array($decoded) ? $decoded : [];
            }

            $closePrice = isset($row['close_price']) && (float) $row['close_price'] > 0
                ? (float) $row['close_price']
                : (
                    $row['status'] === 'TP_HIT' && isset($row['take_profit']) && (float) $row['take_profit'] > 0
                        ? (float) $row['take_profit']
                        : (
                            $row['status'] === 'SL_HIT' && isset($row['stop_loss']) && (float) $row['stop_loss'] > 0
                                ? (float) $row['stop_loss']
                                : (float) ($row['current_price'] ?? $row['entry_price'] ?? 0)
                        )
                );

            $side = (string) ($row['side'] ?? '');
            $entry = (float) ($row['entry_price'] ?? 0);
            $positionSize = (float) ($row['position_size'] ?? 0);
            $quantity = (float) ($row['quantity'] ?? 0);
            $leverage = max(1, (int) ($row['leverage'] ?? 1));
            if ($quantity <= 0.0 && $entry > 0.0 && $positionSize > 0.0) {
                $quantity = ($positionSize * $leverage) / $entry;
            }
            $leveragedPnlPct = (float) ($row['leveraged_pnl_percent'] ?? 0);

            $openFee = isset($row['open_fee']) && $row['open_fee'] !== null
                ? -abs((float) $row['open_fee'])
                : ($entry > 0.0 && $quantity > 0.0 ? $costs->openFeeUsdt($entry * $quantity) : 0.0);
            $closeFee = isset($row['close_fee']) && $row['close_fee'] !== null
                ? -abs((float) $row['close_fee'])
                : ($closePrice > 0.0 && $quantity > 0.0 ? $costs->closeFeeUsdt($closePrice * $quantity) : 0.0);
            $rawFundingFee = (float) ($row['funding_fee'] ?? 0.0);
            $fundingFee = $rawFundingFee > 0.0 ? -$rawFundingFee : $rawFundingFee;
            $totalFees = $openFee + $closeFee + $fundingFee;
            $breakEvenPrice = $costs->breakEvenPrice($side, $entry, $quantity, $openFee, $fundingFee);

            if (isset($row['realized_pnl_usdt']) && $row['realized_pnl_usdt'] !== null) {
                $grossPnl = (float) $row['realized_pnl_usdt'];
            } elseif ($quantity > 0.0 && $closePrice > 0.0 && $entry > 0.0) {
                $grossPnl = $costs->realizedPnlUsdt($side, $entry, $closePrice, $quantity);
            } else {
                $grossPnl = 0.0;
            }

            // Net realized PnL after trading fees & funding takes priority.
            if (isset($row['position_pnl_usdt']) && $row['position_pnl_usdt'] !== null) {
                $netPnl = (float) $row['position_pnl_usdt'];
            } elseif ($grossPnl != 0.0) {
                $netPnl = $costs->positionPnlUsdt($grossPnl, $openFee, $closeFee, $fundingFee);
            } elseif ($positionSize > 0 && $leveragedPnlPct != 0.0) {
                $netPnl = round($positionSize * ($leveragedPnlPct / 100.0), 4);
            } else {
                $netPnl = $totalFees;
            }

            $closeReason = (string) ($row['status'] ?? '');
            if ($closeReason === '' || $closeReason === 'OPEN') {
                $closeReason = $row['result'] !== null && $row['result'] !== ''
                    ? (string) $row['result']
                    : 'MANUAL';
            }

            $openedAt = (string) ($row['created_at'] ?? '');
            $closedAt = $row['closed_at'] !== null ? (string) $row['closed_at'] : null;
            $durationSeconds = null;
            $durationFormatted = null;
            if ($openedAt !== '' && $closedAt !== null) {
                $openTs = strtotime($openedAt);
                $closeTs = strtotime($closedAt);
                if ($openTs !== false && $closeTs !== false && $closeTs >= $openTs) {
                    $durationSeconds = $closeTs - $openTs;
                    $h = (int) floor($durationSeconds / 3600);
                    $m = (int) floor(($durationSeconds % 3600) / 60);
                    $s = (int) ($durationSeconds % 60);
                    if ($h > 0) {
                        $durationFormatted = sprintf('%dh %02dm', $h, $m);
                    } elseif ($m > 0) {
                        $durationFormatted = sprintf('%dm %02ds', $m, $s);
                    } else {
                        $durationFormatted = sprintf('%ds', $s);
                    }
                }
            }

            return [
                'id' => (int) ($row['id'] ?? 0),
                'symbol' => (string) ($row['symbol'] ?? ''),
                'side' => $side,
                'timeframe' => (string) ($row['timeframe'] ?? ''),
                'status' => (string) ($row['status'] ?? ''),
                'result' => $row['result'] !== null ? (string) $row['result'] : null,
                'leveraged_pnl_percent' => $leveragedPnlPct,
                'pnl_percent' => $leveragedPnlPct,
                'realized_pnl_usdt' => round($netPnl, 4),
                'net_pnl_usdt' => round($netPnl, 4),
                'gross_pnl_usdt' => round($grossPnl, 4),
                'pnl' => round($netPnl, 4),
                'open_fee' => round($openFee, 6),
                'close_fee' => round($closeFee, 6),
                'funding_fee' => round($fundingFee, 6),
                'total_fees' => round($totalFees, 6),
                'break_even_price' => round($breakEvenPrice, 8),
                'leverage' => (int) ($row['leverage'] ?? 0),
                'entry_price' => $entry,
                'close_price' => $closePrice > 0 ? $closePrice : null,
                'exit_price' => $closePrice > 0 ? $closePrice : null,
                'stop_loss' => isset($row['stop_loss']) && (float) $row['stop_loss'] > 0 ? (float) $row['stop_loss'] : null,
                'take_profit' => isset($row['take_profit']) && (float) $row['take_profit'] > 0 ? (float) $row['take_profit'] : null,
                'risk_reward' => isset($row['risk_reward']) && (float) $row['risk_reward'] > 0 ? (float) $row['risk_reward'] : null,
                'close_reason' => $closeReason,
                'position_size' => $positionSize,
                'quantity' => $quantity,
                'size' => $quantity > 0 ? $quantity : $positionSize,
                'closed_at' => $closedAt,
                'opened_at' => $openedAt,
                'duration_seconds' => $durationSeconds,
                'duration_formatted' => $durationFormatted,
                'experiment_key' => (string) ($row['experiment_key'] ?? 'live'),
                'mode' => (string) ($row['mode'] ?? 'paper'),
                'is_live' => (int) ($row['is_live'] ?? 0) === 1,
                'ai_reviewed' => (int) ($row['ai_reviewed'] ?? 0) === 1,
                'ai_decision' => $row['ai_decision'] !== null ? (string) $row['ai_decision'] : null,
                'ai_adjusted' => (int) ($row['ai_adjusted'] ?? 0) === 1,
                'ai_labels' => $labels,
                'ai_rationale' => $row['ai_rationale'] !== null ? (string) $row['ai_rationale'] : null,
                'strategy' => (string) ($row['strategy'] ?? ''),
                'strategy_slug' => (string) ($row['strategy_slug'] ?? ''),
            ];
        }, $rows ?: []);
    }

    public function dailyPnl(int $days = 30, string $mode = 'all', string $strategy = 'all'): array
    {
        $days = max(7, min(90, $days));
        $mode = PerformanceReportRepository::normalizeMode($mode);
        $strategy = PerformanceReportRepository::normalizeStrategy($strategy);
        $modeSql = $this->executionModeSql($mode);
        $strategySql = $this->strategySlugSql($strategy);
        $cursorSql = $this->cursorPositionFilterSql($strategy, 'p');
        $joinSql = ($strategy === 'all' || CursorModelCatalog::isCursorSlug($strategy))
            ? ''
            : 'INNER JOIN strategies s ON s.id = p.strategy_id';
        $sql = <<<SQL
SELECT
    DATE(COALESCE(p.closed_at, p.updated_at)) AS day,
    COUNT(*) AS trades,
    COALESCE(SUM(p.result = 'WIN'), 0) AS wins,
    COALESCE(SUM(p.result = 'LOSS'), 0) AS losses,
    ROUND(COALESCE(SUM(COALESCE(p.leveraged_pnl_percent, 0)), 0), 4) AS pnl,
    ROUND(COALESCE(SUM(COALESCE(p.position_pnl_usdt, p.realized_pnl_usdt, 0)), 0), 4) AS pnl_usdt
FROM positions p
{$joinSql}
WHERE p.status <> 'OPEN'
  AND COALESCE(p.closed_at, p.updated_at) >= DATE_SUB(CURDATE(), INTERVAL {$days} DAY)
{$strategySql}
{$cursorSql}
{$modeSql}
GROUP BY DATE(COALESCE(p.closed_at, p.updated_at))
ORDER BY day ASC
SQL;

        $stmt = $this->pdo->query($sql);
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);

        $cumulative = 0.0;
        $cumulativeUsdt = 0.0;
        $series = [];

        foreach ($rows ?: [] as $row) {
            $pnl = (float) ($row['pnl'] ?? 0);
            $pnlUsdt = (float) ($row['pnl_usdt'] ?? 0);
            $trades = (int) ($row['trades'] ?? 0);
            $wins = (int) ($row['wins'] ?? 0);
            $cumulative += $pnl;
            $cumulativeUsdt += $pnlUsdt;
            $series[] = [
                'day' => (string) ($row['day'] ?? ''),
                'trades' => $trades,
                'wins' => $wins,
                'losses' => (int) ($row['losses'] ?? 0),
                'win_rate' => $trades > 0 ? round((100.0 * $wins) / $trades, 1) : 0.0,
                'pnl' => $pnl,
                'pnl_percent' => $pnl,
                'pnl_usdt' => $pnlUsdt,
                'cumulative_pnl' => round($cumulative, 4),
                'cumulative_usdt' => round($cumulativeUsdt, 4),
            ];
        }

        return $series;
    }

    public function todayLiveStats(): array
    {
        return $this->todayBookStats('live');
    }

    public function todayBookStats(string $mode = 'live', string $strategy = 'all'): array
    {
        $mode = PerformanceReportRepository::normalizeMode($mode);
        $strategy = PerformanceReportRepository::normalizeStrategy($strategy);
        $modeSql = $this->executionModeSql($mode === 'all' ? 'all' : $mode);
        $strategySql = $this->strategySlugSql($strategy);
        $cursorSql = $this->cursorPositionFilterSql($strategy, 'p');
        $joinSql = ($strategy === 'all' || CursorModelCatalog::isCursorSlug($strategy))
            ? ''
            : 'INNER JOIN strategies s ON s.id = p.strategy_id';
        $sql = <<<SQL
SELECT
    COUNT(*) AS closed_count,
    COALESCE(SUM(p.result = 'WIN'), 0) AS wins,
    COALESCE(SUM(p.result = 'LOSS'), 0) AS losses,
    ROUND(COALESCE(SUM(COALESCE(p.leveraged_pnl_percent, 0)), 0), 4) AS leveraged_pnl_sum,
    ROUND(COALESCE(SUM(COALESCE(p.position_pnl_usdt, p.realized_pnl_usdt, 0)), 0), 4) AS realized_usdt_sum
FROM positions p
{$joinSql}
WHERE p.status <> 'OPEN'
  AND COALESCE(p.closed_at, p.updated_at) >= :since
{$strategySql}
{$cursorSql}
{$modeSql}
SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['since' => AppTime::startOfDay()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $this->normalizeBookStats(is_array($row) ? $row : []);
    }

    /**
     * Closed-trade stats for one book between two timestamps.
     *
     * @return array{closed_count: int, wins: int, losses: int, leveraged_pnl_sum: float, realized_usdt_sum: float}
     */
    public function bookStatsBetween(string $mode, string $since, string $until, string $strategy = 'all'): array
    {
        $mode = PerformanceReportRepository::normalizeMode($mode);
        $strategy = PerformanceReportRepository::normalizeStrategy($strategy);
        $modeSql = $this->executionModeSql($mode === 'all' ? 'all' : $mode);
        $strategySql = $this->strategySlugSql($strategy);
        $cursorSql = $this->cursorPositionFilterSql($strategy, 'p');
        $joinSql = ($strategy === 'all' || CursorModelCatalog::isCursorSlug($strategy))
            ? ''
            : 'INNER JOIN strategies s ON s.id = p.strategy_id';
        $sql = <<<SQL
SELECT
    COUNT(*) AS closed_count,
    COALESCE(SUM(p.result = 'WIN'), 0) AS wins,
    COALESCE(SUM(p.result = 'LOSS'), 0) AS losses,
    ROUND(COALESCE(SUM(COALESCE(p.leveraged_pnl_percent, 0)), 0), 4) AS leveraged_pnl_sum,
    ROUND(COALESCE(SUM(COALESCE(p.position_pnl_usdt, p.realized_pnl_usdt, 0)), 0), 4) AS realized_usdt_sum
FROM positions p
{$joinSql}
WHERE p.status <> 'OPEN'
  AND COALESCE(p.closed_at, p.updated_at) >= :since
  AND COALESCE(p.closed_at, p.updated_at) < :until
{$strategySql}
{$cursorSql}
{$modeSql}
SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['since' => $since, 'until' => $until]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $this->normalizeBookStats(is_array($row) ? $row : []);
    }

    public function openCount(string $mode = 'all'): int
    {
        $mode = PerformanceReportRepository::normalizeMode($mode);
        $modeSql = $this->executionModeSql($mode === 'all' ? 'all' : $mode);
        $sql = 'SELECT COUNT(*) FROM positions p WHERE p.status = \'OPEN\'' . $modeSql;
        $stmt = $this->pdo->query($sql);

        return (int) (($stmt === false ? false : $stmt->fetchColumn()) ?: 0);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{closed_count: int, wins: int, losses: int, leveraged_pnl_sum: float, realized_usdt_sum: float}
     */
    private function normalizeBookStats(array $row): array
    {
        return [
            'closed_count' => (int) ($row['closed_count'] ?? 0),
            'wins' => (int) ($row['wins'] ?? 0),
            'losses' => (int) ($row['losses'] ?? 0),
            'leveraged_pnl_sum' => (float) ($row['leveraged_pnl_sum'] ?? 0),
            'realized_usdt_sum' => (float) ($row['realized_usdt_sum'] ?? 0),
        ];
    }

    public function paperEquity(float $initialBalance, string $book = 'sim'): array
    {
        $normalized = match (strtolower(trim($book))) {
            'live' => 'live',
            default => 'sim',
        };
        $modeSql = $this->executionModeSql($normalized);
        $closedSql = <<<SQL
SELECT ROUND(COALESCE(SUM(COALESCE(p.position_pnl_usdt, p.realized_pnl_usdt, 0)), 0), 4) AS closed_pnl
FROM positions p
WHERE p.status <> 'OPEN'
{$modeSql}
SQL;
        $openSql = <<<SQL
SELECT
    ROUND(COALESCE(SUM(
        CASE
            WHEN p.quantity IS NOT NULL AND p.quantity > 0 AND p.entry_price > 0
            THEN (
                CASE WHEN UPPER(p.side) = 'SHORT'
                    THEN (p.entry_price - COALESCE(NULLIF(p.current_price, 0), p.entry_price)) * p.quantity
                    ELSE (COALESCE(NULLIF(p.current_price, 0), p.entry_price) - p.entry_price) * p.quantity
                END
                - ABS(COALESCE(p.open_fee, p.entry_price * p.quantity * 0.0006))
                - ABS(COALESCE(NULLIF(p.current_price, 0), p.entry_price) * p.quantity * 0.0006)
                + COALESCE(p.funding_fee, 0)
            )
            ELSE (
                COALESCE(p.position_size, 0) * COALESCE(p.leveraged_pnl_percent, 0) / 100
                - ABS(COALESCE(p.open_fee, 0))
            )
        END
    ), 0), 4) AS open_pnl
FROM positions p
WHERE p.status = 'OPEN'
{$modeSql}
SQL;

        $closedStmt = $this->pdo->query($closedSql);
        $openStmt = $this->pdo->query($openSql);
        $closedPnl = (float) (($closedStmt === false ? false : $closedStmt->fetchColumn()) ?: 0);
        $openPnl = (float) (($openStmt === false ? false : $openStmt->fetchColumn()) ?: 0);
        $initial = round($initialBalance, 4);
        $equity = round($initial + $closedPnl + $openPnl, 4);

        return [
            'initial_balance' => $initial,
            'closed_pnl_usdt' => round($closedPnl, 4),
            'open_pnl_usdt' => round($openPnl, 4),
            'equity' => $equity,
        ];
    }

    public function strategiesMeta(): array
    {
        $labels = [
            'martingale' => 'Martingale DCA',
            'ny_session' => 'NY Session',
        ];

        $versions = [
            'martingale' => '1.0.0',
            'ny_session' => '1.0.0',
        ];

        $bySlug = [];
        try {
            $stmt = $this->pdo->query(
                'SELECT id, name, slug, description, enabled FROM strategies ORDER BY name ASC'
            );
            $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows ?: [] as $row) {
                $slug = strtolower(trim((string) ($row['slug'] ?? '')));
                if ($slug === '' || !in_array($slug, StrategyEnablement::CATALOG, true)) {
                    continue;
                }
                $dbEnabled = isset($row['enabled']) ? ((int) $row['enabled'] === 1) : true;
                $bySlug[$slug] = [
                    'id' => (int) ($row['id'] ?? 0),
                    'name' => (string) (($row['name'] ?? '') !== '' ? $row['name'] : ($labels[$slug] ?? $slug)),
                    'slug' => $slug,
                    'version' => $versions[$slug] ?? '1.0.0',
                    'kind' => 'strategy',
                    'in_catalog' => true,
                    'enabled' => $dbEnabled && $this->enablement->isEnabled($slug),
                    'live_enabled' => $dbEnabled && $this->enablement->isEnabledForMode($slug, 'live'),
                    'paper_enabled' => $dbEnabled && $this->enablement->isEnabledForMode($slug, 'paper'),
                    'description' => $row['description'] !== null ? (string) $row['description'] : null,
                ];
            }
        } catch (\Throwable) {
            $bySlug = [];
        }

        foreach (StrategyEnablement::CATALOG as $slug) {
            if (isset($bySlug[$slug])) {
                continue;
            }
            $bySlug[$slug] = [
                'id' => 0,
                'name' => $labels[$slug] ?? $slug,
                'slug' => $slug,
                'version' => $versions[$slug] ?? '2.0.0',
                'kind' => 'strategy',
                'in_catalog' => true,
                'enabled' => $this->enablement->isEnabled($slug),
                'live_enabled' => $this->enablement->isEnabledForMode($slug, 'live'),
                'paper_enabled' => $this->enablement->isEnabledForMode($slug, 'paper'),
                'description' => null,
            ];
        }

        $mapped = array_values($bySlug);
        usort($mapped, static function (array $a, array $b): int {
            $aCat = !empty($a['in_catalog']) ? 0 : 1;
            $bCat = !empty($b['in_catalog']) ? 0 : 1;
            if ($aCat !== $bCat) {
                return $aCat <=> $bCat;
            }
            if ($a['enabled'] !== $b['enabled']) {
                return $a['enabled'] ? -1 : 1;
            }

            return strcmp((string) $a['name'], (string) $b['name']);
        });

        return $mapped;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recentCursorChecks(int $limit = 16, string $mode = 'all', string $strategy = 'all'): array
    {
        $limit = max(1, min(50, $limit));
        $mode = PerformanceReportRepository::normalizeMode($mode);
        $book = match ($mode) {
            'live' => 'live',
            'sim' => 'paper',
            default => null,
        };
        $strategy = PerformanceReportRepository::normalizeStrategy($strategy);
        $modelLabel = CursorModelCatalog::isCursorSlug($strategy)
            ? CursorModelCatalog::labelForSlug($strategy)
            : null;

        try {
            $rows = $this->cursorChecks()->listRecent($limit, $book, $modelLabel);
        } catch (\Throwable) {
            return [];
        }

        return array_map(static function (array $row): array {
            $modelsOut = [];
            $models = is_array($row['models'] ?? null) ? $row['models'] : [];
            foreach ($models as $label => $state) {
                if (!is_array($state)) {
                    continue;
                }
                $estimate = is_array($state['estimate'] ?? null) ? $state['estimate'] : [];
                $modelsOut[(string) $label] = [
                    'status' => (string) ($state['status'] ?? ''),
                    'decision' => isset($estimate['decision']) ? (string) $estimate['decision'] : null,
                    'side' => isset($estimate['side']) ? (string) $estimate['side'] : null,
                    'entry' => isset($estimate['entry']) ? $estimate['entry'] : null,
                    'stop_loss' => isset($estimate['stop_loss']) ? $estimate['stop_loss'] : null,
                    'take_profit' => isset($estimate['take_profit']) ? $estimate['take_profit'] : null,
                    'confidence' => isset($estimate['confidence']) ? $estimate['confidence'] : null,
                    'rationale' => isset($estimate['rationale']) ? (string) $estimate['rationale'] : null,
                    'error' => isset($state['error']) ? (string) $state['error'] : (isset($estimate['error']) ? (string) $estimate['error'] : null),
                    'open_skipped' => isset($state['open_skipped']) ? (string) $state['open_skipped'] : null,
                    'opened_position_id' => isset($state['opened_position_id']) ? (int) $state['opened_position_id'] : null,
                ];
            }

            $signal = is_array($row['signal'] ?? null) ? $row['signal'] : [];

            return [
                'id' => (int) ($row['id'] ?? 0),
                'fingerprint' => (string) ($row['fingerprint'] ?? ''),
                'book' => (string) ($row['book'] ?? ''),
                'symbol' => (string) ($row['symbol'] ?? ''),
                'timeframe' => (string) ($row['timeframe'] ?? ''),
                'strategy_slug' => (string) ($row['strategy_slug'] ?? ''),
                'signal_side' => isset($signal['side']) ? (string) $signal['side'] : null,
                'status' => (string) ($row['status'] ?? ''),
                'opened_position_id' => $row['opened_position_id'] ?? null,
                'models' => $modelsOut,
                'created_at' => (string) ($row['created_at'] ?? ''),
                'updated_at' => $row['updated_at'] ?? null,
                'expires_at' => (string) ($row['expires_at'] ?? ''),
            ];
        }, $rows);
    }

    public function activityFeed(int $limit = 12, string $mode = 'all', string $strategy = 'all'): array
    {
        $limit = max(1, min(50, $limit));
        $mode = PerformanceReportRepository::normalizeMode($mode);
        $strategy = PerformanceReportRepository::normalizeStrategy($strategy);
        $modeSql = $this->executionModeSql($mode);
        $strategySql = $this->strategySlugSql($strategy);
        $cursorSql = $this->cursorPositionFilterSql($strategy, 'p');
        $sql = <<<SQL
SELECT
    'open' AS event_type,
    p.id AS position_id,
    p.symbol,
    p.side,
    p.leverage,
    COALESCE(p.leveraged_pnl_percent, 0) AS leveraged_pnl_percent,
    p.created_at AS event_at,
    s.name AS strategy,
    COALESCE(p.ai_reviewed, 0) AS ai_reviewed,
    COALESCE(p.ai_adjusted, 0) AS ai_adjusted
FROM positions p
INNER JOIN strategies s ON s.id = p.strategy_id
WHERE p.status = 'OPEN'
{$strategySql}
{$cursorSql}
{$modeSql}

UNION ALL

SELECT
    'close' AS event_type,
    p.id AS position_id,
    p.symbol,
    p.side,
    p.leverage,
    COALESCE(p.leveraged_pnl_percent, 0) AS leveraged_pnl_percent,
    COALESCE(p.closed_at, p.updated_at) AS event_at,
    s.name AS strategy,
    COALESCE(p.ai_reviewed, 0) AS ai_reviewed,
    COALESCE(p.ai_adjusted, 0) AS ai_adjusted
FROM positions p
INNER JOIN strategies s ON s.id = p.strategy_id
WHERE p.status <> 'OPEN'
  AND COALESCE(p.closed_at, p.updated_at) IS NOT NULL
{$strategySql}
{$cursorSql}
{$modeSql}

ORDER BY event_at DESC
LIMIT {$limit}
SQL;

        $stmt = $this->pdo->query($sql);
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static function (array $row): array {
            return [
                'event_type' => (string) ($row['event_type'] ?? ''),
                'position_id' => (int) ($row['position_id'] ?? 0),
                'symbol' => (string) ($row['symbol'] ?? ''),
                'side' => (string) ($row['side'] ?? ''),
                'leverage' => (int) ($row['leverage'] ?? 0),
                'leveraged_pnl_percent' => (float) ($row['leveraged_pnl_percent'] ?? 0),
                'event_at' => (string) ($row['event_at'] ?? ''),
                'strategy' => (string) ($row['strategy'] ?? ''),
                'ai_reviewed' => (int) ($row['ai_reviewed'] ?? 0) === 1,
                'ai_adjusted' => (int) ($row['ai_adjusted'] ?? 0) === 1,
            ];
        }, $rows ?: []);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recentAiReviews(int $limit = 12, string $strategy = 'all'): array
    {
        $limit = max(1, min(50, $limit));
        $strategy = PerformanceReportRepository::normalizeStrategy($strategy);
        if (CursorModelCatalog::isCursorSlug($strategy)) {
            return [];
        }
        $strategySql = $this->strategySlugSql($strategy, 's');
        $joinSql = $strategy === 'all'
            ? ''
            : 'INNER JOIN strategies s ON s.id = r.strategy_id';
        try {
            $stmt = $this->pdo->query(
                "SELECT r.id, r.symbol, r.timeframe, r.strategy_id, r.ai_decision, r.ai_side, r.ai_confidence,
                        r.labels_json, r.rationale, r.created_at
                 FROM ai_reviews r
                 {$joinSql}
                 WHERE 1 = 1
                 {$strategySql}
                 ORDER BY r.created_at DESC, r.id DESC
                 LIMIT {$limit}"
            );
        } catch (\Throwable) {
            return [];
        }

        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static function (array $row): array {
            $labels = [];
            if (!empty($row['labels_json'])) {
                $decoded = json_decode((string) $row['labels_json'], true);
                $labels = is_array($decoded) ? $decoded : [];
            }

            return [
                'id' => (int) ($row['id'] ?? 0),
                'symbol' => (string) ($row['symbol'] ?? ''),
                'timeframe' => (string) ($row['timeframe'] ?? ''),
                'strategy_id' => (int) ($row['strategy_id'] ?? 0),
                'ai_decision' => (string) ($row['ai_decision'] ?? ''),
                'ai_side' => (string) ($row['ai_side'] ?? ''),
                'ai_confidence' => (int) ($row['ai_confidence'] ?? 0),
                'labels' => $labels,
                'rationale' => $row['rationale'] !== null ? (string) $row['rationale'] : null,
                'created_at' => (string) ($row['created_at'] ?? ''),
            ];
        }, $rows ?: []);
    }

    private function executionModeSql(string $mode, string $alias = 'p'): string
    {
        $mode = PerformanceReportRepository::normalizeMode($mode);
        if ($mode === 'live') {
            return " AND {$alias}.exchange_order_id IS NOT NULL AND {$alias}.exchange_order_id <> '' AND LOWER(COALESCE({$alias}.experiment_key, '')) NOT LIKE 'sim:%'";
        }
        if ($mode === 'sim') {
            return " AND ({$alias}.exchange_order_id IS NULL OR {$alias}.exchange_order_id = '' OR LOWER(COALESCE({$alias}.experiment_key, '')) LIKE 'sim:%')";
        }

        return '';
    }

    private function strategySlugSql(string $strategy, string $alias = 's'): string
    {
        $slugs = PerformanceReportRepository::normalizeStrategies($strategy);
        if ($slugs === []) {
            return '';
        }

        if (count($slugs) === 1) {
            $safe = str_replace("'", "''", $slugs[0]);

            return " AND {$alias}.slug = '{$safe}'";
        }

        $quoted = array_map(
            static fn (string $slug): string => "'" . str_replace("'", "''", $slug) . "'",
            $slugs
        );

        return " AND {$alias}.slug IN (" . implode(', ', $quoted) . ')';
    }

    private function cursorPositionFilterSql(string $strategy, string $alias = 'p'): string
    {
        $strategy = PerformanceReportRepository::normalizeStrategy($strategy);
        if (!CursorModelCatalog::isCursorSlug($strategy)) {
            return '';
        }

        $label = CursorModelCatalog::labelForSlug($strategy);
        if ($label === null) {
            return ' AND 1 = 0';
        }

        $ids = $this->cursorChecks()->openedPositionIdsForModel($label);
        if ($ids === []) {
            return ' AND 1 = 0';
        }

        $safe = implode(',', array_map('intval', $ids));

        return " AND {$alias}.id IN ({$safe})";
    }

    private function cursorModelEnabled(string $label, string $mode): bool
    {
        $entry = $this->config->get('cursor_position_check.models.' . $label, null);
        if ($entry === null && $label === 'auto') {
            return false;
        }
        if (is_string($entry)) {
            return true;
        }
        if (!is_array($entry)) {
            return true;
        }

        $enabled = (bool) ($entry['enabled'] ?? true);
        if ($mode === 'live') {
            return (bool) ($entry['live_enabled'] ?? $enabled);
        }

        return (bool) ($entry['paper_enabled'] ?? $enabled);
    }

    private function cursorChecks(): CursorPositionCheckRepository
    {
        return $this->cursorChecks ??= new CursorPositionCheckRepository($this->pdo);
    }
}
