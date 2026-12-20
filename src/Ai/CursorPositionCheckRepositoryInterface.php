<?php

declare(strict_types=1);

namespace TradingBot\Ai;

interface CursorPositionCheckRepositoryInterface
{
    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int;

    /**
     * @return array<string, mixed>|null
     */
    public function findByFingerprint(string $fingerprint): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array;

    /**
     * @return list<array<string, mixed>>
     */
    public function listPending(string $book): array;

    /**
     * @param array<string, mixed> $models
     */
    public function updateModels(int $id, array $models, string $status): void;

    public function markOpened(int $id, int $positionId): void;

    public function markExpired(int $id): void;

    public function markFailed(int $id, string $reason = ''): void;

    public function markRejected(int $id): void;
}
