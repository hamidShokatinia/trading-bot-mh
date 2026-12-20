<?php

declare(strict_types=1);

namespace TradingBot\Data;

final class FileMarketCache
{
    public function __construct(private readonly string $directory)
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0755, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Unable to create cache directory.');
        }
    }

    public function get(string $key): ?array
    {
        $path = $this->path($key);

        if (!is_file($path)) {
            return null;
        }

        $raw = file_get_contents($path);

        if ($raw === false) {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (!is_array($decoded) || !isset($decoded['expires_at'], $decoded['payload'])) {
            return null;
        }

        if ((int) $decoded['expires_at'] < time()) {
            @unlink($path);

            return null;
        }

        return is_array($decoded['payload']) ? $decoded['payload'] : null;
    }

    public function set(string $key, array $payload, int $ttlSeconds): void
    {
        $record = [
            'expires_at' => time() + max(1, $ttlSeconds),
            'payload' => $payload,
        ];

        file_put_contents(
            $this->path($key),
            json_encode($record, JSON_UNESCAPED_SLASHES),
            LOCK_EX
        );
    }

    private function path(string $key): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
    }
}
