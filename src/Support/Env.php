<?php

declare(strict_types=1);

namespace TradingBot\Support;

use RuntimeException;

final class Env
{
    public static function load(string $path, bool $override = false): void
    {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES);

        if ($lines === false) {
            throw new RuntimeException('Unable to read environment file.');
        }

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }

            $separator = strpos($line, '=');

            if ($separator === false) {
                continue;
            }

            $key = trim(substr($line, 0, $separator));
            $value = self::parseValue(trim(substr($line, $separator + 1)));

            if ($key === '') {
                continue;
            }

            if (!$override && self::exists($key)) {
                continue;
            }

            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv($key . '=' . $value);
        }
    }

    public static function exists(string $key): bool
    {
        if (array_key_exists($key, $_ENV) || array_key_exists($key, $_SERVER)) {
            return true;
        }

        $value = getenv($key);

        return $value !== false && $value !== '';
    }

    private static function parseValue(string $value): string
    {
        return self::parseValuePublic($value);
    }

    public static function parseValuePublic(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (
            (str_starts_with($value, '"') && str_ends_with($value, '"'))
            || (str_starts_with($value, "'") && str_ends_with($value, "'"))
        ) {
            return substr($value, 1, -1);
        }

        $comment = strpos($value, ' #');

        if ($comment !== false) {
            $value = rtrim(substr($value, 0, $comment));
        }

        return $value;
    }
}
