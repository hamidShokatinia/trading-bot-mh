<?php

declare(strict_types=1);

namespace TradingBot\Data;

final class CachedMarketDataProvider implements MarketDataProvider
{
    public function __construct(
        private readonly MarketDataProvider $inner,
        private readonly FileMarketCache $cache,
        private readonly int $ttlSeconds = 20,
    ) {
    }

    public function getTicker(string $symbol): Ticker
    {
        $key = 'ticker:' . strtoupper($symbol);
        $cached = $this->cache->get($key);

        if (is_array($cached) && isset($cached['symbol'], $cached['price'])) {
            return new Ticker((string) $cached['symbol'], (float) $cached['price'], isset($cached['volume24h']) ? (float) $cached['volume24h'] : null);
        }

        $ticker = $this->inner->getTicker($symbol);
        $this->cache->set($key, [
            'symbol' => $ticker->symbol,
            'price' => $ticker->price,
            'volume24h' => $ticker->volume24h,
        ], $this->ttlSeconds);

        return $ticker;
    }

    public function getTickers(array $symbols): array
    {
        $tickers = $this->inner->getTickers($symbols);

        foreach ($tickers as $ticker) {
            $this->cache->set('ticker:' . $ticker->symbol, [
                'symbol' => $ticker->symbol,
                'price' => $ticker->price,
                'volume24h' => $ticker->volume24h,
            ], $this->ttlSeconds);
        }

        return $tickers;
    }

    public function getCandles(string $symbol, string $timeframe, int $limit, ?int $startTimeMs = null): array
    {
        $key = 'candles:' . strtoupper($symbol) . ':' . strtolower($timeframe) . ':' . $limit . ':' . ($startTimeMs ?? 'latest');
        $cached = $this->cache->get($key);

        if (is_array($cached)) {
            return array_map(static fn (array $row): Candle => Candle::fromArray($row), $cached);
        }

        $candles = $this->inner->getCandles($symbol, $timeframe, $limit, $startTimeMs);
        $this->cache->set(
            $key,
            array_map(static fn (Candle $candle): array => $candle->toArray(), $candles),
            $this->ttlSeconds
        );

        return $candles;
    }

    public function getOrderBook(string $symbol, int $limit = 50): OrderBook
    {
        $limit = max(1, min(1000, $limit));
        $key = 'orderbook:' . strtoupper($symbol) . ':' . $limit;
        $cached = $this->cache->get($key);

        if (is_array($cached) && isset($cached['symbol'], $cached['bids'], $cached['asks'])
            && is_array($cached['bids']) && is_array($cached['asks'])
        ) {
            return new OrderBook(
                (string) $cached['symbol'],
                $this->mapLevels($cached['bids']),
                $this->mapLevels($cached['asks'])
            );
        }

        $book = $this->inner->getOrderBook($symbol, $limit);
        $this->cache->set($key, [
            'symbol' => $book->symbol,
            'bids' => $book->bids,
            'asks' => $book->asks,
        ], max(5, min($this->ttlSeconds, 15)));

        return $book;
    }

    public function getFundingRate(string $symbol): ?float
    {
        if ($this->inner instanceof ToobitMarketDataProvider) {
            return $this->inner->getFundingRate($symbol);
        }
        if (method_exists($this->inner, 'getFundingRate')) {
            return $this->inner->getFundingRate($symbol);
        }

        return null;
    }

    /**
     * @param list<mixed> $rows
     * @return list<array{price: float, size: float}>
     */
    private function mapLevels(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['price'], $row['size'])) {
                continue;
            }
            $out[] = [
                'price' => (float) $row['price'],
                'size' => (float) $row['size'],
            ];
        }

        return $out;
    }
}
