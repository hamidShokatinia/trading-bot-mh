<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use RuntimeException;

/**
 * Writes per-check / per-model JSON artifacts under logs/cursor-position-check/.
 * Kept separate from the positions table and app storage logs.
 */
final class CursorPositionCheckLogger
{
    private readonly string $rootDir;

    public function __construct(string $appRoot, string $relativeLogDir = 'logs/cursor-position-check')
    {
        $relative = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, trim($relativeLogDir, "/\\"));
        if ($relative === '') {
            $relative = 'logs' . DIRECTORY_SEPARATOR . 'cursor-position-check';
        }
        $this->rootDir = rtrim($appRoot, "/\\") . DIRECTORY_SEPARATOR . $relative;
    }

    public function rootDir(): string
    {
        return $this->rootDir;
    }

    public function checkDir(string $fingerprint): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $fingerprint) ?? 'unknown';

        return $this->rootDir . DIRECTORY_SEPARATOR . $safe;
    }

    public function modelDir(string $fingerprint, string $modelLabel): string
    {
        $safeModel = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $modelLabel) ?? 'model';

        return $this->checkDir($fingerprint) . DIRECTORY_SEPARATOR . $safeModel;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function write(string $fingerprint, string $relativePath, array $data): string
    {
        $path = $this->checkDir($fingerprint) . DIRECTORY_SEPARATOR
            . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($relativePath, "/\\"));
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create Cursor check log dir: ' . $dir);
        }

        $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new RuntimeException('Unable to encode Cursor check log JSON.');
        }

        if (file_put_contents($path, $encoded . PHP_EOL) === false) {
            throw new RuntimeException('Unable to write Cursor check log: ' . $path);
        }

        return $path;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function read(string $fingerprint, string $relativePath): ?array
    {
        $path = $this->checkDir($fingerprint) . DIRECTORY_SEPARATOR
            . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($relativePath, "/\\"));
        if (!is_file($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }
}
