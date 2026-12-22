<?php

declare(strict_types=1);

namespace TradingBot\Strategies\Martingale;

use TradingBot\Notifications\NotificationService;
use TradingBot\Notifications\TelegramEventLayout;
use TradingBot\Support\Logger;
use TradingBot\Trading\Position;
use Throwable;

/**
 * Formats and threads Martingale DCA cycle notifications via Telegram.
 */
final class MartingaleNotifier
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly Logger $logger,
    ) {
    }

    public function formatBaseOrderOpened(MartingaleCycle $cycle, float $entryPrice, float $quantity): string
    {
        $breakEven = MartingaleMath::breakEvenPrice($cycle->side, $entryPrice, $quantity);
        $estRoundTripFee = abs(\TradingBot\Trading\ToobitFuturesCostModel::standard()->openFeeUsdt($entryPrice * $quantity)) * 2.0;

        return TelegramEventLayout::render([
            'book' => $this->book($cycle),
            'event' => 'MARTINGALE BASE ORDER OPENED',
            'symbol' => $cycle->symbol,
            'side' => $cycle->side,
            'leverage' => $cycle->leverage(),
            'cycle_id' => $cycle->cycleId,
            'strategy' => 'Martingale DCA',
            'entry' => $entryPrice,
            'avg_entry' => $entryPrice,
            'break_even' => $breakEven,
            'take_profit' => (float) $cycle->currentTakeProfit,
            'stop_loss' => (float) $cycle->cycleStopLossPrice,
            'quantity' => $quantity,
            'margin' => $cycle->baseOrderSize,
            'fees' => $estRoundTripFee,
            'note' => 'Max budget ' . number_format($cycle->maxCycleAllocation, 2, '.', '') . ' USDT',
        ]);
    }

    public function formatSafetyOrderFilled(
        MartingaleCycle $cycle,
        float $fillPrice,
        float $fillQty
    ): string {
        $breakEven = MartingaleMath::breakEvenPrice($cycle->side, $cycle->weightedAvgPrice, $cycle->totalQuantity);

        return TelegramEventLayout::render([
            'book' => $this->book($cycle),
            'event' => 'MARTINGALE SAFETY ORDER FILLED',
            'symbol' => $cycle->symbol,
            'side' => $cycle->side,
            'leverage' => $cycle->leverage(),
            'cycle_id' => $cycle->cycleId,
            'step' => $cycle->step . '/' . $cycle->maxSafetyOrders,
            'strategy' => 'Martingale DCA',
            'entry' => $fillPrice,
            'avg_entry' => $cycle->weightedAvgPrice,
            'break_even' => $breakEven,
            'take_profit' => (float) $cycle->currentTakeProfit,
            'stop_loss' => (float) $cycle->cycleStopLossPrice,
            'quantity' => $fillQty,
            'margin' => $cycle->allocatedMargin,
        ]);
    }

    public function formatTakeProfitHit(MartingaleCycle $cycle, float $exitPrice): string
    {
        return $this->formatClose($cycle, $exitPrice, Position::TP_HIT);
    }

    public function formatCycleStopLossHit(MartingaleCycle $cycle, float $exitPrice): string
    {
        return $this->formatClose($cycle, $exitPrice, Position::SL_HIT);
    }

    public function formatClose(
        MartingaleCycle $cycle,
        float $exitPrice,
        string $status,
        ?Position $position = null,
        ?string $title = null
    ): string {
        $event = $title !== null && trim($title) !== ''
            ? trim($title)
            : match ($status) {
                Position::TP_HIT => 'MARTINGALE TAKE PROFIT HIT',
                Position::SL_HIT => 'MARTINGALE CYCLE STOP LOSS HIT',
                Position::CLOSED_BY_USER => 'MARTINGALE CLOSED BY USER',
                default => 'MARTINGALE POSITION CLOSED',
            };

        $result = match ($status) {
            Position::TP_HIT => 'WIN',
            Position::SL_HIT => 'LOSS',
            default => (string) ($position?->result ?? $status),
        };

        return TelegramEventLayout::render([
            'book' => $this->book($cycle),
            'event' => $event,
            'symbol' => $cycle->symbol,
            'side' => $cycle->side,
            'leverage' => $cycle->leverage(),
            'cycle_id' => $cycle->cycleId,
            'step' => $cycle->step . '/' . $cycle->maxSafetyOrders,
            'position_id' => $position?->id,
            'strategy' => 'Martingale DCA',
            'avg_entry' => $cycle->weightedAvgPrice,
            'exit' => $exitPrice,
            'take_profit' => (float) $cycle->currentTakeProfit,
            'stop_loss' => (float) $cycle->cycleStopLossPrice,
            'quantity' => $cycle->totalQuantity,
            'margin' => $cycle->allocatedMargin,
            'fees' => $position !== null
                ? abs((float) ($position->openFee ?? 0.0)) + abs((float) ($position->closeFee ?? 0.0))
                : null,
            'pnl_percent' => $position?->leveragedPnlPercent,
            'pnl_usdt' => $position?->realizedPnlUsdt ?? $position?->positionPnlUsdt,
            'result' => $result,
        ]);
    }

    public function sendBaseOrder(MartingaleCycle $cycle, float $entryPrice, float $quantity): ?int
    {
        $text = $this->formatBaseOrderOpened($cycle, $entryPrice, $quantity);
        try {
            $message = $this->notifications->sendMessage($text);

            return $message->id > 0 ? $message->id : null;
        } catch (Throwable $exception) {
            $this->logger->exception('Martingale base order Telegram notice failed', $exception, [
                'cycle_id' => $cycle->cycleId,
                'symbol' => $cycle->symbol,
            ]);

            return null;
        }
    }

    public function sendSafetyOrder(MartingaleCycle $cycle, float $fillPrice, float $fillQty): ?int
    {
        return $this->sendThreaded($cycle, $this->formatSafetyOrderFilled($cycle, $fillPrice, $fillQty));
    }

    public function sendTakeProfitHit(MartingaleCycle $cycle, float $exitPrice): ?int
    {
        return $this->sendThreaded($cycle, $this->formatTakeProfitHit($cycle, $exitPrice));
    }

    public function sendCycleStopLossHit(MartingaleCycle $cycle, float $exitPrice): ?int
    {
        return $this->sendThreaded($cycle, $this->formatCycleStopLossHit($cycle, $exitPrice));
    }

    public function sendClose(
        MartingaleCycle $cycle,
        float $exitPrice,
        string $status,
        ?Position $position = null,
        ?string $title = null
    ): ?int {
        return $this->sendThreaded($cycle, $this->formatClose($cycle, $exitPrice, $status, $position, $title));
    }

    public function sendThreaded(MartingaleCycle $cycle, string $text): ?int
    {
        $replyId = $cycle->telegramMessageId();
        try {
            $message = $replyId !== null
                ? $this->notifications->replyToMessage($replyId, $text)
                : $this->notifications->sendMessage($text);

            return $message->id > 0 ? $message->id : null;
        } catch (Throwable $exception) {
            $this->logger->exception('Martingale threaded Telegram notice failed', $exception, [
                'cycle_id' => $cycle->cycleId,
                'symbol' => $cycle->symbol,
                'reply_to_message_id' => $replyId,
            ]);

            return null;
        }
    }

    private function book(MartingaleCycle $cycle): string
    {
        return strtolower($cycle->mode) === 'live' ? 'LIVE' : 'PAPER';
    }
}
