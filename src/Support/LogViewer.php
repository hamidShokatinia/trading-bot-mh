<?php

declare(strict_types=1);

namespace TradingBot\Support;

final class LogViewer
{
    public function __construct(
        private readonly string $root,
    ) {
    }

    /**
     * @return array{
     *   entries: list<array<string, mixed>>,
     *   files: list<array{path: string, source: string, bytes: int}>,
     *   limit: int,
     *   level: string,
     *   source: string,
     *   label: string,
     *   book: string
     * }
     */
    public function recent(int $limit = 80, string $level = 'all', string $source = 'all', string $label = 'all', string $book = 'all'): array
    {
        $limit = max(10, min(300, $limit));
        $level = $this->normalizeLevel($level);
        $source = $this->normalizeSource($source);
        $label = $this->normalizeLabel($label);
        $book = $this->normalizeBook($book);
        $collected = $this->collectEntries($level, $source, $label);
        $entries = $collected['entries'];

        if ($book !== 'all') {
            $entries = array_values(array_filter(
                $entries,
                static fn (array $entry): bool => ($entry['book'] ?? 'shared') === $book
            ));
        }

        if (count($entries) > $limit) {
            $entries = array_slice($entries, 0, $limit);
        }

        return [
            'entries' => $entries,
            'files' => $collected['files'],
            'limit' => $limit,
            'level' => $level,
            'source' => $source,
            'label' => $label,
            'book' => $book,
        ];
    }

    /**
     * @return array{
     *   live: array{entries: list<array<string, mixed>>, files: list<array{path: string, source: string, bytes: int}>, limit: int, level: string, source: string, label: string, book: string},
     *   paper: array{entries: list<array<string, mixed>>, files: list<array{path: string, source: string, bytes: int}>, limit: int, level: string, source: string, label: string, book: string},
     *   limit: int,
     *   level: string,
     *   source: string,
     *   label: string
     * }
     */
    public function recentSplit(int $limit = 80, string $level = 'all', string $source = 'all', string $label = 'all'): array
    {
        $limit = max(10, min(300, $limit));
        $level = $this->normalizeLevel($level);
        $source = $this->normalizeSource($source);
        $label = $this->normalizeLabel($label);
        $collected = $this->collectEntries($level, $source, $label);
        $live = [];
        $paper = [];

        foreach ($collected['entries'] as $entry) {
            $entryBook = (string) ($entry['book'] ?? 'shared');
            if ($entryBook === 'live' && count($live) < $limit) {
                $live[] = $entry;
            } elseif ($entryBook === 'paper' && count($paper) < $limit) {
                $paper[] = $entry;
            }
            if (count($live) >= $limit && count($paper) >= $limit) {
                break;
            }
        }

        $meta = [
            'files' => $collected['files'],
            'limit' => $limit,
            'level' => $level,
            'source' => $source,
            'label' => $label,
        ];

        return [
            'live' => $meta + ['entries' => $live, 'book' => 'live'],
            'paper' => $meta + ['entries' => $paper, 'book' => 'paper'],
            'limit' => $limit,
            'level' => $level,
            'source' => $source,
            'label' => $label,
        ];
    }

    private function normalizeLevel(string $level): string
    {
        $level = strtoupper(trim($level));
        if ($level === '' || $level === 'ALL') {
            return 'all';
        }

        return $level;
    }

    private function normalizeSource(string $source): string
    {
        $source = strtolower(trim($source));
        if (!in_array($source, ['all', 'app', 'cron'], true)) {
            return 'all';
        }

        return $source;
    }

    private function normalizeLabel(string $label): string
    {
        $label = strtolower(trim($label));

        return $label === '' ? 'all' : $label;
    }

    private function normalizeBook(string $book): string
    {
        $book = strtolower(trim($book));
        if ($book === 'sim') {
            $book = 'paper';
        }
        if (!in_array($book, ['all', 'live', 'paper'], true)) {
            return 'all';
        }

        return $book;
    }

    /**
     * @return array{entries: list<array<string, mixed>>, files: list<array{path: string, source: string, bytes: int}>}
     */
    private function collectEntries(string $level, string $source, string $label): array
    {
        $files = $this->discoverFiles($source);
        $entries = [];

        foreach ($files as $file) {
            $parsed = $this->parseFile($file['absolute'], $file['source'], $file['label'], 400);

            foreach ($parsed as $entry) {
                if ($level !== 'all' && strtoupper((string) ($entry['level'] ?? '')) !== $level) {
                    continue;
                }
                if ($label !== 'all') {
                    $contextLabel = strtolower((string) (($entry['context']['label'] ?? '') ?: ''));
                    $contextModel = strtolower((string) (($entry['context']['model'] ?? '') ?: ''));
                    $message = (string) ($entry['message'] ?? '');
                    $aiAnalystTouched = $contextLabel === 'ai_analyst'
                        || (!empty($entry['context']['ai_decision']) && $contextLabel !== 'ai_strategy')
                        || stripos($message, 'AI analyst') !== false;
                    $aiStrategyTouched = $contextLabel === 'ai_strategy'
                        || stripos($message, 'AI strategy') !== false;
                    $websocketProbeTouched = $contextLabel === 'websocket_probe'
                        || $contextLabel === 'open_position_ws'
                        || stripos($message, 'WebSocket probe') !== false
                        || stripos($message, 'Open position WebSocket') !== false;
                    if ($label === 'ai_analyst' && !$aiAnalystTouched) {
                        continue;
                    }
                    if ($label === 'ai_strategy' && !$aiStrategyTouched) {
                        continue;
                    }
                    if (($label === 'websocket_probe' || $label === 'open_position_ws') && !$websocketProbeTouched) {
                        continue;
                    }
                    if ($label === 'non_ai' && ($aiAnalystTouched || $aiStrategyTouched || $websocketProbeTouched)) {
                        continue;
                    }
                    $known = [
                        'ai_analyst', 'ai_strategy', 'websocket_probe', 'open_position_ws', 'non_ai',
                    ];
                    if (!in_array($label, $known, true) && $contextLabel !== $label) {
                        continue;
                    }
                }
                $entry['book'] = $this->entryBook($entry);
                $entries[] = $entry;
            }
        }

        return [
            'entries' => $this->sortByTimestampDesc($entries),
            'files' => array_map(static function (array $file): array {
                return [
                    'path' => $file['path'] ?? $file['label'] ?? '',
                    'source' => $file['source'],
                    'bytes' => $file['bytes'],
                ];
            }, $files),
        ];
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function entryBook(array $entry): string
    {
        $context = is_array($entry['context'] ?? null) ? $entry['context'] : [];
        $fromContext = strtolower(trim((string) ($context['book'] ?? $context['mode'] ?? '')));
        if ($fromContext === 'sim') {
            $fromContext = 'paper';
        }
        if (in_array($fromContext, ['live', 'paper'], true)) {
            return $fromContext;
        }

        $experimentKey = strtolower(trim((string) ($context['experiment_key'] ?? '')));
        if (str_starts_with($experimentKey, 'sim:') || $experimentKey === 'sim' || $experimentKey === 'paper') {
            return 'paper';
        }

        if (array_key_exists('exchange_order_id', $context)) {
            return trim((string) $context['exchange_order_id']) !== '' ? 'live' : 'paper';
        }

        $file = strtolower(str_replace('\\', '/', (string) ($entry['file'] ?? '')));
        $base = basename($file);
        if (str_starts_with($base, 'live-')) {
            return 'live';
        }
        if (str_starts_with($base, 'paper-')) {
            return 'paper';
        }

        return 'shared';
    }

    /**
     * @return list<array{absolute: string, label: string, source: string, bytes: int}>
     */
    private function discoverFiles(string $source): array
    {
        $out = [];

        if ($source === 'all' || $source === 'app') {
            $dir = $this->root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
            $out = array_merge($out, $this->filesInDirectory($dir, 'app', 'storage/logs/'));
        }

        if ($source === 'all' || $source === 'cron') {
            $dir = $this->root . DIRECTORY_SEPARATOR . 'cron';
            $out = array_merge($out, $this->filesInDirectory($dir, 'cron', 'cron/', true));
        }

        $out = $this->sortFilesByMtimeDesc($out);
        $sliced = array_slice($out, 0, 80);

        return array_map(static function (array $row): array {
            unset($row['mtime']);

            return $row;
        }, $sliced);
    }



    /**
     * @return list<array{absolute: string, label: string, source: string, bytes: int, mtime: int}>
     */
    private function filesInDirectory(string $dir, string $source, string $prefix, bool $cronStyle = false): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $files = [];
        $handle = opendir($dir);
        if ($handle === false) {
            return [];
        }

        while (($name = readdir($handle)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            if (!is_file($path) || !is_readable($path)) {
                continue;
            }

            $lower = strtolower($name);
            if ($cronStyle) {
                if (
                    $lower !== 'error_log'
                    && !str_ends_with($lower, '.log')
                    && !str_ends_with($lower, '.txt')
                    && !str_contains($lower, 'error')
                ) {
                    continue;
                }
                if (str_ends_with($lower, '.php')) {
                    continue;
                }
            } elseif (!str_ends_with($lower, '.log')) {
                continue;
            }

            $files[] = [
                'absolute' => $path,
                'label' => $prefix . $name,
                'source' => $source,
                'bytes' => (int) filesize($path),
                'mtime' => (int) filemtime($path),
            ];
        }

        closedir($handle);

        return $files;
    }



    /**
     * @return list<array<string, mixed>>
     */
    private function parseFile(string $path, string $source, string $label, int $maxLines): array
    {
        $lines = $this->tailLines($path, $maxLines);
        $entries = [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $json = json_decode($line, true);
            if (is_array($json) && isset($json['message'])) {
                $entries[] = [
                    'ts' => (string) ($json['ts'] ?? ''),
                    'level' => strtoupper((string) ($json['level'] ?? 'INFO')),
                    'message' => (string) $json['message'],
                    'context' => is_array($json['context'] ?? null) ? $json['context'] : [],
                    'source' => $source,
                    'file' => $label,
                    'format' => 'json',
                ];
                continue;
            }

            if (preg_match('/^\[([^\]]+)\]\s*(.*)$/s', $line, $matches) === 1) {
                $body = trim($matches[2]);
                $level = 'INFO';
                if (stripos($body, 'fatal') !== false || stripos($body, 'error') !== false) {
                    $level = 'ERROR';
                } elseif (stripos($body, 'warning') !== false) {
                    $level = 'WARNING';
                }

                $entries[] = [
                    'ts' => $this->normalizeBracketTs($matches[1]),
                    'level' => $level,
                    'message' => $body !== '' ? $body : $line,
                    'context' => [],
                    'source' => $source,
                    'file' => $label,
                    'format' => 'raw',
                ];
                continue;
            }

            $entries[] = [
                'ts' => '',
                'level' => stripos($line, 'error') !== false ? 'ERROR' : 'INFO',
                'message' => $line,
                'context' => [],
                'source' => $source,
                'file' => $label,
                'format' => 'raw',
            ];
        }

        return $entries;
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private function sortByTimestampDesc(array $entries): array
    {
        usort($entries, static function (array $a, array $b): int {
            return strcmp((string) ($b['ts'] ?? ''), (string) ($a['ts'] ?? ''));
        });

        return $entries;
    }

    /**
     * @param list<array{absolute: string, label: string, source: string, bytes: int, mtime: int}> $files
     * @return list<array{absolute: string, label: string, source: string, bytes: int, mtime: int}>
     */
    private function sortFilesByMtimeDesc(array $files): array
    {
        usort($files, static function (array $a, array $b): int {
            return ($b['mtime'] <=> $a['mtime']);
        });

        return $files;
    }

    private function normalizeBracketTs(string $raw): string
    {
        $raw = trim($raw);
        if (preg_match('/^(\d{2})-([A-Za-z]{3})-(\d{4})\s+(\d{2}:\d{2}:\d{2})/', $raw, $m) === 1) {
            $months = [
                'Jan' => '01', 'Feb' => '02', 'Mar' => '03', 'Apr' => '04',
                'May' => '05', 'Jun' => '06', 'Jul' => '07', 'Aug' => '08',
                'Sep' => '09', 'Oct' => '10', 'Nov' => '11', 'Dec' => '12',
            ];
            $month = $months[$m[2]] ?? '01';

            return $m[3] . '-' . $month . '-' . $m[1] . ' ' . $m[4];
        }

        return $raw;
    }

    /**
     * @return list<string>
     */
    private function tailLines(string $path, int $maxLines): array
    {
        $maxLines = max(1, $maxLines);
        $size = filesize($path);
        if ($size === false || $size === 0) {
            return [];
        }

        $fh = fopen($path, 'rb');
        if ($fh === false) {
            return [];
        }

        $buffer = '';
        $chunk = 8192;
        $pos = $size;

        while ($pos > 0 && substr_count($buffer, "\n") <= $maxLines) {
            $read = min($chunk, $pos);
            $pos -= $read;
            fseek($fh, $pos);
            $buffer = fread($fh, $read) . $buffer;
            if ($buffer === false) {
                fclose($fh);

                return [];
            }
        }

        fclose($fh);

        $lines = preg_split("/\r\n|\n|\r/", $buffer) ?: [];
        $lines = array_values(array_filter($lines, static fn (string $line): bool => trim($line) !== ''));

        if (count($lines) > $maxLines) {
            $lines = array_slice($lines, -$maxLines);
        }

        return $lines;
    }
}
