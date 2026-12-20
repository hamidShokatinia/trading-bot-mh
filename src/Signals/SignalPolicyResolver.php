<?php

declare(strict_types=1);

namespace TradingBot\Signals;

use TradingBot\Strategies\StrategyResult;
use TradingBot\Support\Config;

final class SignalPolicyResolver
{
    public function __construct(
        private readonly Config $config,
        private readonly TradeDirectionPolicy $directionPolicy = new TradeDirectionPolicy(),
        private readonly SignalModeTransformer $signalTransformer = new SignalModeTransformer(),
    ) {
    }

    public function directionMode(string $strategySlug, ?array $override = null): string
    {
        if (isset($override['direction_mode'])) {
            return $this->directionPolicy->normalize((string) $override['direction_mode']);
        }

        $fromStrategy = $this->config->get('strategies.' . $strategySlug . '.direction_mode');
        if ($fromStrategy !== null && $fromStrategy !== '') {
            return $this->directionPolicy->normalize((string) $fromStrategy);
        }

        $fromPolicy = $this->config->get('strategy_policies.' . $strategySlug . '.direction_mode', TradeDirectionPolicy::ALL);

        return $this->directionPolicy->normalize((string) $fromPolicy);
    }

    public function signalMode(string $strategySlug, ?array $override = null): string
    {
        if (isset($override['signal_mode'])) {
            return $this->signalTransformer->normalize((string) $override['signal_mode']);
        }

        $fromStrategy = $this->config->get('strategies.' . $strategySlug . '.signal_mode');
        if ($fromStrategy !== null && $fromStrategy !== '') {
            return $this->signalTransformer->normalize((string) $fromStrategy);
        }

        $fromPolicy = $this->config->get('strategy_policies.' . $strategySlug . '.signal_mode');
        if ($fromPolicy !== null && $fromPolicy !== '') {
            return $this->signalTransformer->normalize((string) $fromPolicy);
        }

        if (str_ends_with($strategySlug, '_inverse')) {
            return $this->signalTransformer->normalize(SignalModeTransformer::INVERSE);
        }

        return $this->signalTransformer->normalize(SignalModeTransformer::NORMAL);
    }

    public function experimentKey(string $strategySlug, ?array $override = null, ?string $context = null): string
    {
        if (isset($override['experiment_key']) && trim((string) $override['experiment_key']) !== '') {
            return trim((string) $override['experiment_key']);
        }

        $direction = $this->directionMode($strategySlug, $override);
        $signal = $this->signalMode($strategySlug, $override);
        $resolvedContext = $this->executionContext($override, $context);

        return $resolvedContext . ':' . $strategySlug . ':' . $direction . ':' . $signal;
    }

    public function executionMode(?array $override = null): ?string
    {
        if ($override === null || !isset($override['execution_mode'])) {
            return null;
        }

        $mode = strtolower(trim((string) $override['execution_mode']));

        return match ($mode) {
            'sim', 'paper' => 'sim',
            'live' => 'live',
            default => null,
        };
    }

    public function executionContext(?array $override = null, ?string $fallback = null): string
    {
        $mode = $this->executionMode($override);
        if ($mode !== null) {
            return $mode;
        }

        $fallback = $fallback !== null && trim($fallback) !== '' ? strtolower(trim($fallback)) : 'live';

        return $fallback === 'sim' || $fallback === 'paper' ? 'sim' : 'live';
    }

    public function apply(StrategyResult $result, string $strategySlug, ?array $override = null): StrategyResult
    {
        $signalMode = $this->signalMode($strategySlug, $override);
        $directionMode = $this->directionMode($strategySlug, $override);
        $transformed = $this->signalTransformer->transform($result, $signalMode);
        $filtered = $this->directionPolicy->filter($transformed, $directionMode);

        if (!$filtered->isTrade()) {
            return $filtered;
        }

        return new StrategyResult(
            $filtered->direction,
            $filtered->confidence,
            $filtered->reasons,
            $filtered->entry,
            $filtered->stopLoss,
            $filtered->takeProfit,
            $filtered->riskReward,
            array_merge($filtered->metadata, [
                'direction_mode' => $directionMode,
                'signal_mode' => $signalMode,
                'execution_mode' => $this->executionMode($override),
                'experiment_key' => $this->experimentKey($strategySlug, $override),
            ])
        );
    }
}
