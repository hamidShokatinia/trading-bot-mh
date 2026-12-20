<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use TradingBot\Support\AppTime;

final class InMemoryAiReviewRepository implements AiReviewRepositoryInterface
{
    private int $nextId = 1;

    /** @var array<int, array<string, mixed>> */
    private array $items = [];

    public function findByFingerprint(string $fingerprint): ?array
    {
        foreach ($this->items as $row) {
            if ((string) $row['fingerprint'] === $fingerprint) {
                return $row;
            }
        }

        return null;
    }

    public function create(array $data): int
    {
        $id = $this->nextId++;
        $this->items[$id] = array_merge($data, [
            'id' => $id,
            'created_at' => $data['created_at'] ?? AppTime::now(),
        ]);

        return $id;
    }

    public function countApiCallsSince(string $sinceDatetime): int
    {
        $count = 0;
        foreach ($this->items as $row) {
            if (($row['interaction_id'] ?? null) === null || $row['interaction_id'] === '') {
                continue;
            }
            if ((string) ($row['created_at'] ?? '') >= $sinceDatetime) {
                $count++;
            }
        }

        return $count;
    }

    public function lastApiCallAt(): ?string
    {
        $latest = null;
        foreach ($this->items as $row) {
            if (($row['interaction_id'] ?? null) === null || $row['interaction_id'] === '') {
                continue;
            }
            $ts = (string) ($row['created_at'] ?? '');
            if ($latest === null || $ts > $latest) {
                $latest = $ts;
            }
        }

        return $latest;
    }

    public function recent(int $limit = 20): array
    {
        $rows = array_values($this->items);
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

        return array_slice($rows, 0, max(1, $limit));
    }
}
