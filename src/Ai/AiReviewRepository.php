<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use PDO;
use TradingBot\Support\AppTime;

final class AiReviewRepository implements AiReviewRepositoryInterface
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function findByFingerprint(string $fingerprint): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ai_reviews WHERE fingerprint = :fp LIMIT 1');
        $stmt->execute(['fp' => $fingerprint]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->map($row) : null;
    }

    public function create(array $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO ai_reviews (
                fingerprint, symbol, timeframe, strategy_id, experiment_key, candle_open_time,
                strategy_side, strategy_entry, strategy_stop_loss, strategy_take_profit,
                ai_decision, ai_side, ai_entry, ai_stop_loss, ai_take_profit, ai_confidence,
                labels_json, rationale, interaction_id, raw_response_json, created_at
            ) VALUES (
                :fingerprint, :symbol, :timeframe, :strategy_id, :experiment_key, :candle_open_time,
                :strategy_side, :strategy_entry, :strategy_stop_loss, :strategy_take_profit,
                :ai_decision, :ai_side, :ai_entry, :ai_stop_loss, :ai_take_profit, :ai_confidence,
                :labels_json, :rationale, :interaction_id, :raw_response_json, :created_at
            )'
        );
        $stmt->execute([
            'fingerprint' => $data['fingerprint'],
            'symbol' => $data['symbol'],
            'timeframe' => $data['timeframe'],
            'strategy_id' => $data['strategy_id'],
            'experiment_key' => $data['experiment_key'],
            'candle_open_time' => $data['candle_open_time'],
            'strategy_side' => $data['strategy_side'],
            'strategy_entry' => $data['strategy_entry'],
            'strategy_stop_loss' => $data['strategy_stop_loss'],
            'strategy_take_profit' => $data['strategy_take_profit'],
            'ai_decision' => $data['ai_decision'],
            'ai_side' => $data['ai_side'],
            'ai_entry' => $data['ai_entry'],
            'ai_stop_loss' => $data['ai_stop_loss'],
            'ai_take_profit' => $data['ai_take_profit'],
            'ai_confidence' => $data['ai_confidence'],
            'labels_json' => json_encode($data['labels'] ?? [], JSON_UNESCAPED_UNICODE),
            'rationale' => $data['rationale'] ?? null,
            'interaction_id' => $data['interaction_id'] ?? null,
            'raw_response_json' => isset($data['raw_response'])
                ? json_encode($data['raw_response'], JSON_UNESCAPED_UNICODE)
                : null,
            'created_at' => $data['created_at'] ?? AppTime::now(),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function countApiCallsSince(string $sinceDatetime): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM ai_reviews
             WHERE interaction_id IS NOT NULL AND interaction_id <> ''
               AND created_at >= :since"
        );
        $stmt->execute(['since' => $sinceDatetime]);

        return (int) $stmt->fetchColumn();
    }

    public function lastApiCallAt(): ?string
    {
        $stmt = $this->pdo->query(
            "SELECT created_at FROM ai_reviews
             WHERE interaction_id IS NOT NULL AND interaction_id <> ''
             ORDER BY created_at DESC, id DESC
             LIMIT 1"
        );
        $value = $stmt === false ? false : $stmt->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    public function recent(int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        $stmt = $this->pdo->query(
            "SELECT * FROM ai_reviews ORDER BY created_at DESC, id DESC LIMIT {$limit}"
        );
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map([$this, 'map'], $rows ?: []);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function map(array $row): array
    {
        $labels = [];
        if (!empty($row['labels_json'])) {
            $decoded = json_decode((string) $row['labels_json'], true);
            $labels = is_array($decoded) ? $decoded : [];
        }

        $raw = null;
        if (!empty($row['raw_response_json'])) {
            $decoded = json_decode((string) $row['raw_response_json'], true);
            $raw = is_array($decoded) ? $decoded : null;
        }

        return [
            'id' => (int) $row['id'],
            'fingerprint' => (string) $row['fingerprint'],
            'symbol' => (string) $row['symbol'],
            'timeframe' => (string) $row['timeframe'],
            'strategy_id' => (int) $row['strategy_id'],
            'experiment_key' => (string) $row['experiment_key'],
            'candle_open_time' => (int) $row['candle_open_time'],
            'strategy_side' => (string) $row['strategy_side'],
            'strategy_entry' => (float) $row['strategy_entry'],
            'strategy_stop_loss' => (float) $row['strategy_stop_loss'],
            'strategy_take_profit' => (float) $row['strategy_take_profit'],
            'ai_decision' => (string) $row['ai_decision'],
            'ai_side' => (string) $row['ai_side'],
            'ai_entry' => (float) $row['ai_entry'],
            'ai_stop_loss' => (float) $row['ai_stop_loss'],
            'ai_take_profit' => (float) $row['ai_take_profit'],
            'ai_confidence' => (int) $row['ai_confidence'],
            'labels' => $labels,
            'rationale' => $row['rationale'] !== null ? (string) $row['rationale'] : null,
            'interaction_id' => $row['interaction_id'] !== null ? (string) $row['interaction_id'] : null,
            'raw_response' => $raw,
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }
}
