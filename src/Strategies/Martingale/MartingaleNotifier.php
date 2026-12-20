<?php

declare(strict_types=1);

namespace TradingBot\Strategies\Martingale;

use TradingBot\Notifications\NotificationService;
use TradingBot\Support\Format;
use TradingBot\Support\Logger;
use Throwable;

/**
 * Formats and threads Martingale DCA cycle notifications via Telegram (Specification Section 9).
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

        return "🚀 MARTINGALE BASE ORDER OPENED [" . $this->bookBadge($cycle) . "]\n\n"
            . '💰 ' . $this->e($cycle->symbol) . ' ' . $this->e($cycle->side) . ' ' . $cycle->leverage() . "x\n"
            . '📌 Cycle: ' . $this->e($cycle->cycleId) . "\n"
            . '📊 Entry Price: ' . $this->e(Format::price($entryPrice)) . "\n"
            . '⚖️ Break-Even Price: ' . $this->e(Format::price($breakEven)) . "\n"
            . '💸 Est. Round-Trip Fees: ' . $this->e(Format::number($estRoundTripFee, 4)) . " USDT\n"
            . '📦 Quantity: ' . $this->e($this->qty($quantity)) . "\n"
            . '🎯 Initial Take Profit: ' . $this->e(Format::price((float) $cycle->currentTakeProfit))
            . ' (' . $this->e(Format::number($cycle->takeProfitPct, 2)) . "%)\n"
            . '🛑 Cycle Stop Loss: ' . $this->e(Format::price((float) $cycle->cycleStopLossPrice))
            . ' (after ' . $cycle->maxSafetyOrders . " SOs)\n"
            . '💼 Base Margin: ' . $this->e(Format::number($cycle->baseOrderSize, 2))
            . ' USDT / Max Budget: ' . $this->e(Format::number($cycle->maxCycleAllocation, 2)) . ' USDT';
    }

    public function formatSafetyOrderFilled(
        MartingaleCycle $cycle,
        float $fillPrice,
        float $fillQty
    ): string {
        $breakEven = MartingaleMath::breakEvenPrice($cycle->side, $cycle->weightedAvgPrice, $cycle->totalQuantity);

        return "🔄 MARTINGALE SAFETY ORDER FILLED [" . $this->bookBadge($cycle) . "]\n\n"
            . '💰 ' . $this->e($cycle->symbol) . ' ' . $this->e($cycle->side) . ' ' . $cycle->leverage() . "x\n"
            . '📌 Cycle: ' . $this->e($cycle->cycleId) . "\n"
            . '🪜 Step: ' . $cycle->step . ' of ' . $cycle->maxSafetyOrders . "\n"
            . '📊 Fill Price: ' . $this->e(Format::price($fillPrice)) . "\n"
            . '📦 Fill Quantity: ' . $this->e($this->qty($fillQty)) . "\n"
            . '🎯 New Weighted Avg Entry: ' . $this->e(Format::price($cycle->weightedAvgPrice)) . "\n"
            . '⚖️ Break-Even Price: ' . $this->e(Format::price($breakEven)) . "\n"
            . '💵 New Take Profit: ' . $this->e(Format::price((float) $cycle->currentTakeProfit)) . "\n"
            . '💼 Total Allocated Margin: ' . $this->e(Format::number($cycle->allocatedMargin, 2))
            . ' USDT / ' . $this->e(Format::number($cycle->maxCycleAllocation, 2)) . ' USDT';
    }

    public function formatTakeProfitHit(MartingaleCycle $cycle, float $exitPrice): string
    {
        return "🎯 MARTINGALE TAKE PROFIT HIT [" . $this->bookBadge($cycle) . "]\n\n"
            . '💰 ' . $this->e($cycle->symbol) . ' ' . $this->e($cycle->side) . ' ' . $cycle->leverage() . "x\n"
            . '📌 Cycle: ' . $this->e($cycle->cycleId) . ' (Step ' . $cycle->step . '/' . $cycle->maxSafetyOrders . ")\n"
            . '🎯 Weighted Avg Entry: ' . $this->e(Format::price($cycle->weightedAvgPrice)) . "\n"
            . '💵 Exit Price: ' . $this->e(Format::price($exitPrice)) . "\n"
            . '📦 Total Quantity: ' . $this->e($this->qty($cycle->totalQuantity)) . "\n"
            . '⏱ Cycle Completed: WIN';
    }

    public function formatCycleStopLossHit(MartingaleCycle $cycle, float $exitPrice): string
    {
        return "🛑 MARTINGALE CYCLE STOP LOSS HIT [" . $this->bookBadge($cycle) . "]\n\n"
            . '💰 ' . $this->e($cycle->symbol) . ' ' . $this->e($cycle->side) . ' ' . $cycle->leverage() . "x\n"
            . '📌 Cycle: ' . $this->e($cycle->cycleId) . "\n"
            . '🪜 Steps Executed: ' . $cycle->step . ' of ' . $cycle->maxSafetyOrders . " (Exhausted)\n"
            . '🎯 Weighted Avg Entry: ' . $this->e(Format::price($cycle->weightedAvgPrice)) . "\n"
            . '💵 Exit Price: ' . $this->e(Format::price($exitPrice)) . "\n"
            . '⚠️ Cycle Terminated on Hard SL';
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
        $text = $this->formatSafetyOrderFilled($cycle, $fillPrice, $fillQty);

        return $this->sendThreaded($cycle, $text);
    }

    public function sendTakeProfitHit(MartingaleCycle $cycle, float $exitPrice): ?int
    {
        $text = $this->formatTakeProfitHit($cycle, $exitPrice);

        return $this->sendThreaded($cycle, $text);
    }

    public function sendCycleStopLossHit(MartingaleCycle $cycle, float $exitPrice): ?int
    {
        $text = $this->formatCycleStopLossHit($cycle, $exitPrice);

        return $this->sendThreaded($cycle, $text);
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

    private function bookBadge(MartingaleCycle $cycle): string
    {
        return strtolower($cycle->mode) === 'live' ? '🔴 LIVE' : '🔵 PAPER';
    }

    private function qty(float $quantity): string
    {
        $formatted = number_format($quantity, 8, '.', '');
        $formatted = rtrim(rtrim($formatted, '0'), '.');

        return $formatted === '' || $formatted === '-0' ? '0' : $formatted;
    }

    private function e(string $value): string
    {
        return str_replace(
            ['&', '<', '>', '"'],
            ['&amp;', '&lt;', '&gt;', '&quot;'],
            $value
        );
    }
}
