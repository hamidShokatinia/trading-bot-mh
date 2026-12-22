<?php

declare(strict_types=1);

namespace TradingBot\Reports;

use TradingBot\Notifications\TelegramEventLayout;
use TradingBot\Support\AppTime;
use TradingBot\Support\Format;

final class DailyStatusFormatter
{
    /**
     * @param array<string, mixed> $live
     * @param array<string, mixed> $paper
     */
    public function render(string $day, array $live, array $paper): string
    {
        $lines = [
            '🌙 <b>Midnight day status</b>',
            '📅 ' . TelegramEventLayout::e($day) . ' IRST',
            '🕐 ' . TelegramEventLayout::e(AppTime::now()) . ' IRST',
            '',
            $this->bookBlock('LIVE', '⚡', $live),
            '',
            $this->bookBlock('PAPER', '📝', $paper),
        ];

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $stats
     */
    private function bookBlock(string $book, string $icon, array $stats): string
    {
        $closed = (int) ($stats['closed_count'] ?? 0);
        $wins = (int) ($stats['wins'] ?? 0);
        $losses = (int) ($stats['losses'] ?? 0);
        $breakevens = max(0, $closed - $wins - $losses);
        $realized = (float) ($stats['realized_usdt_sum'] ?? 0);
        $openCount = (int) ($stats['open_count'] ?? 0);
        $openPnl = (float) ($stats['open_pnl_usdt'] ?? 0);
        $equity = $stats['equity'] ?? null;
        $winRate = $closed > 0 ? ($wins / $closed) * 100 : null;
        $dayIcon = $realized > 0 ? '💚' : ($realized < 0 ? '❤️' : '➖');

        $lines = [
            $icon . ' <b>[' . $book . ']</b> day overall',
            $dayIcon . ' Realized: ' . TelegramEventLayout::e(Format::money($realized)),
            '📦 Closed: ' . $closed,
            '🏆 Wins: ' . $wins . ' · ❌ Losses: ' . $losses . ' · ➖ BE: ' . $breakevens,
            '🎯 Win rate: ' . ($winRate === null ? 'n/a' : TelegramEventLayout::e(number_format($winRate, 2, '.', '') . '%')),
            '📂 Open now: ' . $openCount,
            '📊 Open PnL: ' . TelegramEventLayout::e(Format::money($openPnl)),
        ];

        if ($equity !== null && $equity !== '') {
            $lines[] = '💼 Equity: ' . TelegramEventLayout::e(Format::money((float) $equity, 2, false));
        }

        return implode("\n", $lines);
    }
}
