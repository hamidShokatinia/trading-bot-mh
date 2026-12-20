<?php

declare(strict_types=1);

namespace TradingBot\Ai;

interface PendingEntryRepositoryInterface
{
    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int;

    public function findPendingByFingerprint(string $fingerprint): ?array;

    /**
     * @return list<array<string, mixed>>
     */
    public function listPending(?string $experimentKeyPrefix = null): array;

    public function markFilled(int $id, int $positionId): void;

    public function markExpired(int $id): void;

    public function markCancelled(int $id): void;
}
