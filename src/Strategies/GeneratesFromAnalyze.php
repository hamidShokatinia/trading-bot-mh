<?php

declare(strict_types=1);

namespace TradingBot\Strategies;

use TradingBot\Signals\TradeSignal;

/**
 * Shared default: convert legacy StrategyResult into TradeSignal list.
 */
trait GeneratesFromAnalyze
{
    public function version(): string
    {
        return '2.0.0';
    }


    public function generate(MarketContext $ctx): array
    {
        $result = $this->analyze($ctx->symbol, $ctx->timeframe, $ctx->candles);
        if (!$result->isTrade()) {
            return [];
        }

        $mark = $result->entry ?? $ctx->markPrice() ?? 0.0;
        $quantity = (float) ($result->metadata['quantity'] ?? 0.0);
        if ($quantity <= 0.0 && $mark > 0.0) {
            $notional = (float) ($result->metadata['notional'] ?? $result->metadata['position_size'] ?? 0.0);
            if ($notional > 0.0) {
                $quantity = $notional / $mark;
            }
        }

        if ($quantity <= 0.0) {
            // Placeholder qty; OrderManager/RiskManager will size from TradePlan when needed.
            $quantity = 1.0;
        }

        $candleOpen = null;
        if ($ctx->candles !== []) {
            $last = $ctx->candles[array_key_last($ctx->candles)];
            if (is_object($last) && isset($last->openTime)) {
                $candleOpen = (int) $last->openTime;
            }
        }

        return [
            new TradeSignal(
                strategy: $this->slug(),
                symbol: $ctx->symbol,
                side: $result->direction,
                type: TradeSignal::TYPE_MARKET,
                quantity: $quantity,
                price: $mark > 0 ? $mark : null,
                stopLoss: $result->stopLoss,
                takeProfit: $result->takeProfit,
                leverage: (int) ($result->metadata['leverage'] ?? 1),
                confidence: $result->confidence,
                reasons: $result->reasons,
                metadata: array_merge($result->metadata, [
                    'risk_reward' => $result->riskReward,
                    'from_analyze' => true,
                ]),
                timeframe: $ctx->timeframe,
                candleOpenTime: $candleOpen,
            ),
        ];
    }
}
