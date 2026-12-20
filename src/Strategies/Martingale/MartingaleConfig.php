<?php

declare(strict_types=1);

namespace TradingBot\Strategies\Martingale;

use TradingBot\Support\Config;
use TradingBot\Support\Helpers;

/**
 * Book-aware Martingale DCA configuration resolver implementing the 3-tier hierarchy:
 * 1. LIVE_MARTINGALE_{PARAM} or PAPER_MARTINGALE_{PARAM}
 * 2. Global fallback MARTINGALE_{PARAM} (and Config 'strategies.martingale.*')
 * 3. System default.
 */
final class MartingaleConfig
{
    public function __construct(
        public readonly string $mode,
        public readonly bool $enabled,
        public readonly string $directionMode,
        public readonly string $timeframe,
        /** @var list<string> */
        public readonly array $symbols,
        public readonly float $baseOrderSize,
        public readonly float $safetyOrderSize,
        public readonly int $maxSafetyOrders,
        public readonly float $priceDeviationPct,
        public readonly float $stepScale,
        public readonly float $volumeScale,
        public readonly float $takeProfitPct,
        public readonly float $cycleStopLossPct,
        public readonly float $maxCycleAllocation,
        public readonly int $maxConcurrentCycles,
        public readonly int $symbolCooldownMinutes,
        public readonly bool $dynamicLeverage,
        public readonly int $leverage,
        public readonly int $minLeverage,
        public readonly int $maxLeverage,
        public readonly int $rsiPeriod,
        public readonly float $rsiOversold,
        public readonly float $rsiOverbought,
        public readonly bool $bbFilterEnabled,
        public readonly bool $candleConfirmation,
        public readonly int $bbPeriod,
        public readonly float $bbStddev,
        public readonly int $atrPeriod,
        public readonly float $refAtrPct,
        public readonly float $liquidationBufferFactor,
        public readonly float $maxProfitPercent,
        public readonly float $maxLossPercent,
        public readonly bool $profitCapCloseEnabled,
        public readonly bool $lossCapCloseEnabled,
        public readonly bool $ignoreBookDailyCaps,
        public readonly bool $ignoreTradingHours,
        public readonly float $profitCapCloseFeeCoverRatio,
    ) {
    }

    public static function forBook(Config $config, string $mode): self
    {
        $normalized = strtolower(trim($mode));
        $isLive = $normalized === 'live';
        $book = $isLive ? 'live' : 'paper';
        $prefix = strtoupper($book);
        $stratCfg = (array) $config->get('strategies.martingale', []);
        $stratBookCfg = (array) $config->get('trading.' . $book . '.strategies.martingale', []);

        $enabledCfg = $stratBookCfg['enabled'] ?? null;
        $enabledDefault = $enabledCfg !== null
            ? (bool) $enabledCfg
            : !$isLive;

        $enabled = self::resolveBool(
            $prefix . '_MARTINGALE_ENABLED',
            'MARTINGALE_ENABLED',
            $stratCfg,
            $isLive ? 'live_enabled' : 'paper_enabled',
            $enabledDefault
        );

        $directionMode = strtoupper(self::resolveString(
            $prefix . '_MARTINGALE_DIRECTION_MODE',
            'MARTINGALE_DIRECTION_MODE',
            $stratCfg,
            'direction_mode',
            'ALL'
        ));
        if (!in_array($directionMode, ['ALL', 'LONG_ONLY', 'SHORT_ONLY'], true)) {
            $directionMode = 'ALL';
        }

        $timeframe = self::resolveString(
            $prefix . '_MARTINGALE_TIMEFRAME',
            'MARTINGALE_TIMEFRAME',
            $stratCfg,
            'timeframe',
            '5m'
        );
        if ($timeframe === '') {
            $timeframe = '5m';
        }

        $symbols = self::resolveList(
            $prefix . '_MARTINGALE_SYMBOLS',
            'MARTINGALE_SYMBOLS',
            $stratCfg,
            'symbols',
            []
        );

        $baseOrderSize = max(0.1, self::resolveFloat(
            $prefix . '_MARTINGALE_BASE_ORDER_SIZE',
            'MARTINGALE_BASE_ORDER_SIZE',
            $stratCfg,
            'base_order_size',
            5.0
        ));

        $safetyOrderSize = max(0.1, self::resolveFloat(
            $prefix . '_MARTINGALE_SAFETY_ORDER_SIZE',
            'MARTINGALE_SAFETY_ORDER_SIZE',
            $stratCfg,
            'safety_order_size',
            5.0
        ));

        $maxSafetyOrders = max(0, self::resolveInt(
            $prefix . '_MARTINGALE_MAX_SAFETY_ORDERS',
            'MARTINGALE_MAX_SAFETY_ORDERS',
            $stratCfg,
            'max_safety_orders',
            5
        ));

        $priceDeviationPct = max(0.01, self::resolveFloat(
            $prefix . '_MARTINGALE_PRICE_DEVIATION_PCT',
            'MARTINGALE_PRICE_DEVIATION_PCT',
            $stratCfg,
            'price_deviation_pct',
            1.5
        ));

        $stepScale = max(1.0, self::resolveFloat(
            $prefix . '_MARTINGALE_STEP_SCALE',
            'MARTINGALE_STEP_SCALE',
            $stratCfg,
            'step_scale',
            1.3
        ));

        $volumeScale = max(0.1, self::resolveFloat(
            $prefix . '_MARTINGALE_VOLUME_SCALE',
            'MARTINGALE_VOLUME_SCALE',
            $stratCfg,
            'volume_scale',
            1.2
        ));

        $takeProfitPct = max(0.01, self::resolveFloat(
            $prefix . '_MARTINGALE_TAKE_PROFIT_PCT',
            'MARTINGALE_TAKE_PROFIT_PCT',
            $stratCfg,
            'take_profit_pct',
            1.5
        ));

        $cycleStopLossPct = max(0.01, self::resolveFloat(
            $prefix . '_MARTINGALE_CYCLE_STOP_LOSS_PCT',
            'MARTINGALE_CYCLE_STOP_LOSS_PCT',
            $stratCfg,
            'cycle_stop_loss_pct',
            3.0
        ));

        $maxCycleAllocation = max($baseOrderSize, self::resolveFloat(
            $prefix . '_MARTINGALE_MAX_CYCLE_ALLOCATION',
            'MARTINGALE_MAX_CYCLE_ALLOCATION',
            $stratCfg,
            'max_cycle_allocation',
            200.0
        ));

        $maxConcurrentCycles = max(1, self::resolveInt(
            $prefix . '_MARTINGALE_MAX_CONCURRENT_CYCLES',
            'MARTINGALE_MAX_CONCURRENT_CYCLES',
            $stratCfg,
            'max_concurrent_cycles',
            3
        ));

        $cooldownMinutes = max(0, self::resolveInt(
            $prefix . '_MARTINGALE_SYMBOL_COOLDOWN_MINUTES',
            'MARTINGALE_SYMBOL_COOLDOWN_MINUTES',
            $stratCfg,
            'symbol_cooldown_minutes',
            30
        ));

        $dynamicLeverage = self::resolveBool(
            $prefix . '_MARTINGALE_DYNAMIC_LEVERAGE',
            'MARTINGALE_DYNAMIC_LEVERAGE',
            $stratCfg,
            'dynamic_leverage',
            true
        );

        $leverage = max(1, self::resolveInt(
            $prefix . '_MARTINGALE_LEVERAGE',
            'MARTINGALE_LEVERAGE',
            $stratCfg,
            'leverage',
            10
        ));

        $minLeverage = max(1, self::resolveInt(
            $prefix . '_MARTINGALE_MIN_LEVERAGE',
            'MARTINGALE_MIN_LEVERAGE',
            $stratCfg,
            'min_leverage',
            2
        ));

        $maxLeverage = max($minLeverage, self::resolveInt(
            $prefix . '_MARTINGALE_MAX_LEVERAGE',
            'MARTINGALE_MAX_LEVERAGE',
            $stratCfg,
            'max_leverage',
            15
        ));

        $rsiPeriod = max(2, self::resolveInt(
            $prefix . '_MARTINGALE_RSI_PERIOD',
            'MARTINGALE_RSI_PERIOD',
            $stratCfg,
            'rsi_period',
            14
        ));

        $rsiOversold = self::resolveFloat(
            $prefix . '_MARTINGALE_RSI_OVERSOLD',
            'MARTINGALE_RSI_OVERSOLD',
            $stratCfg,
            'rsi_oversold',
            30.0
        );

        $rsiOverbought = self::resolveFloat(
            $prefix . '_MARTINGALE_RSI_OVERBOUGHT',
            'MARTINGALE_RSI_OVERBOUGHT',
            $stratCfg,
            'rsi_overbought',
            70.0
        );

        $bbFilterEnabled = self::resolveBool(
            $prefix . '_MARTINGALE_BB_FILTER_ENABLED',
            'MARTINGALE_BB_FILTER_ENABLED',
            $stratCfg,
            'bb_filter_enabled',
            true
        );

        $candleConfirmation = self::resolveBool(
            $prefix . '_MARTINGALE_CANDLE_CONFIRMATION',
            'MARTINGALE_CANDLE_CONFIRMATION',
            $stratCfg,
            'candle_confirmation',
            true
        );

        $maxProfitPercent = max(0.0, self::resolveFloat(
            $prefix . '_MARTINGALE_MAX_PROFIT_PERCENT',
            'MARTINGALE_MAX_PROFIT_PERCENT',
            $stratCfg,
            'max_profit_percent',
            20.0
        ));

        $maxLossPercent = max(0.0, self::resolveFloat(
            $prefix . '_MARTINGALE_MAX_LOSS_PERCENT',
            'MARTINGALE_MAX_LOSS_PERCENT',
            $stratCfg,
            'max_loss_percent',
            0.0
        ));

        $profitCapCloseEnabled = self::resolveBool(
            $prefix . '_MARTINGALE_PROFIT_CAP_CLOSE_ENABLED',
            'MARTINGALE_PROFIT_CAP_CLOSE_ENABLED',
            $stratCfg,
            'profit_cap_close_enabled',
            true
        );

        $lossCapCloseEnabled = self::resolveBool(
            $prefix . '_MARTINGALE_LOSS_CAP_CLOSE_ENABLED',
            'MARTINGALE_LOSS_CAP_CLOSE_ENABLED',
            $stratCfg,
            'loss_cap_close_enabled',
            false
        );

        $ignoreBookDailyCaps = self::resolveBool(
            $prefix . '_MARTINGALE_IGNORE_BOOK_DAILY_CAPS',
            'MARTINGALE_IGNORE_BOOK_DAILY_CAPS',
            $stratCfg,
            'ignore_book_daily_caps',
            true
        );

        $ignoreTradingHours = self::resolveBool(
            $prefix . '_MARTINGALE_IGNORE_TRADING_HOURS',
            'MARTINGALE_IGNORE_TRADING_HOURS',
            $stratCfg,
            'ignore_trading_hours',
            true
        );

        $bbPeriod = max(2, (int) ($stratCfg['bb_period'] ?? $config->get('indicators.bb_period', 20)));
        $bbStddev = max(0.1, (float) ($stratCfg['bb_stddev'] ?? $config->get('indicators.bb_stddev', 2.0)));
        $atrPeriod = max(2, (int) ($stratCfg['atr_period'] ?? $config->get('indicators.atr_period', 14)));
        $refAtrPct = max(0.05, (float) ($stratCfg['ref_atr_pct'] ?? 1.0));
        $bufferFactor = max(0.1, min(0.99, (float) ($stratCfg['liquidation_buffer_factor'] ?? 0.85)));

        $feeCoverRatio = (float) $config->get(
            'trading.' . $book . '.profit_cap_close_fee_cover_ratio',
            $config->get('trading.profit_cap_close_fee_cover_ratio', 1.0)
        );
        if ($feeCoverRatio <= 0.0) {
            $feeCoverRatio = 1.0;
        }

        return new self(
            mode: $book,
            enabled: $enabled,
            directionMode: $directionMode,
            timeframe: $timeframe,
            symbols: $symbols,
            baseOrderSize: $baseOrderSize,
            safetyOrderSize: $safetyOrderSize,
            maxSafetyOrders: $maxSafetyOrders,
            priceDeviationPct: $priceDeviationPct,
            stepScale: $stepScale,
            volumeScale: $volumeScale,
            takeProfitPct: $takeProfitPct,
            cycleStopLossPct: $cycleStopLossPct,
            maxCycleAllocation: $maxCycleAllocation,
            maxConcurrentCycles: $maxConcurrentCycles,
            symbolCooldownMinutes: $cooldownMinutes,
            dynamicLeverage: $dynamicLeverage,
            leverage: $leverage,
            minLeverage: $minLeverage,
            maxLeverage: $maxLeverage,
            rsiPeriod: $rsiPeriod,
            rsiOversold: $rsiOversold,
            rsiOverbought: $rsiOverbought,
            bbFilterEnabled: $bbFilterEnabled,
            candleConfirmation: $candleConfirmation,
            bbPeriod: $bbPeriod,
            bbStddev: $bbStddev,
            atrPeriod: $atrPeriod,
            refAtrPct: $refAtrPct,
            liquidationBufferFactor: $bufferFactor,
            maxProfitPercent: $maxProfitPercent,
            maxLossPercent: $maxLossPercent,
            profitCapCloseEnabled: $profitCapCloseEnabled,
            lossCapCloseEnabled: $lossCapCloseEnabled,
            ignoreBookDailyCaps: $ignoreBookDailyCaps,
            ignoreTradingHours: $ignoreTradingHours,
            profitCapCloseFeeCoverRatio: $feeCoverRatio,
        );
    }

    /**
     * Real-time capacity calculation (Specification Section 8.2).
     *
     * @return array{cycle_margin: float, total_margin: float, max_safe_base_size: ?float, exceeds_available: bool}
     */
    public function capacitySummary(?float $availableUsdt = null): array
    {
        return MartingaleMath::capacitySummary(
            $this->baseOrderSize,
            $this->safetyOrderSize,
            $this->maxSafetyOrders,
            $this->volumeScale,
            $this->maxConcurrentCycles,
            $availableUsdt
        );
    }

    public function ignoresBookDailyCaps(): bool
    {
        return $this->ignoreBookDailyCaps || $this->maxProfitPercent > 0.0;
    }

    /**
     * @return array<string, mixed>
     */
    public function toStrategyParams(): array
    {
        return [
            'direction_mode' => $this->directionMode,
            'timeframe' => $this->timeframe,
            'base_order_size' => $this->baseOrderSize,
            'safety_order_size' => $this->safetyOrderSize,
            'max_safety_orders' => $this->maxSafetyOrders,
            'price_deviation_pct' => $this->priceDeviationPct,
            'step_scale' => $this->stepScale,
            'volume_scale' => $this->volumeScale,
            'take_profit_pct' => $this->takeProfitPct,
            'cycle_stop_loss_pct' => $this->cycleStopLossPct,
            'max_cycle_allocation' => $this->maxCycleAllocation,
            'dynamic_leverage' => $this->dynamicLeverage,
            'leverage' => $this->leverage,
            'min_leverage' => $this->minLeverage,
            'max_leverage' => $this->maxLeverage,
            'rsi_period' => $this->rsiPeriod,
            'rsi_oversold' => $this->rsiOversold,
            'rsi_overbought' => $this->rsiOverbought,
            'bb_filter_enabled' => $this->bbFilterEnabled,
            'candle_confirmation' => $this->candleConfirmation,
            'bb_period' => $this->bbPeriod,
            'bb_stddev' => $this->bbStddev,
            'atr_period' => $this->atrPeriod,
            'ref_atr_pct' => $this->refAtrPct,
            'liquidation_buffer_factor' => $this->liquidationBufferFactor,
        ];
    }

    private static function resolveBool(string $bookKey, string $globalKey, array $cfg, string $cfgKey, bool $default): bool
    {
        if (Helpers::envDefined($bookKey)) {
            return Helpers::envBool($bookKey, $default);
        }
        if (Helpers::envDefined($globalKey)) {
            return Helpers::envBool($globalKey, $default);
        }
        if (array_key_exists($cfgKey, $cfg) && $cfg[$cfgKey] !== null && $cfg[$cfgKey] !== '') {
            return filter_var($cfg[$cfgKey], FILTER_VALIDATE_BOOLEAN);
        }

        return $default;
    }

    private static function resolveInt(string $bookKey, string $globalKey, array $cfg, string $cfgKey, int $default): int
    {
        if (Helpers::envDefined($bookKey)) {
            return Helpers::envInt($bookKey, $default);
        }
        if (Helpers::envDefined($globalKey)) {
            return Helpers::envInt($globalKey, $default);
        }
        if (array_key_exists($cfgKey, $cfg) && is_numeric($cfg[$cfgKey])) {
            return (int) $cfg[$cfgKey];
        }

        return $default;
    }

    private static function resolveFloat(string $bookKey, string $globalKey, array $cfg, string $cfgKey, float $default): float
    {
        if (Helpers::envDefined($bookKey)) {
            return Helpers::envFloat($bookKey, $default);
        }
        if (Helpers::envDefined($globalKey)) {
            return Helpers::envFloat($globalKey, $default);
        }
        if (array_key_exists($cfgKey, $cfg) && is_numeric($cfg[$cfgKey])) {
            return (float) $cfg[$cfgKey];
        }

        return $default;
    }

    private static function resolveString(string $bookKey, string $globalKey, array $cfg, string $cfgKey, string $default): string
    {
        if (Helpers::envDefined($bookKey)) {
            return Helpers::envString($bookKey, $default);
        }
        if (Helpers::envDefined($globalKey)) {
            return Helpers::envString($globalKey, $default);
        }
        if (array_key_exists($cfgKey, $cfg) && is_string($cfg[$cfgKey]) && trim($cfg[$cfgKey]) !== '') {
            return trim($cfg[$cfgKey]);
        }

        return $default;
    }

    /**
     * @param list<string> $default
     * @return list<string>
     */
    private static function resolveList(string $bookKey, string $globalKey, array $cfg, string $cfgKey, array $default): array
    {
        if (Helpers::envDefined($bookKey)) {
            return Helpers::envList($bookKey, $default);
        }
        if (Helpers::envDefined($globalKey)) {
            return Helpers::envList($globalKey, $default);
        }
        if (array_key_exists($cfgKey, $cfg) && is_array($cfg[$cfgKey])) {
            return array_values(array_filter(array_map(
                static fn ($v): string => strtoupper(trim((string) $v)),
                $cfg[$cfgKey]
            ), static fn (string $v): bool => $v !== ''));
        }

        return $default;
    }
}
