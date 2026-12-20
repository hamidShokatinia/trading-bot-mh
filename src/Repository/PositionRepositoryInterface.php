<?php

declare(strict_types=1);

namespace TradingBot\Repository;

use TradingBot\Trading\Position;

interface PositionRepositoryInterface
{
    public function create(array $data): Position;

    public function open(): array;

    public function countOpen(): int;

    public function countOpenByStrategy(string $strategySlug): int;

    public function countOpenByExperimentKey(string $experimentKey): int;

    public function hasOpenSymbol(string $symbol, ?string $strategySlug = null, ?string $experimentKey = null): bool;

    public function existsDuplicate(
        string $symbol,
        string $timeframe,
        int $strategyId,
        int $candleOpenTime,
        string $side,
        string $experimentKey = 'live'
    ): bool;

    public function find(int $id): ?Position;

    public function updatePrice(int $positionId, float $price, ?float $pnlPercent, ?float $leveragedPnlPercent): void;

    public function updateStopLoss(int $positionId, float $stopLoss): void;

    public function setTelegramMessageId(int $positionId, int $messageId): void;

    public function close(int $positionId, string $status, float $closePrice, float $pnlPercent, float $leveragedPnlPercent, string $result, string $closedAt, array $settlement = []): Position;

    public function updateQuantity(int $positionId, float $quantity): void;

    public function updateExchangeSync(
        int $positionId,
        float $entryPrice,
        float $quantity,
        int $leverage,
        ?float $positionSize = null
    ): void;

    public function updateAveragedEntry(
        int $positionId,
        float $entryPrice,
        float $quantity,
        float $positionSize,
        float $takeProfit,
        ?float $openFee = null
    ): void;

    public function closedTrades(): array;

    /** Sum live closed leveraged PnL % since day reset. */
    public function sumLiveClosedLeveragedPercent(): float;

    /** Sum paper/sim closed leveraged PnL % since day reset. */
    public function sumPaperClosedLeveragedPercent(): float;
}
