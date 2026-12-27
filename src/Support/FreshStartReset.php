<?php

declare(strict_types=1);

namespace TradingBot\Support;

use PDO;
use Throwable;

/**
 * Wipe trade history / risk logs and reset paper equity for a clean strategy restart.
 */
final class FreshStartReset
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $root,
        private readonly float $equity = 1000.0,
    ) {
    }

    /**
     * @return array{ok: bool, equity: float, deleted_rows: array<string, int|string>, cleared_log_files: int, enabled: list<string>, message: string}
     */
    public function run(): array
    {
        $deleted = [];

        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');

            foreach ([
                'position_updates',
                'fills',
                'orders',
                'trades',
                'funding_payments',
                'ai_pending_entries',
                'ai_reviews',
                'cursor_position_checks',
                'risk_events',
                'equity_snapshots',
                'market_snapshots',
                'martingale_cycles',
                'positions',
            ] as $table) {
                try {
                    $count = (int) $this->pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
                    $this->pdo->exec("DELETE FROM `{$table}`");
                    try {
                        $this->pdo->exec("ALTER TABLE `{$table}` AUTO_INCREMENT = 1");
                    } catch (Throwable) {
                    }
                    $deleted[$table] = $count;
                } catch (Throwable $e) {
                    $deleted[$table] = 'skip: ' . $e->getMessage();
                }
            }

            $stmt = $this->pdo->prepare(
                "INSERT INTO balances (mode, currency, available, total)
                 VALUES ('paper', 'USDT', :a1, :t1), ('sim', 'USDT', :a2, :t2)
                 ON DUPLICATE KEY UPDATE available = VALUES(available), total = VALUES(total), updated_at = CURRENT_TIMESTAMP"
            );
            $stmt->execute([
                'a1' => $this->equity,
                't1' => $this->equity,
                'a2' => $this->equity,
                't2' => $this->equity,
            ]);

            $strategies = [
                ['Martingale DCA', 'martingale', 'Multi-step Dollar-Cost Averaging (DCA) Martingale with dynamic leverage and ATR/RSI/BB signals', 1],
                ['NY Session', 'ny_session', 'Paper-only New York session liquidity, structure shift, and propulsion-block entries', 1],
            ];

            $ins = $this->pdo->prepare(
                'INSERT INTO strategies (name, slug, description, enabled, configuration_json)
                 VALUES (:name, :slug, :description, :enabled, JSON_OBJECT())
                 ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description),
                   enabled = VALUES(enabled), updated_at = CURRENT_TIMESTAMP'
            );
            $insCfg = $this->pdo->prepare(
                'INSERT INTO strategy_configurations (strategy_slug, enabled, configuration_json)
                 VALUES (:slug, :enabled, JSON_OBJECT())
                 ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), updated_at = CURRENT_TIMESTAMP'
            );

            foreach ($strategies as [$name, $slug, $description, $enabled]) {
                $ins->execute([
                    'name' => $name,
                    'slug' => $slug,
                    'description' => $description,
                    'enabled' => $enabled,
                ]);
                try {
                    $insCfg->execute(['slug' => $slug, 'enabled' => $enabled]);
                } catch (Throwable) {
                }
            }

            try {
                $this->pdo->exec("DELETE FROM strategies WHERE slug NOT IN ('martingale', 'ny_session')");
                $this->pdo->exec("DELETE FROM strategy_configurations WHERE strategy_slug NOT IN ('martingale', 'ny_session')");
            } catch (Throwable) {
            }

            $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return [
            'ok' => true,
            'equity' => $this->equity,
            'deleted_rows' => $deleted,
            'cleared_log_files' => $this->clearLogFiles(),
            'enabled' => ['martingale', 'ny_session'],
            'message' => 'Paper book reset to $' . number_format($this->equity, 0) . '. History cleared. Martingale DCA and paper NY Session enabled.',
        ];
    }

    private function clearLogFiles(): int
    {
        $cleared = 0;
        $logDir = $this->root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
        if (!is_dir($logDir)) {
            return 0;
        }

        foreach (scandir($logDir) ?: [] as $name) {
            if ($name === '.' || $name === '..' || $name === '.gitkeep') {
                continue;
            }
            $full = $logDir . DIRECTORY_SEPARATOR . $name;
            if (is_file($full) && @unlink($full)) {
                $cleared++;
            }
        }

        return $cleared;
    }
}
