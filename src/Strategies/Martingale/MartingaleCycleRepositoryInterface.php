<?php

declare(strict_types=1);

namespace TradingBot\Strategies\Martingale;

interface MartingaleCycleRepositoryInterface
{
    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): MartingaleCycle;

    public function find(int $id): ?MartingaleCycle;

    public function findByCycleId(string $cycleId): ?MartingaleCycle;

    public function findActiveBySymbol(string $symbol, string $mode): ?MartingaleCycle;

    public function findActiveByPositionId(int $positionId): ?MartingaleCycle;

    /**
     * @return list<MartingaleCycle>
     */
    public function listActive(?string $mode = null): array;

    public function countActive(string $mode): int;

    public function lastCompletedAt(string $symbol, string $mode): ?int;

    /**
     * @param array<string, mixed> $fields
     */
    public function update(int $id, array $fields): MartingaleCycle;

    /**
     * Sum today's closed leveraged PnL % for Martingale strategy in the given book.
     */
    public function sumClosedLeveragedPercentToday(string $mode): float;
}
