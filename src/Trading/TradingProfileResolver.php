<?php

declare(strict_types=1);

namespace TradingBot\Trading;

use TradingBot\Support\Config;

final class TradingProfileResolver
{
    public function __construct(private readonly Config $config)
    {
    }

    public function liveEnabled(): bool
    {
        return (bool) $this->config->get('trading.live.enabled', $this->config->get('trading.live_enabled', false));
    }

    public function paperEnabled(): bool
    {
        return (bool) $this->config->get('trading.paper.enabled', $this->config->get('trading.paper_enabled', false));
    }

    public function profile(string $mode): TradingProfile
    {
        $normalized = strtolower(trim($mode));
        $mode = $normalized === TradingProfile::LIVE ? TradingProfile::LIVE : TradingProfile::PAPER;
        $liveLike = $mode === TradingProfile::LIVE;

        $block = (array) $this->config->get('trading.' . $mode, []);
        $strategies = [];
        foreach (\TradingBot\Strategies\StrategyEnablement::CATALOG as $slug) {
            $row = (array) ($block['strategies'][$slug] ?? $this->config->get('strategies.' . $slug, []));
            $strategies[$slug] = [
                'enabled' => (bool) ($row['enabled'] ?? $this->config->get('strategies.' . $slug . '.enabled', true)),
                'direction_mode' => (string) ($row['direction_mode'] ?? $this->config->get('strategies.' . $slug . '.direction_mode', 'ALL')),
                'signal_mode' => (string) ($row['signal_mode'] ?? $this->config->get('strategies.' . $slug . '.signal_mode', 'NORMAL')),
            ];
        }

        $sharedSymbols = (array) $this->config->get('market.symbols', []);
        $defaultEnabled = $mode === TradingProfile::LIVE ? $this->liveEnabled() : $this->paperEnabled();

        return new TradingProfile(
            mode: $mode,
            enabled: (bool) ($block['enabled'] ?? $defaultEnabled),
            symbols: array_values(array_filter(array_map('strval', (array) ($block['symbols'] ?? $sharedSymbols)))),
            defaultLeverage: (int) ($block['default_leverage'] ?? $this->config->get('trading.default_leverage', 10)),
            maxOpenPositions: (int) ($block['max_open_positions'] ?? $this->config->get('trading.max_open_positions', 5)),
            minSignalConfidence: (int) ($block['min_signal_confidence'] ?? $this->config->get('trading.min_signal_confidence', 70)),
            riskReward: (float) ($block['risk_reward'] ?? $this->config->get('trading.risk_reward', 2.0)),
            atrSlMultiplier: (float) ($block['atr_sl_multiplier'] ?? $this->config->get('trading.atr_sl_multiplier', 1.5)),
            positionSize: (float) ($block['position_size'] ?? $this->config->get('trading.position_size', 100.0)),
            sizingMode: strtolower((string) ($block['sizing_mode'] ?? $this->config->get('trading.sizing_mode', 'fixed_margin'))),
            riskPerTradePercent: (float) ($block['risk_per_trade_percent'] ?? $this->config->get('trading.risk_per_trade_percent', 1.0)),
            maxRiskPercent: (float) ($block['max_risk_percent'] ?? $this->config->get('trading.max_risk_percent', 1.0)),
            initialBalance: (float) ($block['initial_balance'] ?? $this->config->get('trading.initial_balance', 10000.0)),
            virtualEquity: (float) ($block['virtual_equity'] ?? $this->config->get('trading.virtual_equity', 10000.0)),
            onePositionPerSymbol: (bool) ($block['one_position_per_symbol'] ?? $this->config->get('trading.one_position_per_symbol', true)),
            paperTrackInverse: (bool) ($block['paper_track_inverse'] ?? ($liveLike ? false : $this->config->get('trading.paper_track_inverse', true))),
            strategies: $strategies,
            cutLossEnabled: (bool) ($block['cut_loss_enabled'] ?? ($liveLike ? $this->config->get('trading.live_cut_loss_enabled', true) : false)),
            maxProfitPercent: (float) ($block['max_profit_percent'] ?? ($liveLike ? $this->config->get('trading.max_profit_percent', 10.0) : 0.0)),
            minProfitPercent: (float) ($block['min_profit_percent'] ?? ($liveLike ? $this->config->get('trading.min_profit_percent', 0.0) : 0.0)),
            minProfitProtectionEnabled: (bool) ($block['min_profit_protection_enabled'] ?? ($liveLike ? $this->config->get('trading.min_profit_protection_enabled', true) : false)),
            maxLossPercent: (float) ($block['max_loss_percent'] ?? ($liveLike ? $this->config->get('trading.max_loss_percent', 0.0) : 0.0)),
            lossCapCloseEnabled: (bool) ($block['loss_cap_close_enabled'] ?? ($liveLike ? $this->config->get('trading.loss_cap_close_enabled', true) : false)),
            profitCapCloseEnabled: (bool) ($block['profit_cap_close_enabled'] ?? ($liveLike ? $this->config->get('trading.profit_cap_close_enabled', true) : false)),
            profitCapCloseFeeCoverRatio: (float) ($block['profit_cap_close_fee_cover_ratio'] ?? $this->config->get('trading.profit_cap_close_fee_cover_ratio', 1.0)),
            openPositionPollEnabled: (bool) ($block['open_position_poll_enabled'] ?? $this->config->get('trading.open_position_poll_enabled', true)),
            openPositionPollIntervalSeconds: (int) ($block['open_position_poll_interval_seconds'] ?? $this->config->get('trading.open_position_poll_interval_seconds', 3)),
            openPositionPollBudgetSeconds: (int) ($block['open_position_poll_budget_seconds'] ?? $this->config->get('trading.open_position_poll_budget_seconds', 55)),
            openPositionWsEnabled: (bool) ($block['open_position_ws_enabled'] ?? $this->config->get('trading.open_position_ws_enabled', false)),
            openPositionWsSeconds: (int) ($block['open_position_ws_seconds'] ?? $this->config->get('trading.open_position_ws_seconds', 55)),
            maxSameSidePositions: (int) ($block['max_same_side_positions'] ?? $this->config->get('trading.max_same_side_positions', 2)),
        );
    }

    public function live(): TradingProfile
    {
        return $this->profile(TradingProfile::LIVE);
    }

    public function paper(): TradingProfile
    {
        return $this->profile(TradingProfile::PAPER);
    }

    /**
     * Modes that should be scanned this run.
     *
     * @return list<TradingProfile>
     */
    public function activeProfiles(): array
    {
        $out = [];

        if ($this->liveEnabled()) {
            $out[] = $this->live();
        }

        if ($this->paperEnabled()) {
            $out[] = $this->paper();
        }

        return $out;
    }
}
