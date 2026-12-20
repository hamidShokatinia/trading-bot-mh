<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use TradingBot\Support\AppTime;

final class InMemoryCursorPositionCheckRepository implements CursorPositionCheckRepositoryInterface
{
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];

    private int $nextId = 1;

    public function create(array $data): int
    {
        $id = $this->nextId++;
        $this->rows[$id] = [
            'id' => $id,
            'fingerprint' => (string) $data['fingerprint'],
            'book' => (string) $data['book'],
            'symbol' => (string) $data['symbol'],
            'timeframe' => (string) $data['timeframe'],
            'strategy_id' => (int) $data['strategy_id'],
            'strategy_slug' => $data['strategy_slug'] ?? null,
            'experiment_key' => (string) $data['experiment_key'],
            'candle_open_time' => (int) ($data['candle_open_time'] ?? 0),
            'signal' => is_array($data['signal'] ?? null) ? $data['signal'] : [],
            'models' => is_array($data['models'] ?? null) ? $data['models'] : [],
            'status' => (string) ($data['status'] ?? 'PENDING'),
            'opened_position_id' => null,
            'expires_at' => (string) $data['expires_at'],
            'created_at' => (string) ($data['created_at'] ?? AppTime::now()),
            'updated_at' => null,
        ];

        return $id;
    }

    public function findByFingerprint(string $fingerprint): ?array
    {
        foreach ($this->rows as $row) {
            if ($row['fingerprint'] === $fingerprint) {
                return $row;
            }
        }

        return null;
    }

    public function findById(int $id): ?array
    {
        return $this->rows[$id] ?? null;
    }

    public function listPending(string $book): array
    {
        $out = [];
        foreach ($this->rows as $row) {
            if ($row['book'] === $book && in_array($row['status'], ['PENDING', 'READY'], true)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    public function updateModels(int $id, array $models, string $status): void
    {
        if (!isset($this->rows[$id])) {
            return;
        }
        $this->rows[$id]['models'] = $models;
        $this->rows[$id]['status'] = $status;
        $this->rows[$id]['updated_at'] = AppTime::now();
    }

    public function markOpened(int $id, int $positionId): void
    {
        if (!isset($this->rows[$id])) {
            return;
        }
        $this->rows[$id]['status'] = 'OPENED';
        $this->rows[$id]['opened_position_id'] = $positionId;
        $this->rows[$id]['updated_at'] = AppTime::now();
    }

    public function markExpired(int $id): void
    {
        if (!isset($this->rows[$id])) {
            return;
        }
        if (in_array($this->rows[$id]['status'], ['PENDING', 'READY'], true)) {
            $this->rows[$id]['status'] = 'EXPIRED';
            $this->rows[$id]['updated_at'] = AppTime::now();
        }
    }

    public function markFailed(int $id, string $reason = ''): void
    {
        unset($reason);
        if (!isset($this->rows[$id])) {
            return;
        }
        $this->rows[$id]['status'] = 'FAILED';
        $this->rows[$id]['updated_at'] = AppTime::now();
    }

    public function markRejected(int $id): void
    {
        if (!isset($this->rows[$id])) {
            return;
        }
        $this->rows[$id]['status'] = 'REJECTED';
        $this->rows[$id]['updated_at'] = AppTime::now();
    }
}
