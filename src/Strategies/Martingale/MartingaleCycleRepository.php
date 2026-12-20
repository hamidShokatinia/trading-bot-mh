<?php

declare(strict_types=1);

namespace TradingBot\Strategies\Martingale;

use PDO;
use RuntimeException;
use TradingBot\Support\AppTime;

final class MartingaleCycleRepository implements MartingaleCycleRepositoryInterface
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(array $data): MartingaleCycle
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO martingale_cycles (
                cycle_id, symbol, side, state, step,
                base_order_size, safety_order_size, max_safety_orders,
                price_deviation_pct, step_scale, volume_scale,
                take_profit_pct, cycle_stop_loss_pct, max_cycle_allocation,
                allocated_margin, total_quantity, weighted_avg_price,
                base_entry_price, current_take_profit, cycle_stop_loss_price,
                tp_order_id, last_fill_price, last_step_at, last_step_candle_time,
                active_position_id, mode, context_data
            ) VALUES (
                :cycle_id, :symbol, :side, :state, :step,
                :base_order_size, :safety_order_size, :max_safety_orders,
                :price_deviation_pct, :step_scale, :volume_scale,
                :take_profit_pct, :cycle_stop_loss_pct, :max_cycle_allocation,
                :allocated_margin, :total_quantity, :weighted_avg_price,
                :base_entry_price, :current_take_profit, :cycle_stop_loss_price,
                :tp_order_id, :last_fill_price, :last_step_at, :last_step_candle_time,
                :active_position_id, :mode, :context_data
            )'
        );

        $contextJson = isset($data['context_data'])
            ? (is_string($data['context_data'])
                ? $data['context_data']
                : json_encode($data['context_data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
            : null;

        $stmt->execute([
            'cycle_id' => (string) $data['cycle_id'],
            'symbol' => strtoupper((string) $data['symbol']),
            'side' => strtoupper((string) $data['side']),
            'state' => strtoupper((string) ($data['state'] ?? MartingaleCycle::STATE_ACTIVE)),
            'step' => (int) ($data['step'] ?? 0),
            'base_order_size' => (float) ($data['base_order_size'] ?? 5.0),
            'safety_order_size' => (float) ($data['safety_order_size'] ?? 5.0),
            'max_safety_orders' => (int) ($data['max_safety_orders'] ?? 5),
            'price_deviation_pct' => (float) ($data['price_deviation_pct'] ?? 1.5),
            'step_scale' => (float) ($data['step_scale'] ?? 1.3),
            'volume_scale' => (float) ($data['volume_scale'] ?? 1.2),
            'take_profit_pct' => (float) ($data['take_profit_pct'] ?? 1.5),
            'cycle_stop_loss_pct' => (float) ($data['cycle_stop_loss_pct'] ?? 3.0),
            'max_cycle_allocation' => (float) ($data['max_cycle_allocation'] ?? 100.0),
            'allocated_margin' => (float) ($data['allocated_margin'] ?? 0.0),
            'total_quantity' => (float) ($data['total_quantity'] ?? 0.0),
            'weighted_avg_price' => (float) ($data['weighted_avg_price'] ?? 0.0),
            'base_entry_price' => $data['base_entry_price'] ?? null,
            'current_take_profit' => $data['current_take_profit'] ?? null,
            'cycle_stop_loss_price' => $data['cycle_stop_loss_price'] ?? null,
            'tp_order_id' => $data['tp_order_id'] ?? null,
            'last_fill_price' => $data['last_fill_price'] ?? null,
            'last_step_at' => $data['last_step_at'] ?? null,
            'last_step_candle_time' => $data['last_step_candle_time'] ?? null,
            'active_position_id' => $data['active_position_id'] ?? null,
            'mode' => self::normalizeMode((string) ($data['mode'] ?? 'paper')),
            'context_data' => $contextJson,
        ]);

        $created = $this->find((int) $this->pdo->lastInsertId());
        if ($created === null) {
            throw new RuntimeException('Failed to load created Martingale cycle.');
        }

        return $created;
    }

    public function find(int $id): ?MartingaleCycle
    {
        $stmt = $this->pdo->prepare('SELECT * FROM martingale_cycles WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? MartingaleCycle::fromRow($row) : null;
    }

    public function findByCycleId(string $cycleId): ?MartingaleCycle
    {
        $stmt = $this->pdo->prepare('SELECT * FROM martingale_cycles WHERE cycle_id = :cycle_id LIMIT 1');
        $stmt->execute(['cycle_id' => $cycleId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? MartingaleCycle::fromRow($row) : null;
    }

    public function findActiveBySymbol(string $symbol, string $mode): ?MartingaleCycle
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM martingale_cycles
             WHERE symbol = :symbol AND mode = :mode
               AND state IN ('ACTIVE', 'AVERAGING', 'CLOSING')
             ORDER BY id DESC
             LIMIT 1"
        );
        $stmt->execute([
            'symbol' => strtoupper($symbol),
            'mode' => self::normalizeMode($mode),
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? MartingaleCycle::fromRow($row) : null;
    }

    public function findActiveByPositionId(int $positionId): ?MartingaleCycle
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM martingale_cycles
             WHERE active_position_id = :position_id
               AND state IN ('ACTIVE', 'AVERAGING', 'CLOSING')
             ORDER BY id DESC
             LIMIT 1"
        );
        $stmt->execute(['position_id' => $positionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? MartingaleCycle::fromRow($row) : null;
    }

    public function listActive(?string $mode = null): array
    {
        if ($mode !== null && $mode !== '') {
            $stmt = $this->pdo->prepare(
                "SELECT * FROM martingale_cycles
                 WHERE mode = :mode AND state IN ('ACTIVE', 'AVERAGING', 'CLOSING')
                 ORDER BY id ASC"
            );
            $stmt->execute(['mode' => self::normalizeMode($mode)]);
        } else {
            $stmt = $this->pdo->query(
                "SELECT * FROM martingale_cycles
                 WHERE state IN ('ACTIVE', 'AVERAGING', 'CLOSING')
                 ORDER BY id ASC"
            );
        }

        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map([MartingaleCycle::class, 'fromRow'], $rows ?: []);
    }

    public function countActive(string $mode): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM martingale_cycles
             WHERE mode = :mode AND state IN ('ACTIVE', 'AVERAGING', 'CLOSING')"
        );
        $stmt->execute(['mode' => self::normalizeMode($mode)]);

        return (int) $stmt->fetchColumn();
    }

    public function lastCompletedAt(string $symbol, string $mode): ?int
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM martingale_cycles
             WHERE symbol = :symbol AND mode = :mode AND state = 'COMPLETED'
             ORDER BY id DESC
             LIMIT 1"
        );
        $stmt->execute([
            'symbol' => strtoupper($symbol),
            'mode' => self::normalizeMode($mode),
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }

        return MartingaleCycle::fromRow($row)->completedAtUnix();
    }

    public function update(int $id, array $fields): MartingaleCycle
    {
        $allowed = [
            'state',
            'step',
            'allocated_margin',
            'total_quantity',
            'weighted_avg_price',
            'base_entry_price',
            'current_take_profit',
            'cycle_stop_loss_price',
            'tp_order_id',
            'last_fill_price',
            'last_step_at',
            'last_step_candle_time',
            'active_position_id',
            'context_data',
        ];

        $sets = [];
        $params = ['id' => $id];

        foreach ($allowed as $col) {
            if (!array_key_exists($col, $fields)) {
                continue;
            }
            $val = $fields[$col];
            if ($col === 'context_data' && is_array($val)) {
                $val = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $sets[] = "{$col} = :{$col}";
            $params[$col] = $val;
        }

        if ($sets !== []) {
            $sql = 'UPDATE martingale_cycles SET ' . implode(', ', $sets) . ' WHERE id = :id';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
        }

        $updated = $this->find($id);
        if ($updated === null) {
            throw new RuntimeException('Martingale cycle not found after update: #' . $id);
        }

        return $updated;
    }

    public function sumClosedLeveragedPercentToday(string $mode): float
    {
        $normalized = self::normalizeMode($mode);
        $modeSql = $normalized === 'live'
            ? "AND p.exchange_order_id IS NOT NULL AND p.exchange_order_id <> '' AND p.experiment_key NOT LIKE 'sim:%'"
            : "AND (p.experiment_key LIKE 'sim:%' OR p.exchange_order_id IS NULL OR p.exchange_order_id = '')";

        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(p.leveraged_pnl_percent), 0)
             FROM positions p
             INNER JOIN strategies s ON s.id = p.strategy_id
             WHERE s.slug = 'martingale'
               AND p.status IN ('TP_HIT', 'SL_HIT', 'CLOSED', 'CLOSED_BY_USER')
               AND p.closed_at >= :since
               {$modeSql}"
        );
        $stmt->execute(['since' => AppTime::startOfDay()]);

        return (float) $stmt->fetchColumn();
    }

    private static function normalizeMode(string $mode): string
    {
        return strtolower(trim($mode)) === 'live' ? 'live' : 'paper';
    }
}
