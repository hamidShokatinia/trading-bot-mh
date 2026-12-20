<?php

declare(strict_types=1);

namespace TradingBot\Trading\Execution;

use TradingBot\Support\AppTime;
use TradingBot\Trading\Order;
use TradingBot\Trading\Paper\PaperFillSimulator;
use TradingBot\Trading\TradingModeResolver;

/**
 * Paper executor: simulates fills only. Never receives an exchange client.
 */
final class PaperOrderExecutor implements OrderExecutorInterface
{
    public function __construct(
        private readonly PaperFillSimulator $simulator,
        private readonly TradingModeResolver $modeResolver,
        private readonly ?float $markPriceOverride = null,
        private readonly ?float $bookQtyOverride = null,
    ) {
    }

    public function submit(Order $order): Order
    {
        if (!$this->modeResolver->canExecutePaper()) {
            return $order->with([
                'status' => Order::STATUS_REJECTED,
                'rejectReason' => 'paper_execution_not_allowed',
                'updatedAt' => AppTime::now(),
            ]);
        }

        $mark = $this->markPriceOverride
            ?? (float) ($order->metadata['mark_price'] ?? $order->requestedPrice ?? $order->price ?? 0.0);

        if ($mark <= 0.0) {
            return $order->with([
                'status' => Order::STATUS_REJECTED,
                'rejectReason' => 'missing_mark_price',
                'updatedAt' => AppTime::now(),
            ]);
        }

        $result = $this->simulator->simulate($order, $mark, $this->bookQtyOverride);
        if ($result === null) {
            // Resting limit — leave as NEW
            return $order->with([
                'status' => Order::STATUS_NEW,
                'requestedPrice' => $order->requestedPrice ?? $order->price,
                'updatedAt' => AppTime::now(),
                'metadata' => array_merge($order->metadata, [
                    'resting' => true,
                    'mark_price' => $mark,
                ]),
            ]);
        }

        $filled = $result['order'];
        $fill = $result['fills'][0] ?? null;
        if ($fill !== null) {
            $filled = $filled->with([
                'metadata' => array_merge($filled->metadata, [
                    'fills' => [$fill],
                    'paper_simulated' => true,
                ]),
            ]);
        }

        return $filled;
    }

    public function cancel(Order $order): Order
    {
        return $order->with([
            'status' => Order::STATUS_CANCELLED,
            'updatedAt' => AppTime::now(),
        ]);
    }

    public function amend(Order $order): Order
    {
        return $order;
    }

    public function name(): string
    {
        return 'paper';
    }

    /**
     * Re-evaluate a resting limit against a new mark (partial fill support).
     */
    public function tryFillResting(Order $order, float $markPrice, ?float $bookQty = null): Order
    {
        if (!$order->isOpen()) {
            return $order;
        }

        $result = $this->simulator->simulate($order, $markPrice, $bookQty);
        if ($result === null) {
            return $order;
        }

        $filled = $result['order'];
        $fill = $result['fills'][0] ?? null;
        if ($fill !== null) {
            $filled = $filled->with([
                'metadata' => array_merge($filled->metadata, [
                    'fills' => [$fill],
                    'paper_simulated' => true,
                ]),
            ]);
        }

        return $filled;
    }
}
