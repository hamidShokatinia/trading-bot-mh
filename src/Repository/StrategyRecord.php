<?php

declare(strict_types=1);

namespace TradingBot\Repository;

final class StrategyRecord
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $slug,
        public readonly string $description,
        public readonly bool $enabled,
        public readonly array $configuration,
    ) {
    }
}
