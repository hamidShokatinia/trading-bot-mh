<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use PDO;
use TradingBot\Support\AppTime;

final class PendingEntryRepository implements PendingEntryRepositoryInterface
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(array $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO ai_pending_entries (
                review_id, fingerprint, symbol, timeframe, strategy_id, strategy_slug,
                experiment_key, candle_open_time, side, entry_price, entry_min, entry_max,
                stop_loss, take_profit, take_profit_2, take_profit_3,
                confidence, risk_reward, leverage, quantity, position_size,
                reasons_json, labels_json, rationale, status, expires_at, created_at
            ) VALUES (
                :review_id, :fingerprint, :symbol, :timeframe, :strategy_id, :strategy_slug,
                :experiment_key, :candle_open_time, :side, :entry_price, :entry_min, :entry_max,
                :stop_loss, :take_profit, :take_profit_2, :take_profit_3,
                :confidence, :risk_reward, :leverage, :quantity, :position_size,
                :reasons_json, :labels_json, :rationale, :status, :expires_at, :created_at
            )'
        );
        $stmt->execute([
            'review_id' => $data['review_id'],
            'fingerprint' => $data['fingerprint'],
            'symbol' => $data['symbol'],
            'timeframe' => $data['timeframe'],
            'strategy_id' => $data['strategy_id'],
            'strategy_slug' => $data['strategy_slug'] ?? null,
            'experiment_key' => $data['experiment_key'],
            'candle_open_time' => (int) ($data['candle_open_time'] ?? 0),
            'side' => $data['side'],
            'entry_price' => $data['entry_price'],
            'entry_min' => $data['entry_min'] ?? null,
            'entry_max' => $data['entry_max'] ?? null,
            'stop_loss' => $data['stop_loss'],
            'take_profit' => $data['take_profit'],
            'take_profit_2' => $data['take_profit_2'] ?? null,
            'take_profit_3' => $data['take_profit_3'] ?? null,
            'confidence' => $data['confidence'],
            'risk_reward' => $data['risk_reward'],
            'leverage' => $data['leverage'],
            'quantity' => $data['quantity'] ?? null,
            'position_size' => $data['position_size'] ?? null,
            'reasons_json' => json_encode($data['reasons'] ?? [], JSON_UNESCAPED_UNICODE),
            'labels_json' => json_encode($data['labels'] ?? [], JSON_UNESCAPED_UNICODE),
            'rationale' => $data['rationale'] ?? null,
            'status' => $data['status'] ?? 'PENDING',
            'expires_at' => $data['expires_at'],
            'created_at' => $data['created_at'] ?? AppTime::now(),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function findPendingByFingerprint(string $fingerprint): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM ai_pending_entries
             WHERE fingerprint = :fp AND status = 'PENDING'
             LIMIT 1"
        );
        $stmt->execute(['fp' => $fingerprint]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->map($row) : null;
    }

    public function listPending(?string $experimentKeyPrefix = null): array
    {
        $sql = "SELECT * FROM ai_pending_entries WHERE status = 'PENDING'";
        if ($experimentKeyPrefix === 'live') {
            $sql .= " AND experiment_key NOT LIKE 'sim:%'";
        } elseif ($experimentKeyPrefix === 'sim') {
            $sql .= " AND experiment_key LIKE 'sim:%'";
        }
        $sql .= ' ORDER BY id ASC';

        $stmt = $this->pdo->query($sql);
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map([$this, 'map'], $rows ?: []);
    }

    public function markFilled(int $id, int $positionId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE ai_pending_entries
             SET status = 'FILLED', filled_position_id = :position_id
             WHERE id = :id AND status = 'PENDING'"
        );
        $stmt->execute(['id' => $id, 'position_id' => $positionId]);
    }

    public function markExpired(int $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE ai_pending_entries SET status = 'EXPIRED' WHERE id = :id AND status = 'PENDING'"
        );
        $stmt->execute(['id' => $id]);
    }

    public function markCancelled(int $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE ai_pending_entries SET status = 'CANCELLED' WHERE id = :id AND status = 'PENDING'"
        );
        $stmt->execute(['id' => $id]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function map(array $row): array
    {
        $reasons = [];
        if (!empty($row['reasons_json'])) {
            $decoded = json_decode((string) $row['reasons_json'], true);
            $reasons = is_array($decoded) ? $decoded : [];
        }
        $labels = [];
        if (!empty($row['labels_json'])) {
            $decoded = json_decode((string) $row['labels_json'], true);
            $labels = is_array($decoded) ? $decoded : [];
        }

        return [
            'id' => (int) $row['id'],
            'review_id' => (int) $row['review_id'],
            'fingerprint' => (string) $row['fingerprint'],
            'symbol' => (string) $row['symbol'],
            'timeframe' => (string) $row['timeframe'],
            'strategy_id' => (int) $row['strategy_id'],
            'strategy_slug' => isset($row['strategy_slug']) ? (string) $row['strategy_slug'] : null,
            'experiment_key' => (string) $row['experiment_key'],
            'candle_open_time' => (int) ($row['candle_open_time'] ?? 0),
            'side' => (string) $row['side'],
            'entry_price' => (float) $row['entry_price'],
            'entry_min' => isset($row['entry_min']) && $row['entry_min'] !== null ? (float) $row['entry_min'] : null,
            'entry_max' => isset($row['entry_max']) && $row['entry_max'] !== null ? (float) $row['entry_max'] : null,
            'stop_loss' => (float) $row['stop_loss'],
            'take_profit' => (float) $row['take_profit'],
            'take_profit_2' => isset($row['take_profit_2']) && $row['take_profit_2'] !== null ? (float) $row['take_profit_2'] : null,
            'take_profit_3' => isset($row['take_profit_3']) && $row['take_profit_3'] !== null ? (float) $row['take_profit_3'] : null,
            'confidence' => (int) $row['confidence'],
            'risk_reward' => (float) $row['risk_reward'],
            'leverage' => (int) $row['leverage'],
            'quantity' => isset($row['quantity']) && $row['quantity'] !== null ? (float) $row['quantity'] : null,
            'position_size' => isset($row['position_size']) && $row['position_size'] !== null ? (float) $row['position_size'] : null,
            'reasons' => $reasons,
            'labels' => $labels,
            'rationale' => $row['rationale'] !== null ? (string) $row['rationale'] : null,
            'status' => (string) $row['status'],
            'expires_at' => (string) $row['expires_at'],
            'filled_position_id' => isset($row['filled_position_id']) && $row['filled_position_id'] !== null
                ? (int) $row['filled_position_id']
                : null,
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }
}
