<?php

declare(strict_types=1);

namespace TradingBot\Trading;

use TradingBot\Exchange\ToobitExchangeInfo;
use TradingBot\Exchange\ToobitFuturesExchange;
use TradingBot\Exchange\ToobitTradingStop;
use TradingBot\Risk\PositionSizer;
use TradingBot\Risk\TradePlan;
use TradingBot\Support\AppTime;
use TradingBot\Support\Config;
use TradingBot\Support\Logger;
use Throwable;

final class LiveExecutor
{
    public function __construct(
        private readonly Config $config,
        private readonly ExchangeInterface $exchange,
        private readonly Logger $logger,
        private readonly ?ToobitExchangeInfo $exchangeInfo = null,
        private readonly PositionSizer $sizer = new PositionSizer(),
    ) {
    }

    public function isLive(): bool
    {
        if (!$this->hasLiveExchange()) {
            return false;
        }

        // Hard gate: real orders only when TRADING_ENABLED=true AND TRADING_MODE=live.
        $tradingEnabled = (bool) $this->config->get('trading.trading_enabled', false);
        $mode = strtolower((string) $this->config->get(
            'trading.trading_mode',
            $this->config->get('trading.mode', 'paper')
        ));
        if ($mode !== 'live' || !$tradingEnabled) {
            return false;
        }

        return (bool) $this->config->get(
            'trading.live.enabled',
            $this->config->get(
                'trading.live_enabled',
                false
            )
        );
    }

    public function hasLiveExchange(): bool
    {
        return !$this->exchange instanceof UnsupportedExchange;
    }

    public function exchangeRulesFor(string $symbol): ?\TradingBot\Exchange\SymbolTradingRules
    {
        return $this->exchangeInfo?->tryRulesFor($symbol);
    }

    public function availableBalanceUsdt(): ?float
    {
        if (!$this->hasLiveExchange()) {
            return null;
        }

        try {
            return $this->exchange->getBalance()->available;
        } catch (Throwable $exception) {
            $this->logger->warning('Live balance lookup failed', [
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    public function shouldManageExchange(?Position $position = null): bool
    {
        // Hard gate: real orders only when TRADING_ENABLED=true AND TRADING_MODE=live AND live.enabled=true.
        if (!$this->isLive() || $position === null) {
            return false;
        }

        // Paper/sim books must never be reconciled against live exchange flatness.
        $experimentKey = strtolower(trim((string) ($position->experimentKey ?? '')));
        if (str_starts_with($experimentKey, 'sim:')) {
            return false;
        }

        return trim((string) ($position->exchangeOrderId ?? '')) !== '';
    }

    /**
     * @return array{quantity: float, margin: float, notional: float}
     */
    public function sizeForSymbol(string $symbol, TradePlan $plan): array
    {
        $margin = $plan->margin > 0
            ? $plan->margin
            : (float) $this->config->get('trading.position_size', 100.0);
        $leverage = max(1, $plan->leverage);
        $entry = $plan->entry > 0 ? $plan->entry : 0.0;
        $quantity = (float) ($plan->quantity ?? 0);
        if ($quantity <= 0 && $entry > 0) {
            $quantity = $this->sizer->quantityForSize($margin, $entry, $leverage);
        }

        $rules = $this->exchangeInfo?->tryRulesFor($symbol);
        if ($rules !== null && $entry > 0) {
            $sized = $this->sizer->ensureExchangeMinimum(
                $margin,
                $entry,
                $leverage,
                $rules->minQty,
                $rules->stepSize,
                $rules->minNotional,
                $rules->minAmount,
                $rules->contractMultiplier
            );
            if ($sized['margin'] > $margin + 1e-8) {
                $this->logger->info('Position size raised to meet Toobit minimums', [
                    'symbol' => strtoupper($symbol),
                    'configured_margin' => $margin,
                    'effective_margin' => $sized['margin'],
                    'quantity' => $sized['quantity'],
                    'notional' => $sized['notional'],
                    'min_qty' => $rules->minQty,
                    'step_size' => $rules->stepSize,
                    'min_notional' => $rules->minimumNotionalUsdt(),
                    'contract_multiplier' => $rules->contractMultiplier,
                ]);
            }

            return $sized;
        }

        $notional = $quantity > 0 && $entry > 0 ? $quantity * $entry : ($margin * $leverage);

        return [
            'quantity' => $quantity,
            'margin' => $margin,
            'notional' => $notional,
        ];
    }

    public function open(string $symbol, string $side, TradePlan $plan, bool $forceLive = false): ?Order
    {
        // Absolute safety: never hit Toobit order endpoints without full live gates.
        if (!$this->isLive()) {
            return null;
        }

        $sized = $this->sizeForSymbol($symbol, $plan);
        $notional = max(1.0, ceil($sized['notional'] - 1e-9));
        $leverage = max(1, $plan->leverage);
        $margin = $notional / $leverage;
        $quantity = $plan->entry > 0 ? $notional / $plan->entry : $sized['quantity'];

        $order = $this->exchange->createOrder(new OrderRequest(
            symbol: $symbol,
            side: $side,
            type: 'MARKET',
            quantity: 0.0,
            leverage: $plan->leverage,
            metadata: [
                'action' => 'OPEN',
                'size_by' => 'value_quantity',
                'value_quantity' => $notional,
                'take_profit' => $plan->takeProfit,
                'stop_loss' => $plan->stopLoss,
                'client_order_id' => 'open' . bin2hex(random_bytes(10)),
                'set_leverage' => true,
                'set_margin_type' => true,
                'margin_type' => 'ISOLATED',
                'position_size' => $margin,
            ]
        ));

        $qty = (float) ($order->filledQuantity ?? $order->quantity);
        $entry = (float) ($order->price ?? $plan->entry);
        if ($qty <= 0 && $this->exchange instanceof ToobitFuturesExchange) {
            try {
                $position = $this->exchange->getPosition($symbol, $side);
                if ($position->quantity > 0) {
                    $qty = $position->quantity;
                    if ($position->entryPrice > 0) {
                        $entry = $position->entryPrice;
                    }
                    $order = new Order(
                        $order->id,
                        $order->symbol,
                        $order->side,
                        $order->type,
                        $order->status,
                        $qty,
                        $entry > 0 ? $entry : $order->price,
                        $qty,
                        array_merge($order->metadata, [
                            'exchange_position' => $position->metadata,
                            'margin_type' => 'ISOLATED',
                        ])
                    );
                }
            } catch (Throwable $exception) {
                $this->logger->exception('Failed to resolve live open quantity from position', $exception, [
                    'symbol' => $symbol,
                ]);
            }
        }

        $entry = $order->price !== null && $order->price > 0 ? (float) $order->price : $plan->entry;
        $effectiveQty = $this->coinQuantity($qty, $quantity, $entry, $notional, $symbol);
        $effectiveNotional = $notional;
        if ($effectiveQty > 0 && $entry > 0) {
            $fillNotional = $effectiveQty * $entry;
            if ($fillNotional > 0 && $notional > 0 && $fillNotional / $notional < 2.5 && $notional / $fillNotional < 2.5) {
                $effectiveNotional = $fillNotional;
            }
        }
        $effectiveMargin = $effectiveNotional / $leverage;
        $costs = ToobitFuturesCostModel::standard();
        $openFee = $entry > 0.0 && $effectiveQty > 0.0
            ? $costs->openFeeUsdt($entry * $effectiveQty)
            : $costs->openFeeUsdt($effectiveNotional);
        $breakEvenPrice = $entry > 0.0
            ? $costs->breakEvenPrice($side, $entry, $effectiveQty, $openFee)
            : 0.0;

        $effectiveTp = $plan->takeProfit;
        if ($effectiveTp > 0.0 && $breakEvenPrice > 0.0) {
            $tickSize = $this->priceTickSize($symbol);
            $minStep = $tickSize ?? ($breakEvenPrice >= 1000.0
                ? 0.1
                : ($breakEvenPrice >= 100.0 ? 0.01 : ($breakEvenPrice >= 1.0 ? 0.0001 : 0.000001)));
            $buffer = max($minStep, $breakEvenPrice * 0.001);
            $normalizedSide = strtoupper(trim($side));
            if ($normalizedSide === 'LONG' && $effectiveTp <= $breakEvenPrice) {
                $effectiveTp = $tickSize !== null
                    ? ToobitTradingStop::roundPrice($breakEvenPrice + $buffer, $tickSize)
                    : ($breakEvenPrice + $buffer);
                if ($effectiveTp <= $breakEvenPrice) {
                    $effectiveTp = $breakEvenPrice + $minStep;
                }
            } elseif ($normalizedSide === 'SHORT' && $effectiveTp >= $breakEvenPrice) {
                $effectiveTp = $tickSize !== null
                    ? ToobitTradingStop::roundPrice(max($breakEvenPrice * 0.5, $breakEvenPrice - $buffer), $tickSize)
                    : max($breakEvenPrice * 0.5, $breakEvenPrice - $buffer);
                if ($effectiveTp >= $breakEvenPrice || $effectiveTp <= 0.0) {
                    $effectiveTp = max($breakEvenPrice * 0.5, $breakEvenPrice - $minStep);
                }
            }
        }

        if ($this->exchange instanceof ToobitFuturesExchange && ($effectiveTp > 0.0 || $plan->stopLoss > 0.0)) {
            try {
                $stopQty = (float) ($order->filledQuantity ?? $order->quantity);
                $stopQty = $this->normalizeTradingStopQuantity($symbol, $stopQty, $entry, $effectiveNotional);
                $tickSize = $this->priceTickSize($symbol);
                $this->exchange->setTradingStop(
                    $symbol,
                    $side,
                    $effectiveTp,
                    $plan->stopLoss,
                    $stopQty > 0 ? $stopQty : null,
                    $entry > 0.0 ? $entry : null,
                    $tickSize
                );
            } catch (Throwable $exception) {
                $this->logger->exception('Toobit trading-stop failed after open', $exception, [
                    'symbol' => $symbol,
                    'side' => $side,
                ]);
            }
        }

        return new Order(
            $order->id,
            $order->symbol,
            $order->side,
            $order->type,
            $order->status,
            $order->quantity,
            $order->price,
            $order->filledQuantity,
            array_merge($order->metadata, [
                'position_size' => $effectiveMargin,
                'sized_quantity' => $effectiveQty,
                'sized_notional' => $effectiveNotional,
                'open_fee' => $openFee,
                'fee' => $openFee,
                'break_even_price' => $breakEvenPrice,
                'effective_take_profit' => $effectiveTp,
            ])
        );
    }

    public function close(Position $position): ?Order
    {
        if (!$this->shouldManageExchange($position)) {
            return null;
        }

        $quantity = (float) ($position->quantity ?? 0);
        $resolvedFromExchange = false;
        if ($this->exchange instanceof ToobitFuturesExchange) {
            try {
                $exchangePosition = $this->exchange->getPosition($position->symbol, $position->side);
                if ($exchangePosition->quantity <= 0.0 && $exchangePosition->side === 'FLAT') {
                    return null;
                }
                if ($exchangePosition->quantity > 0) {
                    $quantity = $exchangePosition->quantity;
                    $resolvedFromExchange = true;
                }
            } catch (Throwable) {
            }
        }

        if (!$resolvedFromExchange && $quantity > 0 && $position->entryPrice > 0) {
            $mult = $this->exchangeInfo?->tryRulesFor($position->symbol)?->contractMultiplier ?? 0.0;
            $expectedNotional = $this->marginFor($position) * max(1, $position->leverage);
            if ($mult > 0.0 && $expectedNotional > 0.0 && $this->notionalMatches($quantity * $position->entryPrice, $expectedNotional)) {
                $rules = $this->exchangeInfo?->tryRulesFor($position->symbol);
                if ($rules !== null && $mult < 1.0 && $rules->stepSize >= 1.0 - 1e-12) {
                    $quantity = $quantity / $mult;
                }
            }
        }

        $metadata = [
            'action' => 'CLOSE',
            'client_order_id' => 'close' . bin2hex(random_bytes(10)),
            'set_leverage' => false,
            'set_margin_type' => false,
            'margin_type' => 'ISOLATED',
        ];

        if ($quantity <= 0) {
            $metadata['value_quantity'] = $this->marginFor($position) * max(1, $position->leverage);
        }

        try {
            return $this->exchange->createOrder(new OrderRequest(
                symbol: $position->symbol,
                side: $position->side,
                type: 'MARKET',
                quantity: max($quantity, 0.0),
                leverage: $position->leverage,
                metadata: $metadata
            ));
        } catch (Throwable $exception) {
            $this->logger->exception('Live close order failed (may already be closed by exchange TP/SL)', $exception, [
                'position_id' => $position->id,
                'symbol' => $position->symbol,
            ]);

            return null;
        }
    }

    public function settle(Position $position, ?float $fallbackExit = null): ?TradeSettlement
    {
        if (!$this->shouldManageExchange($position) || !$this->exchange instanceof ToobitFuturesExchange) {
            return null;
        }

        $openedAt = AppTime::toUnix($position->openedAt);
        $margin = $this->marginFor($position);

        try {
            $settlement = $this->exchange->settleClosedPosition(
                $position->symbol,
                $position->side,
                $openedAt,
                $fallbackExit,
                $position->quantity,
                $margin,
                $position->leverage,
                $position->entryPrice
            );
        } catch (Throwable $exception) {
            $this->logger->exception('Live settlement lookup failed', $exception, [
                'position_id' => $position->id,
                'symbol' => $position->symbol,
            ]);

            return null;
        }

        return $settlement;
    }

    public function updateTradingStop(Position $position, ?float $markPrice = null, bool $includeStopLoss = true): bool
    {
        if (!$this->shouldManageExchange($position) || !$this->exchange instanceof ToobitFuturesExchange) {
            return false;
        }

        $tickSize = $this->priceTickSize($position->symbol);
        $stopLoss = $includeStopLoss
            ? ToobitTradingStop::roundPrice((float) $position->stopLoss, $tickSize)
            : 0.0;
        $takeProfit = ToobitTradingStop::roundPrice((float) $position->takeProfit, $tickSize);

        if ($markPrice !== null && $markPrice > 0.0
            && !ToobitTradingStop::isValid($position->side, $stopLoss, $takeProfit, $markPrice)
        ) {
            $this->logger->info('Toobit trading-stop skipped, stop prices invalid for current mark', [
                'position_id' => $position->id,
                'symbol' => $position->symbol,
                'side' => $position->side,
                'stop_loss' => $stopLoss,
                'take_profit' => $takeProfit,
                'mark' => $markPrice,
            ]);

            return false;
        }

        try {
            $stopQty = $position->quantity !== null && $position->quantity > 0 ? (float) $position->quantity : null;
            if ($stopQty !== null && $stopQty > 0.0) {
                $expectedNotional = $this->marginFor($position) * max(1, $position->leverage);
                $stopQty = $this->normalizeTradingStopQuantity(
                    $position->symbol,
                    $stopQty,
                    (float) $position->entryPrice,
                    $expectedNotional
                );
            }

            return $this->exchange->setTradingStop(
                $position->symbol,
                $position->side,
                $takeProfit,
                $stopLoss,
                $stopQty,
                $markPrice,
                $tickSize
            );
        } catch (Throwable $exception) {
            $this->logger->exception('Toobit trading-stop update failed', $exception, [
                'position_id' => $position->id,
                'symbol' => $position->symbol,
                'stop_loss' => $stopLoss,
                'mark' => $markPrice,
            ]);

            return false;
        }
    }

    /**
     * Place an incremental market add-on order (e.g. Martingale safety order) without resetting leverage/margin mode.
     */
    public function addToPosition(
        string $symbol,
        string $side,
        float $margin,
        int $leverage,
        float $priceHint
    ): ?Order {
        if (!$this->isLive()) {
            return null;
        }

        $plan = new TradePlan($side, $priceHint, 0.0, 0.0, 1.0, max(1, $leverage), 0.0, 0.0, null, $margin);
        $sized = $this->sizeForSymbol($symbol, $plan);
        $notional = max(1.0, ceil($sized['notional'] - 1e-9));
        $lev = max(1, $leverage);
        $effectiveQtyHint = $priceHint > 0.0 ? ($notional / $priceHint) : $sized['quantity'];

        $order = $this->exchange->createOrder(new OrderRequest(
            symbol: $symbol,
            side: $side,
            type: 'MARKET',
            quantity: 0.0,
            leverage: $lev,
            metadata: [
                'action' => 'OPEN',
                'size_by' => 'value_quantity',
                'value_quantity' => $notional,
                'client_order_id' => 'mtg' . bin2hex(random_bytes(10)),
                'set_leverage' => false,
                'set_margin_type' => false,
                'margin_type' => 'ISOLATED',
                'position_size' => $notional / $lev,
            ]
        ));

        $qty = (float) ($order->filledQuantity ?? $order->quantity);
        $fillPrice = ($order->price !== null && $order->price > 0.0) ? (float) $order->price : $priceHint;
        $effectiveQty = $this->coinQuantity($qty, $effectiveQtyHint, $fillPrice, $notional, $symbol);
        $effectiveNotional = ($effectiveQty > 0.0 && $fillPrice > 0.0) ? ($effectiveQty * $fillPrice) : $notional;
        $effectiveMargin = $effectiveNotional / $lev;

        return new Order(
            $order->id,
            $order->symbol,
            $order->side,
            $order->type,
            $order->status,
            $order->quantity,
            $fillPrice,
            $order->filledQuantity,
            array_merge($order->metadata, [
                'position_size' => $effectiveMargin,
                'sized_quantity' => $effectiveQty,
                'sized_notional' => $effectiveNotional,
            ])
        );
    }

    private function priceTickSize(string $symbol): ?float
    {
        $tick = $this->exchangeInfo?->tryRulesFor($symbol)?->tickSize ?? 0.0;

        return $tick > 0.0 ? $tick : null;
    }

    public function exchangePosition(string $symbol, ?string $side = null, ?Position $dbPosition = null): ?ExchangePosition
    {
        if (!$this->hasLiveExchange()) {
            return null;
        }

        try {
            $pos = $this->exchange instanceof ToobitFuturesExchange
                ? $this->exchange->getPosition($symbol, $side)
                : $this->exchange->getPosition($symbol);

            return $this->normalizeExchangePosition($pos, $dbPosition);
        } catch (Throwable $exception) {
            $this->logger->exception('Live position sync failed', $exception, ['symbol' => $symbol]);

            return null;
        }
    }

    /**
     * @return list<ExchangePosition>|null null when exchange lookup is unavailable or errors
     */
    public function allExchangePositions(): ?array
    {
        if (!$this->hasLiveExchange() || !$this->exchange instanceof ToobitFuturesExchange) {
            return null;
        }

        try {
            $rows = $this->exchange->getOpenPositions();
            $out = [];
            foreach ($rows as $row) {
                $out[] = $this->normalizeExchangePosition($row);
            }

            return $out;
        } catch (Throwable $exception) {
            $this->logger->exception('Live open positions list sync failed', $exception);

            return null;
        }
    }

    public function normalizeExchangePosition(ExchangePosition $exchangePosition, ?Position $dbPosition = null): ExchangePosition
    {
        if ($exchangePosition->quantity <= 0.0) {
            return $exchangePosition;
        }

        $rawQty = $exchangePosition->quantity;
        $entry = $exchangePosition->entryPrice > 0.0
            ? $exchangePosition->entryPrice
            : ($dbPosition?->entryPrice ?? 0.0);
        $leverage = max(1, $exchangePosition->leverage);
        $meta = $exchangePosition->metadata;
        $rawMargin = isset($meta['margin']) && is_numeric($meta['margin']) ? (float) $meta['margin'] : 0.0;
        $rawValue = isset($meta['position_value']) && is_numeric($meta['position_value']) ? (float) $meta['position_value'] : 0.0;

        $expectedNotional = 0.0;
        if ($rawValue > 0.0) {
            $expectedNotional = $rawValue;
        } elseif ($rawMargin > 0.0) {
            $expectedNotional = $rawMargin * $leverage;
        } elseif ($dbPosition !== null) {
            $dbMargin = $dbPosition->isolatedMarginUsdt((float) $this->config->get('trading.position_size', 100.0));
            $expectedNotional = $dbMargin * max(1, $dbPosition->leverage);
        }

        $coinQty = $rawQty;
        $rules = $this->exchangeInfo?->tryRulesFor($exchangePosition->symbol);
        $mult = $rules?->contractMultiplier ?? 0.0;

        if ($entry > 0.0 && $mult > 0.0) {
            if ($expectedNotional > 0.0) {
                if ($this->notionalMatches($rawQty * $entry, $expectedNotional)) {
                    $coinQty = $rawQty;
                } elseif ($this->notionalMatches($rawQty * $mult * $entry, $expectedNotional)) {
                    $coinQty = $rawQty * $mult;
                }
            } elseif ($rules !== null && $mult < 1.0 && $rules->stepSize >= 1.0 - 1e-12) {
                // No notional hint (e.g. external position without margin field): contract-sized pairs use mult < 1 with integer steps.
                $coinQty = $rawQty * $mult;
            }
        }

        $computedMargin = $rawMargin > 0.0
            ? $rawMargin
            : ($entry > 0.0 && $coinQty > 0.0 ? ($coinQty * $entry) / $leverage : null);

        $meta['raw_quantity'] = $rawQty;
        if ($computedMargin !== null && $computedMargin > 0.0) {
            $meta['margin'] = $computedMargin;
        }

        return new ExchangePosition(
            $exchangePosition->symbol,
            $exchangePosition->side,
            $coinQty,
            $exchangePosition->entryPrice,
            $leverage,
            $exchangePosition->unrealizedPnl,
            $meta
        );
    }

    /**
     * Convert a stored coin quantity into a Toobit trading-stop contract size and round to filters.
     */
    public function normalizeTradingStopQuantity(string $symbol, float $qty, float $entry, float $expectedNotional): float
    {
        if ($qty <= 0.0) {
            return $qty;
        }

        $rules = $this->exchangeInfo?->tryRulesFor($symbol);
        $mult = $rules?->contractMultiplier ?? 0.0;
        $contractQty = $qty;

        if ($rules !== null && $mult > 0.0) {
            $coinNotional = $entry > 0.0 ? $qty * $entry : 0.0;
            $contractNotional = $entry > 0.0 ? $qty * $mult * $entry : 0.0;
            $looksLikeCoins = $expectedNotional > 0.0 && $this->notionalMatches($coinNotional, $expectedNotional);
            $looksLikeContracts = $expectedNotional > 0.0 && $this->notionalMatches($contractNotional, $expectedNotional);

            if ($looksLikeCoins && $mult < 1.0 && $rules->stepSize >= 1.0 - 1e-12) {
                $contractQty = $qty / $mult;
            } elseif (!$looksLikeContracts && $mult < 1.0 && $rules->stepSize >= 1.0 - 1e-12 && $qty < $rules->stepSize) {
                $contractQty = $qty / $mult;
            }
        }

        if ($rules !== null && $rules->stepSize > 0.0) {
            $steps = floor(($contractQty / $rules->stepSize) + 1e-12);
            $contractQty = $steps * $rules->stepSize;
            if ($contractQty <= 0.0 && $rules->minQty > 0.0) {
                $contractQty = $rules->minQty;
            } elseif ($rules->minQty > 0.0 && $contractQty + 1e-12 < $rules->minQty) {
                $contractQty = $rules->minQty;
            }
        }

        if ($rules !== null && $rules->maxQty > 0.0 && $contractQty > $rules->maxQty) {
            $contractQty = $rules->maxQty;
        }

        return $contractQty;
    }

    private function coinQuantity(float $fillQty, float $plannedQty, float $entry, float $notional, string $symbol): float
    {
        if ($entry <= 0.0) {
            return $plannedQty;
        }

        $fromNotional = $notional > 0.0 ? $notional / $entry : $plannedQty;
        if ($fillQty <= 0.0) {
            return $fromNotional;
        }

        if ($this->notionalMatches($fillQty * $entry, $notional)) {
            return $fillQty;
        }

        $mult = $this->exchangeInfo?->tryRulesFor($symbol)?->contractMultiplier ?? 0.0;
        if ($mult > 0.0 && $this->notionalMatches($fillQty * $mult * $entry, $notional)) {
            return $fillQty * $mult;
        }

        return $fromNotional;
    }

    private function notionalMatches(float $actual, float $sent): bool
    {
        if ($actual <= 0.0 || $sent <= 0.0) {
            return false;
        }

        $ratio = $actual / $sent;

        return $ratio > 0.5 && $ratio < 2.5;
    }

    private function marginFor(Position $position): float
    {
        return $position->isolatedMarginUsdt((float) $this->config->get('trading.position_size', 100.0));
    }

    private function normalizeSettledQuantity(string $symbol, float $qty, float $entry, float $expectedNotional): float
    {
        if ($qty <= 0.0 || $entry <= 0.0) {
            return $expectedNotional > 0.0 && $entry > 0.0 ? $expectedNotional / $entry : $qty;
        }

        if ($this->notionalMatches($qty * $entry, $expectedNotional)) {
            return $qty;
        }

        $mult = $this->exchangeInfo?->tryRulesFor($symbol)?->contractMultiplier ?? 0.0;
        if ($mult > 0.0 && $this->notionalMatches($qty * $mult * $entry, $expectedNotional)) {
            return $qty * $mult;
        }

        if ($expectedNotional > 0.0 && $qty * $entry > $expectedNotional * 2.5) {
            return $expectedNotional / $entry;
        }

        return $qty;
    }
}
