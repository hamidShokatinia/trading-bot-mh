<?php

declare(strict_types=1);

namespace TradingBot\Trading;

use TradingBot\Support\Config;

/**
 * Resolves TRADING_MODE / TRADING_ENABLED and whether live order endpoints may be used.
 */
final class TradingModeResolver
{
    private readonly KillSwitch $killSwitch;

    public function __construct(
        private readonly Config $config,
        ?KillSwitch $killSwitch = null,
    ) {
        $this->killSwitch = $killSwitch ?? new KillSwitch(sys_get_temp_dir(), $config);
    }

    public function mode(): TradingMode
    {
        return TradingMode::fromEnv(
            (string) $this->config->get('trading.trading_mode', $this->config->get('trading.mode', 'paper'))
        );
    }

    public function tradingEnabled(): bool
    {
        return (bool) $this->config->get('trading.trading_enabled', false);
    }

    public function killSwitchActive(): bool
    {
        return $this->killSwitch->isActive();
    }

    /** Paper fills allowed when mode is paper (or live without TRADING_ENABLED) and kill switch is off. */
    public function canExecutePaper(): bool
    {
        if ($this->killSwitchActive()) {
            return false;
        }

        $mode = $this->mode();
        if ($mode === TradingMode::Disabled) {
            return false;
        }

        if ($mode->allowsPaperExecution()) {
            return true;
        }

        // Legacy/safe: TRADING_MODE=live allows parallel Paper when PAPER_ENABLED=true (or when TRADING_ENABLED=false fallback).
        if ($mode === TradingMode::Live) {
            return !$this->tradingEnabled()
                ? (bool) $this->config->get('trading.paper_enabled', true)
                : (bool) $this->config->get('trading.paper.enabled', $this->config->get('trading.paper_enabled', false));
        }

        return false;
    }

    public function liveEnabled(): bool
    {
        return (bool) $this->config->get(
            'trading.live.enabled',
            $this->config->get('trading.live_enabled', false)
        );
    }

    /**
     * Real Toobit create/modify/cancel order endpoints may be called only when
     * TRADING_ENABLED=true AND TRADING_MODE=live AND live.enabled=true AND kill switch is off.
     */
    public function canExecuteLiveOrders(): bool
    {
        if ($this->killSwitchActive() || !$this->liveEnabled()) {
            return false;
        }

        return $this->mode()->allowsLiveOrders($this->tradingEnabled());
    }

    public function isDisabled(): bool
    {
        return $this->mode() === TradingMode::Disabled || $this->killSwitchActive();
    }

    /**
     * @return array{mode: string, trading_enabled: bool, live_enabled: bool, kill_switch: bool, can_paper: bool, can_live: bool}
     */
    public function status(): array
    {
        return [
            'mode' => $this->mode()->value,
            'trading_enabled' => $this->tradingEnabled(),
            'live_enabled' => $this->liveEnabled(),
            'kill_switch' => $this->killSwitchActive(),
            'can_paper' => $this->canExecutePaper(),
            'can_live' => $this->canExecuteLiveOrders(),
        ];
    }
}
