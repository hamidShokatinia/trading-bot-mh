<?php

declare(strict_types=1);

namespace TradingBot\Support;

final class Helpers
{
    public static function env(string $key, mixed $default = null): mixed
    {
        foreach ([
            array_key_exists($key, $_ENV) ? $_ENV[$key] : null,
            array_key_exists($key, $_SERVER) ? $_SERVER[$key] : null,
            getenv($key),
        ] as $value) {
            if ($value === false || $value === null) {
                continue;
            }

            if (is_string($value) && trim($value) === '') {
                continue;
            }

            return $value;
        }

        return $default;
    }

    public static function envDefined(string $key): bool
    {
        return array_key_exists($key, $_ENV) || array_key_exists($key, $_SERVER);
    }

    public static function envString(string $key, string $default = ''): string
    {
        $value = self::env($key, $default);

        return is_string($value) ? $value : (string) $value;
    }

    public static function envBool(string $key, bool $default = false): bool
    {
        $value = self::env($key);

        if ($value === null) {
            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        $normalized = strtolower(trim((string) $value));

        return match ($normalized) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => $default,
        };
    }

    public static function envInt(string $key, int $default = 0): int
    {
        $value = self::env($key);

        if ($value === null || !is_numeric($value)) {
            return $default;
        }

        return (int) $value;
    }

    public static function envFloat(string $key, float $default = 0.0): float
    {
        $value = self::env($key);

        if ($value === null || !is_numeric($value)) {
            return $default;
        }

        return (float) $value;
    }

    public static function envList(string $key, array $default = []): array
    {
        $value = self::env($key);

        if ($value === null) {
            return $default;
        }

        if (is_array($value)) {
            return array_values(array_filter(array_map('trim', $value), static fn (string $item): bool => $item !== ''));
        }

        $items = array_map('trim', explode(',', (string) $value));

        return array_values(array_filter($items, static fn (string $item): bool => $item !== ''));
    }
}
