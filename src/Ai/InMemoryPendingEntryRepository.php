<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use TradingBot\Support\AppTime;

final class InMemoryPendingEntryRepository implements PendingEntryRepositoryInterface
{
    private int $nextId = 1;

    /** @var array<int, array<string, mixed>> */
    private array $items = [];

    public function create(array $data): int
    {
        $id = $this->nextId++;
        $this->items[$id] = array_merge($data, [
            'id' => $id,
            'status' => $data['status'] ?? 'PENDING',
            'created_at' => $data['created_at'] ?? AppTime::now(),
            'filled_position_id' => $data['filled_position_id'] ?? null,
        ]);

        return $id;
    }

    public function findPendingByFingerprint(string $fingerprint): ?array
    {
        foreach ($this->items as $row) {
            if ((string) ($row['fingerprint'] ?? '') === $fingerprint && ($row['status'] ?? '') === 'PENDING') {
                return $row;
            }
        }

        return null;
    }

    public function listPending(?string $experimentKeyPrefix = null): array
    {
        $out = [];
        foreach ($this->items as $row) {
            if (($row['status'] ?? '') !== 'PENDING') {
                continue;
            }
            if ($experimentKeyPrefix !== null && $experimentKeyPrefix !== '') {
                $key = (string) ($row['experiment_key'] ?? '');
                if ($experimentKeyPrefix === 'live' && str_starts_with($key, 'sim:')) {
                    continue;
                }
                if ($experimentKeyPrefix === 'sim' && !str_starts_with($key, 'sim:')) {
                    continue;
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    public function markFilled(int $id, int $positionId): void
    {
        if (!isset($this->items[$id])) {
            return;
        }
        $this->items[$id]['status'] = 'FILLED';
        $this->items[$id]['filled_position_id'] = $positionId;
    }

    public function markExpired(int $id): void
    {
        if (!isset($this->items[$id])) {
            return;
        }
        $this->items[$id]['status'] = 'EXPIRED';
    }

    public function markCancelled(int $id): void
    {
        if (!isset($this->items[$id])) {
            return;
        }
        $this->items[$id]['status'] = 'CANCELLED';
    }
}
