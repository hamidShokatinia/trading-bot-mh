<?php

declare(strict_types=1);

namespace TradingBot\Trading\Execution;

use TradingBot\Trading\TradingModeResolver;

final class OrderExecutorFactory
{
    public function __construct(
        private readonly TradingModeResolver $modeResolver,
        private readonly PaperOrderExecutor $paper,
        private readonly LiveOrderExecutor $live,
        private readonly NullOrderExecutor $nullExecutor,
    ) {
    }

    public function make(): OrderExecutorInterface
    {
        if ($this->modeResolver->isDisabled()) {
            return $this->nullExecutor;
        }

        if ($this->modeResolver->canExecuteLiveOrders()) {
            return $this->live;
        }

        if ($this->modeResolver->canExecutePaper()) {
            return $this->paper;
        }

        return $this->nullExecutor;
    }

    /**
     * Resolve executor for an explicit book/order mode without risking live execution from paper orders.
     */
    public function forMode(string $mode): OrderExecutorInterface
    {
        if ($this->modeResolver->isDisabled()) {
            return $this->nullExecutor;
        }

        return match (strtolower(trim($mode))) {
            'paper', 'sim' => $this->modeResolver->canExecutePaper()
                ? $this->paper
                : $this->nullExecutor,
            'live' => $this->modeResolver->canExecuteLiveOrders()
                ? $this->live
                : $this->nullExecutor,
            default => $this->make(),
        };
    }
}
