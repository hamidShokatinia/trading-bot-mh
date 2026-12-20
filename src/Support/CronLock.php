<?php

declare(strict_types=1);

namespace TradingBot\Support;

final class CronLock
{
    private array $handles = [];

    public function __construct(private readonly string $directory)
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0755, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Unable to create lock directory.');
        }
    }

    public function acquire(string $name, int $ttlSeconds = 180): bool
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . preg_replace('/[^a-z0-9_-]/i', '_', $name) . '.lock';
        $handle = fopen($path, 'c+');

        if ($handle === false) {
            return false;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }

        ftruncate($handle, 0);
        fwrite($handle, (string) (time() + $ttlSeconds));
        fflush($handle);

        $this->handles[$name] = $handle;

        return true;
    }

    public function release(string $name): void
    {
        if (!isset($this->handles[$name])) {
            return;
        }

        $handle = $this->handles[$name];
        unset($this->handles[$name]);

        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
