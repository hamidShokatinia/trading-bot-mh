<?php

declare(strict_types=1);

namespace TradingBot\Exchange;

final class ToobitSymbol
{
    public static function toFutures(string $symbol): string
    {
        $symbol = strtoupper(trim($symbol));

        if ($symbol === '') {
            throw new \InvalidArgumentException('Empty market symbol.');
        }

        if (str_contains($symbol, '-SWAP-')) {
            return $symbol;
        }

        if (str_ends_with($symbol, 'USDT')) {
            return substr($symbol, 0, -4) . '-SWAP-USDT';
        }

        if (str_ends_with($symbol, 'USDC')) {
            return substr($symbol, 0, -4) . '-SWAP-USDC';
        }

        throw new \InvalidArgumentException('Unsupported Toobit futures symbol: ' . $symbol);
    }

    public static function toSpot(string $futuresSymbol): string
    {
        $futuresSymbol = strtoupper(trim($futuresSymbol));

        if (preg_match('/^([A-Z0-9]+)-SWAP-(USDT|USDC)$/', $futuresSymbol, $matches) === 1) {
            return $matches[1] . $matches[2];
        }

        return $futuresSymbol;
    }
}
