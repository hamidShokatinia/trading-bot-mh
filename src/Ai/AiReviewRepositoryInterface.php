<?php

declare(strict_types=1);

namespace TradingBot\Ai;

interface AiReviewRepositoryInterface
{
    public function findByFingerprint(string $fingerprint): ?array;

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int;

    public function countApiCallsSince(string $sinceDatetime): int;

    public function lastApiCallAt(): ?string;

    /**
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 20): array;
}
