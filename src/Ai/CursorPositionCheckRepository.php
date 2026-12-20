<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use PDO;
use TradingBot\Support\AppTime;

final class CursorPositionCheckRepository implements CursorPositionCheckRepositoryInterface
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(array $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO cursor_position_checks (
                fingerprint, book, symbol, timeframe, strategy_id, strategy_slug,
                experiment_key, candle_open_time, signal_json, models_json,
                status, expires_at, created_at
            ) VALUES (
                :fingerprint, :book, :symbol, :timeframe, :strategy_id, :strategy_slug,
                :experiment_key, :candle_open_time, :signal_json, :models_json,
                :status, :expires_at, :created_at
            )'
        );
        $stmt->execute([
            'fingerprint' => $data['fingerprint'],
            'book' => $data['book'],
            'symbol' => $data['symbol'],
            'timeframe' => $data['timeframe'],
            'strategy_id' => $data['strategy_id'],
            'strategy_slug' => $data['strategy_slug'] ?? null,
            'experiment_key' => $data['experiment_key'],
            'candle_open_time' => (int) ($data['candle_open_time'] ?? 0),
            'signal_json' => json_encode($data['signal'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'models_json' => json_encode($data['models'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => $data['status'] ?? 'PENDING',
            'expires_at' => $data['expires_at'],
            'created_at' => $data['created_at'] ?? AppTime::now(),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function findByFingerprint(string $fingerprint): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM cursor_position_checks WHERE fingerprint = :fp LIMIT 1'
        );
        $stmt->execute(['fp' => $fingerprint]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->map($row) : null;
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM cursor_position_checks WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->map($row) : null;
    }

    public function listPending(string $book): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM cursor_position_checks
             WHERE book = :book AND status IN ('PENDING', 'READY')
             ORDER BY id ASC"
        );
        $stmt->execute(['book' => $book]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return array_map([$this, 'map'], $rows);
    }

    public function updateModels(int $id, array $models, string $status): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE cursor_position_checks
             SET models_json = :models_json, status = :status, updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->execute([
            'id' => $id,
            'models_json' => json_encode($models, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => $status,
            'updated_at' => AppTime::now(),
        ]);
    }

    public function markOpened(int $id, int $positionId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE cursor_position_checks
             SET status = 'OPENED', opened_position_id = :position_id, updated_at = :updated_at
             WHERE id = :id"
        );
        $stmt->execute([
            'id' => $id,
            'position_id' => $positionId,
            'updated_at' => AppTime::now(),
        ]);
    }

    public function markExpired(int $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE cursor_position_checks
             SET status = 'EXPIRED', updated_at = :updated_at
             WHERE id = :id AND status IN ('PENDING', 'READY')"
        );
        $stmt->execute(['id' => $id, 'updated_at' => AppTime::now()]);
    }

    public function markFailed(int $id, string $reason = ''): void
    {
        unset($reason);
        $stmt = $this->pdo->prepare(
            "UPDATE cursor_position_checks
             SET status = 'FAILED', updated_at = :updated_at
             WHERE id = :id"
        );
        $stmt->execute(['id' => $id, 'updated_at' => AppTime::now()]);
    }

    public function markRejected(int $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE cursor_position_checks
             SET status = 'REJECTED', updated_at = :updated_at
             WHERE id = :id"
        );
        $stmt->execute(['id' => $id, 'updated_at' => AppTime::now()]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRecent(int $limit = 20, ?string $book = null, ?string $modelLabel = null): array
    {
        $limit = max(1, min(100, $limit));
        $sql = 'SELECT * FROM cursor_position_checks WHERE 1 = 1';
        $params = [];
        if ($book !== null && $book !== '' && $book !== 'all') {
            $sql .= ' AND book = :book';
            $params['book'] = $book === 'sim' ? 'paper' : $book;
        }
        if ($modelLabel !== null && $modelLabel !== '') {
            $safeLabel = preg_replace('/[^a-zA-Z0-9._-]+/', '', $modelLabel) ?? '';
            if ($safeLabel !== '') {
                $sql .= " AND JSON_EXTRACT(models_json, '$.{$safeLabel}') IS NOT NULL";
            }
        }
        $sql .= " ORDER BY COALESCE(updated_at, created_at) DESC, id DESC LIMIT {$limit}";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
        } catch (\Throwable) {
            // JSON_EXTRACT may be unavailable — fall back without model filter.
            $sql = 'SELECT * FROM cursor_position_checks WHERE 1 = 1';
            $params = [];
            if ($book !== null && $book !== '' && $book !== 'all') {
                $sql .= ' AND book = :book';
                $params['book'] = $book === 'sim' ? 'paper' : $book;
            }
            $sql .= " ORDER BY id DESC LIMIT {$limit}";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
        }

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $mapped = array_map([$this, 'map'], $rows);
        if ($modelLabel !== null && $modelLabel !== '') {
            $mapped = array_values(array_filter(
                $mapped,
                static fn (array $row): bool => isset($row['models'][$modelLabel])
            ));
        }

        return $mapped;
    }

    /**
     * Aggregate per-model check stats for the strategy leaderboard.
     *
     * @return array<string, array<string, mixed>>
     */
    public function modelStats(?string $book = null): array
    {
        $sql = 'SELECT status, models_json, updated_at, created_at FROM cursor_position_checks WHERE 1 = 1';
        $params = [];
        if ($book !== null && $book !== '' && $book !== 'all') {
            $sql .= ' AND book = :book';
            $params['book'] = $book === 'sim' ? 'paper' : $book;
        }

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }

        $stats = [];
        foreach (CursorModelCatalog::LABELS as $label) {
            $stats[$label] = [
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
        }

        foreach ($rows as $row) {
            $models = [];
            if (!empty($row['models_json'])) {
                $decoded = json_decode((string) $row['models_json'], true);
                $models = is_array($decoded) ? $decoded : [];
            }
            $status = strtoupper((string) ($row['status'] ?? ''));
            $at = (string) (($row['updated_at'] ?? '') !== '' ? $row['updated_at'] : ($row['created_at'] ?? ''));

            foreach ($models as $label => $state) {
                $label = (string) $label;
                if (!isset($stats[$label])) {
                    continue;
                }
                $stats[$label]['checks']++;
                if (in_array($status, ['PENDING', 'READY'], true)) {
                    $stats[$label]['pending']++;
                } elseif ($status === 'OPENED') {
                    $stats[$label]['opened']++;
                } elseif (in_array($status, ['FAILED', 'EXPIRED', 'REJECTED'], true)) {
                    $stats[$label]['failed']++;
                }

                if (is_array($state)) {
                    $decision = strtoupper((string) (($state['estimate']['decision'] ?? '') ?: ''));
                    if ($decision === 'APPROVE') {
                        $stats[$label]['approve']++;
                    } elseif ($decision === 'REJECT') {
                        $stats[$label]['reject']++;
                    } elseif ($decision === 'WAIT') {
                        $stats[$label]['wait']++;
                    }
                    if (($state['status'] ?? '') === 'CREATE_FAILED' || !empty($state['error'])
                        || !empty($state['estimate']['error']) || !empty($state['estimate']['parse_error'])
                    ) {
                        $stats[$label]['errors']++;
                    }
                }

                if ($at !== '' && ($stats[$label]['last_at'] === null || $at > $stats[$label]['last_at'])) {
                    $stats[$label]['last_at'] = $at;
                }
            }
        }

        return $stats;
    }

    /**
     * Position IDs opened after a Cursor check that included the given model.
     *
     * @return list<int>
     */
    public function openedPositionIdsForModel(string $modelLabel, ?string $book = null): array
    {
        $sql = "SELECT opened_position_id, models_json FROM cursor_position_checks
                WHERE opened_position_id IS NOT NULL AND status = 'OPENED'";
        $params = [];
        if ($book !== null && $book !== '' && $book !== 'all') {
            $sql .= ' AND book = :book';
            $params['book'] = $book === 'sim' ? 'paper' : $book;
        }

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }

        $ids = [];
        foreach ($rows as $row) {
            $models = [];
            if (!empty($row['models_json'])) {
                $decoded = json_decode((string) $row['models_json'], true);
                $models = is_array($decoded) ? $decoded : [];
            }
            if (!isset($models[$modelLabel])) {
                continue;
            }
            $id = (int) ($row['opened_position_id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function map(array $row): array
    {
        $signal = [];
        if (!empty($row['signal_json'])) {
            $decoded = json_decode((string) $row['signal_json'], true);
            $signal = is_array($decoded) ? $decoded : [];
        }
        $models = [];
        if (!empty($row['models_json'])) {
            $decoded = json_decode((string) $row['models_json'], true);
            $models = is_array($decoded) ? $decoded : [];
        }

        return [
            'id' => (int) $row['id'],
            'fingerprint' => (string) $row['fingerprint'],
            'book' => (string) $row['book'],
            'symbol' => (string) $row['symbol'],
            'timeframe' => (string) $row['timeframe'],
            'strategy_id' => (int) $row['strategy_id'],
            'strategy_slug' => isset($row['strategy_slug']) ? (string) $row['strategy_slug'] : null,
            'experiment_key' => (string) $row['experiment_key'],
            'candle_open_time' => (int) ($row['candle_open_time'] ?? 0),
            'signal' => $signal,
            'models' => $models,
            'status' => (string) $row['status'],
            'opened_position_id' => isset($row['opened_position_id']) && $row['opened_position_id'] !== null
                ? (int) $row['opened_position_id']
                : null,
            'expires_at' => (string) $row['expires_at'],
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        ];
    }
}
