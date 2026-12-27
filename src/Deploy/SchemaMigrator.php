<?php

declare(strict_types=1);

namespace TradingBot\Deploy;

use PDO;
use Throwable;

final class SchemaMigrator
{
    public static function apply(PDO $pdo, string $schemaSql): string
    {
        $pdo->exec('SET NAMES utf8mb4');
        $notes = [];

        $notes[] = self::mergeSignalsIntoPositions($pdo);
        $notes[] = self::ensureLiveTradingColumns($pdo);
        $notes[] = self::ensureClosedByUserStatus($pdo);
        $notes[] = self::ensureExperimentKey($pdo);
        $notes[] = self::ensureAiAnalystSchema($pdo);
        $notes[] = self::ensureCursorPositionCheckSchema($pdo);
        $notes[] = self::runSchemaSql($pdo, $schemaSql);
        $notes[] = self::ensureMartingaleSchema($pdo);
        $notes[] = self::ensureTelegramSignalSchema($pdo);
        $notes[] = self::ensureStrategiesCatalog($pdo);
        $notes[] = self::ensurePaperLedgerTables($pdo);
        $notes[] = self::deleteRemovedStrategyPositions($pdo);
        $notes[] = self::deleteRemovedStrategies($pdo);
        $notes[] = self::deleteRemovedVoucherRecords($pdo);
        $notes[] = self::deleteRemovedDemoRecords($pdo);
        $notes[] = self::removeDemoModeEnums($pdo);
        $notes[] = self::normalizePositionTimestamps($pdo);
        $notes[] = self::fixPositionDiscrepancies($pdo);

        return implode('; ', array_filter($notes));
    }

    private static function fixPositionDiscrepancies(PDO $pdo): string
    {
        if (!self::tableExists($pdo, 'positions')) {
            return '';
        }

        try {
            // Correct position #641 (FILUSDT SHORT on 2026-11-02 that falsely recorded profit instead of Toobit's real -12% stop loss)
            $stmt = $pdo->prepare(
                "UPDATE positions
                 SET status = 'SL_HIT',
                     result = 'LOSS',
                     close_price = 0.8718,
                     leveraged_pnl_percent = -12.0,
                     pnl_percent = -0.856,
                     realized_pnl_usdt = -0.63,
                     position_pnl_usdt = -0.63
                 WHERE id = 641 AND symbol = 'FILUSDT' AND status = 'CLOSED' AND result = 'WIN'"
            );
            $stmt->execute();
            if ($stmt->rowCount() > 0) {
                return 'fixed position 641 to actual Toobit loss';
            }
        } catch (Throwable) {
        }

        return '';
    }

    private static function ensureExperimentKey(PDO $pdo): string
    {
        if (!self::tableExists($pdo, 'positions')) {
            return 'experiment_key skipped';
        }

        $notes = [];

        if (!self::columnExists($pdo, 'positions', 'experiment_key')) {
            $pdo->exec(
                "ALTER TABLE positions
                 ADD COLUMN experiment_key VARCHAR(64) NOT NULL DEFAULT 'live'
                 AFTER margin_mode"
            );
            $notes[] = 'added experiment_key';
        }

        if (self::indexExists($pdo, 'positions', 'uq_positions_duplicate')) {
            $pdo->exec('ALTER TABLE positions DROP INDEX uq_positions_duplicate');
            $notes[] = 'dropped old unique';
        }

        if (!self::indexExists($pdo, 'positions', 'uq_positions_duplicate')) {
            $pdo->exec(
                'ALTER TABLE positions
                 ADD UNIQUE KEY uq_positions_duplicate
                 (symbol, timeframe, strategy_id, candle_open_time, side, experiment_key)'
            );
            $notes[] = 'unique with experiment_key';
        }

        return $notes === [] ? 'experiment_key ready' : implode(',', $notes);
    }

    private static function ensureStrategiesCatalog(PDO $pdo): string
    {
        if (!self::tableExists($pdo, 'strategies')) {
            return 'strategies catalog skipped';
        }

        $catalog = [
            'martingale' => ['Martingale DCA', 'Multi-step Dollar-Cost Averaging (DCA) Martingale with dynamic leverage and ATR/RSI/BB signals'],
            'ny_session' => ['NY Session', 'Paper-only New York session liquidity, structure shift, and propulsion-block entries'],
            'telegram_signal' => ['Telegram Signal Watch', 'Paper-only positions opened from watched Telegram signal channels'],
        ];

        $changed = [];
        $select = $pdo->prepare('SELECT id FROM strategies WHERE slug = :slug LIMIT 1');
        $insert = $pdo->prepare(
            'INSERT INTO strategies (name, slug, description, enabled, configuration_json)
             VALUES (:name, :slug, :description, 1, JSON_OBJECT())'
        );
        $updateMeta = $pdo->prepare(
            'UPDATE strategies SET name = :name, description = :description WHERE id = :id'
        );

        foreach ($catalog as $slug => [$name, $description]) {
            $select->execute(['slug' => $slug]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                $insert->execute([
                    'name' => $name,
                    'slug' => $slug,
                    'description' => $description,
                ]);
                $changed[] = $slug . '+';
                continue;
            }

            $updateMeta->execute([
                'name' => $name,
                'description' => $description,
                'id' => (int) $row['id'],
            ]);
        }

        return $changed === [] ? 'strategies catalog ready' : 'strategies catalog inserted ' . implode(',', $changed);
    }

    private static function deleteRemovedStrategyPositions(PDO $pdo): string
    {
        if (!self::tableExists($pdo, 'strategies')) {
            return 'removed-strategy positions skipped';
        }

        $rows = $pdo->query(
            "SELECT id, slug, name FROM strategies WHERE slug NOT IN ('martingale', 'ny_session', 'telegram_signal')"
        )->fetchAll(PDO::FETCH_ASSOC);

        $removedSlugs = [
            'v_shape', 'sp2l', 'btb', 'btb_sp2l', 'gold_btb', 'ai', 'voucher',
            'funding_arbitrage', 'futures_grid', 'statistical_pairs',
            'market_making', 'spot_grid', 'dca',
            'trend_following_inverse', 'momentum', 'momentum_inverse', 'breakout_inverse',
            'combined', 'combined_inverse', 'trend_pullback', 'trend_pullback_inverse',
            'trend_pullback_v2', 'structure_trend', 'break_even_sweep', 'breakout',
            'trend_following', 'trend_following_2',
        ];
        $removedNames = [
            'VShape', 'SP2L Spike–2Leg', 'SP2L', 'Pro BTB', 'BTB + SP2L Combo',
            'Gold BTB (XAUUSD)', 'Gold BTB', 'Ai', 'Voucher', 'Funding Arbitrage', 'Futures Grid',
            'Statistical Pairs', 'Market Making', 'Spot Grid', 'DCA',
            'Break Even & Sweep', 'Breakout', 'Trend Following', 'Trend Following 2',
        ];
        $slugList = array_values(array_unique(array_merge($removedSlugs, array_column($rows ?: [], 'slug'))));
        $nameList = array_values(array_filter(array_unique(array_merge($removedNames, array_column($rows ?: [], 'name')))));

        $ids = array_map('intval', array_column($rows ?: [], 'id'));

        $deletedUpdates = 0;
        $deletedPositions = 0;
        $deletedOrders = 0;
        $deletedTrades = 0;

        if ($ids !== []) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));

            if (self::tableExists($pdo, 'position_updates') && self::tableExists($pdo, 'positions')) {
                $upd = $pdo->prepare(
                    "DELETE pu FROM position_updates pu
                     INNER JOIN positions p ON p.id = pu.position_id
                     WHERE p.strategy_id IN ({$placeholders})"
                );
                $upd->execute($ids);
                $deletedUpdates = $upd->rowCount();
            }

            if (self::tableExists($pdo, 'fills') && self::tableExists($pdo, 'orders')) {
                try {
                    $delFills = $pdo->prepare(
                        "DELETE f FROM fills f
                         INNER JOIN orders o ON o.id = f.order_id
                         WHERE o.position_id IN (SELECT id FROM positions WHERE strategy_id IN ({$placeholders}))"
                    );
                    $delFills->execute($ids);
                } catch (\Throwable) {}
            }

            if (self::tableExists($pdo, 'orders')) {
                try {
                    $delOrders = $pdo->prepare(
                        "DELETE FROM orders WHERE position_id IN (SELECT id FROM positions WHERE strategy_id IN ({$placeholders}))"
                    );
                    $delOrders->execute($ids);
                    $deletedOrders += $delOrders->rowCount();
                } catch (\Throwable) {}
            }

            if (self::tableExists($pdo, 'trades')) {
                try {
                    $delTrades = $pdo->prepare(
                        "DELETE FROM trades WHERE position_id IN (SELECT id FROM positions WHERE strategy_id IN ({$placeholders}))"
                    );
                    $delTrades->execute($ids);
                    $deletedTrades += $delTrades->rowCount();
                } catch (\Throwable) {}
            }

            if (self::tableExists($pdo, 'cursor_position_checks')) {
                try {
                    $delCursor = $pdo->prepare("DELETE FROM cursor_position_checks WHERE strategy_id IN ({$placeholders})");
                    $delCursor->execute($ids);
                } catch (\Throwable) {}
            }

            if (self::tableExists($pdo, 'ai_pending_entries')) {
                try {
                    $delAiPending = $pdo->prepare("DELETE FROM ai_pending_entries WHERE strategy_id IN ({$placeholders})");
                    $delAiPending->execute($ids);
                } catch (\Throwable) {}
            }

            if (self::tableExists($pdo, 'ai_reviews')) {
                try {
                    $delAiReviews = $pdo->prepare("DELETE FROM ai_reviews WHERE strategy_id IN ({$placeholders})");
                    $delAiReviews->execute($ids);
                } catch (\Throwable) {}
            }

            if (self::tableExists($pdo, 'positions')) {
                $del = $pdo->prepare("DELETE FROM positions WHERE strategy_id IN ({$placeholders})");
                $del->execute($ids);
                $deletedPositions = $del->rowCount();
            }
        }

        // Clean up remaining records by strategy slug or name
        if ($slugList !== []) {
            $slugPlaceholders = implode(',', array_fill(0, count($slugList), '?'));

            if (self::tableExists($pdo, 'orders')) {
                try {
                    $delOrdersBySlug = $pdo->prepare("DELETE FROM orders WHERE strategy IN ({$slugPlaceholders})");
                    $delOrdersBySlug->execute($slugList);
                    $deletedOrders += $delOrdersBySlug->rowCount();
                } catch (\Throwable) {}
            }

            if (self::tableExists($pdo, 'trades')) {
                try {
                    $tradeTargets = array_values(array_unique(array_merge($slugList, $nameList)));
                    $tradePlaceholders = implode(',', array_fill(0, count($tradeTargets), '?'));
                    $delTradesBySlug = $pdo->prepare("DELETE FROM trades WHERE strategy IN ({$tradePlaceholders})");
                    $delTradesBySlug->execute($tradeTargets);
                    $deletedTrades += $delTradesBySlug->rowCount();
                } catch (\Throwable) {}
            }

            if (self::tableExists($pdo, 'cursor_position_checks')) {
                try {
                    $delCursorSlug = $pdo->prepare("DELETE FROM cursor_position_checks WHERE strategy_slug IN ({$slugPlaceholders})");
                    $delCursorSlug->execute($slugList);
                } catch (\Throwable) {}
            }

            if (self::tableExists($pdo, 'ai_pending_entries')) {
                try {
                    $delAiSlug = $pdo->prepare("DELETE FROM ai_pending_entries WHERE strategy_slug IN ({$slugPlaceholders})");
                    $delAiSlug->execute($slugList);
                } catch (\Throwable) {}
            }
        }

        return 'deleted updates ' . $deletedUpdates . ', positions ' . $deletedPositions . ', orders ' . $deletedOrders . ', trades ' . $deletedTrades;
    }

    private static function deleteRemovedStrategies(PDO $pdo): string
    {
        if (!self::tableExists($pdo, 'strategies')) {
            return 'removed strategies skipped';
        }

        if (self::tableExists($pdo, 'strategy_configurations')) {
            try {
                $pdo->exec(
                    "DELETE FROM strategy_configurations
                     WHERE strategy_slug NOT IN ('martingale', 'ny_session', 'telegram_signal')"
                );
            } catch (\Throwable) {}
        }

        $stmt = $pdo->prepare(
            "DELETE FROM strategies WHERE slug NOT IN ('martingale', 'ny_session', 'telegram_signal')"
        );
        $stmt->execute();

        try {
            $pdo->exec('DROP TABLE IF EXISTS btb_setups');
        } catch (\Throwable) {}

        return 'deleted strategies ' . $stmt->rowCount();
    }

    private static function deleteRemovedVoucherRecords(PDO $pdo): string
    {
        $deletedPositions = 0;

        if (self::tableExists($pdo, 'positions')) {
            if (self::tableExists($pdo, 'position_updates')) {
                try {
                    $pdo->exec(
                        "DELETE pu FROM position_updates pu
                         INNER JOIN positions p ON p.id = pu.position_id
                         WHERE LOWER(p.experiment_key) LIKE 'voucher%'"
                    );
                } catch (\Throwable) {}
            }

            if (self::tableExists($pdo, 'fills') && self::tableExists($pdo, 'orders')) {
                try {
                    $pdo->exec(
                        "DELETE f FROM fills f
                         INNER JOIN orders o ON o.id = f.order_id
                         LEFT JOIN positions p ON p.id = o.position_id
                         WHERE LOWER(f.mode) = 'voucher'
                            OR LOWER(o.mode) = 'voucher'
                            OR LOWER(COALESCE(o.strategy, '')) = 'voucher'
                            OR LOWER(COALESCE(p.experiment_key, '')) LIKE 'voucher%'"
                    );
                } catch (\Throwable) {}
            }

            if (self::tableExists($pdo, 'orders')) {
                try {
                    $pdo->exec(
                        "DELETE o FROM orders o
                         LEFT JOIN positions p ON p.id = o.position_id
                         WHERE LOWER(o.mode) = 'voucher'
                            OR LOWER(COALESCE(o.strategy, '')) = 'voucher'
                            OR LOWER(COALESCE(p.experiment_key, '')) LIKE 'voucher%'"
                    );
                } catch (\Throwable) {}
            }

            if (self::tableExists($pdo, 'trades')) {
                try {
                    $pdo->exec(
                        "DELETE t FROM trades t
                         LEFT JOIN positions p ON p.id = t.position_id
                         WHERE LOWER(t.mode) = 'voucher'
                            OR LOWER(t.strategy) = 'voucher'
                            OR LOWER(COALESCE(p.experiment_key, '')) LIKE 'voucher%'"
                    );
                } catch (\Throwable) {}
            }

            try {
                $stmtPos = $pdo->prepare("DELETE FROM positions WHERE LOWER(experiment_key) LIKE 'voucher%'");
                $stmtPos->execute();
                $deletedPositions = $stmtPos->rowCount();
            } catch (\Throwable) {}
        }

        foreach (['funding_payments', 'balances', 'equity_snapshots', 'risk_events'] as $table) {
            if (self::tableExists($pdo, $table)) {
                try {
                    $pdo->exec("DELETE FROM `{$table}` WHERE LOWER(mode) = 'voucher'");
                } catch (\Throwable) {}
            }
        }

        if (self::tableExists($pdo, 'cursor_position_checks')) {
            try {
                $pdo->exec(
                    "DELETE FROM cursor_position_checks
                     WHERE LOWER(experiment_key) LIKE 'voucher%'
                        OR LOWER(COALESCE(strategy_slug, '')) = 'voucher'"
                );
            } catch (\Throwable) {}
        }

        if (self::tableExists($pdo, 'ai_pending_entries')) {
            try {
                $pdo->exec(
                    "DELETE FROM ai_pending_entries
                     WHERE LOWER(experiment_key) LIKE 'voucher%'
                        OR LOWER(COALESCE(strategy_slug, '')) = 'voucher'"
                );
            } catch (\Throwable) {}
        }

        if (self::tableExists($pdo, 'ai_reviews')) {
            try {
                $pdo->exec("DELETE FROM ai_reviews WHERE LOWER(experiment_key) LIKE 'voucher%'");
            } catch (\Throwable) {}
        }

        return $deletedPositions > 0 ? 'purged voucher positions ' . $deletedPositions : 'voucher db clean';
    }

    private static function normalizePositionTimestamps(PDO $pdo): string
    {
        if (!self::tableExists($pdo, 'positions')) {
            return 'timestamp normalize skipped';
        }

        $notes = [];

        if (self::columnExists($pdo, 'positions', 'opened_at')) {
            $pdo->exec(
                'UPDATE positions
                 SET created_at = DATE_ADD(opened_at, INTERVAL 210 MINUTE),
                     closed_at = IF(closed_at IS NULL, NULL, DATE_ADD(closed_at, INTERVAL 210 MINUTE))
                 WHERE ABS(TIMESTAMPDIFF(MINUTE, opened_at, created_at)) <= 5'
            );
            $notes[] = 'converted utc datetimes to +03:30';

            if (self::indexExists($pdo, 'positions', 'idx_positions_opened_at')) {
                $pdo->exec('ALTER TABLE positions DROP INDEX idx_positions_opened_at');
            }

            $pdo->exec('ALTER TABLE positions DROP COLUMN opened_at');
            $notes[] = 'dropped opened_at';
        }

        if (self::columnExists($pdo, 'positions', 'last_update_sent_at')) {
            if (self::indexExists($pdo, 'positions', 'idx_positions_last_update_sent_at')) {
                $pdo->exec('ALTER TABLE positions DROP INDEX idx_positions_last_update_sent_at');
            }

            $pdo->exec('ALTER TABLE positions DROP COLUMN last_update_sent_at');
            $notes[] = 'dropped last_update_sent_at';
        }

        if (!self::indexExists($pdo, 'positions', 'idx_positions_created_at')) {
            $pdo->exec('ALTER TABLE positions ADD KEY idx_positions_created_at (created_at)');
            $notes[] = 'indexed created_at';
        }

        return $notes === [] ? 'timestamps ready' : implode(',', $notes);
    }

    private static function ensureLiveTradingColumns(PDO $pdo): string
    {
        if (!self::tableExists($pdo, 'positions')) {
            return 'live columns skipped';
        }

        $added = [];
        $columns = [
            'quantity' => 'ALTER TABLE positions ADD COLUMN quantity DECIMAL(24,12) NULL AFTER current_price',
            'position_size' => 'ALTER TABLE positions ADD COLUMN position_size DECIMAL(24,12) NULL AFTER quantity',
            'exchange_order_id' => 'ALTER TABLE positions ADD COLUMN exchange_order_id VARCHAR(64) NULL AFTER position_size',
            'exchange_symbol' => 'ALTER TABLE positions ADD COLUMN exchange_symbol VARCHAR(64) NULL AFTER exchange_order_id',
            'open_fee' => 'ALTER TABLE positions ADD COLUMN open_fee DECIMAL(24,12) NULL AFTER exchange_symbol',
            'close_fee' => 'ALTER TABLE positions ADD COLUMN close_fee DECIMAL(24,12) NULL AFTER open_fee',
            'funding_fee' => 'ALTER TABLE positions ADD COLUMN funding_fee DECIMAL(24,12) NULL AFTER close_fee',
            'realized_pnl_usdt' => 'ALTER TABLE positions ADD COLUMN realized_pnl_usdt DECIMAL(24,12) NULL AFTER funding_fee',
            'position_pnl_usdt' => 'ALTER TABLE positions ADD COLUMN position_pnl_usdt DECIMAL(24,12) NULL AFTER realized_pnl_usdt',
            'margin_mode' => 'ALTER TABLE positions ADD COLUMN margin_mode VARCHAR(16) NULL AFTER position_pnl_usdt',
            'take_profit_2' => 'ALTER TABLE positions ADD COLUMN take_profit_2 DECIMAL(24,12) NULL AFTER take_profit',
            'take_profit_3' => 'ALTER TABLE positions ADD COLUMN take_profit_3 DECIMAL(24,12) NULL AFTER take_profit_2',
        ];

        foreach ($columns as $name => $sql) {
            if (!self::columnExists($pdo, 'positions', $name)) {
                $pdo->exec($sql);
                $added[] = $name;
            }
        }

        return $added === [] ? 'live columns ready' : 'added ' . implode(',', $added);
    }

    private static function ensureAiAnalystSchema(PDO $pdo): string
    {
        $notes = [];

        if (self::tableExists($pdo, 'positions')) {
            $columns = [
                'ai_reviewed' => "ALTER TABLE positions ADD COLUMN ai_reviewed TINYINT(1) NOT NULL DEFAULT 0 AFTER experiment_key",
                'ai_decision' => "ALTER TABLE positions ADD COLUMN ai_decision VARCHAR(16) NULL AFTER ai_reviewed",
                'ai_adjusted' => "ALTER TABLE positions ADD COLUMN ai_adjusted TINYINT(1) NOT NULL DEFAULT 0 AFTER ai_decision",
                'ai_labels_json' => "ALTER TABLE positions ADD COLUMN ai_labels_json JSON NULL AFTER ai_adjusted",
                'ai_rationale' => "ALTER TABLE positions ADD COLUMN ai_rationale TEXT NULL AFTER ai_labels_json",
                'ai_review_id' => "ALTER TABLE positions ADD COLUMN ai_review_id BIGINT UNSIGNED NULL AFTER ai_rationale",
            ];
            foreach ($columns as $name => $sql) {
                if (!self::columnExists($pdo, 'positions', $name)) {
                    $pdo->exec($sql);
                    $notes[] = 'positions.' . $name;
                }
            }
        }

        if (!self::tableExists($pdo, 'ai_reviews')) {
            $pdo->exec(
                "CREATE TABLE ai_reviews (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    fingerprint VARCHAR(191) NOT NULL,
                    symbol VARCHAR(32) NOT NULL,
                    timeframe VARCHAR(8) NOT NULL,
                    strategy_id BIGINT UNSIGNED NOT NULL,
                    experiment_key VARCHAR(64) NOT NULL,
                    candle_open_time BIGINT UNSIGNED NOT NULL,
                    strategy_side ENUM('LONG', 'SHORT') NOT NULL,
                    strategy_entry DECIMAL(24,12) NOT NULL,
                    strategy_stop_loss DECIMAL(24,12) NOT NULL,
                    strategy_take_profit DECIMAL(24,12) NOT NULL,
                    ai_decision VARCHAR(16) NOT NULL,
                    ai_side ENUM('LONG', 'SHORT') NOT NULL,
                    ai_entry DECIMAL(24,12) NOT NULL,
                    ai_stop_loss DECIMAL(24,12) NOT NULL,
                    ai_take_profit DECIMAL(24,12) NOT NULL,
                    ai_confidence TINYINT UNSIGNED NOT NULL DEFAULT 0,
                    labels_json JSON NULL,
                    rationale TEXT NULL,
                    interaction_id VARCHAR(128) NULL,
                    raw_response_json JSON NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_ai_reviews_fingerprint (fingerprint),
                    KEY idx_ai_reviews_created (created_at),
                    KEY idx_ai_reviews_symbol (symbol, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $notes[] = 'ai_reviews';
        }

        if (!self::tableExists($pdo, 'ai_pending_entries')) {
            $pdo->exec(
                "CREATE TABLE ai_pending_entries (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    review_id BIGINT UNSIGNED NULL,
                    fingerprint VARCHAR(191) NOT NULL,
                    symbol VARCHAR(32) NOT NULL,
                    timeframe VARCHAR(8) NOT NULL,
                    strategy_id BIGINT UNSIGNED NOT NULL,
                    strategy_slug VARCHAR(50) NULL,
                    experiment_key VARCHAR(64) NOT NULL,
                    candle_open_time BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    side ENUM('LONG', 'SHORT') NOT NULL,
                    entry_price DECIMAL(24,12) NOT NULL,
                    entry_min DECIMAL(24,12) NULL,
                    entry_max DECIMAL(24,12) NULL,
                    stop_loss DECIMAL(24,12) NOT NULL,
                    take_profit DECIMAL(24,12) NOT NULL,
                    take_profit_2 DECIMAL(24,12) NULL,
                    take_profit_3 DECIMAL(24,12) NULL,
                    confidence TINYINT UNSIGNED NOT NULL,
                    risk_reward DECIMAL(8,4) NOT NULL,
                    leverage SMALLINT UNSIGNED NOT NULL,
                    quantity DECIMAL(24,12) NULL,
                    position_size DECIMAL(24,12) NULL,
                    reasons_json JSON NULL,
                    labels_json JSON NULL,
                    rationale TEXT NULL,
                    status ENUM('PENDING', 'FILLED', 'EXPIRED', 'CANCELLED') NOT NULL DEFAULT 'PENDING',
                    expires_at DATETIME NOT NULL,
                    filled_position_id BIGINT UNSIGNED NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_ai_pending_status (status, expires_at),
                    KEY idx_ai_pending_fingerprint (fingerprint),
                    CONSTRAINT fk_ai_pending_review FOREIGN KEY (review_id) REFERENCES ai_reviews (id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $notes[] = 'ai_pending_entries';
        }

        if (self::tableExists($pdo, 'ai_pending_entries')) {
            $pendingCols = [
                'entry_min' => "ALTER TABLE ai_pending_entries ADD COLUMN entry_min DECIMAL(24,12) NULL AFTER entry_price",
                'entry_max' => "ALTER TABLE ai_pending_entries ADD COLUMN entry_max DECIMAL(24,12) NULL AFTER entry_min",
                'take_profit_2' => "ALTER TABLE ai_pending_entries ADD COLUMN take_profit_2 DECIMAL(24,12) NULL AFTER take_profit",
                'take_profit_3' => "ALTER TABLE ai_pending_entries ADD COLUMN take_profit_3 DECIMAL(24,12) NULL AFTER take_profit_2",
            ];
            foreach ($pendingCols as $name => $sql) {
                if (!self::columnExists($pdo, 'ai_pending_entries', $name)) {
                    $pdo->exec($sql);
                    $notes[] = 'ai_pending_entries.' . $name;
                }
            }

            try {
                $pdo->exec('ALTER TABLE ai_pending_entries DROP FOREIGN KEY fk_ai_pending_review');
            } catch (\Throwable) {
            }
            try {
                $pdo->exec('ALTER TABLE ai_pending_entries MODIFY review_id BIGINT UNSIGNED NULL');
                $notes[] = 'ai_pending_entries.review_id nullable';
            } catch (\Throwable) {
            }
            try {
                $pdo->exec(
                    'ALTER TABLE ai_pending_entries
                     ADD CONSTRAINT fk_ai_pending_review FOREIGN KEY (review_id) REFERENCES ai_reviews (id)'
                );
            } catch (\Throwable) {
            }
        }

        return $notes === [] ? 'ai schema ready' : 'ai added ' . implode(',', $notes);
    }

    private static function ensureCursorPositionCheckSchema(PDO $pdo): string
    {
        if (self::tableExists($pdo, 'cursor_position_checks')) {
            return 'cursor_position_checks ready';
        }

        $pdo->exec(
            "CREATE TABLE cursor_position_checks (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                fingerprint VARCHAR(191) NOT NULL,
                book ENUM('live', 'paper') NOT NULL,
                symbol VARCHAR(32) NOT NULL,
                timeframe VARCHAR(8) NOT NULL,
                strategy_id BIGINT UNSIGNED NOT NULL,
                strategy_slug VARCHAR(50) NULL,
                experiment_key VARCHAR(64) NOT NULL,
                candle_open_time BIGINT UNSIGNED NOT NULL DEFAULT 0,
                signal_json JSON NOT NULL,
                models_json JSON NOT NULL,
                status ENUM('PENDING', 'READY', 'OPENED', 'EXPIRED', 'FAILED', 'REJECTED') NOT NULL DEFAULT 'PENDING',
                opened_position_id BIGINT UNSIGNED NULL,
                expires_at DATETIME NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_cursor_check_fp (fingerprint),
                KEY idx_cursor_check_status (status, expires_at),
                KEY idx_cursor_check_book (book, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        return 'cursor_position_checks created';
    }

    private static function ensureMartingaleSchema(PDO $pdo): string
    {
        if (self::tableExists($pdo, 'martingale_cycles')) {
            return 'martingale_cycles ready';
        }

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS martingale_cycles (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                cycle_id VARCHAR(64) NOT NULL UNIQUE,
                symbol VARCHAR(32) NOT NULL,
                side ENUM('LONG', 'SHORT') NOT NULL,
                state ENUM('IDLE', 'ACTIVE', 'AVERAGING', 'CLOSING', 'COMPLETED') NOT NULL DEFAULT 'IDLE',
                step INT UNSIGNED NOT NULL DEFAULT 0,
                base_order_size DECIMAL(16, 4) NOT NULL DEFAULT 5.0000,
                safety_order_size DECIMAL(16, 4) NOT NULL DEFAULT 5.0000,
                max_safety_orders INT UNSIGNED NOT NULL DEFAULT 5,
                price_deviation_pct DECIMAL(8, 4) NOT NULL DEFAULT 1.5000,
                step_scale DECIMAL(8, 4) NOT NULL DEFAULT 1.3000,
                volume_scale DECIMAL(8, 4) NOT NULL DEFAULT 1.2000,
                take_profit_pct DECIMAL(8, 4) NOT NULL DEFAULT 1.5000,
                cycle_stop_loss_pct DECIMAL(8, 4) NOT NULL DEFAULT 3.0000,
                max_cycle_allocation DECIMAL(16, 4) NOT NULL DEFAULT 100.0000,
                allocated_margin DECIMAL(16, 4) NOT NULL DEFAULT 0.0000,
                total_quantity DECIMAL(24, 8) NOT NULL DEFAULT 0.00000000,
                weighted_avg_price DECIMAL(24, 8) NOT NULL DEFAULT 0.00000000,
                base_entry_price DECIMAL(24, 8) NULL,
                current_take_profit DECIMAL(24, 8) NULL,
                cycle_stop_loss_price DECIMAL(24, 8) NULL,
                tp_order_id VARCHAR(64) NULL,
                last_fill_price DECIMAL(24, 8) NULL,
                last_step_at BIGINT UNSIGNED NULL,
                last_step_candle_time BIGINT UNSIGNED NULL,
                active_position_id BIGINT UNSIGNED NULL,
                mode ENUM('live', 'paper') NOT NULL DEFAULT 'live',
                context_data JSON NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_mtg_symbol (symbol),
                INDEX idx_mtg_state (state),
                INDEX idx_mtg_pos (active_position_id),
                INDEX idx_mtg_mode (mode)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        return 'martingale_cycles created';
    }

    private static function ensureTelegramSignalSchema(PDO $pdo): string
    {
        $created = [];

        if (!self::tableExists($pdo, 'telegram_signal_channels')) {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS telegram_signal_channels (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    username VARCHAR(64) NOT NULL,
                    title VARCHAR(191) NULL,
                    status ENUM('candidate', 'watchlist', 'ignored') NOT NULL DEFAULT 'candidate',
                    last_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    parse_hits INT UNSIGNED NOT NULL DEFAULT 0,
                    message_count INT UNSIGNED NOT NULL DEFAULT 0,
                    long_count INT UNSIGNED NOT NULL DEFAULT 0,
                    short_count INT UNSIGNED NOT NULL DEFAULT 0,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_tg_signal_channel (username),
                    KEY idx_tg_signal_status (status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $created[] = 'telegram_signal_channels';
        }

        if (!self::tableExists($pdo, 'telegram_signal_messages')) {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS telegram_signal_messages (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    channel_id BIGINT UNSIGNED NOT NULL,
                    telegram_message_id BIGINT UNSIGNED NOT NULL,
                    posted_at DATETIME NULL,
                    raw_text MEDIUMTEXT NOT NULL,
                    parsed_json JSON NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_tg_signal_message (channel_id, telegram_message_id),
                    KEY idx_tg_signal_msg_channel (channel_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $created[] = 'telegram_signal_messages';
        }

        if (!self::tableExists($pdo, 'telegram_parsed_signals')) {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS telegram_parsed_signals (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    channel_id BIGINT UNSIGNED NOT NULL,
                    message_id BIGINT UNSIGNED NOT NULL,
                    symbol VARCHAR(32) NOT NULL,
                    side ENUM('LONG', 'SHORT') NOT NULL,
                    entry_price DECIMAL(24,12) NULL,
                    take_profit DECIMAL(24,12) NULL,
                    stop_loss DECIMAL(24,12) NULL,
                    confidence TINYINT UNSIGNED NOT NULL DEFAULT 0,
                    paper_position_id BIGINT UNSIGNED NULL,
                    status ENUM('parsed', 'opened', 'skipped', 'expired') NOT NULL DEFAULT 'parsed',
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_tg_parsed_message (message_id),
                    KEY idx_tg_parsed_channel (channel_id, status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $created[] = 'telegram_parsed_signals';
        }

        return $created === [] ? 'telegram signal schema ready' : 'telegram signal schema created ' . implode(',', $created);
    }

    private static function deleteRemovedDemoRecords(PDO $pdo): string
    {
        $deletedPositions = 0;

        if (self::tableExists($pdo, 'positions')) {
            if (self::tableExists($pdo, 'position_updates')) {
                try {
                    $pdo->exec(
                        "DELETE pu FROM position_updates pu
                         INNER JOIN positions p ON p.id = pu.position_id
                         WHERE LOWER(COALESCE(p.experiment_key, '')) LIKE 'demo%'"
                    );
                } catch (Throwable) {}
            }

            if (self::tableExists($pdo, 'fills') && self::tableExists($pdo, 'orders')) {
                try {
                    $pdo->exec(
                        "DELETE f FROM fills f
                         INNER JOIN orders o ON o.id = f.order_id
                         LEFT JOIN positions p ON p.id = o.position_id
                         WHERE LOWER(f.mode) = 'demo'
                            OR LOWER(o.mode) = 'demo'
                            OR LOWER(COALESCE(p.experiment_key, '')) LIKE 'demo%'"
                    );
                } catch (Throwable) {}
            }

            if (self::tableExists($pdo, 'orders')) {
                try {
                    $pdo->exec(
                        "DELETE o FROM orders o
                         LEFT JOIN positions p ON p.id = o.position_id
                         WHERE LOWER(o.mode) = 'demo'
                            OR LOWER(COALESCE(p.experiment_key, '')) LIKE 'demo%'"
                    );
                } catch (Throwable) {}
            }

            if (self::tableExists($pdo, 'trades')) {
                try {
                    $pdo->exec(
                        "DELETE t FROM trades t
                         LEFT JOIN positions p ON p.id = t.position_id
                         WHERE LOWER(t.mode) = 'demo'
                            OR LOWER(COALESCE(p.experiment_key, '')) LIKE 'demo%'"
                    );
                } catch (Throwable) {}
            }

            try {
                $stmtPos = $pdo->prepare("DELETE FROM positions WHERE LOWER(COALESCE(experiment_key, '')) LIKE 'demo%'");
                $stmtPos->execute();
                $deletedPositions = $stmtPos->rowCount();
            } catch (Throwable) {}
        }

        foreach (['funding_payments', 'balances', 'equity_snapshots', 'risk_events', 'martingale_cycles'] as $table) {
            if (self::tableExists($pdo, $table)) {
                try {
                    $pdo->exec("DELETE FROM `{$table}` WHERE LOWER(mode) = 'demo'");
                } catch (Throwable) {}
            }
        }

        if (self::tableExists($pdo, 'cursor_position_checks')) {
            try {
                $pdo->exec("DELETE FROM cursor_position_checks WHERE LOWER(book) = 'demo' OR LOWER(experiment_key) LIKE 'demo%'");
            } catch (Throwable) {}
        }

        if (self::tableExists($pdo, 'ai_pending_entries')) {
            try {
                $pdo->exec("DELETE FROM ai_pending_entries WHERE LOWER(experiment_key) LIKE 'demo%'");
            } catch (Throwable) {}
        }

        if (self::tableExists($pdo, 'ai_reviews')) {
            try {
                $pdo->exec("DELETE FROM ai_reviews WHERE LOWER(experiment_key) LIKE 'demo%'");
            } catch (Throwable) {}
        }

        return $deletedPositions > 0 ? 'purged demo positions ' . $deletedPositions : 'demo db clean';
    }

    private static function removeDemoModeEnums(PDO $pdo): string
    {
        $updated = [];
        try {
            if (self::tableExists($pdo, 'martingale_cycles') && self::columnExists($pdo, 'martingale_cycles', 'mode')) {
                $pdo->exec("ALTER TABLE martingale_cycles MODIFY COLUMN mode ENUM('live', 'paper') NOT NULL DEFAULT 'live'");
                $updated[] = 'martingale_cycles.mode';
            }
        } catch (Throwable) {
        }

        try {
            if (self::tableExists($pdo, 'cursor_position_checks') && self::columnExists($pdo, 'cursor_position_checks', 'book')) {
                $pdo->exec("ALTER TABLE cursor_position_checks MODIFY COLUMN book ENUM('live', 'paper') NOT NULL");
                $updated[] = 'cursor_position_checks.book';
            }
        } catch (Throwable) {
        }

        return $updated === [] ? '' : 'demo enums removed (' . implode(',', $updated) . ')';
    }

    private static function ensureClosedByUserStatus(PDO $pdo): string
    {
        if (!self::tableExists($pdo, 'positions') || !self::columnExists($pdo, 'positions', 'status')) {
            return 'status enum skipped';
        }

        $pdo->exec(
            "ALTER TABLE positions
             MODIFY COLUMN status ENUM('OPEN', 'TP_HIT', 'SL_HIT', 'CLOSED', 'EXPIRED', 'CLOSED_BY_USER')
             NOT NULL DEFAULT 'OPEN'"
        );

        return 'status enum CLOSED_BY_USER';
    }

    private static function mergeSignalsIntoPositions(PDO $pdo): string
    {
        if (!self::tableExists($pdo, 'positions')) {
            return 'positions table missing (fresh install)';
        }

        $hasSignalId = self::columnExists($pdo, 'positions', 'signal_id');
        $hasStrategyId = self::columnExists($pdo, 'positions', 'strategy_id');
        $hasSignals = self::tableExists($pdo, 'signals');

        if (!$hasSignalId && $hasStrategyId) {
            if ($hasSignals) {
                $pdo->exec('DROP TABLE IF EXISTS signals');
                return 'signals dropped (already merged)';
            }

            return 'positions already merged';
        }

        if (!$hasSignalId) {
            return 'positions has no signal_id';
        }

        $alters = [
            'timeframe' => "ALTER TABLE positions ADD COLUMN timeframe VARCHAR(8) NULL AFTER side",
            'strategy_id' => "ALTER TABLE positions ADD COLUMN strategy_id BIGINT UNSIGNED NULL AFTER timeframe",
            'confidence' => "ALTER TABLE positions ADD COLUMN confidence TINYINT UNSIGNED NULL AFTER strategy_id",
            'risk_reward' => "ALTER TABLE positions ADD COLUMN risk_reward DECIMAL(8,4) NULL AFTER confidence",
            'reasons_json' => "ALTER TABLE positions ADD COLUMN reasons_json JSON NULL AFTER leverage",
            'telegram_message_id' => "ALTER TABLE positions ADD COLUMN telegram_message_id BIGINT NULL AFTER reasons_json",
            'candle_open_time' => "ALTER TABLE positions ADD COLUMN candle_open_time BIGINT UNSIGNED NULL AFTER telegram_message_id",
        ];

        foreach ($alters as $column => $sql) {
            if (!self::columnExists($pdo, 'positions', $column)) {
                $pdo->exec($sql);
            }
        }

        if ($hasSignals) {
            $pdo->exec(
                'UPDATE positions p
                 INNER JOIN signals s ON s.id = p.signal_id
                 SET p.timeframe = s.timeframe,
                     p.strategy_id = s.strategy_id,
                     p.confidence = s.confidence,
                     p.risk_reward = s.risk_reward,
                     p.reasons_json = s.reasons_json,
                     p.telegram_message_id = s.telegram_message_id,
                     p.candle_open_time = s.candle_open_time'
            );
        }

        $openTsColumn = self::columnExists($pdo, 'positions', 'opened_at') ? 'opened_at' : 'created_at';
        $pdo->exec(
            "UPDATE positions
             SET timeframe = COALESCE(timeframe, '5m'),
                 confidence = COALESCE(confidence, 0),
                 risk_reward = COALESCE(risk_reward, 2),
                 reasons_json = COALESCE(reasons_json, JSON_ARRAY()),
                 candle_open_time = COALESCE(candle_open_time, UNIX_TIMESTAMP({$openTsColumn}) * 1000)
             WHERE timeframe IS NULL
                OR confidence IS NULL
                OR risk_reward IS NULL
                OR reasons_json IS NULL
                OR candle_open_time IS NULL"
        );

        if (self::columnExists($pdo, 'positions', 'strategy_id')) {
            $pdo->exec(
                'UPDATE positions p
                 LEFT JOIN strategies st ON st.slug = \'breakout\'
                 SET p.strategy_id = st.id
                 WHERE p.strategy_id IS NULL'
            );
        }

        self::dropForeignKeys($pdo, 'positions', ['fk_positions_signal']);

        if (self::indexExists($pdo, 'positions', 'uq_positions_signal_id')) {
            $pdo->exec('ALTER TABLE positions DROP INDEX uq_positions_signal_id');
        }

        if (self::columnExists($pdo, 'positions', 'signal_id')) {
            $pdo->exec('ALTER TABLE positions DROP COLUMN signal_id');
        }

        $pdo->exec('ALTER TABLE positions MODIFY timeframe VARCHAR(8) NOT NULL');
        $pdo->exec('ALTER TABLE positions MODIFY strategy_id BIGINT UNSIGNED NOT NULL');
        $pdo->exec('ALTER TABLE positions MODIFY confidence TINYINT UNSIGNED NOT NULL');
        $pdo->exec('ALTER TABLE positions MODIFY risk_reward DECIMAL(8,4) NOT NULL');
        $pdo->exec('ALTER TABLE positions MODIFY reasons_json JSON NOT NULL');
        $pdo->exec('ALTER TABLE positions MODIFY candle_open_time BIGINT UNSIGNED NOT NULL');

        if (!self::indexExists($pdo, 'positions', 'uq_positions_duplicate')) {
            $pdo->exec(
                'ALTER TABLE positions
                 ADD UNIQUE KEY uq_positions_duplicate (symbol, timeframe, strategy_id, candle_open_time, side)'
            );
        }

        if (!self::indexExists($pdo, 'positions', 'idx_positions_strategy_id')) {
            $pdo->exec('ALTER TABLE positions ADD KEY idx_positions_strategy_id (strategy_id)');
        }

        if (!self::foreignKeyExists($pdo, 'positions', 'fk_positions_strategy')) {
            $pdo->exec(
                'ALTER TABLE positions
                 ADD CONSTRAINT fk_positions_strategy FOREIGN KEY (strategy_id) REFERENCES strategies (id)'
            );
        }

        if ($hasSignals) {
            $pdo->exec('DROP TABLE IF EXISTS signals');
        }

        return 'merged signals into positions';
    }

    private static function runSchemaSql(PDO $pdo, string $sql): string
    {
        $statements = preg_split('/;\s*$/m', $sql) ?: [];
        $applied = 0;

        foreach ($statements as $statement) {
            $statement = trim($statement);

            if ($statement === '' || str_starts_with($statement, '--')) {
                continue;
            }

            try {
                $pdo->exec($statement);
                $applied++;
            } catch (Throwable $exception) {
                $message = $exception->getMessage();

                if (
                    str_contains($message, 'already exists')
                    || str_contains($message, 'Duplicate')
                    || str_contains($message, 'check that it exists')
                ) {
                    continue;
                }

                throw $exception;
            }
        }

        return 'schema statements=' . $applied;
    }

    private static function ensurePaperLedgerTables(PDO $pdo): string
    {
        $required = [
            'orders',
            'fills',
            'trades',
            'funding_payments',
            'balances',
            'equity_snapshots',
            'risk_events',
            'strategy_configurations',
            'market_snapshots',
        ];
        $present = [];
        $missing = [];
        foreach ($required as $table) {
            if (self::tableExists($pdo, $table)) {
                $present[] = $table;
            } else {
                $missing[] = $table;
            }
        }

        if ($missing !== []) {
            return 'paper ledger missing: ' . implode(',', $missing);
        }

        return 'paper ledger ready (' . count($present) . ' tables)';
    }

    private static function tableExists(PDO $pdo, string $table): bool
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table'
        );
        $stmt->execute(['table' => $table]);

        return (int) $stmt->fetchColumn() > 0;
    }

    private static function columnExists(PDO $pdo, string $table, string $column): bool
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column'
        );
        $stmt->execute(['table' => $table, 'column' => $column]);

        return (int) $stmt->fetchColumn() > 0;
    }

    private static function indexExists(PDO $pdo, string $table, string $index): bool
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND INDEX_NAME = :index'
        );
        $stmt->execute(['table' => $table, 'index' => $index]);

        return (int) $stmt->fetchColumn() > 0;
    }

    private static function foreignKeyExists(PDO $pdo, string $table, string $name): bool
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = :table
               AND CONSTRAINT_NAME = :name
               AND CONSTRAINT_TYPE = \'FOREIGN KEY\''
        );
        $stmt->execute(['table' => $table, 'name' => $name]);

        return (int) $stmt->fetchColumn() > 0;
    }

    private static function dropForeignKeys(PDO $pdo, string $table, array $names): void
    {
        foreach ($names as $name) {
            if (self::foreignKeyExists($pdo, $table, $name)) {
                $pdo->exec('ALTER TABLE `' . $table . '` DROP FOREIGN KEY `' . $name . '`');
            }
        }

        $stmt = $pdo->prepare(
            'SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = :table
               AND COLUMN_NAME = \'signal_id\'
               AND REFERENCED_TABLE_NAME IS NOT NULL'
        );
        $stmt->execute(['table' => $table]);
        $keys = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

        foreach ($keys as $key) {
            $pdo->exec('ALTER TABLE `' . $table . '` DROP FOREIGN KEY `' . $key . '`');
        }
    }
}
