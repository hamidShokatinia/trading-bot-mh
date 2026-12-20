<?php

declare(strict_types=1);

namespace TradingBot\Repository;

use TradingBot\Support\AppTime;
use TradingBot\Trading\PositionUpdate;

final class InMemoryPositionUpdateRepository implements PositionUpdateRepositoryInterface
{
    private int $nextId = 1;

    private array $items = [];

    public function create(array $data): PositionUpdate
    {
        $update = new PositionUpdate(
            $this->nextId++,
            (int) $data['position_id'],
            (float) $data['price'],
            (float) $data['price_change_percent'],
            (float) $data['leveraged_pnl_percent'],
            isset($data['telegram_message_id']) ? (int) $data['telegram_message_id'] : null,
            AppTime::now(),
        );
        $this->items[] = $update;

        return $update;
    }

    public function all(): array
    {
        return $this->items;
    }
}
