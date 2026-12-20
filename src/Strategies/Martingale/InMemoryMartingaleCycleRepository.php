<?php

declare(strict_types=1);

namespace TradingBot\Strategies\Martingale;

use RuntimeException;
use TradingBot\Repository\PositionRepositoryInterface;
use TradingBot\Support\AppTime;
use TradingBot\Trading\Position;

final class InMemoryMartingaleCycleRepository implements MartingaleCycleRepositoryInterface
{
    private int $nextId = 1;

    /** @var array<int, MartingaleCycle> */
    private array $items = [];

    public function __construct(private readonly ?PositionRepositoryInterface $positions = null)
    {
    }

    public function create(array $data): MartingaleCycle
    {
        $id = $this->nextId++;
        $now = AppTime::now();
        $row = array_merge($data, [
            'id' => $id,
            'created_at' => $data['created_at'] ?? $now,
            'updated_at' => $data['updated_at'] ?? $now,
        ]);
        $cycle = MartingaleCycle::fromRow($row);
        $this->items[$id] = $cycle;

        return $cycle;
    }

    public function find(int $id): ?MartingaleCycle
    {
        return $this->items[$id] ?? null;
    }

    public function findByCycleId(string $cycleId): ?MartingaleCycle
    {
        foreach ($this->items as $cycle) {
            if ($cycle->cycleId === $cycleId) {
                return $cycle;
            }
        }

        return null;
    }

    public function findActiveBySymbol(string $symbol, string $mode): ?MartingaleCycle
    {
        $symbol = strtoupper($symbol);
        $mode = self::normalizeMode($mode);

        foreach (array_reverse($this->items, true) as $cycle) {
            if ($cycle->symbol === $symbol && $cycle->mode === $mode && $cycle->isActive()) {
                return $cycle;
            }
        }

        return null;
    }

    public function findActiveByPositionId(int $positionId): ?MartingaleCycle
    {
        foreach (array_reverse($this->items, true) as $cycle) {
            if ($cycle->activePositionId === $positionId && $cycle->isActive()) {
                return $cycle;
            }
        }

        return null;
    }

    public function listActive(?string $mode = null): array
    {
        $filterMode = $mode !== null && $mode !== '' ? self::normalizeMode($mode) : null;
        $out = [];
        foreach ($this->items as $cycle) {
            if (!$cycle->isActive()) {
                continue;
            }
            if ($filterMode !== null && $cycle->mode !== $filterMode) {
                continue;
            }
            $out[] = $cycle;
        }

        return $out;
    }

    public function countActive(string $mode): int
    {
        return count($this->listActive($mode));
    }

    public function lastCompletedAt(string $symbol, string $mode): ?int
    {
        $symbol = strtoupper($symbol);
        $mode = self::normalizeMode($mode);

        foreach (array_reverse($this->items, true) as $cycle) {
            if ($cycle->symbol === $symbol
                && $cycle->mode === $mode
                && $cycle->state === MartingaleCycle::STATE_COMPLETED
            ) {
                return $cycle->completedAtUnix();
            }
        }

        return null;
    }

    public function update(int $id, array $fields): MartingaleCycle
    {
        $existing = $this->items[$id] ?? null;
        if ($existing === null) {
            throw new RuntimeException('Martingale cycle not found: #' . $id);
        }

        $overrides = ['updatedAt' => AppTime::now()];
        $map = [
            'state' => 'state',
            'step' => 'step',
            'allocated_margin' => 'allocatedMargin',
            'total_quantity' => 'totalQuantity',
            'weighted_avg_price' => 'weightedAvgPrice',
            'base_entry_price' => 'baseEntryPrice',
            'current_take_profit' => 'currentTakeProfit',
            'cycle_stop_loss_price' => 'cycleStopLossPrice',
            'tp_order_id' => 'tpOrderId',
            'last_fill_price' => 'lastFillPrice',
            'last_step_at' => 'lastStepAt',
            'last_step_candle_time' => 'lastStepCandleTime',
            'active_position_id' => 'activePositionId',
            'context_data' => 'contextData',
        ];

        foreach ($map as $col => $prop) {
            if (array_key_exists($col, $fields)) {
                $overrides[$prop] = $fields[$col];
            }
        }

        $updated = $existing->with($overrides);
        $this->items[$id] = $updated;

        return $updated;
    }

    public function sumClosedLeveragedPercentToday(string $mode): float
    {
        if ($this->positions === null) {
            return 0.0;
        }

        $normalized = self::normalizeMode($mode);
        $since = AppTime::startOfDay();
        $sum = 0.0;

        foreach ($this->positions->closedTrades() as $position) {
            if ($position->strategySlug !== 'martingale') {
                continue;
            }
            if ($normalized === 'live' && !$position->isExchangeLive()) {
                continue;
            }
            if ($normalized === 'paper' && $position->isExchangeLive()) {
                continue;
            }
            if ($position->closedAt === null || $position->closedAt < $since) {
                continue;
            }
            if (!in_array($position->status, [Position::TP_HIT, Position::SL_HIT, Position::CLOSED, Position::CLOSED_BY_USER], true)) {
                continue;
            }

            $sum += (float) ($position->leveragedPnlPercent ?? 0.0);
        }

        return $sum;
    }

    private static function normalizeMode(string $mode): string
    {
        return strtolower(trim($mode)) === 'live' ? 'live' : 'paper';
    }
}
