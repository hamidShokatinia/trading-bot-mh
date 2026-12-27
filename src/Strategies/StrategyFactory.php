<?php

declare(strict_types=1);

namespace TradingBot\Strategies;

use TradingBot\Indicators\IndicatorCalculator;
use TradingBot\Support\Config;
use InvalidArgumentException;

final class StrategyFactory
{
    public function __construct(
        private readonly Config $config,
        private readonly IndicatorCalculator $indicators,
    ) {
    }

    public static function baseSlug(string $slug): string
    {
        return str_ends_with($slug, '_inverse') ? substr($slug, 0, -8) : $slug;
    }

    public function make(string $slug, array $override = []): StrategyInterface
    {
        $baseSlug = self::baseSlug($slug);
        $strategyConfig = (array) $this->config->get('strategies.' . $slug, []);
        if ($strategyConfig === []) {
            $strategyConfig = (array) $this->config->get('strategies.' . $baseSlug, []);
        }
        $params = array_merge(
            (array) $this->config->get('indicators', []),
            (array) $this->config->get('trading', []),
            $this->flattenStrategyConfig($strategyConfig),
            $override
        );

        return match ($baseSlug) {
            'martingale' => new MartingaleStrategy($params, $this->indicators),
            'ny_session' => new NySessionStrategy($params),
            default => throw new InvalidArgumentException('Unknown strategy: ' . $slug),
        };
    }

    private function flattenStrategyConfig(array $config): array
    {
        $out = [];

        foreach ($config as $key => $value) {
            if ($key === 'profiles' && is_array($value)) {
                continue;
            }

            if ($key === 'enabled' || $key === 'symbols' || $key === 'system_prompt') {
                continue;
            }

            if (is_scalar($value) || $value === null) {
                $out[(string) $key] = $value;
            }
        }

        return $out;
    }
}
