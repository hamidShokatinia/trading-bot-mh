<?php

declare(strict_types=1);

namespace TradingBot\Exchange;

use TradingBot\Support\HttpClient;
use TradingBot\Support\Logger;
use RuntimeException;
use Throwable;

final class ToobitExchangeInfo
{
    private const CACHE_TTL_SECONDS = 3600;

    private ?array $bySymbol = null;

    private int $loadedAt = 0;

    public function __construct(
        private readonly HttpClient $http,
        private readonly Logger $logger,
        private readonly string $baseUrl = 'https://api.toobit.com',
    ) {
    }

    public function rulesFor(string $symbol): SymbolTradingRules
    {
        $futures = ToobitSymbol::toFutures($symbol);
        $this->ensureLoaded();

        if (isset($this->bySymbol[$futures])) {
            return $this->bySymbol[$futures];
        }

        throw new RuntimeException('Toobit exchangeInfo has no filters for ' . $futures);
    }

    public function tryRulesFor(string $symbol): ?SymbolTradingRules
    {
        try {
            return $this->rulesFor($symbol);
        } catch (Throwable $exception) {
            $this->logger->warning('Toobit symbol filters unavailable', [
                'symbol' => $symbol,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function ensureLoaded(): void
    {
        if ($this->bySymbol !== null && (time() - $this->loadedAt) < self::CACHE_TTL_SECONDS) {
            return;
        }

        $payload = $this->http->getJson(rtrim($this->baseUrl, '/') . '/api/v1/exchangeInfo');
        $rows = $payload['contracts'] ?? $payload['symbols'] ?? null;
        if (!is_array($rows)) {
            throw new RuntimeException('Malformed Toobit exchangeInfo response.');
        }

        $mapped = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $symbol = strtoupper((string) ($row['symbol'] ?? ''));
            if ($symbol === '') {
                continue;
            }

            $minQty = 0.0;
            $maxQty = 0.0;
            $stepSize = 0.0;
            $minNotional = 0.0;
            $minAmount = 0.0;
            $tickSize = 0.0;

            foreach (($row['filters'] ?? []) as $filter) {
                if (!is_array($filter)) {
                    continue;
                }
                $type = strtoupper((string) ($filter['filterType'] ?? ''));
                if ($type === 'LOT_SIZE') {
                    $minQty = (float) ($filter['minQty'] ?? 0);
                    $maxQty = (float) ($filter['maxQty'] ?? 0);
                    $stepSize = (float) ($filter['stepSize'] ?? 0);
                } elseif ($type === 'MIN_NOTIONAL') {
                    $minNotional = (float) ($filter['minNotional'] ?? 0);
                } elseif ($type === 'TRADE_AMOUNT') {
                    $minAmount = (float) ($filter['minAmount'] ?? 0);
                } elseif ($type === 'PRICE_FILTER') {
                    $tickSize = (float) ($filter['tickSize'] ?? 0);
                }
            }

            $mapped[$symbol] = new SymbolTradingRules(
                $symbol,
                $minQty,
                $maxQty,
                $stepSize,
                $minNotional,
                $minAmount,
                (float) ($row['contractMultiplier'] ?? 0),
                $tickSize
            );
        }

        if ($mapped === []) {
            throw new RuntimeException('Toobit exchangeInfo returned no symbols.');
        }

        $this->bySymbol = $mapped;
        $this->loadedAt = time();
        $this->logger->info('Toobit exchangeInfo loaded', ['symbols' => count($mapped)]);
    }
}
