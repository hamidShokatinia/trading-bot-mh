<?php

declare(strict_types=1);

namespace TradingBot\Telegram;

final class TelegramSignalParser
{
    /**
     * @return array{symbol: string, side: string, entry: ?float, take_profit: ?float, stop_loss: ?float, confidence: int}|null
     */
    public function parse(string $text): ?array
    {
        $normalized = strtoupper(str_replace(["\r", "\n", "\t"], ' ', $text));
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;

        $symbol = $this->parseSymbol($normalized);
        $side = $this->parseSide($normalized);
        if ($symbol === null || $side === null) {
            return null;
        }

        $entry = $this->parseLabeledPrice($normalized, ['ENTRY', 'ENTER', 'BUY ZONE', 'SELL ZONE', 'PRICE']);
        $takeProfit = $this->parseLabeledPrice($normalized, ['TP1', 'TP 1', 'TAKE PROFIT', 'TARGET1', 'TARGET 1', 'TP', 'TARGET']);
        $stopLoss = $this->parseLabeledPrice($normalized, ['STOP LOSS', 'STOPLOSS', 'SL', 'STOP']);

        $confidence = 55;
        if ($entry !== null) {
            $confidence += 15;
        }
        if ($takeProfit !== null) {
            $confidence += 15;
        }
        if ($stopLoss !== null) {
            $confidence += 15;
        }

        return [
            'symbol' => $symbol,
            'side' => $side,
            'entry' => $entry,
            'take_profit' => $takeProfit,
            'stop_loss' => $stopLoss,
            'confidence' => min(100, $confidence),
        ];
    }

    private function parseSymbol(string $text): ?string
    {
        if (preg_match('/\b([A-Z0-9]{2,15})(?:\/)?(USDT|USD)\b/', $text, $matches) === 1) {
            $base = $matches[1];
            if (in_array($base, ['LONG', 'SHORT', 'BUY', 'SELL', 'ENTRY', 'STOP'], true)) {
                return null;
            }

            return $base . 'USDT';
        }

        if (preg_match('/#([A-Z0-9]{2,12})\b/', $text, $matches) === 1) {
            return $matches[1] . (str_ends_with($matches[1], 'USDT') ? '' : 'USDT');
        }

        return null;
    }

    private function parseSide(string $text): ?string
    {
        $long = preg_match('/\b(LONG|BUY|BULLISH)\b/', $text) === 1;
        $short = preg_match('/\b(SHORT|SELL|BEARISH)\b/', $text) === 1;
        if ($long === $short) {
            return null;
        }

        return $long ? 'LONG' : 'SHORT';
    }

    /**
     * @param list<string> $labels
     */
    private function parseLabeledPrice(string $text, array $labels): ?float
    {
        foreach ($labels as $label) {
            $quoted = preg_quote($label, '/');
            if (preg_match('/\b' . $quoted . '\b[^0-9]{0,12}([0-9]+(?:\.[0-9]+)?)/', $text, $matches) === 1) {
                $value = (float) $matches[1];
                if ($value > 0.0) {
                    return $value;
                }
            }
        }

        return null;
    }
}
