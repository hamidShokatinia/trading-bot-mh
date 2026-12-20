<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use RuntimeException;

/**
 * Writes per-model HTTP request/response artifacts for calls to the Cursor Cloudflare worker.
 * Kept separate from position-check estimate logs.
 */
final class CursorWorkerRequestLogger
{
    private readonly string $rootDir;

    public function __construct(string $appRoot, string $relativeLogDir = 'logs/cursor-worker')
    {
        $relative = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, trim($relativeLogDir, "/\\"));
        if ($relative === '') {
            $relative = 'logs' . DIRECTORY_SEPARATOR . 'cursor-worker';
        }
        $this->rootDir = rtrim($appRoot, "/\\") . DIRECTORY_SEPARATOR . $relative;
    }

    public function rootDir(): string
    {
        return $this->rootDir;
    }

    public function modelDir(string $modelLabel): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $modelLabel) ?? 'unknown';
        if ($safe === '') {
            $safe = 'unknown';
        }

        return $this->rootDir . DIRECTORY_SEPARATOR . $safe;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function write(string $modelLabel, string $filename, array $data): string
    {
        $safeName = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $filename) ?? 'log.json';
        if ($safeName === '' || !str_ends_with(strtolower($safeName), '.json')) {
            $safeName .= '.json';
        }

        $dir = $this->modelDir($modelLabel);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create Cursor worker log dir: ' . $dir);
        }

        $path = $dir . DIRECTORY_SEPARATOR . $safeName;
        $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new RuntimeException('Unable to encode Cursor worker log JSON.');
        }

        if (file_put_contents($path, $encoded . PHP_EOL) === false) {
            throw new RuntimeException('Unable to write Cursor worker log: ' . $path);
        }

        return $path;
    }
}
