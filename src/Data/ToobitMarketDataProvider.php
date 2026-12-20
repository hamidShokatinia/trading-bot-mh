<?php

declare(strict_types=1);

namespace TradingBot\Data;

use TradingBot\Exchange\ToobitSymbol;
use TradingBot\Support\HttpClient;
use TradingBot\Support\Logger;
use RuntimeException;

final class ToobitMarketDataProvider implements MarketDataProvider, KlineHistorySource
{
    private const INTERVALS = ['1m', '3m', '5m', '15m', '30m', '1h', '2h', '4h', '6h', '8h', '12h', '1d', '1w', '1M'];

    public function __construct(
        private readonly HttpClient $http,
        private readonly Logger $logger,
        private readonly string $baseUrl = 'https://api.toobit.com',
    ) {
    }

    public function getTicker(string $symbol): Ticker
    {
        $spot = $this->canonicalSpot($symbol);
        $futures = ToobitSymbol::toFutures($spot);
        $payload = $this->unwrap($this->http->getJson($this->baseUrl . '/quote/v1/ticker/price', ['symbol' => $futures]));
        $row = $this->firstTickerRow($payload, $futures);

        if ($row === null) {
            throw new RuntimeException('Malformed ticker response for ' . $spot);
        }

        return new Ticker($spot, $row->price);
    }

    public function getTickers(array $symbols): array
    {
        $wanted = [];
        foreach ($symbols as $symbol) {
            $wanted[$this->canonicalSpot((string) $symbol)] = true;
        }

        try {
            $payload = $this->unwrap($this->http->getJson($this->baseUrl . '/quote/v1/ticker/price'));
            $rows = $this->tickerRows($payload);
        } catch (\Throwable) {
            $rows = [];
        }

        if ($rows === []) {
            $tickers = [];
            foreach (array_keys($wanted) as $symbol) {
                try {
                    $tickers[$symbol] = $this->getTicker($symbol);
                } catch (\Throwable) {
                    continue;
                }
            }

            return $tickers;
        }

        $tickers = [];

        foreach ($rows as $ticker) {
            $spot = ToobitSymbol::toSpot($ticker->symbol);
            if (isset($wanted[$spot])) {
                $tickers[$spot] = new Ticker($spot, $ticker->price);
            }
        }

        return $tickers;
    }

    public function getCandles(string $symbol, string $timeframe, int $limit, ?int $startTimeMs = null): array
    {
        return $this->getKlines($symbol, $timeframe, $limit, $startTimeMs, null);
    }

    public function getOrderBook(string $symbol, int $limit = 50): OrderBook
    {
        $spot = $this->canonicalSpot($symbol);
        $futures = ToobitSymbol::toFutures($spot);
        $limit = max(1, min(1000, $limit));
        $payload = $this->unwrap($this->http->getJson($this->baseUrl . '/quote/v1/depth', [
            'symbol' => $futures,
            'limit' => $limit,
        ]));

        $bidsRaw = $payload['b'] ?? $payload['bids'] ?? [];
        $asksRaw = $payload['a'] ?? $payload['asks'] ?? [];
        if (!is_array($bidsRaw) || !is_array($asksRaw)) {
            throw new RuntimeException('Malformed order book response for ' . $spot);
        }

        return new OrderBook($spot, $this->mapDepthLevels($bidsRaw), $this->mapDepthLevels($asksRaw));
    }

    /**
     * Public funding rate for perpetual (best-effort; returns null on failure).
     */
    public function getFundingRate(string $symbol): ?float
    {
        $spot = $this->canonicalSpot($symbol);
        $futures = ToobitSymbol::toFutures($spot);
        $paths = [
            '/api/v1/futures/fundingRate',
            '/quote/v1/premiumIndex',
        ];

        foreach ($paths as $path) {
            try {
                $payload = $this->unwrap($this->http->getJson($this->baseUrl . $path, [
                    'symbol' => $futures,
                ]));
                $rate = $payload['fundingRate']
                    ?? $payload['lastFundingRate']
                    ?? $payload['rate']
                    ?? null;
                if (is_array($payload) && isset($payload[0]) && is_array($payload[0])) {
                    $rate = $payload[0]['fundingRate'] ?? $payload[0]['lastFundingRate'] ?? $rate;
                }
                if (is_numeric($rate)) {
                    return (float) $rate;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }

    /**
     * @param list<mixed> $rows
     * @return list<array{price: float, size: float}>
     */
    private function mapDepthLevels(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row[0], $row[1]) || !is_numeric($row[0]) || !is_numeric($row[1])) {
                continue;
            }
            $out[] = [
                'price' => (float) $row[0],
                'size' => (float) $row[1],
            ];
        }

        return $out;
    }

    public function getKlines(
        string $symbol,
        string $timeframe,
        int $limit,
        ?int $startTimeMs = null,
        ?int $endTimeMs = null
    ): array {
        $spot = $this->canonicalSpot($symbol);
        $futures = ToobitSymbol::toFutures($spot);
        $interval = $this->normalizeInterval($timeframe);
        $limit = max(1, min(1000, $limit));
        $params = [
            'symbol' => $futures,
            'interval' => $interval,
            'limit' => $limit,
        ];

        if ($startTimeMs !== null) {
            $params['startTime'] = $startTimeMs;
        }
        if ($endTimeMs !== null) {
            $params['endTime'] = $endTimeMs;
        }

        $windowed = $startTimeMs !== null || $endTimeMs !== null;

        try {
            $payload = $this->unwrap($this->http->getJson($this->baseUrl . '/quote/v1/klines', $params));
        } catch (\Throwable $exception) {
            if ($windowed) {
                $this->logger->warning('Paginated kline request failed', [
                    'symbol' => $spot,
                    'futures_symbol' => $futures,
                    'error' => $exception->getMessage(),
                ]);

                return [];
            }
            throw $exception;
        }

        if (($payload === [] || !isset($payload[0]) || !is_array($payload[0])) && !$windowed) {
            $payload = $this->unwrap($this->http->getJson($this->baseUrl . '/quote/v1/klines', [
                'symbol' => $futures,
                'interval' => $interval,
                'limit' => $limit,
            ]));
        }

        if ($payload === [] || !isset($payload[0]) || !is_array($payload[0])) {
            if ($windowed) {
                return [];
            }
            throw new RuntimeException('Malformed candles response for ' . $spot);
        }

        $candles = [];

        foreach ($payload as $row) {
            if (!is_array($row)) {
                $this->logger->warning('Skipping malformed candle', ['symbol' => $spot]);
                continue;
            }

            try {
                $candles[] = Candle::fromKline($row);
            } catch (\Throwable $exception) {
                $this->logger->warning('Skipping malformed candle', [
                    'symbol' => $spot,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $candles = array_values(array_filter(
            $candles,
            static function (Candle $candle) use ($startTimeMs, $endTimeMs): bool {
                if ($startTimeMs !== null && $candle->openTime < $startTimeMs) {
                    return false;
                }
                if ($endTimeMs !== null && $candle->openTime > $endTimeMs) {
                    return false;
                }

                return true;
            }
        ));

        if ($candles === []) {
            if ($windowed) {
                return [];
            }
            throw new RuntimeException('No valid candles for ' . $spot);
        }

        usort($candles, static fn (Candle $a, Candle $b): int => $a->openTime <=> $b->openTime);

        return $candles;
    }

    public function intervalMilliseconds(string $interval): int
    {
        $interval = $this->normalizeInterval($interval);

        return match ($interval) {
            '1m' => 60_000,
            '3m' => 180_000,
            '5m' => 300_000,
            '15m' => 900_000,
            '30m' => 1_800_000,
            '1h' => 3_600_000,
            '2h' => 7_200_000,
            '4h' => 14_400_000,
            '6h' => 21_600_000,
            '8h' => 28_800_000,
            '12h' => 43_200_000,
            '1d' => 86_400_000,
            '1w' => 604_800_000,
            '1M' => 2_592_000_000,
            default => 300_000,
        };
    }

    private function unwrap(array $payload): array
    {
        foreach (['data', 'result', 'klines', 'ticks'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                return $payload[$key];
            }
        }

        return $payload;
    }

    private function firstTickerRow(array $payload, string $futuresSymbol): ?Ticker
    {
        $spot = ToobitSymbol::toSpot($futuresSymbol);

        foreach ($this->tickerRows($payload) as $ticker) {
            $rowSpot = ToobitSymbol::toSpot($ticker->symbol);
            if ($ticker->symbol === $futuresSymbol || $rowSpot === $spot || $ticker->symbol === $spot) {
                return $ticker;
            }
        }

        $rows = $this->tickerRows($payload);

        return $rows[0] ?? null;
    }

    private function tickerRows(array $payload): array
    {
        if (isset($payload['s']) && (isset($payload['p']) || isset($payload['c']))) {
            $price = $payload['p'] ?? $payload['c'];
            if (is_numeric($price)) {
                return [new Ticker(strtoupper((string) $payload['s']), (float) $price)];
            }
        }

        if (isset($payload['symbol'], $payload['price']) && is_numeric($payload['price'])) {
            return [new Ticker(strtoupper((string) $payload['symbol']), (float) $payload['price'])];
        }

        if (!isset($payload[0]) || !is_array($payload[0])) {
            return [];
        }

        $tickers = [];

        foreach ($payload as $row) {
            if (!is_array($row)) {
                continue;
            }

            $symbol = $row['s'] ?? $row['symbol'] ?? null;
            $price = $row['p'] ?? $row['c'] ?? $row['price'] ?? null;

            if (!is_string($symbol) && !is_numeric($symbol)) {
                continue;
            }

            if (!is_numeric($price)) {
                continue;
            }

            $tickers[] = new Ticker(strtoupper((string) $symbol), (float) $price);
        }

        return $tickers;
    }

    private function canonicalSpot(string $symbol): string
    {
        $symbol = strtoupper(trim($symbol));

        if ($symbol === '') {
            throw new \InvalidArgumentException('Invalid market symbol.');
        }

        if (str_contains($symbol, '-SWAP-')) {
            return ToobitSymbol::toSpot($symbol);
        }

        if (!preg_match('/^[A-Z0-9]{5,30}$/', $symbol)) {
            throw new \InvalidArgumentException('Invalid market symbol.');
        }

        return $symbol;
    }

    private function normalizeInterval(string $timeframe): string
    {
        $timeframe = trim($timeframe);

        if (in_array($timeframe, self::INTERVALS, true)) {
            return $timeframe;
        }

        $timeframe = strtolower($timeframe);

        if (!in_array($timeframe, self::INTERVALS, true)) {
            throw new \InvalidArgumentException('Unsupported timeframe: ' . $timeframe);
        }

        return $timeframe;
    }
}
