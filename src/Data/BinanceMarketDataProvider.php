<?php

declare(strict_types=1);

namespace TradingBot\Data;

use TradingBot\Support\HttpClient;
use TradingBot\Support\Logger;
use RuntimeException;

final class BinanceMarketDataProvider implements MarketDataProvider
{
    private const INTERVALS = ['1m', '5m', '15m', '30m', '1h', '4h', '1d'];

    public function __construct(
        private readonly HttpClient $http,
        private readonly Logger $logger,
        private readonly string $baseUrl = 'https://api.binance.com',
    ) {
    }

    public function getTicker(string $symbol): Ticker
    {
        $symbol = $this->normalizeSymbol($symbol);
        $payload = $this->http->getJson($this->baseUrl . '/api/v3/ticker/price', ['symbol' => $symbol]);

        if (!isset($payload['price']) || !is_numeric($payload['price'])) {
            throw new RuntimeException('Malformed ticker response for ' . $symbol);
        }

        return new Ticker($symbol, (float) $payload['price']);
    }

    public function getTickers(array $symbols): array
    {
        $wanted = [];
        foreach ($symbols as $symbol) {
            $wanted[$this->normalizeSymbol((string) $symbol)] = true;
        }

        $payload = $this->http->getJson($this->baseUrl . '/api/v3/ticker/price');

        if (!isset($payload[0]) || !is_array($payload)) {
            throw new RuntimeException('Malformed tickers response.');
        }

        $tickers = [];

        foreach ($payload as $row) {
            if (!is_array($row) || !isset($row['symbol'], $row['price'])) {
                continue;
            }

            $symbol = strtoupper((string) $row['symbol']);

            if (!isset($wanted[$symbol]) || !is_numeric($row['price'])) {
                continue;
            }

            $tickers[$symbol] = new Ticker($symbol, (float) $row['price']);
        }

        return $tickers;
    }

    public function getCandles(string $symbol, string $timeframe, int $limit, ?int $startTimeMs = null): array
    {
        $symbol = $this->normalizeSymbol($symbol);
        $interval = $this->normalizeInterval($timeframe);
        $limit = max(1, min(1000, $limit));
        $params = [
            'symbol' => $symbol,
            'interval' => $interval,
            'limit' => $limit,
        ];

        if ($startTimeMs !== null) {
            $params['startTime'] = $startTimeMs;
        }

        $payload = $this->http->getJson($this->baseUrl . '/api/v3/klines', $params);

        if ($payload === [] || !isset($payload[0]) || !is_array($payload[0])) {
            throw new RuntimeException('Malformed candles response for ' . $symbol);
        }

        $candles = [];

        foreach ($payload as $row) {
            if (!is_array($row)) {
                $this->logger->warning('Skipping malformed candle', ['symbol' => $symbol]);
                continue;
            }

            try {
                $candles[] = Candle::fromKline($row);
            } catch (\Throwable $exception) {
                $this->logger->warning('Skipping malformed candle', [
                    'symbol' => $symbol,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        if ($candles === []) {
            throw new RuntimeException('No valid candles for ' . $symbol);
        }

        return $candles;
    }

    public function getOrderBook(string $symbol, int $limit = 50): OrderBook
    {
        $symbol = $this->normalizeSymbol($symbol);
        $limit = max(1, min(1000, $limit));
        $payload = $this->http->getJson($this->baseUrl . '/api/v3/depth', [
            'symbol' => $symbol,
            'limit' => $limit,
        ]);

        $bidsRaw = $payload['bids'] ?? null;
        $asksRaw = $payload['asks'] ?? null;
        if (!is_array($bidsRaw) || !is_array($asksRaw)) {
            throw new RuntimeException('Malformed order book response for ' . $symbol);
        }

        return new OrderBook($symbol, $this->mapDepthLevels($bidsRaw), $this->mapDepthLevels($asksRaw));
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

    private function normalizeSymbol(string $symbol): string
    {
        $symbol = strtoupper(trim($symbol));

        if (!preg_match('/^[A-Z0-9]{5,20}$/', $symbol)) {
            throw new \InvalidArgumentException('Invalid market symbol.');
        }

        return $symbol;
    }

    private function normalizeInterval(string $timeframe): string
    {
        $timeframe = strtolower(trim($timeframe));

        if (!in_array($timeframe, self::INTERVALS, true)) {
            throw new \InvalidArgumentException('Unsupported timeframe: ' . $timeframe);
        }

        return $timeframe;
    }
}
