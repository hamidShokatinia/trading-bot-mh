<?php

declare(strict_types=1);

namespace TradingBot\Trading;

use TradingBot\Support\Config;
use TradingBot\Support\Helpers;

/**
 * Global emergency stop. When active, no new orders (paper or live).
 */
final class KillSwitch
{
    public const FILENAME = 'emergency_stop';

    public function __construct(
        private readonly string $locksDir,
        private readonly ?Config $config = null,
    ) {
    }

    public function isActive(): bool
    {
        if ($this->envKillSwitch()) {
            return true;
        }

        return is_file($this->path());
    }

    public function engage(string $reason = 'manual'): void
    {
        if (!is_dir($this->locksDir)) {
            mkdir($this->locksDir, 0775, true);
        }

        file_put_contents(
            $this->path(),
            json_encode([
                'engaged_at' => date('c'),
                'reason' => $reason,
            ], JSON_UNESCAPED_SLASHES)
        );
    }

    public function clear(): void
    {
        $path = $this->path();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function path(): string
    {
        return rtrim($this->locksDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::FILENAME;
    }

    private function envKillSwitch(): bool
    {
        if ($this->config !== null) {
            return (bool) $this->config->get('trading.kill_switch', false);
        }

        return Helpers::envBool('KILL_SWITCH', false);
    }
}
