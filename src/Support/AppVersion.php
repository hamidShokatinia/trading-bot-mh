<?php

declare(strict_types=1);

namespace TradingBot\Support;

final class AppVersion
{
    /**
     * @return array{version: string, build_date: string, build_dotted: string}
     */
    public static function current(?string $root = null): array
    {
        $root ??= dirname(__DIR__, 2);
        $version = '3.7.0';
        $buildDate = '2026-12-20';
        $path = $root . DIRECTORY_SEPARATOR . 'VERSION';

        if (is_file($path)) {
            $lines = preg_split('/\R/', (string) file_get_contents($path)) ?: [];
            $rawVersion = trim((string) ($lines[0] ?? ''));
            $rawBuild = trim((string) ($lines[1] ?? ''));
            if (preg_match('/^\d+\.\d+\.\d+$/', $rawVersion) === 1) {
                $version = $rawVersion;
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawBuild) === 1) {
                $buildDate = $rawBuild;
            }
        }

        return [
            'version' => $version,
            'build_date' => $buildDate,
            'build_dotted' => str_replace('-', '.', $buildDate),
        ];
    }
}
