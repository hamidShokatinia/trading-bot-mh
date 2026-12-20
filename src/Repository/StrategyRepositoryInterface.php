<?php

declare(strict_types=1);

namespace TradingBot\Repository;

interface StrategyRepositoryInterface
{
    public function enabled(): array;

    /** All catalog strategies present in DB (ignore enable flags). */
    public function catalog(): array;

    public function findBySlug(string $slug): ?StrategyRecord;

    public function find(int $id): ?StrategyRecord;
}
