<?php

declare(strict_types=1);

namespace TradingBot\Reports;

use TradingBot\Strategies\StrategyFactory;
use TradingBot\Support\Format;
use DateTimeImmutable;
use DateTimeZone;

final class TradingReportFormatter
{
    private const TELEGRAM_LIMIT = 3900;

    public function __construct(private readonly string $timezone = '+03:30')
    {
    }

    public function buildChunks(
        array $overall,
        array $strategies,
        array $directions,
        array $symbols,
        array $openPositions,
        array $enabledSlugs = []
    ): array {
        if ($enabledSlugs !== []) {
            $strategies = $this->onlyEnabled($strategies, $enabledSlugs, 'slug');
            $directions = $this->onlyEnabled($directions, $enabledSlugs, 'slug');
            $openPositions = $this->onlyEnabled($openPositions, $enabledSlugs, 'strategy_slug');
        }

        $sections = [];
        $sections[] = $this->header();
        $sections[] = "📌 <b>LIVE / PAPER CURRENT PERFORMANCE</b>\n(actual positions only)";
        $sections[] = $this->overallSection($overall);
        $sections[] = $this->strategiesSection($strategies);
        $sections[] = $this->directionSection($directions);
        $sections[] = $this->symbolsSection($symbols);
        $sections[] = $this->openPositionsSection($openPositions);
        $sections[] = $this->rankingSection($strategies);

        return $this->chunkSections($sections);
    }

    private function header(): string
    {
        $now = new DateTimeImmutable('now', new DateTimeZone($this->timezone));

        return "📊 <b>Trading Performance Report</b>\n"
            . '🕐 ' . $this->e($now->format('d M Y — H:i'))
            . "\n\n━━━━━━━━━━━━━━━━━━";
    }

    private function overallSection(array $o): string
    {
        if ((int) ($o['total_positions'] ?? 0) === 0) {
            return "📈 <b>Overall</b>\n\nNo positions yet.";
        }

        return "📈 <b>Overall</b>\n\n"
            . 'Positions: ' . $this->e((string) $o['total_positions']) . "\n"
            . 'Open: ' . $this->e((string) $o['open_positions']) . "\n"
            . 'Closed: ' . $this->e((string) $o['closed_positions']) . "\n\n"
            . '✅ Wins: ' . $this->e((string) $o['wins']) . "\n"
            . '❌ Losses: ' . $this->e((string) $o['losses']) . "\n"
            . '➖ Breakeven: ' . $this->e((string) $o['breakevens']) . "\n\n"
            . '🎯 Win Rate: ' . $this->e($this->rate($o['win_rate'])) . "\n\n"
            . '💰 Realized PnL: ' . $this->e($this->pct($o['realized_pnl'])) . "\n"
            . '📊 Unrealized PnL: ' . $this->e($this->pct($o['unrealized_pnl'])) . "\n"
            . '💵 Total PnL: ' . $this->e($this->pct($o['total_pnl'])) . "\n\n"
            . '⚖️ Profit Factor: ' . $this->e($this->pf($o['profit_factor']));
    }

    private function strategiesSection(array $strategies): string
    {
        if ($strategies === []) {
            return "🧠 <b>Strategy Performance</b>\n\nNo strategies found.";
        }

        $parts = ["🧠 <b>Strategy Performance</b>"];

        foreach ($strategies as $s) {
            $parts[] = $this->strategyBlock($s);
        }

        return implode("\n\n", $parts);
    }

    private function strategyBlock(array $s): string
    {
        return '🧠 Strategy: <b>' . $this->e((string) $s['strategy']) . "</b>\n\n"
            . 'Trades: ' . $this->e((string) $s['total_trades']) . "\n"
            . 'Open: ' . $this->e((string) $s['open_trades']) . "\n\n"
            . '✅ Wins: ' . $this->e((string) $s['wins']) . "\n"
            . '❌ Losses: ' . $this->e((string) $s['losses']) . "\n"
            . '➖ Breakeven: ' . $this->e((string) $s['breakevens']) . "\n\n"
            . '🎯 Win Rate: ' . $this->e($this->rate($s['win_rate'])) . "\n\n"
            . '💰 Realized: ' . $this->e($this->pct($s['realized_pnl'])) . "\n"
            . '📊 Unrealized: ' . $this->e($this->pct($s['unrealized_pnl'])) . "\n"
            . '💵 Total PnL: ' . $this->e($this->pct($s['total_pnl'])) . "\n\n"
            . '📈 Avg Win: ' . $this->e($this->nullablePct($s['avg_win'])) . "\n"
            . '📉 Avg Loss: ' . $this->e($this->nullablePct($s['avg_loss'])) . "\n\n"
            . '⚖️ Profit Factor: ' . $this->e($this->pf($s['profit_factor'])) . "\n\n"
            . '🚀 Best: ' . $this->e($this->nullablePct($s['best_trade'])) . "\n"
            . '💥 Worst: ' . $this->e($this->nullablePct($s['worst_trade'])) . "\n\n"
            . '⚡ Avg Leverage: ' . $this->e($this->leverage($s['avg_leverage']));
    }

    private function directionSection(array $directions): string
    {
        if ($directions === []) {
            return "📊 <b>Direction Performance</b>\n\nNo closed/open direction data.";
        }

        $grouped = [];
        foreach ($directions as $row) {
            $key = (string) $row['strategy'];
            $grouped[$key][] = $row;
        }

        $parts = ["📊 <b>Direction Performance</b>"];
        foreach ($grouped as $strategy => $rows) {
            $block = '<b>' . $this->e($strategy) . '</b>';
            foreach ($rows as $row) {
                $icon = $row['side'] === 'LONG' ? '🟢' : '🔴';
                $block .= "\n" . $icon . ' ' . $this->e((string) $row['side'])
                    . "\nTrades: " . $this->e((string) $row['trades'])
                    . ' | Win Rate: ' . $this->e($this->rate($row['win_rate']))
                    . ' | PnL: ' . $this->e($this->pct($row['pnl']));
            }
            $parts[] = $block;
        }

        return implode("\n\n", $parts);
    }

    private function symbolsSection(array $symbols): string
    {
        if ($symbols === []) {
            return "🪙 <b>Symbol Performance</b>\n\nNo symbol data.";
        }

        $parts = ["🪙 <b>Symbol Performance</b>"];
        foreach ($symbols as $row) {
            if (($row['symbol'] ?? '') === '…') {
                $parts[] = '…';
                continue;
            }
            $parts[] = '<b>' . $this->e((string) $row['symbol']) . "</b>\n"
                . 'Trades: ' . $this->e((string) $row['trades']) . "\n"
                . 'Win Rate: ' . $this->e($this->rate($row['win_rate'])) . "\n"
                . 'PnL: ' . $this->e($this->pct($row['pnl']));
        }

        return implode("\n\n", $parts);
    }

    private function openPositionsSection(array $openPositions): string
    {
        if ($openPositions === []) {
            return "🔓 <b>Open Positions</b>\n\nNone.";
        }

        $parts = ["🔓 <b>Open Positions</b>"];
        $now = new DateTimeImmutable('now', new DateTimeZone($this->timezone));

        foreach ($openPositions as $p) {
            $icon = $p['side'] === 'LONG' ? '🟢' : '🔴';
            $opened = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) ($p['opened_at'] ?? $p['created_at'] ?? ''), new DateTimeZone($this->timezone))
                ?: $now;
            $age = max(0, $now->getTimestamp() - $opened->getTimestamp());

            $parts[] = $icon . ' <b>' . $this->e((string) $p['symbol']) . ' ' . $this->e((string) $p['side']) . "</b>\n"
                . 'Strategy: ' . $this->e((string) $p['strategy']) . "\n"
                . 'TF: ' . $this->e((string) $p['timeframe']) . "\n"
                . 'Entry: ' . $this->e(Format::price((float) $p['entry_price'])) . "\n"
                . 'Current: ' . $this->e(Format::price((float) $p['current_price'])) . "\n"
                . 'SL: ' . $this->e(Format::price((float) $p['stop_loss'])) . "\n"
                . 'TP: ' . $this->e(Format::price((float) $p['take_profit'])) . "\n"
                . 'Leverage: ' . $this->e((string) $p['leverage']) . "x\n"
                . 'PnL: ' . $this->e($this->pct((float) $p['leveraged_pnl_percent'])) . "\n"
                . 'Age: ' . $this->e(Format::compactAge($age));
        }

        return implode("\n\n", $parts);
    }

    private function rankingSection(array $strategies): string
    {
        $withTrades = array_values(array_filter(
            $strategies,
            static fn (array $s): bool => (int) ($s['total_trades'] ?? 0) > 0
        ));

        if ($withTrades === []) {
            return "🏆 <b>Strategy Ranking</b>\n\nNo ranked strategies.";
        }

        $parts = ["🏆 <b>Strategy Ranking</b>"];
        $medals = ['🥇', '🥈', '🥉'];
        $top = array_slice($withTrades, 0, 3);

        foreach ($top as $i => $s) {
            $medal = $medals[$i] ?? '•';
            $parts[] = $medal . ' ' . $this->e((string) $s['strategy'])
                . ' — ' . $this->e($this->pct($s['total_pnl']))
                . ' | WR ' . $this->e($this->rate($s['win_rate']))
                . ' | PF ' . $this->e($this->pf($s['profit_factor']));
        }

        $weakest = $withTrades[array_key_last($withTrades)];
        if ((float) $weakest['total_pnl'] < 0 || count($withTrades) > 1) {
            $parts[] = "\n⚠️ Weakest:\n"
                . $this->e((string) $weakest['strategy'])
                . ' — ' . $this->e($this->pct($weakest['total_pnl']))
                . ' | WR ' . $this->e($this->rate($weakest['win_rate']))
                . ' | PF ' . $this->e($this->pf($weakest['profit_factor']));
        }

        return implode("\n", $parts);
    }

    /**
     * @param string[] $sections
     * @return string[]
     */
    private function chunkSections(array $sections): array
    {
        $chunks = [];
        $current = '';

        foreach ($sections as $index => $section) {
            $candidate = $current === '' ? $section : $current . "\n\n━━━━━━━━━━━━━━━━━━\n\n" . $section;

            if (strlen($candidate) <= self::TELEGRAM_LIMIT) {
                $current = $candidate;
                continue;
            }

            if ($current !== '') {
                $chunks[] = $current;
                $current = '';
            }

            if (strlen($section) <= self::TELEGRAM_LIMIT) {
                $current = $index === 0 ? $section : $section;
                continue;
            }

            foreach ($this->hardSplit($section) as $piece) {
                if ($current !== '' && strlen($current . "\n\n" . $piece) > self::TELEGRAM_LIMIT) {
                    $chunks[] = $current;
                    $current = $piece;
                } elseif ($current === '') {
                    $current = $piece;
                } else {
                    $current .= "\n\n" . $piece;
                }
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks === [] ? ['📊 Trading Performance Report\n\nNo data.'] : $chunks;
    }

    /**
     * @return string[]
     */
    private function hardSplit(string $section): array
    {
        $lines = explode("\n", $section);
        $parts = [];
        $buf = '';

        foreach ($lines as $line) {
            $candidate = $buf === '' ? $line : $buf . "\n" . $line;
            if (strlen($candidate) > self::TELEGRAM_LIMIT && $buf !== '') {
                $parts[] = $buf;
                $buf = $line;
            } else {
                $buf = $candidate;
            }
        }

        if ($buf !== '') {
            $parts[] = $buf;
        }

        return $parts;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $enabledSlugs
     * @return list<array<string, mixed>>
     */
    private function onlyEnabled(array $rows, array $enabledSlugs, string $key): array
    {
        $allow = [];
        foreach ($enabledSlugs as $slug) {
            $allow[strtolower(StrategyFactory::baseSlug((string) $slug))] = true;
        }

        return array_values(array_filter(
            $rows,
            function (array $row) use ($allow, $key): bool {
                $slug = strtolower(StrategyFactory::baseSlug((string) ($row[$key] ?? '')));

                return $slug !== '' && isset($allow[$slug]);
            }
        ));
    }

    private function money(float $value): string
    {
        return Format::money($value);
    }

    private function pct(float $value): string
    {
        return Format::percent($value, 2);
    }

    private function nullablePct(?float $value): string
    {
        return $value === null ? 'n/a' : Format::percent($value, 2);
    }

    private function rate(?float $value): string
    {
        return $value === null ? 'n/a' : number_format($value, 2, '.', '') . '%';
    }

    private function pf(?float $value): string
    {
        return $value === null ? 'n/a' : number_format($value, 2, '.', '');
    }

    private function leverage(?float $value): string
    {
        return $value === null ? 'n/a' : rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.') . 'x';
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
