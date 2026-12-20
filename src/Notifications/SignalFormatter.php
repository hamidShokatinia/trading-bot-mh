<?php

declare(strict_types=1);

namespace TradingBot\Notifications;

use TradingBot\Support\Format;
use TradingBot\Support\AppTime;
use TradingBot\Trading\PnLCalculator;
use TradingBot\Trading\Position;

final class SignalFormatter
{
    public function __construct(
        private readonly float $positionSize = 100.0,
        private readonly ?PnLCalculator $pnl = null,
    ) {
    }

    public function opened(Position $position): string
    {
        $icon = $position->side === 'LONG' ? '🟢' : '🔴';
        $reasons = '';

        foreach ($position->reasons as $reason) {
            $reasons .= "\n• " . $this->e((string) $reason);
        }

        return $icon . ' <b>' . $this->e($position->side) . ' ' . $this->e((string) $position->leverage) . 'x</b>'
            . "\n\n💰 <b>" . $this->e($position->symbol) . '</b>'
            . "\n📌 Strategy: " . $this->e($this->strategyLabel($position->strategySlug))
            . "\n🔀 Mode: " . $this->e($this->signalModeLabel($position))
            . "\n\n📊 Market Price: " . $this->e(Format::price($position->entryPrice))
            . "\n🎯 Entry: " . $this->e(Format::price($position->entryPrice))
            . "\n\n🛑 Stop Loss: " . $this->e(Format::price($position->stopLoss))
            . "\n💵 Take Profit: " . $this->e(Format::price($position->takeProfit))
            . "\n\n📈 Risk/Reward: 1:" . $this->e(Format::number($position->riskReward, 2))
            . "\n\n⏱ Timeframe: " . $this->e($position->timeframe)
            . "\n🔥 Confidence: " . $this->e((string) $position->confidence) . '%'
            . ($position->aiReviewed
                ? "\n🤖 AI: " . $this->e((string) ($position->aiDecision ?? 'APPROVE'))
                    . ($position->aiAdjusted ? ' (adjusted)' : '')
                    . ($position->aiRationale ? "\n↳ " . $this->e($position->aiRationale) : '')
                : '')
            . ($reasons !== '' ? "\n\n📌 Reasons:" . $reasons : '')
            . "\n\n━━━━━"
            . ($position->isExchangeLive() ? "\n📌 Live Position" : "\n📌 Paper Position")
            . "\nSize: " . $this->e(Format::money($this->sizeFor($position), 2, false))
            . "\nLeverage: " . $this->e((string) $position->leverage) . 'x'
            . "\nStatus: OPEN"
            . ($position->exchangeOrderId
                ? "\nExchange: LIVE #" . $this->e($position->exchangeOrderId)
                : "\nMode: PAPER");
    }

    public function update(Position $position, float $priceChange, float $leveraged, int $elapsedSeconds): string
    {
        $profit = $this->profit($leveraged, $position);

        return '↳ 📊 Update'
            . "\n\n💰 " . $this->e($position->symbol)
            . "\n📌 Strategy: " . $this->e($this->strategyLabel($position->strategySlug))
            . "\n🔀 Mode: " . $this->e($this->signalModeLabel($position))
            . "\nSize: " . $this->e(Format::money($this->sizeFor($position), 2, false))
            . "\n\n📊 Market Price: " . $this->e(Format::price($position->currentPrice))
            . "\n🎯 Entry: " . $this->e(Format::price($position->entryPrice))
            . "\n\n🛑 Stop Loss: " . $this->e(Format::price($position->stopLoss))
            . "\n💵 Take Profit: " . $this->e(Format::price($position->takeProfit))
            . "\n\nLeveraged PnL: " . $this->e(Format::percent($leveraged))
            . "\nProfit: " . $this->e(Format::money($profit))
            . "\n\n⏱ " . $this->e(Format::duration($elapsedSeconds)) . ' elapsed';
    }

    public function close(Position $position, ?string $titleOverride = null): string
    {
        $title = $titleOverride ?? $this->closeTitle($position);
        $result = match ($position->result) {
            'WIN' => '✅ WIN',
            'BREAKEVEN' => '➖ BREAKEVEN',
            default => '❌ LOSS',
        };
        $opened = AppTime::toUnix($position->openedAt);
        $closed = AppTime::toUnix($position->closedAt ?? AppTime::now());
        $profit = $this->profit((float) $position->leveragedPnlPercent, $position);

        return $title
            . "\n\n💰 " . $this->e($position->symbol)
            . ' ' . $this->e($position->side) . ' ' . $this->e((string) $position->leverage) . 'x'
            . "\n📌 Strategy: " . $this->e($this->strategyLabel($position->strategySlug))
            . "\n🔀 Mode: " . $this->e($this->signalModeLabel($position))
            . "\nSize: " . $this->e(Format::money($this->sizeFor($position), 2, false))
            . "\n\n🎯 Entry: " . $this->e(Format::price($position->entryPrice))
            . "\n📊 Exit: " . $this->e(Format::price((float) $position->closePrice))
            . "\n🛑 Stop Loss: " . $this->e(Format::price($position->stopLoss))
            . "\n💵 Take Profit: " . $this->e(Format::price($position->takeProfit))
            . "\n\nLeveraged PnL: " . $this->e(Format::percent((float) $position->leveragedPnlPercent))
            . "\nProfit: " . $this->e(Format::money($profit))
            . ($position->realizedPnlUsdt !== null ? "\nRealized P&L: " . $this->e(Format::number((float) $position->realizedPnlUsdt, 8)) . ' USDT' : '')
            . ($position->openFee !== null ? "\nOpening fee: " . $this->e(Format::number((float) $position->openFee, 8)) . ' USDT' : '')
            . ($position->closeFee !== null ? "\nClosing fee: " . $this->e(Format::number((float) $position->closeFee, 8)) . ' USDT' : '')
            . ($position->fundingFee !== null ? "\nFunding fee: " . $this->e(Format::number((float) $position->fundingFee, 8)) . ' USDT' : '')
            . ($position->positionPnlUsdt !== null ? "\nPosition P&L: " . $this->e(Format::number((float) $position->positionPnlUsdt, 8)) . ' USDT' : '')
            . "\n\n⏱ " . $this->e(Format::duration($closed - $opened)) . ' elapsed'
            . "\n\nResult: " . $result;
    }

    private function closeTitle(Position $position): string
    {
        if ($position->status === Position::CLOSED_BY_USER) {
            return '↳ 👤 CLOSED BY USER';
        }

        if ($position->status === Position::TP_HIT) {
            return '↳ 🎯 TAKE PROFIT HIT';
        }

        if ($position->status === Position::SL_HIT) {
            return '↳ 🛑 STOP LOSS HIT';
        }

        $exit = (float) ($position->closePrice ?? $position->currentPrice);
        $distSl = abs($exit - $position->stopLoss);
        $distTp = abs($exit - $position->takeProfit);

        if ($distTp < $distSl) {
            return '↳ 🎯 TAKE PROFIT HIT';
        }

        if ($distSl < $distTp) {
            return '↳ 🛑 STOP LOSS HIT';
        }

        return match ($position->result) {
            'WIN' => '↳ 🎯 TAKE PROFIT HIT',
            'LOSS' => '↳ 🛑 STOP LOSS HIT',
            default => '↳ 📤 POSITION CLOSED',
        };
    }

    private function strategyLabel(?string $slug): string
    {
        return match ($slug) {
            'martingale' => 'Martingale',
            default => $slug ? str_replace('_', ' ', ucwords($slug, '_')) : 'Unknown',
        };
    }

    private function signalModeLabel(Position $position): string
    {
        $slug = strtolower((string) ($position->strategySlug ?? ''));
        if (str_ends_with($slug, '_inverse')) {
            return 'INVERSE';
        }

        $key = strtoupper($position->experimentKey);
        if (str_contains($key, ':INVERSE') || str_ends_with($key, 'INVERSE')) {
            return 'INVERSE';
        }

        if ($key === 'LIVE' || str_contains($key, ':NORMAL') || str_ends_with($key, 'NORMAL')) {
            return 'NORMAL';
        }

        return $position->experimentKey !== '' ? $position->experimentKey : 'NORMAL';
    }

    private function profit(float $leveragedPercent, ?Position $position = null): float
    {
        return $this->sizeFor($position) * $leveragedPercent / 100;
    }

    private function sizeFor(?Position $position): float
    {
        if ($position !== null && $position->marginUsed !== null && $position->marginUsed > 0) {
            return (float) $position->marginUsed;
        }

        return $this->positionSize;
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
