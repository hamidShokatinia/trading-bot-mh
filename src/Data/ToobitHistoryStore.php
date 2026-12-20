<?php

declare(strict_types=1);

namespace TradingBot\Data;

final class ToobitHistoryStore
{
    public function __construct(
        private readonly KlineHistorySource $toobit,
        private readonly string $directory,
        private readonly int $pauseMicroseconds = 150000,
    ) {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Unable to create Toobit history directory.');
        }
    }

    /**
     * @return Candle[]
     */
    public function load(string $symbol, string $timeframe = '5m'): array
    {
        $path = $this->path($symbol, $timeframe);
        if (!is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded) || !isset($decoded['candles']) || !is_array($decoded['candles'])) {
            return [];
        }

        $out = [];
        foreach ($decoded['candles'] as $row) {
            if (!is_array($row) || !isset($row['open_time'])) {
                continue;
            }
            $out[] = Candle::fromArray($row);
        }

        usort($out, static fn (Candle $a, Candle $b): int => $a->openTime <=> $b->openTime);

        return $out;
    }

    /**
     * @param Candle[] $candles
     */
    public function save(string $symbol, string $timeframe, array $candles): void
    {
        $merged = $this->uniqueSorted(array_merge($this->load($symbol, $timeframe), $candles));
        $dir = dirname($this->path($symbol, $timeframe));
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents(
            $this->path($symbol, $timeframe),
            json_encode([
                'symbol' => strtoupper($symbol),
                'timeframe' => $timeframe,
                'updated_at' => gmdate('c'),
                'count' => count($merged),
                'candles' => array_map(static fn (Candle $c): array => $c->toArray(), $merged),
            ], JSON_UNESCAPED_SLASHES)
        );
    }

    /**
     * @param list<array<int|string, mixed>> $rows
     * @return Candle[]
     */
    public function importRaw(string $symbol, string $timeframe, array $rows): array
    {
        $candles = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            try {
                $candles[] = Candle::fromKline($row);
            } catch (\Throwable) {
                if (isset($row['open_time'])) {
                    try {
                        $candles[] = Candle::fromArray($row);
                    } catch (\Throwable) {
                        continue;
                    }
                }
            }
        }

        if ($candles !== []) {
            $this->save($symbol, $timeframe, $candles);
        }

        return $this->load($symbol, $timeframe);
    }

    /**
     * @param list<string> $symbols
     * @return array<string, Candle[]>
     */
    public function loadOrFetch(array $symbols, string $timeframe, int $days, ?string $seedDir = null, bool $fetchMissing = true): array
    {
        $out = [];
        foreach ($symbols as $symbol) {
            $symbol = strtoupper((string) $symbol);
            if ($seedDir !== null) {
                $this->seedFromRawPath($symbol, $timeframe, $seedDir . DIRECTORY_SEPARATOR . $symbol . '.json');
            }
            $out[$symbol] = $this->history($symbol, $timeframe, $days, $fetchMissing);
        }

        return $out;
    }

    public function seedFromRawPath(string $symbol, string $timeframe, string $path): int
    {
        if (!is_file($path)) {
            return 0;
        }

        $raw = (string) file_get_contents($path);
        $start = strpos($raw, '[');
        $decoded = json_decode($start === false ? $raw : substr($raw, $start), true);
        if (!is_array($decoded)) {
            return 0;
        }
        $rows = isset($decoded['candles']) && is_array($decoded['candles']) ? $decoded['candles'] : $decoded;
        $before = count($this->load($symbol, $timeframe));
        $this->importRaw($symbol, $timeframe, $rows);

        return count($this->load($symbol, $timeframe)) - $before;
    }

    public function history(string $symbol, string $timeframe, int $days, bool $fetchMissing = true, ?int $nowMs = null): array
    {
        $days = max(1, $days);
        $to = $nowMs ?? (int) floor(microtime(true) * 1000);
        $from = $to - ($days * 86_400_000);
        $cached = $this->load($symbol, $timeframe);

        if ($fetchMissing) {
            try {
                $this->fillGaps($symbol, $timeframe, $from, $to, $cached);
                $cached = $this->load($symbol, $timeframe);
            } catch (\Throwable) {
                $cached = $this->load($symbol, $timeframe);
            }
        }

        return array_values(array_filter(
            $cached,
            static fn (Candle $c): bool => $c->openTime >= $from && $c->openTime <= $to
        ));
    }

    public function extendBounded(string $symbol, string $timeframe, int $maxPages = 8): int
    {
        $before = count($this->load($symbol, $timeframe));
        $interval = $this->toobit->intervalMilliseconds($timeframe);
        $to = (int) floor(microtime(true) * 1000);
        $cached = $this->load($symbol, $timeframe);
        try {
            if ($cached === []) {
                $this->fetchBounded($symbol, $timeframe, $to - (14 * 86_400_000), $to, $interval, $maxPages, false);
            } else {
                $first = $cached[0]->openTime;
                $last = $cached[array_key_last($cached)]->openTime;
                $this->fetchBounded($symbol, $timeframe, max(0, $first - ($maxPages * 1000 * $interval)), $first - 1, $interval, $maxPages, true);
                $this->fetchBounded($symbol, $timeframe, $last + $interval, $to, $interval, $maxPages, false);
            }
        } catch (\Throwable) {
        }

        return count($this->load($symbol, $timeframe)) - $before;
    }

    private function fetchBounded(
        string $symbol,
        string $timeframe,
        int $fromMs,
        int $toMs,
        int $interval,
        int $maxPages,
        bool $backward
    ): void {
        $guard = 0;
        $cursor = $backward ? $toMs : $fromMs;
        while ($guard < $maxPages) {
            $guard++;
            if ($backward && $cursor <= $fromMs) {
                break;
            }
            if (!$backward && $cursor >= $toMs) {
                break;
            }
            $page = $backward
                ? $this->toobit->getKlines($symbol, $timeframe, 1000, $fromMs, $cursor)
                : $this->toobit->getKlines($symbol, $timeframe, 1000, $cursor, $toMs);
            if ($page === []) {
                break;
            }
            $this->save($symbol, $timeframe, $page);
            if ($backward) {
                $next = $page[0]->openTime - 1;
                if ($next >= $cursor) {
                    break;
                }
                $cursor = $next;
            } else {
                $last = $page[array_key_last($page)];
                $next = $last->openTime + $interval;
                if ($next <= $cursor) {
                    break;
                }
                $cursor = $next;
            }
            if (count($page) < 1000) {
                break;
            }
            usleep($this->pauseMicroseconds);
        }
    }

    public function coverageDays(string $symbol, string $timeframe = '5m'): float
    {
        $candles = $this->load($symbol, $timeframe);
        if (count($candles) < 2) {
            return 0.0;
        }

        $first = $candles[0];
        $last = $candles[array_key_last($candles)];

        return max(0.0, ($last->closeTime - $first->openTime) / 86_400_000);
    }

    /**
     * @param Candle[] $cached
     */
    private function fillGaps(string $symbol, string $timeframe, int $fromMs, int $toMs, array $cached): void
    {
        $interval = $this->toobit->intervalMilliseconds($timeframe);
        if ($cached !== []) {
            $first = $cached[0]->openTime;
            $last = $cached[array_key_last($cached)]->openTime;
            if ($first - $fromMs > $interval) {
                $this->fetchBackward($symbol, $timeframe, $fromMs, min($first - 1, $toMs), $interval);
            }
            if ($toMs - $last > $interval) {
                $this->fetchForward($symbol, $timeframe, $last + $interval, $toMs, $interval);
            }

            return;
        }

        $this->fetchBackward($symbol, $timeframe, $fromMs, $toMs, $interval);
        $cached = $this->load($symbol, $timeframe);
        if ($cached === []) {
            $this->fetchForward($symbol, $timeframe, $fromMs, $toMs, $interval);
        }
    }

    private function fetchBackward(string $symbol, string $timeframe, int $fromMs, int $toMs, int $interval): void
    {
        $cursorEnd = $toMs;
        $guard = 0;

        while ($cursorEnd > $fromMs && $guard < 200) {
            $guard++;
            $page = $this->toobit->getKlines($symbol, $timeframe, 1000, $fromMs, $cursorEnd);
            if ($page === []) {
                break;
            }
            $this->save($symbol, $timeframe, $page);
            $first = $page[0];
            $nextEnd = $first->openTime - 1;
            if ($nextEnd >= $cursorEnd) {
                break;
            }
            $cursorEnd = $nextEnd;
            if (count($page) < 1000) {
                break;
            }
            usleep($this->pauseMicroseconds);
        }
    }

    private function fetchForward(string $symbol, string $timeframe, int $fromMs, int $toMs, int $interval): void
    {
        $cursor = $fromMs;
        $guard = 0;

        while ($cursor < $toMs && $guard < 200) {
            $guard++;
            $page = $this->toobit->getKlines($symbol, $timeframe, 1000, $cursor, $toMs);
            if ($page === []) {
                break;
            }
            $this->save($symbol, $timeframe, $page);
            $last = $page[array_key_last($page)];
            $next = $last->openTime + $interval;
            if ($next <= $cursor) {
                break;
            }
            $cursor = $next;
            if (count($page) < 1000) {
                break;
            }
            usleep($this->pauseMicroseconds);
        }
    }

    /**
     * @param Candle[] $candles
     * @return Candle[]
     */
    private function uniqueSorted(array $candles): array
    {
        $byTime = [];
        foreach ($candles as $candle) {
            if (!$candle instanceof Candle) {
                continue;
            }
            $byTime[$candle->openTime] = $candle;
        }
        ksort($byTime, SORT_NUMERIC);

        return array_values($byTime);
    }

    private function path(string $symbol, string $timeframe): string
    {
        return $this->directory
            . DIRECTORY_SEPARATOR
            . strtolower($timeframe)
            . DIRECTORY_SEPARATOR
            . strtoupper($symbol)
            . '.json';
    }
}
