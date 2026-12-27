<?php

declare(strict_types=1);

namespace TradingBot\Notifications;

use TradingBot\Support\Format;
use TradingBot\Support\AppTime;
use TradingBot\Trading\PnLCalculator;
use TradingBot\Trading\Position;
use TradingBot\Notifications\TelegramEventLayout;

final class SignalFormatter
{
    public function __construct(
        private readonly float $positionSize = 100.0,
        private readonly ?PnLCalculator $pnl = null,
    ) {
    }

    public function opened(Position $position): string
    {
        $reasons = [];
        foreach ($position->reasons as $reason) {
            $reasons[] = (string) $reason;
        }

        return TelegramEventLayout::render([
            'book' => $position->isExchangeLive() ? 'LIVE' : 'PAPER',
            'event' => 'POSITION OPENED',
            'symbol' => $position->symbol,
            'side' => $position->side,
            'leverage' => $position->leverage,
            'position_id' => $position->id,
            'strategy' => $this->strategyLabel($position->strategySlug),
            'entry' => $position->entryPrice,
            'take_profit' => $position->takeProfit,
            'stop_loss' => $position->stopLoss,
            'quantity' => (float) ($position->quantity ?? 0.0),
            'margin' => $this->sizeFor($position),
            'note' => 'Mode: ' . $this->signalModeLabel($position)
                . ' · TF ' . $position->timeframe
                . ' · RR 1:' . Format::number($position->riskReward, 2)
                . ' · Conf ' . $position->confidence . '%'
                . ($position->aiReviewed ? ' · AI: ' . (string) ($position->aiDecision ?? 'APPROVE') : '')
                . ($reasons !== [] ? "\n" . implode(' · ', $reasons) : ''),
        ]);
    }

    public function update(Position $position, float $priceChange, float $leveraged, int $elapsedSeconds): string
    {
        $profit = $this->profit($leveraged, $position);

        return TelegramEventLayout::render([
            'book' => $position->isExchangeLive() ? 'LIVE' : 'PAPER',
            'event' => 'POSITION UPDATE',
            'symbol' => $position->symbol,
            'side' => $position->side,
            'leverage' => $position->leverage,
            'position_id' => $position->id,
            'strategy' => $this->strategyLabel($position->strategySlug),
            'entry' => $position->entryPrice,
            'exit' => $position->currentPrice,
            'take_profit' => $position->takeProfit,
            'stop_loss' => $position->stopLoss,
            'margin' => $this->sizeFor($position),
            'pnl_percent' => $leveraged,
            'pnl_usdt' => $profit,
            'note' => Format::duration($elapsedSeconds) . ' elapsed',
        ]);
    }

    public function close(Position $position, ?string $titleOverride = null): string
    {
        $title = $titleOverride ?? $this->closeTitle($position);
        $result = match ($position->result) {
            'WIN' => 'WIN',
            'BREAKEVEN' => 'BREAKEVEN',
            default => 'LOSS',
        };
        $opened = AppTime::toUnix($position->openedAt);
        $closed = AppTime::toUnix($position->closedAt ?? AppTime::now());
        $profit = $this->profit((float) $position->leveragedPnlPercent, $position);
        $fees = abs((float) ($position->openFee ?? 0.0))
            + abs((float) ($position->closeFee ?? 0.0))
            + abs((float) ($position->fundingFee ?? 0.0));

        return TelegramEventLayout::render([
            'book' => $position->isExchangeLive() ? 'LIVE' : 'PAPER',
            'event' => trim(str_replace('↳ ', '', $title)),
            'symbol' => $position->symbol,
            'side' => $position->side,
            'leverage' => $position->leverage,
            'position_id' => $position->id,
            'strategy' => $this->strategyLabel($position->strategySlug),
            'entry' => $position->entryPrice,
            'exit' => (float) ($position->closePrice ?? $position->currentPrice),
            'take_profit' => $position->takeProfit,
            'stop_loss' => $position->stopLoss,
            'quantity' => (float) ($position->quantity ?? 0.0),
            'margin' => $this->sizeFor($position),
            'fees' => $fees > 0.0 ? $fees : null,
            'pnl_percent' => (float) $position->leveragedPnlPercent,
            'pnl_usdt' => $position->realizedPnlUsdt ?? $position->positionPnlUsdt ?? $profit,
            'result' => $result,
            'note' => Format::duration($closed - $opened) . ' elapsed',
        ]);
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
            'ny_session' => 'NY Session',
            'telegram_signal' => 'Telegram Signal',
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
