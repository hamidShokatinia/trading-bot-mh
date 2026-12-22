<?php

declare(strict_types=1);

namespace TradingBot\Notifications;

use TradingBot\Support\AppTime;
use TradingBot\Support\Format;

final class TelegramEventLayout
{
    /**
     * @param array<string, mixed> $fields
     */
    public static function render(array $fields): string
    {
        $book = strtoupper((string) ($fields['book'] ?? 'PAPER')) === 'LIVE' ? 'LIVE' : 'PAPER';
        $event = strtoupper(trim((string) ($fields['event'] ?? 'EVENT')));
        $symbol = strtoupper((string) ($fields['symbol'] ?? ''));
        $side = strtoupper((string) ($fields['side'] ?? ''));
        $leverage = max(1, (int) ($fields['leverage'] ?? 1));

        $lines = [
            '<b>[' . self::e($book) . ']</b> ' . self::e($event),
            '<b>' . self::e($symbol) . '</b> ' . self::e($side) . ' ' . $leverage . 'x',
        ];

        if (!empty($fields['cycle_id'])) {
            $cycleLine = 'Cycle: ' . self::e((string) $fields['cycle_id']);
            if (!empty($fields['step'])) {
                $cycleLine .= ' · Step ' . self::e((string) $fields['step']);
            }
            $lines[] = $cycleLine;
        }

        if (!empty($fields['position_id'])) {
            $lines[] = 'Position: #' . self::e((string) $fields['position_id']);
        }

        if (!empty($fields['strategy'])) {
            $lines[] = 'Strategy: ' . self::e((string) $fields['strategy']);
        }

        $lines[] = '';

        if (isset($fields['entry'])) {
            $lines[] = 'Entry: ' . self::e(Format::price((float) $fields['entry']));
        }
        if (isset($fields['avg_entry']) && (float) $fields['avg_entry'] > 0.0) {
            $lines[] = 'Avg: ' . self::e(Format::price((float) $fields['avg_entry']));
        }
        if (isset($fields['break_even']) && (float) $fields['break_even'] > 0.0) {
            $lines[] = 'BE: ' . self::e(Format::price((float) $fields['break_even']));
        }
        if (isset($fields['exit']) && (float) $fields['exit'] > 0.0) {
            $lines[] = 'Exit: ' . self::e(Format::price((float) $fields['exit']));
        }
        if (isset($fields['take_profit']) && (float) $fields['take_profit'] > 0.0) {
            $lines[] = 'Take Profit: ' . self::e(Format::price((float) $fields['take_profit']));
        }
        if (isset($fields['stop_loss']) && (float) $fields['stop_loss'] > 0.0) {
            $lines[] = 'Stop Loss: ' . self::e(Format::price((float) $fields['stop_loss']));
        }

        if (isset($fields['quantity']) && (float) $fields['quantity'] > 0.0) {
            $lines[] = 'Qty: ' . self::e(self::qty((float) $fields['quantity']));
        }
        if (isset($fields['margin']) && (float) $fields['margin'] > 0.0) {
            $lines[] = 'Margin: ' . self::e(Format::money((float) $fields['margin'], 2, false));
        }
        if (isset($fields['fees']) && $fields['fees'] !== null && $fields['fees'] !== '') {
            $lines[] = 'Fees: ' . self::e(Format::number((float) $fields['fees'], 4)) . ' USDT';
        }

        if (isset($fields['pnl_percent'])) {
            $lines[] = 'PnL: ' . self::e(Format::percent((float) $fields['pnl_percent']));
        }
        if (isset($fields['pnl_usdt'])) {
            $lines[] = 'Profit: ' . self::e(Format::money((float) $fields['pnl_usdt']));
        }
        if (!empty($fields['result'])) {
            $lines[] = 'Result: ' . self::e((string) $fields['result']);
        }
        if (!empty($fields['note'])) {
            $lines[] = self::e((string) $fields['note']);
        }

        $lines[] = 'Time: ' . self::e((string) ($fields['time'] ?? AppTime::now())) . ' IRST';

        return implode("\n", $lines);
    }

    public static function e(string $value): string
    {
        return str_replace(
            ['&', '<', '>', '"'],
            ['&amp;', '&lt;', '&gt;', '&quot;'],
            $value
        );
    }

    private static function qty(float $quantity): string
    {
        $formatted = number_format($quantity, 8, '.', '');
        $formatted = rtrim(rtrim($formatted, '0'), '.');

        return $formatted === '' || $formatted === '-0' ? '0' : $formatted;
    }
}
