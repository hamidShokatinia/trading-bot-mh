<?php

declare(strict_types=1);

namespace TradingBot\Support;

final class Format
{
    public static function price(float $value): string
    {
        $abs = abs($value);

        if ($abs >= 1000) {
            return number_format($value, 2, '.', ',');
        }

        if ($abs >= 1) {
            return number_format($value, 4, '.', ',');
        }

        $formatted = number_format($value, 8, '.', ',');

        return rtrim(rtrim($formatted, '0'), '.');
    }

    public static function percent(float $value, int $decimals = 2): string
    {
        $prefix = $value > 0 ? '+' : '';

        return $prefix . number_format($value, $decimals, '.', '') . '%';
    }

    public static function money(float $value, int $decimals = 2, bool $signed = true): string
    {
        if (!$signed) {
            return '$' . number_format($value, $decimals, '.', ',');
        }

        $prefix = $value > 0 ? '+' : ($value < 0 ? '-' : '');

        return $prefix . '$' . number_format(abs($value), $decimals, '.', ',');
    }

    public static function number(float $value, int $decimals = 2): string
    {
        return number_format($value, $decimals, '.', '');
    }

    public static function duration(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $minutes = (int) round($seconds / 60);

        if ($minutes < 1) {
            return '1 minute';
        }

        if ($minutes === 1) {
            return '1 minute';
        }

        if ($minutes < 120) {
            return $minutes . ' minutes';
        }

        $hours = (int) round($minutes / 60);

        if ($hours === 1) {
            return '1 hour';
        }

        return $hours . ' hours';
    }

    public static function compactAge(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        if ($hours > 0 && $minutes > 0) {
            return $hours . 'h ' . $minutes . 'm';
        }

        if ($hours > 0) {
            return $hours . 'h';
        }

        if ($minutes < 1) {
            return '1m';
        }

        return $minutes . 'm';
    }
}
