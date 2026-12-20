<?php

declare(strict_types=1);

namespace TradingBot\Reports;

use PDO;
use TradingBot\Ai\CursorModelCatalog;
use TradingBot\Ai\CursorPositionCheckRepository;
use TradingBot\Strategies\StrategyEnablement;
use TradingBot\Support\Config;
use TradingBot\Trading\ToobitFuturesCostModel;

final class PerformanceReportRepository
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

    public static function normalizeMode(?string $mode): string
    {
        $mode = strtolower(trim((string) $mode));

        return match ($mode) {
            'live' => 'live',
            'sim', 'paper' => 'sim',
            default => 'all',
        };
    }

    public static function normalizeStrategy(?string $strategy): string
    {
        $list = self::normalizeStrategies($strategy);
        if ($list === []) {
            return 'all';
        }

        return implode(',', $list);
    }

    /**
     * @return list<string>
     */
    public static function normalizeStrategies(?string $strategy): array
    {
        $raw = strtolower(trim((string) $strategy));
        if ($raw === '' || $raw === 'all') {
            return [];
        }

        $out = [];
        foreach (explode(',', $raw) as $part) {
            $slug = trim($part);
            if ($slug === '' || $slug === 'all') {
                return [];
            }
            if (in_array($slug, StrategyEnablement::CATALOG, true) && !in_array($slug, $out, true)) {
                $out[] = $slug;
            }
        }

        return $out;
    }

    public function overall(string $mode = 'all', string $strategy = 'all'): array
    {
        $mode = self::normalizeMode($mode);
        $strategy = self::normalizeStrategy($strategy);
        $modeSql = $this->executionModeSql($mode);
        $enabledSql = $strategy === 'all' ? $this->enablement->sqlIn('s') : '';
        $strategySql = $this->strategySlugSql($strategy);
        $cursorSql = $this->cursorPositionFilterSql($strategy, 'p');
        $sql = <<<SQL
SELECT
    COUNT(*) AS total_positions,
    COALESCE(SUM(p.status = 'OPEN'), 0) AS open_positions,
    COALESCE(SUM(p.status <> 'OPEN'), 0) AS closed_positions,
    COALESCE(SUM(p.result = 'WIN'), 0) AS wins,
    COALESCE(SUM(p.result = 'LOSS'), 0) AS losses,
    COALESCE(SUM(p.result = 'BREAKEVEN'), 0) AS breakevens,
    ROUND(
        100 * COALESCE(SUM(p.result = 'WIN'), 0) /
        NULLIF(COALESCE(SUM(p.result IN ('WIN', 'LOSS')), 0), 0),
        2
    ) AS win_rate,
    ROUND(
        COALESCE(SUM(
            CASE
                WHEN p.status = 'OPEN'
                THEN COALESCE(p.leveraged_pnl_percent, 0)
                ELSE 0
            END
        ), 0),
        4
    ) AS unrealized_pnl,
    ROUND(
        COALESCE(SUM(
            CASE
                WHEN p.status <> 'OPEN'
                THEN COALESCE(p.leveraged_pnl_percent, 0)
                ELSE 0
            END
        ), 0),
        4
    ) AS realized_pnl,
    ROUND(
        COALESCE(SUM(
            CASE
                WHEN p.status <> 'OPEN'
                THEN COALESCE(p.position_pnl_usdt, p.realized_pnl_usdt, 0)
                ELSE 0
            END
        ), 0),
        4
    ) AS realized_pnl_usdt,
    ROUND(
        COALESCE(SUM(COALESCE(p.leveraged_pnl_percent, 0)), 0),
        4
    ) AS total_pnl,
    ROUND(
        COALESCE(SUM(COALESCE(p.position_pnl_usdt, p.realized_pnl_usdt, 0)), 0),
        4
    ) AS total_pnl_usdt,
    ROUND(
        COALESCE(AVG(
            CASE
                WHEN p.result = 'WIN'
                THEN p.leveraged_pnl_percent
            END
        ), 0),
        2
    ) AS avg_win,
    ROUND(
        COALESCE(AVG(
            CASE
                WHEN p.result = 'WIN'
                THEN COALESCE(p.position_pnl_usdt, p.realized_pnl_usdt, 0)
            END
        ), 0),
        2
    ) AS avg_win_usdt,
    ROUND(
        COALESCE(AVG(
            CASE
                WHEN p.result = 'LOSS'
                THEN p.leveraged_pnl_percent
            END
        ), 0),
        2
    ) AS avg_loss,
    ROUND(
        COALESCE(AVG(
            CASE
                WHEN p.result = 'LOSS'
                THEN COALESCE(p.position_pnl_usdt, p.realized_pnl_usdt, 0)
            END
        ), 0),
        2
    ) AS avg_loss_usdt,
    ROUND(
        COALESCE(SUM(
            CASE
                WHEN p.result = 'WIN'
                THEN COALESCE(p.leveraged_pnl_percent, 0)
                ELSE 0
            END
        ), 0)
        /
        NULLIF(
            ABS(
                COALESCE(SUM(
                    CASE
                        WHEN p.result = 'LOSS'
                        THEN COALESCE(p.leveraged_pnl_percent, 0)
                        ELSE 0
                    END
                ), 0)
            ),
            0
        ),
        4
    ) AS profit_factor
FROM positions p
INNER JOIN strategies s
    ON s.id = p.strategy_id
WHERE 1 = 1
{$enabledSql}
{$strategySql}
{$cursorSql}
{$modeSql}
SQL;

        $stmt = $this->pdo->query($sql);
        $row = $stmt === false ? false : $stmt->fetch(PDO::FETCH_ASSOC);
        $rowArr = is_array($row) ? $row : [];

        // Compute peak-to-trough max drawdown in both % and USDT from closed trade curve
        $ddSql = <<<SQL
SELECT
    COALESCE(p.leveraged_pnl_percent, 0) AS pct,
    COALESCE(p.position_pnl_usdt, p.realized_pnl_usdt, 0) AS usd
FROM positions p
INNER JOIN strategies s
    ON s.id = p.strategy_id
WHERE p.status <> 'OPEN'
{$enabledSql}
{$strategySql}
{$cursorSql}
{$modeSql}
ORDER BY COALESCE(p.closed_at, p.updated_at) ASC, p.id ASC
SQL;
        $peakPct = 0.0;
        $runPct = 0.0;
        $maxDdPct = 0.0;
        $peakUsd = 0.0;
        $runUsd = 0.0;
        $maxDdUsd = 0.0;
        $ddStmt = $this->pdo->query($ddSql);
        if ($ddStmt !== false) {
            foreach ($ddStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $pt) {
                $runPct += (float) ($pt['pct'] ?? 0.0);
                if ($runPct > $peakPct) {
                    $peakPct = $runPct;
                }
                $ddPct = $peakPct - $runPct;
                if ($ddPct > $maxDdPct) {
                    $maxDdPct = $ddPct;
                }

                $runUsd += (float) ($pt['usd'] ?? 0.0);
                if ($runUsd > $peakUsd) {
                    $peakUsd = $runUsd;
                }
                $ddUsd = $peakUsd - $runUsd;
                if ($ddUsd > $maxDdUsd) {
                    $maxDdUsd = $ddUsd;
                }
            }
        }
        $rowArr['max_drawdown'] = round($maxDdPct, 2);
        $rowArr['max_drawdown_usdt'] = round($maxDdUsd, 2);

        return $this->normalizeOverall($rowArr);
    }

    public function byStrategy(string $mode = 'all', string $strategy = 'all'): array
    {
        $mode = self::normalizeMode($mode);
        $strategy = self::normalizeStrategy($strategy);

        $modeSql = $this->executionModeSql($mode);
        $enabledSql = $strategy === 'all' ? $this->enablement->sqlIn('s') : '';
        $strategySql = $this->strategySlugSql($strategy);
        $sql = <<<SQL
SELECT
    s.id AS strategy_id,
    s.name AS strategy,
    s.slug,
    COUNT(p.id) AS total_trades,
    COALESCE(SUM(p.status = 'OPEN'), 0) AS open_trades,
    COALESCE(SUM(p.result = 'WIN'), 0) AS wins,
    COALESCE(SUM(p.result = 'LOSS'), 0) AS losses,
    COALESCE(SUM(p.result = 'BREAKEVEN'), 0) AS breakevens,
    ROUND(
        100 * COALESCE(SUM(p.result = 'WIN'), 0) /
        NULLIF(COALESCE(SUM(p.result IN ('WIN', 'LOSS')), 0), 0),
        2
    ) AS win_rate,
    ROUND(
        COALESCE(SUM(
            CASE
                WHEN p.status = 'OPEN'
                THEN COALESCE(p.leveraged_pnl_percent, 0)
                ELSE 0
            END
        ), 0),
        4
    ) AS unrealized_pnl,
    ROUND(
        COALESCE(SUM(
            CASE
                WHEN p.status <> 'OPEN'
                THEN COALESCE(p.leveraged_pnl_percent, 0)
                ELSE 0
            END
        ), 0),
        4
    ) AS realized_pnl,
    ROUND(
        COALESCE(SUM(
            CASE
                WHEN p.status <> 'OPEN'
                THEN COALESCE(p.position_pnl_usdt, p.realized_pnl_usdt, 0)
                ELSE 0
            END
        ), 0),
        4
    ) AS realized_pnl_usdt,
    ROUND(
        COALESCE(SUM(COALESCE(p.leveraged_pnl_percent, 0)), 0),
        4
    ) AS total_pnl,
    ROUND(
        COALESCE(SUM(COALESCE(p.position_pnl_usdt, p.realized_pnl_usdt, 0)), 0),
        4
    ) AS total_pnl_usdt,
    ROUND(
        AVG(
            CASE
                WHEN p.result = 'WIN'
                THEN p.leveraged_pnl_percent
            END
        ),
        4
    ) AS avg_win,
    ROUND(
        AVG(
            CASE
                WHEN p.result = 'LOSS'
                THEN p.leveraged_pnl_percent
            END
        ),
        4
    ) AS avg_loss,
    ROUND(
        COALESCE(AVG(
            CASE
                WHEN p.result = 'WIN'
                THEN COALESCE(p.position_pnl_usdt, p.realized_pnl_usdt, 0)
            END
        ), 0),
        2
    ) AS avg_win_usdt,
    ROUND(
        COALESCE(AVG(
            CASE
                WHEN p.result = 'LOSS'
                THEN COALESCE(p.position_pnl_usdt, p.realized_pnl_usdt, 0)
            END
        ), 0),
        2
    ) AS avg_loss_usdt,
    ROUND(
        COALESCE(SUM(
            CASE
                WHEN p.result = 'WIN'
                THEN COALESCE(p.leveraged_pnl_percent, 0)
                ELSE 0
            END
        ), 0)
        /
        NULLIF(
            ABS(
                COALESCE(SUM(
                    CASE
                        WHEN p.result = 'LOSS'
                        THEN COALESCE(p.leveraged_pnl_percent, 0)
                        ELSE 0
                    END
                ), 0)
            ),
            0
        ),
        4
    ) AS profit_factor,
    ROUND(MAX(p.leveraged_pnl_percent), 4) AS best_trade,
    ROUND(MIN(p.leveraged_pnl_percent), 4) AS worst_trade,
    ROUND(AVG(p.leverage), 2) AS avg_leverage
FROM strategies s
LEFT JOIN positions p
    ON p.strategy_id = s.id {$modeSql}
WHERE 1 = 1
{$enabledSql}
{$strategySql}
GROUP BY
    s.id,
    s.name,
    s.slug
ORDER BY total_pnl DESC, s.name ASC
SQL;

        $stmt = $this->pdo->query($sql);
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);
        $mapped = array_map([$this, 'normalizeStrategyRow'], $rows ?: []);

        return $mapped;
    }

    public function byStrategyDirection(string $mode = 'all', string $strategy = 'all'): array
    {
        $mode = self::normalizeMode($mode);
        $strategy = self::normalizeStrategy($strategy);
        if (CursorModelCatalog::isCursorSlug($strategy)) {
            return [];
        }
        $modeSql = $this->executionModeSql($mode);
        $enabledSql = $strategy === 'all' ? $this->enablement->sqlIn('s') : '';
        $strategySql = $this->strategySlugSql($strategy);
        $sql = <<<SQL
SELECT
    s.id AS strategy_id,
    s.name AS strategy,
    s.slug,
    p.side,
    COUNT(p.id) AS trades,
    ROUND(
        100 * COALESCE(SUM(p.result = 'WIN'), 0) /
        NULLIF(COALESCE(SUM(p.result IN ('WIN', 'LOSS')), 0), 0),
        2
    ) AS win_rate,
    ROUND(
        COALESCE(SUM(COALESCE(p.leveraged_pnl_percent, 0)), 0),
        4
    ) AS pnl
FROM strategies s
INNER JOIN positions p
    ON p.strategy_id = s.id
WHERE 1 = 1
{$enabledSql}
{$strategySql}
{$modeSql}
GROUP BY
    s.id,
    s.name,
    s.slug,
    p.side
ORDER BY s.name ASC, p.side ASC
SQL;

        $stmt = $this->pdo->query($sql);
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static function (array $row): array {
            $stratName = (string) ($row['strategy'] ?? '');
            return [
                'strategy_id' => (int) ($row['strategy_id'] ?? 0),
                'name' => $stratName,
                'strategy' => $stratName,
                'slug' => (string) ($row['slug'] ?? ''),
                'side' => (string) ($row['side'] ?? ''),
                'trades' => (int) ($row['trades'] ?? 0),
                'win_rate' => $row['win_rate'] !== null ? (float) $row['win_rate'] : null,
                'pnl' => (float) ($row['pnl'] ?? 0),
            ];
        }, $rows ?: []);
    }

    public function bySymbol(int $top = 10, int $bottom = 5, string $mode = 'all', string $strategy = 'all'): array
    {
        $mode = self::normalizeMode($mode);
        $strategy = self::normalizeStrategy($strategy);
        $modeSql = $this->executionModeSql($mode);
        $enabledSql = $strategy === 'all' ? $this->enablement->sqlIn('s') : '';
        $strategySql = $this->strategySlugSql($strategy);
        $cursorSql = $this->cursorPositionFilterSql($strategy, 'p');
        $sql = <<<SQL
SELECT
    p.symbol,
    COUNT(*) AS trades,
    ROUND(
        100 * COALESCE(SUM(p.result = 'WIN'), 0) /
        NULLIF(COALESCE(SUM(p.result IN ('WIN', 'LOSS')), 0), 0),
        2
    ) AS win_rate,
    ROUND(
        COALESCE(SUM(
            CASE
                WHEN p.status <> 'OPEN'
                THEN COALESCE(p.leveraged_pnl_percent, 0)
                ELSE 0
            END
        ), 0),
        4
    ) AS pnl
FROM positions p
INNER JOIN strategies s
    ON s.id = p.strategy_id
WHERE 1 = 1
{$enabledSql}
{$strategySql}
{$cursorSql}
{$modeSql}
GROUP BY p.symbol
ORDER BY pnl DESC, p.symbol ASC
SQL;

        $stmt = $this->pdo->query($sql);
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);
        $all = array_map(static function (array $row): array {
            return [
                'symbol' => (string) ($row['symbol'] ?? ''),
                'trades' => (int) ($row['trades'] ?? 0),
                'win_rate' => $row['win_rate'] !== null ? (float) $row['win_rate'] : null,
                'pnl' => (float) ($row['pnl'] ?? 0),
            ];
        }, $rows ?: []);

        $count = count($all);
        if ($count <= $top + $bottom) {
            return $all;
        }

        $head = array_slice($all, 0, $top);
        $tail = array_slice($all, -$bottom);
        $tailSymbols = array_column($tail, 'symbol');
        $head = array_values(array_filter(
            $head,
            static fn (array $row): bool => !in_array($row['symbol'], $tailSymbols, true)
        ));

        return array_merge($head, [['symbol' => '…', 'trades' => 0, 'win_rate' => null, 'pnl' => 0.0]], $tail);
    }

    public function openPositions(string $mode = 'all', string $strategy = 'all'): array
    {
        $mode = self::normalizeMode($mode);
        $strategy = self::normalizeStrategy($strategy);
        $modeSql = $this->executionModeSql($mode);
        $strategySql = $this->strategySlugSql($strategy);
        $cursorSql = $this->cursorPositionFilterSql($strategy, 'p');
        $hasPosTp = $this->columnExists('positions', 'take_profit_2');
        $hasPeTp = $this->columnExists('ai_pending_entries', 'take_profit_2');
        if ($hasPosTp && $hasPeTp) {
            $tpSelect = 'COALESCE(p.take_profit_2, pe.take_profit_2) AS take_profit_2,
    COALESCE(p.take_profit_3, pe.take_profit_3) AS take_profit_3,';
        } elseif ($hasPosTp) {
            $tpSelect = 'p.take_profit_2 AS take_profit_2,
    p.take_profit_3 AS take_profit_3,';
        } elseif ($hasPeTp) {
            $tpSelect = 'pe.take_profit_2 AS take_profit_2,
    pe.take_profit_3 AS take_profit_3,';
        } else {
            $tpSelect = 'NULL AS take_profit_2,
    NULL AS take_profit_3,';
        }

        $pendingJoin = $hasPeTp
            ? "LEFT JOIN ai_pending_entries pe\n    ON pe.filled_position_id = p.id"
            : '';

        $sql = <<<SQL
SELECT
    p.id,
    p.symbol,
    p.side,
    p.timeframe,
    p.entry_price,
    p.current_price,
    p.stop_loss,
    p.take_profit,
    {$tpSelect}
    p.leverage,
    COALESCE(p.leveraged_pnl_percent, 0) AS leveraged_pnl_percent,
    COALESCE(p.position_size, 0) AS position_size,
    COALESCE(p.quantity, 0) AS quantity,
    p.open_fee,
    p.close_fee,
    p.funding_fee,
    p.experiment_key,
    p.created_at AS opened_at,
    CASE
        WHEN p.exchange_order_id IS NOT NULL AND p.exchange_order_id <> '' AND LOWER(COALESCE(p.experiment_key, '')) NOT LIKE 'sim:%' THEN 'live'
        ELSE 'paper'
    END AS mode,
    CASE
        WHEN p.exchange_order_id IS NOT NULL AND p.exchange_order_id <> '' AND LOWER(COALESCE(p.experiment_key, '')) NOT LIKE 'sim:%' THEN 1
        ELSE 0
    END AS is_live,
    s.name AS strategy,
    s.slug AS strategy_slug,
    COALESCE(p.ai_reviewed, 0) AS ai_reviewed,
    p.ai_decision,
    COALESCE(p.ai_adjusted, 0) AS ai_adjusted,
    p.ai_labels_json,
    p.ai_rationale
FROM positions p
INNER JOIN strategies s
    ON s.id = p.strategy_id
{$pendingJoin}
WHERE p.status = 'OPEN'
{$strategySql}
{$cursorSql}
{$modeSql}
ORDER BY COALESCE(p.leveraged_pnl_percent, 0) DESC, p.id ASC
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

            $tp2 = isset($row['take_profit_2']) && $row['take_profit_2'] !== null ? (float) $row['take_profit_2'] : null;
            $tp3 = isset($row['take_profit_3']) && $row['take_profit_3'] !== null ? (float) $row['take_profit_3'] : null;

            $side = (string) ($row['side'] ?? '');
            $entryPrice = (float) ($row['entry_price'] ?? 0);
            $currentPrice = (float) ($row['current_price'] ?? 0);
            $markPrice = $currentPrice > 0.0 ? $currentPrice : $entryPrice;
            $leverage = max(1, (int) ($row['leverage'] ?? 1));
            $posSize = (float) ($row['position_size'] ?? 0);
            $qty = (float) ($row['quantity'] ?? 0);
            if ($qty <= 0.0 && $entryPrice > 0.0 && $posSize > 0.0) {
                $qty = ($posSize * $leverage) / $entryPrice;
            }

            $openFee = isset($row['open_fee']) && $row['open_fee'] !== null
                ? -abs((float) $row['open_fee'])
                : ($entryPrice > 0.0 && $qty > 0.0 ? $costs->openFeeUsdt($entryPrice * $qty) : 0.0);
            $estCloseFee = ($markPrice > 0.0 && $qty > 0.0)
                ? $costs->closeFeeUsdt($markPrice * $qty)
                : 0.0;
            $rawFundingFee = (float) ($row['funding_fee'] ?? 0.0);
            $fundingFee = $rawFundingFee > 0.0 ? -$rawFundingFee : $rawFundingFee;
            $totalFees = $openFee + $estCloseFee + $fundingFee;
            $breakEvenPrice = $costs->breakEvenPrice($side, $entryPrice, $qty, $openFee, $fundingFee);
            $unrealizedGross = $costs->realizedPnlUsdt($side, $entryPrice, $markPrice, $qty);
            $unrealizedNet = $costs->positionPnlUsdt($unrealizedGross, $openFee, $estCloseFee, $fundingFee);

            return [
                'id' => (int) ($row['id'] ?? 0),
                'symbol' => (string) ($row['symbol'] ?? ''),
                'side' => $side,
                'mode' => (string) ($row['mode'] ?? 'paper'),
                'is_live' => (int) ($row['is_live'] ?? 0) === 1,
                'experiment_key' => (string) ($row['experiment_key'] ?? ''),
                'timeframe' => (string) ($row['timeframe'] ?? ''),
                'entry_price' => $entryPrice,
                'current_price' => $currentPrice,
                'break_even_price' => round($breakEvenPrice, 8),
                'stop_loss' => (float) ($row['stop_loss'] ?? 0),
                'take_profit' => (float) ($row['take_profit'] ?? 0),
                'take_profit_1' => (float) ($row['take_profit'] ?? 0),
                'take_profit_2' => $tp2 !== null && $tp2 > 0 ? $tp2 : null,
                'take_profit_3' => $tp3 !== null && $tp3 > 0 ? $tp3 : null,
                'leverage' => (int) ($row['leverage'] ?? 0),
                'leveraged_pnl_percent' => (float) ($row['leveraged_pnl_percent'] ?? 0),
                'position_size' => $posSize,
                'quantity' => $qty,
                'size' => $qty > 0 ? $qty : $posSize,
                'open_fee' => round($openFee, 6),
                'estimated_close_fee' => round($estCloseFee, 6),
                'funding_fee' => round($fundingFee, 6),
                'total_fees' => round($totalFees, 6),
                'unrealized_gross_usdt' => round($unrealizedGross, 4),
                'unrealized_net_usdt' => round($unrealizedNet, 4),
                'opened_at' => (string) ($row['opened_at'] ?? ''),
                'strategy' => (string) ($row['strategy'] ?? ''),
                'strategy_slug' => (string) ($row['strategy_slug'] ?? ''),
                'ai_reviewed' => (int) ($row['ai_reviewed'] ?? 0) === 1,
                'ai_decision' => $row['ai_decision'] !== null ? (string) $row['ai_decision'] : null,
                'ai_adjusted' => (int) ($row['ai_adjusted'] ?? 0) === 1,
                'ai_labels' => $labels,
                'ai_rationale' => $row['ai_rationale'] !== null ? (string) $row['ai_rationale'] : null,
            ];
        }, $rows ?: []);
    }

    public function strategyRanking(string $mode = 'all', string $strategy = 'all'): array
    {
        return $this->byStrategy($mode, $strategy);
    }

    private function executionModeSql(string $mode, string $alias = 'p'): string
    {
        $mode = self::normalizeMode($mode);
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
        $slugs = self::normalizeStrategies($strategy);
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
        return '';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cursorModelLeaderboardRows(string $mode, string $strategyFilter): array
    {
        $book = match ($mode) {
            'live' => 'live',
            'sim' => 'paper',
            default => null,
        };
        $stats = $this->cursorChecks()->modelStats($book);
        $rows = [];

        foreach (CursorModelCatalog::SLUG_BY_LABEL as $label => $slug) {
            if ($strategyFilter !== 'all' && $strategyFilter !== $slug) {
                continue;
            }
            $row = $stats[$label] ?? [
                'checks' => 0,
                'pending' => 0,
                'opened' => 0,
                'failed' => 0,
                'approve' => 0,
                'reject' => 0,
                'wait' => 0,
                'errors' => 0,
                'last_at' => null,
            ];
            $checks = (int) ($row['checks'] ?? 0);
            $approve = (int) ($row['approve'] ?? 0);
            $reject = (int) ($row['reject'] ?? 0);
            $decided = $approve + $reject;
            $winRate = $decided > 0 ? round(100 * $approve / $decided, 2) : null;

            $displayName = CursorModelCatalog::displayName($slug);
            $rows[] = [
                'strategy_id' => 0,
                'name' => $displayName,
                'strategy' => $displayName,
                'slug' => $slug,
                'kind' => 'cursor_model',
                'total_trades' => $checks,
                'open_trades' => (int) ($row['pending'] ?? 0),
                'wins' => $approve,
                'losses' => $reject,
                'breakevens' => (int) ($row['wait'] ?? 0),
                'win_rate' => $winRate,
                'unrealized_pnl' => 0.0,
                'realized_pnl' => 0.0,
                'total_pnl' => 0.0,
                'avg_win' => null,
                'avg_loss' => null,
                'profit_factor' => null,
                'best_trade' => null,
                'worst_trade' => null,
                'avg_leverage' => null,
                'cursor_opened' => (int) ($row['opened'] ?? 0),
                'cursor_failed' => (int) ($row['failed'] ?? 0),
                'cursor_errors' => (int) ($row['errors'] ?? 0),
                'cursor_last_at' => $row['last_at'] ?? null,
            ];
        }

        return $rows;
    }

    private function cursorChecks(): CursorPositionCheckRepository
    {
        return $this->cursorChecks ??= new CursorPositionCheckRepository($this->pdo);
    }

    private function normalizeOverall(array $row): array
    {
        $wins = (int) ($row['wins'] ?? 0);
        $losses = (int) ($row['losses'] ?? 0);
        $breakevens = (int) ($row['breakevens'] ?? 0);
        $totalPositions = (int) ($row['total_positions'] ?? 0);
        $totalTrades = (int) ($row['total_trades'] ?? ($wins + $losses + $breakevens));
        $totalPnl = (float) ($row['total_pnl'] ?? 0);
        $realizedPnl = (float) ($row['realized_pnl'] ?? 0);
        $realizedPnlUsdt = (float) ($row['realized_pnl_usdt'] ?? 0);
        $totalPnlUsdt = (float) ($row['total_pnl_usdt'] ?? $realizedPnlUsdt);
        $unrealizedPnl = (float) ($row['unrealized_pnl'] ?? 0);
        $closedCount = (int) ($row['closed_positions'] ?? $totalTrades);
        $winRate = $row['win_rate'] !== null && $row['win_rate'] !== '' ? (float) $row['win_rate'] : null;
        $profitFactor = $row['profit_factor'] !== null && $row['profit_factor'] !== '' ? (float) $row['profit_factor'] : null;

        return [
            'total_positions' => $totalPositions,
            'open_positions' => (int) ($row['open_positions'] ?? 0),
            'open_positions_count' => (int) ($row['open_positions'] ?? 0),
            'closed_positions' => $closedCount,
            'total_trades' => $totalTrades,
            'wins' => $wins,
            'losses' => $losses,
            'breakevens' => $breakevens,
            'winning_trades' => $wins,
            'losing_trades' => $losses,
            'breakeven_trades' => $breakevens,
            'win_rate' => $winRate,
            'unrealized_pnl' => $unrealizedPnl,
            'unrealized_pnl_usdt' => (float) ($row['unrealized_pnl_usdt'] ?? 0.0),
            'realized_pnl' => $realizedPnl,
            'realized_pnl_usdt' => $realizedPnlUsdt,
            'total_pnl' => $totalPnl,
            'total_pnl_usdt' => $totalPnlUsdt,
            'total_pnl_percent' => (float) ($row['total_pnl_percent'] ?? $realizedPnl),
            'profit_factor' => $profitFactor,
            'expectancy' => $totalTrades > 0 ? round($realizedPnl / $totalTrades, 2) : 0.0,
            'expectancy_usdt' => $closedCount > 0 ? round($realizedPnlUsdt / $closedCount, 2) : 0.0,
            'max_drawdown' => (float) ($row['max_drawdown'] ?? 0.0),
            'max_drawdown_usdt' => (float) ($row['max_drawdown_usdt'] ?? 0.0),
            'avg_win' => (float) ($row['avg_win'] ?? 0.0),
            'avg_win_usdt' => (float) ($row['avg_win_usdt'] ?? 0.0),
            'avg_loss' => (float) ($row['avg_loss'] ?? 0.0),
            'avg_loss_usdt' => (float) ($row['avg_loss_usdt'] ?? 0.0),
        ];
    }

    private function normalizeStrategyRow(array $row): array
    {
        $name = (string) ($row['strategy'] ?? $row['name'] ?? '');
        return [
            'strategy_id' => (int) ($row['strategy_id'] ?? 0),
            'name' => $name,
            'strategy' => $name,
            'slug' => (string) ($row['slug'] ?? ''),
            'total_trades' => (int) ($row['total_trades'] ?? 0),
            'open_trades' => (int) ($row['open_trades'] ?? 0),
            'wins' => (int) ($row['wins'] ?? 0),
            'losses' => (int) ($row['losses'] ?? 0),
            'breakevens' => (int) ($row['breakevens'] ?? 0),
            'win_rate' => $row['win_rate'] !== null && $row['win_rate'] !== '' ? (float) $row['win_rate'] : null,
            'unrealized_pnl' => (float) ($row['unrealized_pnl'] ?? 0),
            'realized_pnl' => (float) ($row['realized_pnl'] ?? 0),
            'total_pnl' => (float) ($row['total_pnl'] ?? 0),
            'avg_win' => $row['avg_win'] !== null && $row['avg_win'] !== '' ? (float) $row['avg_win'] : null,
            'avg_loss' => $row['avg_loss'] !== null && $row['avg_loss'] !== '' ? (float) $row['avg_loss'] : null,
            'profit_factor' => $row['profit_factor'] !== null && $row['profit_factor'] !== '' ? (float) $row['profit_factor'] : null,
            'best_trade' => $row['best_trade'] !== null && $row['best_trade'] !== '' ? (float) $row['best_trade'] : null,
            'worst_trade' => $row['worst_trade'] !== null && $row['worst_trade'] !== '' ? (float) $row['worst_trade'] : null,
            'avg_leverage' => $row['avg_leverage'] !== null && $row['avg_leverage'] !== '' ? (float) $row['avg_leverage'] : null,
            'kind' => (string) ($row['kind'] ?? 'strategy'),
            'cursor_opened' => isset($row['cursor_opened']) ? (int) $row['cursor_opened'] : null,
            'cursor_failed' => isset($row['cursor_failed']) ? (int) $row['cursor_failed'] : null,
            'cursor_errors' => isset($row['cursor_errors']) ? (int) $row['cursor_errors'] : null,
            'cursor_last_at' => isset($row['cursor_last_at']) ? (string) $row['cursor_last_at'] : null,
        ];
    }

    private function columnExists(string $table, string $column): bool
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        try {
            $safeTable = str_replace('`', '``', $table);
            $stmt = $this->pdo->prepare("SHOW COLUMNS FROM `{$safeTable}` LIKE ?");
            $stmt->execute([$column]);
            $cache[$key] = $stmt->fetch(PDO::FETCH_ASSOC) !== false;
        } catch (\Throwable) {
            $cache[$key] = false;
        }

        return $cache[$key];
    }
}
