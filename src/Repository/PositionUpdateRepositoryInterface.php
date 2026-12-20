<?php

declare(strict_types=1);

namespace TradingBot\Repository;

use TradingBot\Trading\PositionUpdate;

interface PositionUpdateRepositoryInterface
{
    public function create(array $data): PositionUpdate;
}
