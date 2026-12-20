<?php

declare(strict_types=1);

namespace TradingBot\Strategies\Martingale;

final class MartingaleCycle
{
    public const STATE_IDLE = 'IDLE';
    public const STATE_ACTIVE = 'ACTIVE';
    public const STATE_AVERAGING = 'AVERAGING';
    public const STATE_CLOSING = 'CLOSING';
    public const STATE_COMPLETED = 'COMPLETED';

    /**
     * @param array<string, mixed> $contextData
     */
    public function __construct(
        public readonly int $id,
        public readonly string $cycleId,
        public readonly string $symbol,
        public readonly string $side,
        public readonly string $state,
        public readonly int $step,
        public readonly float $baseOrderSize,
        public readonly float $safetyOrderSize,
        public readonly int $maxSafetyOrders,
        public readonly float $priceDeviationPct,
        public readonly float $stepScale,
        public readonly float $volumeScale,
        public readonly float $takeProfitPct,
        public readonly float $cycleStopLossPct,
        public readonly float $maxCycleAllocation,
        public readonly float $allocatedMargin,
        public readonly float $totalQuantity,
        public readonly float $weightedAvgPrice,
        public readonly ?float $baseEntryPrice,
        public readonly ?float $currentTakeProfit,
        public readonly ?float $cycleStopLossPrice,
        public readonly ?string $tpOrderId,
        public readonly ?float $lastFillPrice,
        public readonly ?int $lastStepAt,
        public readonly ?int $lastStepCandleTime,
        public readonly ?int $activePositionId,
        public readonly string $mode,
        public readonly array $contextData = [],
        public readonly ?string $createdAt = null,
        public readonly ?string $updatedAt = null,
    ) {
    }

    public function isActive(): bool
    {
        return in_array($this->state, [
            self::STATE_ACTIVE,
            self::STATE_AVERAGING,
            self::STATE_CLOSING,
        ], true);
    }

    public function canAddSafetyOrder(): bool
    {
        return in_array($this->state, [self::STATE_ACTIVE, self::STATE_AVERAGING], true)
            && $this->step < $this->maxSafetyOrders;
    }

    public function isExhausted(): bool
    {
        return $this->step >= $this->maxSafetyOrders;
    }

    public function leverage(): int
    {
        $lev = (int) ($this->contextData['leverage'] ?? 10);

        return max(1, $lev);
    }

    public function telegramMessageId(): ?int
    {
        $id = $this->contextData['telegram_message_id'] ?? null;

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    public function timeframe(): string
    {
        $tf = (string) ($this->contextData['timeframe'] ?? '5m');

        return $tf !== '' ? $tf : '5m';
    }

    public function completedAtUnix(): ?int
    {
        $ts = $this->contextData['completed_at'] ?? null;
        if (is_numeric($ts) && (int) $ts > 0) {
            return (int) $ts;
        }

        if ($this->updatedAt !== null && $this->updatedAt !== '') {
            $parsed = strtotime($this->updatedAt);
            if ($parsed !== false && $parsed > 0) {
                return $parsed;
            }
        }

        return $this->lastStepAt;
    }

    public function nextTargetPrice(): ?float
    {
        if (!$this->canAddSafetyOrder() || $this->baseEntryPrice === null || $this->baseEntryPrice <= 0.0) {
            return null;
        }

        return MartingaleMath::targetPrice(
            $this->side,
            $this->baseEntryPrice,
            $this->priceDeviationPct,
            $this->stepScale,
            $this->step + 1
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $context = [];
        if (!empty($row['context_data'])) {
            if (is_array($row['context_data'])) {
                $context = $row['context_data'];
            } else {
                $decoded = json_decode((string) $row['context_data'], true);
                $context = is_array($decoded) ? $decoded : [];
            }
        }

        return new self(
            id: (int) ($row['id'] ?? 0),
            cycleId: (string) ($row['cycle_id'] ?? ''),
            symbol: strtoupper((string) ($row['symbol'] ?? '')),
            side: strtoupper((string) ($row['side'] ?? 'LONG')),
            state: strtoupper((string) ($row['state'] ?? self::STATE_IDLE)),
            step: (int) ($row['step'] ?? 0),
            baseOrderSize: (float) ($row['base_order_size'] ?? 5.0),
            safetyOrderSize: (float) ($row['safety_order_size'] ?? 5.0),
            maxSafetyOrders: (int) ($row['max_safety_orders'] ?? 5),
            priceDeviationPct: (float) ($row['price_deviation_pct'] ?? 1.5),
            stepScale: (float) ($row['step_scale'] ?? 1.3),
            volumeScale: (float) ($row['volume_scale'] ?? 1.2),
            takeProfitPct: (float) ($row['take_profit_pct'] ?? 1.5),
            cycleStopLossPct: (float) ($row['cycle_stop_loss_pct'] ?? 3.0),
            maxCycleAllocation: (float) ($row['max_cycle_allocation'] ?? 100.0),
            allocatedMargin: (float) ($row['allocated_margin'] ?? 0.0),
            totalQuantity: (float) ($row['total_quantity'] ?? 0.0),
            weightedAvgPrice: (float) ($row['weighted_avg_price'] ?? 0.0),
            baseEntryPrice: isset($row['base_entry_price']) && $row['base_entry_price'] !== null ? (float) $row['base_entry_price'] : null,
            currentTakeProfit: isset($row['current_take_profit']) && $row['current_take_profit'] !== null ? (float) $row['current_take_profit'] : null,
            cycleStopLossPrice: isset($row['cycle_stop_loss_price']) && $row['cycle_stop_loss_price'] !== null ? (float) $row['cycle_stop_loss_price'] : null,
            tpOrderId: isset($row['tp_order_id']) && $row['tp_order_id'] !== null ? (string) $row['tp_order_id'] : null,
            lastFillPrice: isset($row['last_fill_price']) && $row['last_fill_price'] !== null ? (float) $row['last_fill_price'] : null,
            lastStepAt: isset($row['last_step_at']) && $row['last_step_at'] !== null ? (int) $row['last_step_at'] : null,
            lastStepCandleTime: isset($row['last_step_candle_time']) && $row['last_step_candle_time'] !== null ? (int) $row['last_step_candle_time'] : null,
            activePositionId: isset($row['active_position_id']) && $row['active_position_id'] !== null ? (int) $row['active_position_id'] : null,
            mode: strtolower(trim((string) ($row['mode'] ?? 'paper'))) === 'live' ? 'live' : 'paper',
            contextData: $context,
            createdAt: isset($row['created_at']) ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public function with(array $overrides): self
    {
        return new self(
            id: $overrides['id'] ?? $this->id,
            cycleId: $overrides['cycleId'] ?? $this->cycleId,
            symbol: $overrides['symbol'] ?? $this->symbol,
            side: $overrides['side'] ?? $this->side,
            state: $overrides['state'] ?? $this->state,
            step: $overrides['step'] ?? $this->step,
            baseOrderSize: $overrides['baseOrderSize'] ?? $this->baseOrderSize,
            safetyOrderSize: $overrides['safetyOrderSize'] ?? $this->safetyOrderSize,
            maxSafetyOrders: $overrides['maxSafetyOrders'] ?? $this->maxSafetyOrders,
            priceDeviationPct: $overrides['priceDeviationPct'] ?? $this->priceDeviationPct,
            stepScale: $overrides['stepScale'] ?? $this->stepScale,
            volumeScale: $overrides['volumeScale'] ?? $this->volumeScale,
            takeProfitPct: $overrides['takeProfitPct'] ?? $this->takeProfitPct,
            cycleStopLossPct: $overrides['cycleStopLossPct'] ?? $this->cycleStopLossPct,
            maxCycleAllocation: $overrides['maxCycleAllocation'] ?? $this->maxCycleAllocation,
            allocatedMargin: $overrides['allocatedMargin'] ?? $this->allocatedMargin,
            totalQuantity: $overrides['totalQuantity'] ?? $this->totalQuantity,
            weightedAvgPrice: $overrides['weightedAvgPrice'] ?? $this->weightedAvgPrice,
            baseEntryPrice: array_key_exists('baseEntryPrice', $overrides) ? $overrides['baseEntryPrice'] : $this->baseEntryPrice,
            currentTakeProfit: array_key_exists('currentTakeProfit', $overrides) ? $overrides['currentTakeProfit'] : $this->currentTakeProfit,
            cycleStopLossPrice: array_key_exists('cycleStopLossPrice', $overrides) ? $overrides['cycleStopLossPrice'] : $this->cycleStopLossPrice,
            tpOrderId: array_key_exists('tpOrderId', $overrides) ? $overrides['tpOrderId'] : $this->tpOrderId,
            lastFillPrice: array_key_exists('lastFillPrice', $overrides) ? $overrides['lastFillPrice'] : $this->lastFillPrice,
            lastStepAt: array_key_exists('lastStepAt', $overrides) ? $overrides['lastStepAt'] : $this->lastStepAt,
            lastStepCandleTime: array_key_exists('lastStepCandleTime', $overrides) ? $overrides['lastStepCandleTime'] : $this->lastStepCandleTime,
            activePositionId: array_key_exists('activePositionId', $overrides) ? $overrides['activePositionId'] : $this->activePositionId,
            mode: $overrides['mode'] ?? $this->mode,
            contextData: array_key_exists('contextData', $overrides) ? (array) $overrides['contextData'] : $this->contextData,
            createdAt: array_key_exists('createdAt', $overrides) ? $overrides['createdAt'] : $this->createdAt,
            updatedAt: array_key_exists('updatedAt', $overrides) ? $overrides['updatedAt'] : $this->updatedAt,
        );
    }
}
