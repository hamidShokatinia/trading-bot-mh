<?php

declare(strict_types=1);

namespace TradingBot\Trading;

/**
 * Shared order object used by paper and live executors.
 */
final class Order
{
    public const STATUS_NEW = 'NEW';
    public const STATUS_PARTIAL = 'PARTIAL';
    public const STATUS_FILLED = 'FILLED';
    public const STATUS_CANCELLED = 'CANCELLED';
    public const STATUS_REJECTED = 'REJECTED';

    public const TYPE_MARKET = 'MARKET';
    public const TYPE_LIMIT = 'LIMIT';
    public const TYPE_STOP = 'STOP';
    public const TYPE_STOP_LIMIT = 'STOP_LIMIT';

    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public readonly string $id,
        public readonly string $symbol,
        public readonly string $side,
        public readonly string $type,
        public readonly string $status,
        public readonly float $quantity,
        public readonly ?float $price = null,
        public readonly ?float $filledQuantity = null,
        public readonly array $metadata = [],
        public readonly ?float $requestedPrice = null,
        public readonly ?float $fillPrice = null,
        public readonly ?float $stopPrice = null,
        public readonly ?float $stopLoss = null,
        public readonly ?float $takeProfit = null,
        public readonly int $leverage = 1,
        public readonly ?string $strategy = null,
        public readonly ?string $rejectReason = null,
        public readonly ?string $createdAt = null,
        public readonly ?string $updatedAt = null,
        public readonly string $mode = 'paper',
    ) {
    }

    public function remainingQuantity(): float
    {
        return max(0.0, $this->quantity - (float) ($this->filledQuantity ?? 0.0));
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::STATUS_NEW, self::STATUS_PARTIAL], true);
    }

    public function with(array $overrides): self
    {
        return new self(
            id: array_key_exists('id', $overrides) ? (string) $overrides['id'] : $this->id,
            symbol: array_key_exists('symbol', $overrides) ? (string) $overrides['symbol'] : $this->symbol,
            side: array_key_exists('side', $overrides) ? (string) $overrides['side'] : $this->side,
            type: array_key_exists('type', $overrides) ? (string) $overrides['type'] : $this->type,
            status: array_key_exists('status', $overrides) ? (string) $overrides['status'] : $this->status,
            quantity: array_key_exists('quantity', $overrides) ? (float) $overrides['quantity'] : $this->quantity,
            price: array_key_exists('price', $overrides) ? $overrides['price'] : $this->price,
            filledQuantity: array_key_exists('filledQuantity', $overrides) ? $overrides['filledQuantity'] : $this->filledQuantity,
            metadata: array_key_exists('metadata', $overrides) ? (array) $overrides['metadata'] : $this->metadata,
            requestedPrice: array_key_exists('requestedPrice', $overrides) ? $overrides['requestedPrice'] : $this->requestedPrice,
            fillPrice: array_key_exists('fillPrice', $overrides) ? $overrides['fillPrice'] : $this->fillPrice,
            stopPrice: array_key_exists('stopPrice', $overrides) ? $overrides['stopPrice'] : $this->stopPrice,
            stopLoss: array_key_exists('stopLoss', $overrides) ? $overrides['stopLoss'] : $this->stopLoss,
            takeProfit: array_key_exists('takeProfit', $overrides) ? $overrides['takeProfit'] : $this->takeProfit,
            leverage: array_key_exists('leverage', $overrides) ? (int) $overrides['leverage'] : $this->leverage,
            strategy: array_key_exists('strategy', $overrides) ? $overrides['strategy'] : $this->strategy,
            rejectReason: array_key_exists('rejectReason', $overrides) ? $overrides['rejectReason'] : $this->rejectReason,
            createdAt: array_key_exists('createdAt', $overrides) ? $overrides['createdAt'] : $this->createdAt,
            updatedAt: array_key_exists('updatedAt', $overrides) ? $overrides['updatedAt'] : $this->updatedAt,
            mode: array_key_exists('mode', $overrides) ? (string) $overrides['mode'] : $this->mode,
        );
    }
}
