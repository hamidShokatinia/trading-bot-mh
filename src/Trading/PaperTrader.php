<?php

declare(strict_types=1);

namespace TradingBot\Trading;

use TradingBot\Repository\PositionRepositoryInterface;
use TradingBot\Support\AppTime;

final class PaperTrader
{
    public function __construct(private readonly PositionRepositoryInterface $positions)
    {
    }

    public function open(array $data): Position
    {
        return $this->positions->create([
            'symbol' => strtoupper((string) $data['symbol']),
            'side' => $data['side'],
            'timeframe' => $data['timeframe'],
            'strategy_id' => $data['strategy_id'],
            'confidence' => $data['confidence'],
            'risk_reward' => $data['risk_reward'],
            'leverage' => $data['leverage'],
            'reasons' => $data['reasons'] ?? [],
            'telegram_message_id' => $data['telegram_message_id'] ?? null,
            'candle_open_time' => $data['candle_open_time'],
            'entry_price' => $data['entry_price'],
            'stop_loss' => $data['stop_loss'],
            'take_profit' => $data['take_profit'],
            'current_price' => $data['current_price'] ?? $data['entry_price'],
            'status' => Position::OPEN,
            'created_at' => $data['created_at'] ?? $data['opened_at'] ?? AppTime::now(),
            'strategy_slug' => $data['strategy_slug'] ?? null,
            'quantity' => $data['quantity'] ?? null,
            'open_fee' => $data['open_fee'] ?? null,
            'exchange_order_id' => $data['exchange_order_id'] ?? null,
            'exchange_symbol' => $data['exchange_symbol'] ?? null,
            'margin_mode' => $data['margin_mode'] ?? null,
            'experiment_key' => $data['experiment_key'] ?? 'live',
            'position_size' => $data['position_size'] ?? $data['margin_used'] ?? null,
            'ai_reviewed' => $data['ai_reviewed'] ?? false,
            'ai_decision' => $data['ai_decision'] ?? null,
            'ai_adjusted' => $data['ai_adjusted'] ?? false,
            'ai_labels' => $data['ai_labels'] ?? [],
            'ai_rationale' => $data['ai_rationale'] ?? null,
            'ai_review_id' => $data['ai_review_id'] ?? null,
        ]);
    }
}
