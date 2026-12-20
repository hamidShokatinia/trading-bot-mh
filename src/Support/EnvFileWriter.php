<?php

declare(strict_types=1);

namespace TradingBot\Support;

use RuntimeException;

final class EnvFileWriter
{
    public function __construct(private readonly string $path)
    {
    }

    public function path(): string
    {
        return $this->path;
    }

    public function readValues(array $keys): array
    {
        $lines = $this->readLines();
        $values = [];

        foreach ($keys as $key) {
            $values[$key] = $this->findValue($lines, $key);
        }

        return $values;
    }

    public function updateValues(array $changes): void
    {
        if ($changes === []) {
            return;
        }

        if (!is_file($this->path)) {
            throw new RuntimeException('.env file not found.');
        }

        if (!is_writable($this->path)) {
            throw new RuntimeException('.env file is not writable.');
        }

        $lines = $this->readLines();
        $seen = [];

        foreach ($lines as $index => $line) {
            $parsed = $this->parseAssignmentLine($line);

            if ($parsed === null) {
                continue;
            }

            [$key, , $comment] = $parsed;

            if (!array_key_exists($key, $changes)) {
                continue;
            }

            $lines[$index] = $key . '=' . $this->formatValue((string) $changes[$key]) . ($comment !== '' ? ' ' . $comment : '');
            $seen[$key] = true;
        }

        foreach ($changes as $key => $value) {
            if (isset($seen[$key])) {
                continue;
            }

            $lines[] = $key . '=' . $this->formatValue((string) $value);
        }

        $backup = $this->path . '.bak.' . date('YmdHis');
        if (!copy($this->path, $backup)) {
            throw new RuntimeException('Unable to create .env backup.');
        }

        $content = implode(PHP_EOL, $lines);
        if ($content !== '' && !str_ends_with($content, PHP_EOL)) {
            $content .= PHP_EOL;
        }

        if (file_put_contents($this->path, $content, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write .env file.');
        }
    }

    private function readLines(): array
    {
        if (!is_file($this->path) || !is_readable($this->path)) {
            throw new RuntimeException('.env file not readable.');
        }

        $lines = file($this->path, FILE_IGNORE_NEW_LINES);

        if ($lines === false) {
            throw new RuntimeException('Unable to read .env file.');
        }

        return $lines;
    }

    private function findValue(array $lines, string $key): string
    {
        foreach ($lines as $line) {
            $parsed = $this->parseAssignmentLine($line);

            if ($parsed !== null && $parsed[0] === $key) {
                return Env::parseValuePublic($parsed[1]);
            }
        }

        return '';
    }

    private function parseAssignmentLine(string $line): ?array
    {
        $trimmed = trim($line);

        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            return null;
        }

        if (str_starts_with($trimmed, 'export ')) {
            $trimmed = trim(substr($trimmed, 7));
        }

        $separator = strpos($trimmed, '=');

        if ($separator === false) {
            return null;
        }

        $key = trim(substr($trimmed, 0, $separator));
        $rawValue = trim(substr($trimmed, $separator + 1));
        $comment = '';

        if ($rawValue !== '' && $rawValue[0] !== '"' && $rawValue[0] !== "'") {
            $inline = strpos($rawValue, ' #');

            if ($inline !== false) {
                $comment = trim(substr($rawValue, $inline + 1));
                $rawValue = rtrim(substr($rawValue, 0, $inline));
            }
        }

        if ($key === '') {
            return null;
        }

        return [$key, $rawValue, $comment];
    }

    private function formatValue(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (preg_match('/[\s#,=#]/', $value) === 1) {
            return '"' . str_replace('"', '\\"', $value) . '"';
        }

        return $value;
    }
}
