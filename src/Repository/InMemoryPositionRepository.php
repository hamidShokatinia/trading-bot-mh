<?php

declare(strict_types=1);

namespace TradingBot\Repository;

use TradingBot\Trading\Position;
use TradingBot\Support\AppTime;

final class InMemoryPositionRepository implements PositionRepositoryInterface
{
    private int $nextId = 1;

    private array $items = [];

    public function create(array $data): Position
    {
        $key = $this->key(
            (string) $data['symbol'],
            (string) $data['timeframe'],
            (int) $data['strategy_id'],
            (int) $data['candle_open_time'],
            (string) $data['side'],
            (string) ($data['experiment_key'] ?? 'live')
        );

        foreach ($this->items as $item) {
            if ($this->key($item->symbol, $item->timeframe, $item->strategyId, $item->candleOpenTime, $item->side, $item->experimentKey) === $key) {
                throw new DuplicatePositionException('Duplicate position for candle.');
            }
        }

        $id = $this->nextId++;
        $position = new Position(
            $id,
            (string) $data['symbol'],
            (string) $data['side'],
            (string) $data['timeframe'],
            (int) $data['strategy_id'],
            (int) $data['confidence'],
            (float) $data['risk_reward'],
            (int) $data['leverage'],
            (array) ($data['reasons'] ?? []),
            isset($data['telegram_message_id']) ? (int) $data['telegram_message_id'] : null,
            (int) $data['candle_open_time'],
            (float) $data['entry_price'],
            (float) $data['stop_loss'],
            (float) $data['take_profit'],
            (float) $data['current_price'],
            (string) ($data['status'] ?? Position::OPEN),
            (string) ($data['created_at'] ?? $data['opened_at'] ?? AppTime::now()),
            null,
            null,
            null,
            null,
            null,
            null,
            $data['strategy_slug'] ?? null,
            isset($data['quantity']) ? (float) $data['quantity'] : null,
            isset($data['exchange_order_id']) ? (string) $data['exchange_order_id'] : null,
            isset($data['exchange_symbol']) ? (string) $data['exchange_symbol'] : null,
            isset($data['open_fee']) ? (float) $data['open_fee'] : null,
            isset($data['close_fee']) ? (float) $data['close_fee'] : null,
            isset($data['funding_fee']) ? (float) $data['funding_fee'] : null,
            isset($data['realized_pnl_usdt']) ? (float) $data['realized_pnl_usdt'] : null,
            isset($data['position_pnl_usdt']) ? (float) $data['position_pnl_usdt'] : null,
            isset($data['margin_mode']) ? (string) $data['margin_mode'] : null,
            (string) ($data['experiment_key'] ?? 'live'),
            isset($data['position_size']) ? (float) $data['position_size'] : (isset($data['margin_used']) ? (float) $data['margin_used'] : null),
            null,
            null,
            [],
            (bool) ($data['ai_reviewed'] ?? false),
            isset($data['ai_decision']) ? (string) $data['ai_decision'] : null,
            (bool) ($data['ai_adjusted'] ?? false),
            is_array($data['ai_labels'] ?? null) ? $data['ai_labels'] : [],
            isset($data['ai_rationale']) ? (string) $data['ai_rationale'] : null,
            isset($data['ai_review_id']) ? (int) $data['ai_review_id'] : null,
        );
        $this->items[$id] = $position;

        return $position;
    }

    public function open(): array
    {
        return array_values(array_filter($this->items, static fn (Position $position): bool => $position->isOpen()));
    }

    public function countOpen(): int
    {
        return count($this->open());
    }

    public function countOpenByStrategy(string $strategySlug): int
    {
        return count(array_filter(
            $this->open(),
            static fn (Position $position): bool => $position->strategySlug === $strategySlug
        ));
    }

    public function countOpenByExperimentKey(string $experimentKey): int
    {
        return count(array_filter(
            $this->open(),
            static fn (Position $position): bool => $position->experimentKey === $experimentKey
        ));
    }

    public function hasOpenSymbol(string $symbol, ?string $strategySlug = null, ?string $experimentKey = null): bool
    {
        $symbol = strtoupper($symbol);

        foreach ($this->items as $position) {
            if (!$position->isOpen() || strtoupper($position->symbol) !== $symbol) {
                continue;
            }

            if ($experimentKey !== null && $experimentKey !== '') {
                if ($position->experimentKey === $experimentKey) {
                    return true;
                }
                continue;
            }

            if ($strategySlug === null || $position->strategySlug === $strategySlug) {
                return true;
            }
        }

        return false;
    }

    public function existsDuplicate(
        string $symbol,
        string $timeframe,
        int $strategyId,
        int $candleOpenTime,
        string $side,
        string $experimentKey = 'live'
    ): bool {
        $key = $this->key($symbol, $timeframe, $strategyId, $candleOpenTime, $side, $experimentKey);

        foreach ($this->items as $position) {
            if ($this->key(
                $position->symbol,
                $position->timeframe,
                $position->strategyId,
                $position->candleOpenTime,
                $position->side,
                $position->experimentKey
            ) === $key) {
                return true;
            }
        }

        return false;
    }

    public function find(int $id): ?Position
    {
        return $this->items[$id] ?? null;
    }

    public function updatePrice(int $positionId, float $price, ?float $pnlPercent, ?float $leveragedPnlPercent): void
    {
        $position = $this->items[$positionId] ?? null;

        if (!$position instanceof Position || !$position->isOpen()) {
            return;
        }

        $this->items[$positionId] = $position->with([
            'currentPrice' => $price,
            'pnlPercent' => $pnlPercent,
            'leveragedPnlPercent' => $leveragedPnlPercent,
        ]);
    }

    public function setTelegramMessageId(int $positionId, int $messageId): void
    {
        $position = $this->items[$positionId] ?? null;

        if (!$position instanceof Position) {
            return;
        }

        $this->items[$positionId] = $position->withTelegramMessageId($messageId);
    }

    public function close(
        int $positionId,
        string $status,
        float $closePrice,
        float $pnlPercent,
        float $leveragedPnlPercent,
        string $result,
        string $closedAt,
        array $settlement = []
    ): Position {
        $position = $this->items[$positionId] ?? null;

        if (!$position instanceof Position || !$position->isOpen()) {
            throw new \RuntimeException('Position is not open.');
        }

        $closed = $position->with([
            'status' => $status,
            'currentPrice' => $closePrice,
            'closePrice' => $closePrice,
            'pnlPercent' => $pnlPercent,
            'leveragedPnlPercent' => $leveragedPnlPercent,
            'result' => $result,
            'closedAt' => $closedAt,
            'openFee' => $settlement['open_fee'] ?? $position->openFee,
            'closeFee' => $settlement['close_fee'] ?? $position->closeFee,
            'fundingFee' => $settlement['funding_fee'] ?? $position->fundingFee,
            'realizedPnlUsdt' => $settlement['realized_pnl_usdt'] ?? $position->realizedPnlUsdt,
            'positionPnlUsdt' => $settlement['position_pnl_usdt'] ?? $position->positionPnlUsdt,
            'quantity' => $settlement['quantity'] ?? $position->quantity,
            'marginUsed' => $settlement['position_size'] ?? $position->marginUsed,
        ]);
        $this->items[$positionId] = $closed;

        return $closed;
    }

    public function updateStopLoss(int $positionId, float $stopLoss): void
    {
        $position = $this->items[$positionId] ?? null;

        if (!$position instanceof Position || !$position->isOpen()) {
            return;
        }

        $this->items[$positionId] = $position->with(['stopLoss' => $stopLoss]);
    }

    public function updateQuantity(int $positionId, float $quantity): void
    {
        $position = $this->items[$positionId] ?? null;

        if (!$position instanceof Position || !$position->isOpen()) {
            return;
        }

        $this->items[$positionId] = $position->with(['quantity' => $quantity]);
    }

    public function updateExchangeSync(
        int $positionId,
        float $entryPrice,
        float $quantity,
        int $leverage,
        ?float $positionSize = null
    ): void {
        $position = $this->items[$positionId] ?? null;

        if (!$position instanceof Position || !$position->isOpen()) {
            return;
        }

        $overrides = ['quantity' => $quantity];
        if ($entryPrice > 0.0) {
            $overrides['entryPrice'] = $entryPrice;
        }
        if ($leverage > 0) {
            $overrides['leverage'] = $leverage;
        }
        if ($positionSize !== null && $positionSize > 0.0) {
            $overrides['marginUsed'] = $positionSize;
        }

        $this->items[$positionId] = $position->with($overrides);
    }

    public function updateAveragedEntry(
        int $positionId,
        float $entryPrice,
        float $quantity,
        float $positionSize,
        float $takeProfit,
        ?float $openFee = null
    ): void {
        $position = $this->items[$positionId] ?? null;

        if (!$position instanceof Position || !$position->isOpen()) {
            return;
        }

        $overrides = [
            'entryPrice' => $entryPrice,
            'quantity' => $quantity,
            'marginUsed' => $positionSize,
            'takeProfit' => $takeProfit,
        ];
        if ($openFee !== null) {
            $overrides['openFee'] = $openFee;
        }

        $this->items[$positionId] = $position->with($overrides);
    }

    public function closedTrades(): array
    {
        $closed = array_filter(
            $this->items,
            static fn (Position $position): bool => in_array($position->status, [Position::TP_HIT, Position::SL_HIT, Position::CLOSED, Position::CLOSED_BY_USER], true)
        );

        usort($closed, static fn (Position $a, Position $b): int => strcmp((string) $a->closedAt, (string) $b->closedAt));

        return array_values($closed);
    }

    public function sumLiveClosedLeveragedPercent(): float
    {
        $since = AppTime::startOfDay();
        $sum = 0.0;
        foreach ($this->items as $position) {
            if (!$position->isExchangeLive()) {
                continue;
            }
            if (!in_array($position->status, [Position::TP_HIT, Position::SL_HIT, Position::CLOSED, Position::CLOSED_BY_USER], true)) {
                continue;
            }
            if ($position->closedAt === null || $position->closedAt < $since) {
                continue;
            }
            $sum += (float) ($position->leveragedPnlPercent ?? 0.0);
        }

        return $sum;
    }

    public function sumPaperClosedLeveragedPercent(): float
    {
        $since = AppTime::startOfDay();
        $sum = 0.0;
        foreach ($this->items as $position) {
            if ($position->isExchangeLive()) {
                continue;
            }
            if (!in_array($position->status, [Position::TP_HIT, Position::SL_HIT, Position::CLOSED, Position::CLOSED_BY_USER], true)) {
                continue;
            }
            if ($position->closedAt === null || $position->closedAt < $since) {
                continue;
            }
            $sum += (float) ($position->leveragedPnlPercent ?? 0.0);
        }

        return $sum;
    }

    private function key(
        string $symbol,
        string $timeframe,
        int $strategyId,
        int $candleOpenTime,
        string $side,
        string $experimentKey = 'live'
    ): string {
        return strtoupper($symbol) . '|' . $timeframe . '|' . $strategyId . '|' . $candleOpenTime . '|' . $side . '|' . $experimentKey;
    }
}
