<?php

declare(strict_types=1);

namespace TradingBot\Signals;

use TradingBot\Strategies\StrategyResult;
use InvalidArgumentException;

final class SignalModeTransformer
{
    public const NORMAL = 'NORMAL';
    public const INVERSE = 'INVERSE';

    public function normalize(string $mode): string
    {
        $mode = strtoupper(trim($mode));

        return match ($mode) {
            self::NORMAL, self::INVERSE => $mode,
            default => throw new InvalidArgumentException('Invalid signal mode: ' . $mode),
        };
    }

    public function transform(StrategyResult $result, string $mode): StrategyResult
    {
        $mode = $this->normalize($mode);
        $metadata = array_merge($result->metadata, [
            'signal_mode' => $mode,
            'original_direction' => $result->direction,
        ]);

        if (!$result->isTrade() || $mode === self::NORMAL) {
            return new StrategyResult(
                $result->direction,
                $result->confidence,
                $result->reasons,
                $result->entry,
                $result->stopLoss,
                $result->takeProfit,
                $result->riskReward,
                $metadata
            );
        }

        $flipped = $result->direction === StrategyResult::LONG
            ? StrategyResult::SHORT
            : StrategyResult::LONG;

        $reasons = array_merge($result->reasons, ['Signal inverted ' . $result->direction . ' → ' . $flipped]);

        return new StrategyResult(
            $flipped,
            $result->confidence,
            $reasons,
            $result->entry,
            null,
            null,
            $result->riskReward,
            $metadata
        );
    }
}
