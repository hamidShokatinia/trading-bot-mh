<?php

declare(strict_types=1);

namespace TradingBot\Signals;

use TradingBot\Strategies\StrategyResult;
use InvalidArgumentException;

final class TradeDirectionPolicy
{
    public const ALL = 'ALL';
    public const LONG_ONLY = 'LONG_ONLY';
    public const SHORT_ONLY = 'SHORT_ONLY';

    public function normalize(string $mode): string
    {
        $mode = strtoupper(trim($mode));

        return match ($mode) {
            self::ALL, self::LONG_ONLY, self::SHORT_ONLY => $mode,
            default => throw new InvalidArgumentException('Invalid direction mode: ' . $mode),
        };
    }

    public function allows(string $direction, string $mode): bool
    {
        $direction = strtoupper(trim($direction));
        $mode = $this->normalize($mode);

        if ($direction !== StrategyResult::LONG && $direction !== StrategyResult::SHORT) {
            return false;
        }

        return match ($mode) {
            self::ALL => true,
            self::LONG_ONLY => $direction === StrategyResult::LONG,
            self::SHORT_ONLY => $direction === StrategyResult::SHORT,
        };
    }

    public function filter(StrategyResult $result, string $mode): StrategyResult
    {
        if (!$result->isTrade()) {
            return $result;
        }

        $mode = $this->normalize($mode);

        if ($this->allows($result->direction, $mode)) {
            return $result;
        }

        return StrategyResult::none(
            array_merge($result->reasons, ['Direction filtered by ' . $mode]),
            array_merge($result->metadata, [
                'direction_mode' => $mode,
                'filtered_direction' => $result->direction,
            ])
        );
    }
}
