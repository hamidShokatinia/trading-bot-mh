<?php

declare(strict_types=1);

namespace TradingBot\Trading;

use TradingBot\Support\Helpers;

/**
 * Builds nested live/paper trading config from env with fallback to shared keys.
 */
final class TradingProfiles
{
    private const DEFAULT_SYMBOLS = [
        'BTCUSDT', 'ETHUSDT', 'BNBUSDT', 'SOLUSDT', 'XRPUSDT',
        'DOGEUSDT', 'TONUSDT', 'ADAUSDT', 'TRXUSDT', 'AVAXUSDT',
        'SHIBUSDT', 'LINKUSDT', 'BCHUSDT', 'DOTUSDT', 'NEARUSDT',
        'LTCUSDT', 'POLUSDT', 'ICPUSDT', 'UNIUSDT', 'APTUSDT',
        'ETCUSDT', 'HBARUSDT', 'XLMUSDT', 'ATOMUSDT', 'FILUSDT',
        'ARBUSDT', 'OPUSDT', 'AAVEUSDT', 'MKRUSDT', 'INJUSDT',
        'SUIUSDT', 'IMXUSDT', 'RENDERUSDT', 'GRTUSDT', 'ALGOUSDT',
        'VETUSDT', 'STXUSDT', 'THETAUSDT', 'SANDUSDT', 'MANAUSDT',
        'AXSUSDT', 'FTMUSDT', 'SEIUSDT', 'TIAUSDT', 'PEPEUSDT',
        'WIFUSDT', 'BONKUSDT', 'WLDUSDT', 'ENAUSDT', 'JUPUSDT', 'XAUUSDT',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function buildTradingConfig(): array
    {
        $tradingMode = TradingMode::fromEnv(Helpers::envString('TRADING_MODE', 'paper'));
        $tradingEnabled = Helpers::envBool('TRADING_ENABLED', false);
        $legacyMode = $tradingMode === TradingMode::Live ? 'live' : 'paper';
        $liveEnabled = Helpers::envDefined('LIVE_ENABLED')
            ? Helpers::envBool('LIVE_ENABLED', false)
            : $legacyMode === 'live';
        $paperEnabled = Helpers::envDefined('PAPER_ENABLED')
            ? Helpers::envBool('PAPER_ENABLED', false)
            : ($tradingMode === TradingMode::Paper || $legacyMode === 'paper');

        // Mode disabled: no book executes new orders via the shared pipeline.
        if ($tradingMode === TradingMode::Disabled) {
            $liveEnabled = false;
            $paperEnabled = false;
        }

        $sharedSymbols = Helpers::envList('SYMBOLS', self::DEFAULT_SYMBOLS);
        $live = self::modeBlock('LIVE', $liveEnabled, $sharedSymbols, true);
        $paper = self::modeBlock('PAPER', $paperEnabled, $sharedSymbols, false);

        $mode = $tradingMode->value;

        return [
            'mode' => $mode,
            'trading_mode' => $tradingMode->value,
            'trading_enabled' => $tradingEnabled,
            'kill_switch' => Helpers::envBool('KILL_SWITCH', false),
            'live_enabled' => $liveEnabled,
            'paper_enabled' => $paperEnabled,
            'blacklisted_symbols' => Helpers::envList('BLACKLISTED_SYMBOLS', ['VETUSDT', 'ALGOUSDT']),
            'paper_currency' => Helpers::envString('PAPER_CURRENCY', 'USDT'),
            'paper_maker_fee' => ToobitFuturesCostModel::MAKER_FEE_RATE,
            'paper_taker_fee' => ToobitFuturesCostModel::TAKER_FEE_RATE,
            'paper_slippage_bps' => Helpers::envFloat('PAPER_SLIPPAGE_BPS', 2.0),
            'max_total_exposure' => Helpers::envFloat('MAX_TOTAL_EXPOSURE', 0.50),
            'max_symbol_exposure' => Helpers::envFloat('MAX_SYMBOL_EXPOSURE', 0.10),
            'max_strategy_exposure' => Helpers::envFloat('MAX_STRATEGY_EXPOSURE', 0.20),
            'max_daily_loss' => Helpers::envFloat('MAX_DAILY_LOSS', 0.015),
            'max_drawdown' => Helpers::envFloat('MAX_DRAWDOWN', 0.05),
            'max_leverage' => Helpers::envInt('MAX_LEVERAGE', 20),
            'min_leverage' => Helpers::envInt('MIN_LEVERAGE', 5),
            'max_simultaneous_trades' => Helpers::envInt('MAX_SIMULTANEOUS_TRADES', 20),
            'default_leverage' => Helpers::envInt('DEFAULT_LEVERAGE', 10),
            'max_open_positions' => Helpers::envInt('MAX_OPEN_POSITIONS', 5),
            'min_signal_confidence' => Helpers::envInt('MIN_SIGNAL_CONFIDENCE', 70),
            'risk_reward' => Helpers::envFloat('RISK_REWARD', 2.0),
            'atr_sl_multiplier' => Helpers::envFloat('ATR_SL_MULTIPLIER', 1.5),
            'position_update_interval_minutes' => Helpers::envInt('POSITION_UPDATE_INTERVAL_MINUTES', 0),
            'ohlc_mode' => strtoupper(Helpers::envString('OHLC_MODE', 'CONSERVATIVE')),
            'virtual_equity' => Helpers::envFloat('VIRTUAL_EQUITY', 1000),
            'initial_balance' => Helpers::envFloat('INITIAL_BALANCE', Helpers::envFloat('VIRTUAL_EQUITY', 1000)),
            'position_size' => Helpers::envFloat('POSITION_SIZE', 100.0),
            'max_risk_percent' => Helpers::envFloat('MAX_RISK_PERCENT', 1.0),
            'risk_per_trade_percent' => Helpers::envFloat('RISK_PER_TRADE_PERCENT', Helpers::envFloat('MAX_RISK_PERCENT', 1.0)),
            'sizing_mode' => strtolower(Helpers::envString('SIZING_MODE', 'fixed_margin')),
            'entry_timing' => strtoupper(Helpers::envString('ENTRY_TIMING', 'CURRENT_CLOSE')),
            'one_position_per_symbol' => Helpers::envBool('ONE_POSITION_PER_SYMBOL', true),
            'paper_track_inverse' => Helpers::envBool('PAPER_TRACK_INVERSE', true),
            'paper_track_signal_modes' => Helpers::envList('PAPER_TRACK_SIGNAL_MODES', ['NORMAL', 'INVERSE']),
            'live_cut_loss_enabled' => Helpers::envBool('LIVE_CUT_LOSS_ENABLED', true),
            'profit_lock_enabled' => Helpers::envBool('PROFIT_LOCK_ENABLED', true),
            'profit_lock_activate_percent' => Helpers::envFloat('PROFIT_LOCK_ACTIVATE_PERCENT', 12.0),
            'profit_lock_step_percent' => Helpers::envFloat('PROFIT_LOCK_STEP_PERCENT', 2.0),
            'profit_lock_ratio' => Helpers::envFloat('PROFIT_LOCK_RATIO', 0.6),
            'profit_lock_min_r' => Helpers::envFloat('PROFIT_LOCK_MIN_R', 1.0),
            'profit_lock_min_breathing_pct' => Helpers::envFloat('PROFIT_LOCK_MIN_BREATHING_PCT', 0.0035),
            'max_same_side_positions' => Helpers::envInt('MAX_SAME_SIDE_POSITIONS', 2),
            'max_profit_percent' => Helpers::envFloat('MAX_PROFIT_PERCENT', 10.0),
            'min_profit_percent' => Helpers::envFloat('MIN_PROFIT_PERCENT', 0.0),
            'min_profit_protection_enabled' => Helpers::envBool('MIN_PROFIT_PROTECTION_ENABLED', true),
            'max_loss_percent' => Helpers::envFloat('MAX_LOSS_PERCENT', 0.0),
            'loss_cap_close_enabled' => Helpers::envBool('LOSS_CAP_CLOSE_ENABLED', true),
            'profit_cap_close_enabled' => Helpers::envBool('PROFIT_CAP_CLOSE_ENABLED', true),
            'profit_cap_close_fee_cover_ratio' => Helpers::envFloat('PROFIT_CAP_CLOSE_FEE_COVER_RATIO', 1.0),
            'open_position_poll_enabled' => Helpers::envBool('OPEN_POSITION_POLL_ENABLED', true),
            'open_position_poll_interval_seconds' => Helpers::envInt('OPEN_POSITION_POLL_INTERVAL_SECONDS', 3),
            'open_position_poll_budget_seconds' => Helpers::envInt('OPEN_POSITION_POLL_BUDGET_SECONDS', 55),
            'open_position_ws_enabled' => Helpers::envBool('OPEN_POSITION_WS_ENABLED', false),
            'open_position_ws_seconds' => Helpers::envInt('OPEN_POSITION_WS_SECONDS', 55),
            'futures_taker_fee_rate' => ToobitFuturesCostModel::TAKER_FEE_RATE,
            'futures_maker_fee_rate' => ToobitFuturesCostModel::MAKER_FEE_RATE,
            'min_fee_reward_coverage' => Helpers::envFloat('MIN_FEE_REWARD_COVERAGE', 2.0),
            'enable_funding' => Helpers::envBool('ENABLE_FUNDING', false),
            'live' => $live,
            'paper' => $paper,
        ];
    }

    /**
     * @param list<string> $sharedSymbols
     * @return array<string, mixed>
     */
    private static function modeBlock(string $prefix, bool $enabled, array $sharedSymbols, bool $isLive): array
    {
        $leverageDefault = self::modeInt($prefix, 'DEFAULT_LEVERAGE', Helpers::envInt('DEFAULT_LEVERAGE', 10));
        $maxOpenDefault = self::modeInt($prefix, 'MAX_OPEN_POSITIONS', Helpers::envInt('MAX_OPEN_POSITIONS', 5));
        $confidenceDefault = self::modeInt($prefix, 'MIN_SIGNAL_CONFIDENCE', Helpers::envInt('MIN_SIGNAL_CONFIDENCE', 70));
        $rrDefault = self::modeFloat($prefix, 'RISK_REWARD', Helpers::envFloat('RISK_REWARD', 2.0));
        $atrDefault = self::modeFloat($prefix, 'ATR_SL_MULTIPLIER', Helpers::envFloat('ATR_SL_MULTIPLIER', 1.5));
        $sizeDefault = self::modeFloat($prefix, 'POSITION_SIZE', Helpers::envFloat('POSITION_SIZE', 100.0));
        $sizingDefault = strtolower(self::modeString($prefix, 'SIZING_MODE', Helpers::envString('SIZING_MODE', 'fixed_margin')));
        $maxRiskDefault = self::modeFloat($prefix, 'MAX_RISK_PERCENT', Helpers::envFloat('MAX_RISK_PERCENT', 1.0));
        $riskPerTradeDefault = self::modeFloat($prefix, 'RISK_PER_TRADE_PERCENT', $maxRiskDefault);
        $equityDefault = Helpers::envFloat('INITIAL_BALANCE', Helpers::envFloat('VIRTUAL_EQUITY', 1000));
        $virtualDefault = Helpers::envFloat('VIRTUAL_EQUITY', 1000);
        $onePerDefault = self::modeBool($prefix, 'ONE_POSITION_PER_SYMBOL', Helpers::envBool('ONE_POSITION_PER_SYMBOL', true));
        $symbols = Helpers::envDefined($prefix . '_SYMBOLS')
            ? Helpers::envList($prefix . '_SYMBOLS', $sharedSymbols)
            : $sharedSymbols;

        return [
            'enabled' => $enabled,
            'symbols' => $symbols,
            'default_leverage' => $leverageDefault,
            'max_open_positions' => $maxOpenDefault,
            'min_signal_confidence' => $confidenceDefault,
            'risk_reward' => $rrDefault,
            'atr_sl_multiplier' => $atrDefault,
            'position_size' => $sizeDefault,
            'sizing_mode' => $sizingDefault,
            'max_risk_percent' => $maxRiskDefault,
            'risk_per_trade_percent' => $riskPerTradeDefault,
            'initial_balance' => Helpers::envDefined($prefix . '_INITIAL_BALANCE')
                ? Helpers::envFloat($prefix . '_INITIAL_BALANCE', $equityDefault)
                : $equityDefault,
            'virtual_equity' => Helpers::envDefined($prefix . '_VIRTUAL_EQUITY')
                ? Helpers::envFloat($prefix . '_VIRTUAL_EQUITY', $virtualDefault)
                : $virtualDefault,
            'one_position_per_symbol' => $onePerDefault,
            'paper_track_inverse' => $isLive
                ? false
                : Helpers::envBool('PAPER_TRACK_INVERSE', true),
            'cut_loss_enabled' => self::modeBoolWithLiveFallback(
                $prefix,
                'CUT_LOSS_ENABLED',
                $isLive ? 'LIVE_CUT_LOSS_ENABLED' : null,
                $isLive
            ),
            // Paper caps stay off unless PAPER_* is set; live inherits shared/live defaults.
            'max_profit_percent' => self::modeFloatWithLiveFallback(
                $prefix,
                'MAX_PROFIT_PERCENT',
                $isLive ? 'MAX_PROFIT_PERCENT' : null,
                $isLive ? 10.0 : 0.0
            ),
            'min_profit_percent' => self::modeFloatWithLiveFallback(
                $prefix,
                'MIN_PROFIT_PERCENT',
                $isLive ? 'MIN_PROFIT_PERCENT' : null,
                $isLive ? Helpers::envFloat('MIN_PROFIT_PERCENT', 0.0) : 0.0
            ),
            'min_profit_protection_enabled' => self::modeBoolWithLiveFallback(
                $prefix,
                'MIN_PROFIT_PROTECTION_ENABLED',
                $isLive ? 'MIN_PROFIT_PROTECTION_ENABLED' : null,
                $isLive
            ),
            'max_loss_percent' => self::modeFloatWithLiveFallback(
                $prefix,
                'MAX_LOSS_PERCENT',
                $isLive ? 'MAX_LOSS_PERCENT' : null,
                $isLive ? Helpers::envFloat('MAX_LOSS_PERCENT', 0.0) : 0.0
            ),
            'loss_cap_close_enabled' => self::modeBoolWithLiveFallback(
                $prefix,
                'LOSS_CAP_CLOSE_ENABLED',
                $isLive ? 'LOSS_CAP_CLOSE_ENABLED' : null,
                $isLive
            ),
            'profit_cap_close_enabled' => self::modeBoolWithLiveFallback(
                $prefix,
                'PROFIT_CAP_CLOSE_ENABLED',
                $isLive ? 'PROFIT_CAP_CLOSE_ENABLED' : null,
                $isLive
            ),
            'profit_cap_close_fee_cover_ratio' => self::modeFloatWithLiveFallback(
                $prefix,
                'PROFIT_CAP_CLOSE_FEE_COVER_RATIO',
                $isLive ? 'PROFIT_CAP_CLOSE_FEE_COVER_RATIO' : null,
                1.0
            ),
            'open_position_poll_enabled' => self::modeBoolWithLiveFallback(
                $prefix,
                'OPEN_POSITION_POLL_ENABLED',
                'OPEN_POSITION_POLL_ENABLED',
                true
            ),
            'open_position_poll_interval_seconds' => self::modeIntWithLiveFallback(
                $prefix,
                'OPEN_POSITION_POLL_INTERVAL_SECONDS',
                'OPEN_POSITION_POLL_INTERVAL_SECONDS',
                3
            ),
            'open_position_poll_budget_seconds' => self::modeIntWithLiveFallback(
                $prefix,
                'OPEN_POSITION_POLL_BUDGET_SECONDS',
                'OPEN_POSITION_POLL_BUDGET_SECONDS',
                55
            ),
            'open_position_ws_enabled' => self::modeBoolWithLiveFallback(
                $prefix,
                'OPEN_POSITION_WS_ENABLED',
                null,
                false
            ),
            'open_position_ws_seconds' => self::modeIntWithLiveFallback(
                $prefix,
                'OPEN_POSITION_WS_SECONDS',
                null,
                55
            ),
            'strategies' => [
                'martingale' => self::strategyBlock($prefix, 'MARTINGALE', true),
                'ny_session' => self::strategyBlock($prefix, 'NY_SESSION', $prefix === 'PAPER'),
            ],
        ];
    }

    private static function modeBoolWithLiveFallback(
        string $prefix,
        string $suffix,
        ?string $sharedKey,
        bool $default
    ): bool {
        $key = $prefix . '_' . $suffix;
        if (Helpers::envDefined($key)) {
            return Helpers::envBool($key, $default);
        }
        if ($sharedKey !== null && Helpers::envDefined($sharedKey)) {
            return Helpers::envBool($sharedKey, $default);
        }

        return $default;
    }

    private static function modeFloatWithLiveFallback(
        string $prefix,
        string $suffix,
        ?string $sharedKey,
        float $default
    ): float {
        $key = $prefix . '_' . $suffix;
        if (Helpers::envDefined($key)) {
            return Helpers::envFloat($key, $default);
        }
        if ($sharedKey !== null && Helpers::envDefined($sharedKey)) {
            return Helpers::envFloat($sharedKey, $default);
        }

        return $default;
    }

    private static function modeIntWithLiveFallback(
        string $prefix,
        string $suffix,
        ?string $sharedKey,
        int $default
    ): int {
        $key = $prefix . '_' . $suffix;
        if (Helpers::envDefined($key)) {
            return Helpers::envInt($key, $default);
        }
        if ($sharedKey !== null && Helpers::envDefined($sharedKey)) {
            return Helpers::envInt($sharedKey, $default);
        }

        return $default;
    }

    private static function modeString(
        string $prefix,
        string $suffix,
        string $default
    ): string {
        $key = $prefix . '_' . $suffix;
        if (Helpers::envDefined($key)) {
            return Helpers::envString($key, $default);
        }
        if (Helpers::envDefined($suffix)) {
            return Helpers::envString($suffix, $default);
        }

        return $default;
    }

    private static function modeBool(
        string $prefix,
        string $suffix,
        bool $default
    ): bool {
        $key = $prefix . '_' . $suffix;
        if (Helpers::envDefined($key)) {
            return Helpers::envBool($key, $default);
        }
        if (Helpers::envDefined($suffix)) {
            return Helpers::envBool($suffix, $default);
        }

        return $default;
    }

    private static function modeFloat(
        string $prefix,
        string $suffix,
        float $default
    ): float {
        $key = $prefix . '_' . $suffix;
        if (Helpers::envDefined($key)) {
            return Helpers::envFloat($key, $default);
        }
        if (Helpers::envDefined($suffix)) {
            return Helpers::envFloat($suffix, $default);
        }

        return $default;
    }

    private static function modeInt(
        string $prefix,
        string $suffix,
        int $default
    ): int {
        $key = $prefix . '_' . $suffix;
        if (Helpers::envDefined($key)) {
            return Helpers::envInt($key, $default);
        }
        if (Helpers::envDefined($suffix)) {
            return Helpers::envInt($suffix, $default);
        }

        return $default;
    }

    /**
     * @return array{enabled: bool, direction_mode: string, signal_mode: string}
     */
    private static function strategyBlock(string $modePrefix, string $strategyPrefix, bool $enabledDefault = true): array
    {
        $enabledKey = $modePrefix . '_' . $strategyPrefix . '_ENABLED';
        $sharedEnabledKey = $strategyPrefix . '_ENABLED';
        $directionKey = $modePrefix . '_' . $strategyPrefix . '_DIRECTION_MODE';
        $sharedDirectionKey = $strategyPrefix . '_DIRECTION_MODE';
        $signalKey = $modePrefix . '_' . $strategyPrefix . '_SIGNAL_MODE';
        $sharedSignalKey = $strategyPrefix . '_SIGNAL_MODE';

        $enabled = $enabledDefault;
        if (Helpers::envDefined($enabledKey)) {
            $enabled = Helpers::envBool($enabledKey, $enabledDefault);
        } elseif (Helpers::envDefined($sharedEnabledKey)) {
            $enabled = Helpers::envBool($sharedEnabledKey, $enabledDefault);
        }

        $directionMode = Helpers::envString($sharedDirectionKey, 'ALL');
        if (Helpers::envDefined($directionKey)) {
            $directionMode = Helpers::envString($directionKey, 'ALL');
        }

        $signalMode = Helpers::envString($sharedSignalKey, 'NORMAL');
        if (Helpers::envDefined($signalKey)) {
            $signalMode = Helpers::envString($signalKey, 'NORMAL');
        }

        return [
            'enabled' => $enabled,
            'direction_mode' => $directionMode,
            'signal_mode' => $signalMode,
        ];
    }
}
