<?php

declare(strict_types=1);

namespace TradingBot\Console;

use TradingBot\Strategies\StrategyEnablement;
use TradingBot\Support\Application;
use TradingBot\Support\EnvFileWriter;
use TradingBot\Trading\TradingMode;

final class TradingCommand
{
    public function __construct(private readonly Application $app)
    {
    }

    /**
     * @param list<string> $args
     */
    public function run(string $command, array $args): int
    {
        return match ($command) {
            'list', 'help', '--help', '-h' => $this->listCommands(),
            'trading:start' => $this->start(),
            'trading:stop' => $this->stop(),
            'trading:status' => $this->status(),
            'trading:mode' => $this->mode($args[0] ?? null),
            'trading:strategies' => $this->strategies(),
            default => $this->unknown($command),
        };
    }

    private function listCommands(): int
    {
        echo "Trading Bot CLI (custom artisan dispatcher)\n\n";
        echo "Available commands:\n";
        echo "  trading:start       Clear kill switch (if mode != disabled) and run one cycle\n";
        echo "  trading:stop        Engage emergency kill switch\n";
        echo "  trading:status      Show mode, gates, equity, strategies\n";
        echo "  trading:mode        Set mode: disabled|paper|live\n";
        echo "  trading:strategies  List strategy enablement\n";

        return 0;
    }

    private function unknown(string $command): int
    {
        fwrite(STDERR, "Unknown command: {$command}\n");
        $this->listCommands();

        return 1;
    }

    private function start(): int
    {
        $services = $this->app->services();
        $resolver = $services->tradingModeResolver();
        $kill = $services->killSwitch();

        if ($resolver->mode() === TradingMode::Disabled) {
            echo "MODE: disabled — refusing to start. Use: php artisan trading:mode paper\n";
            return 1;
        }

        $kill->clear();
        echo "Kill switch: CLEARED\n";
        $this->printModeBanner();

        // One locked cycle: scan + monitor mark-to-market
        $code = $this->app->runLockedCron('trading_start', 180, function (Application $app): void {
            $s = $app->services();
            echo "Running market scan...\n";
            $s->marketScanner()->run(true);
            echo "Running position monitor / paper mark-to-market...\n";
            try {
                $s->paperTradingEngine()->markToMarket();
            } catch (\Throwable $e) {
                echo "Paper MTM skipped: " . $e->getMessage() . "\n";
            }
            try {
                $s->positionMonitor()->run(true);
            } catch (\Throwable $e) {
                echo "Position monitor: " . $e->getMessage() . "\n";
            }
        });

        $this->status();

        return $code;
    }

    private function stop(): int
    {
        $this->app->services()->killSwitch()->engage('trading:stop');
        echo "EMERGENCY KILL SWITCH ENGAGED\n";
        echo "No new orders (paper or live) until trading:start\n";
        $this->printModeBanner();

        return 0;
    }

    private function status(): int
    {
        $this->printModeBanner();
        $services = $this->app->services();
        $resolver = $services->tradingModeResolver();
        $status = $resolver->status();

        echo "\n=== Trading Status ===\n";
        echo sprintf("TRADING_MODE:      %s\n", strtoupper($status['mode']));
        echo sprintf("TRADING_ENABLED:   %s\n", $status['trading_enabled'] ? 'true' : 'false');
        echo sprintf("KILL_SWITCH:       %s\n", $status['kill_switch'] ? 'ACTIVE' : 'off');
        echo sprintf("Can paper execute: %s\n", $status['can_paper'] ? 'YES' : 'NO');
        echo sprintf("Can live orders:   %s\n", $status['can_live'] ? 'YES' : 'NO');
        echo "Live orders require: TRADING_ENABLED=true AND TRADING_MODE=live AND LIVE_ENABLED=true AND kill switch off\n";

        try {
            $summary = $services->paperTradingEngine()->statusSummary();
            echo "\n=== Paper Portfolio ===\n";
            echo sprintf("Cash:       %.4f %s\n", $summary['cash'], $summary['currency']);
            echo sprintf("Equity:     %.4f\n", $summary['equity']);
            echo sprintf("Peak:       %.4f\n", $summary['peak_equity']);
            echo sprintf("Drawdown:   %.2f%%\n", $summary['drawdown'] * 100);
            echo sprintf("Daily loss: %.2f%%\n", $summary['daily_loss_fraction'] * 100);
            echo sprintf("Open trades:%d\n", $summary['open_trades']);
            echo sprintf("Exposure:   %.4f\n", $summary['total_exposure']);
        } catch (\Throwable $e) {
            echo "\nPaper portfolio unavailable: " . $e->getMessage() . "\n";
        }

        try {
            $open = count($services->positionRepository()->open());
            echo sprintf("Open positions (DB): %d\n", $open);
        } catch (\Throwable) {
        }

        echo "\n";
        $this->strategies();

        return 0;
    }

    private function mode(?string $value): int
    {
        if ($value === null || $value === '') {
            fwrite(STDERR, "Usage: php artisan trading:mode {disabled|paper|live}\n");
            return 1;
        }

        $mode = TradingMode::fromEnv($value);
        if (!in_array(strtolower($value), ['disabled', 'paper', 'live'], true)) {
            fwrite(STDERR, "Invalid mode. Use: disabled, paper, or live\n");
            return 1;
        }

        $envPath = $this->app->root() . DIRECTORY_SEPARATOR . '.env';
        $writer = new EnvFileWriter($envPath);
        $writer->updateValues([
            'TRADING_MODE' => $mode->value,
        ]);

        echo "TRADING_MODE set to: {$mode->value}\n";
        if ($mode === TradingMode::Live) {
            echo "NOTE: Live Toobit orders still require TRADING_ENABLED=true (default false).\n";
            echo "Real orders will NOT be sent until both gates pass.\n";
        }
        if ($mode === TradingMode::Disabled) {
            echo "Trading disabled: no paper or live order execution.\n";
        }

        // Reload is not automatic mid-process; remind user.
        echo "Restart cron/CLI processes to pick up the new mode from .env.\n";

        return 0;
    }

    private function strategies(): int
    {
        $config = $this->app->config();
        $enablement = new StrategyEnablement($config);
        $resolver = $this->app->services()->tradingModeResolver();
        $mode = $resolver->mode()->value;

        echo "=== Strategies (mode={$mode}) ===\n";
        echo sprintf("%-22s %-10s %-10s %-10s\n", 'SLUG', 'CATALOG', 'PAPER', 'LIVE');
        echo str_repeat('-', 56) . "\n";

        foreach (StrategyEnablement::CATALOG as $slug) {
            $global = $enablement->isEnabled($slug) ? 'ON' : 'off';
            $paper = $enablement->isEnabledForMode($slug, 'paper') ? 'ON' : 'off';
            $live = $enablement->isEnabledForMode($slug, 'live') ? 'ON' : 'off';
            echo sprintf("%-22s %-10s %-10s %-10s\n", $slug, $global, $paper, $live);
        }

        return 0;
    }

    private function printModeBanner(): void
    {
        $s = $this->app->services()->tradingModeResolver()->status();
        $banner = sprintf(
            '[MODE=%s | TRADING_ENABLED=%s | KILL=%s]',
            strtoupper($s['mode']),
            $s['trading_enabled'] ? 'true' : 'false',
            $s['kill_switch'] ? 'ON' : 'off'
        );
        echo $banner . PHP_EOL;
    }
}
