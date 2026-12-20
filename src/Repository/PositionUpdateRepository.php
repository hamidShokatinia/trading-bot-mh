<?php

declare(strict_types=1);

namespace TradingBot\Repository;

use PDO;
use TradingBot\Support\AppTime;
use TradingBot\Trading\PositionUpdate;

final class PositionUpdateRepository implements PositionUpdateRepositoryInterface
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(array $data): PositionUpdate
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO position_updates (position_id, price, price_change_percent, leveraged_pnl_percent, telegram_message_id)
             VALUES (:position_id, :price, :price_change_percent, :leveraged_pnl_percent, :telegram_message_id)'
        );
        $stmt->execute([
            'position_id' => $data['position_id'],
            'price' => $data['price'],
            'price_change_percent' => $data['price_change_percent'],
            'leveraged_pnl_percent' => $data['leveraged_pnl_percent'],
            'telegram_message_id' => $data['telegram_message_id'] ?? null,
        ]);

        return new PositionUpdate(
            (int) $this->pdo->lastInsertId(),
            (int) $data['position_id'],
            (float) $data['price'],
            (float) $data['price_change_percent'],
            (float) $data['leveraged_pnl_percent'],
            isset($data['telegram_message_id']) ? (int) $data['telegram_message_id'] : null,
            AppTime::now(),
        );
    }
}
