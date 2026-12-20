<?php

declare(strict_types=1);

namespace TradingBot\Indicators;

final class IndicatorCalculator
{
    private array $memo = [];

    public function snapshot(array $candles, array $params): ?IndicatorSnapshot
    {
        if ($candles === []) {
            return null;
        }

        $key = $this->key($candles, $params);

        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }

        $closes = Series::closes($candles);
        $highs = Series::highs($candles);
        $lows = Series::lows($candles);
        $volumes = Series::volumes($candles);

        $emaFastPeriod = (int) ($params['ema_fast'] ?? 20);
        $emaSlowPeriod = (int) ($params['ema_slow'] ?? 50);
        $emaTrendPeriod = (int) ($params['ema_trend'] ?? 200);
        $rsiPeriod = (int) ($params['rsi_period'] ?? 14);
        $macdFast = (int) ($params['macd_fast'] ?? 12);
        $macdSlow = (int) ($params['macd_slow'] ?? 26);
        $macdSignal = (int) ($params['macd_signal'] ?? 9);
        $atrPeriod = (int) ($params['atr_period'] ?? 14);
        $adxPeriod = (int) ($params['adx_period'] ?? 14);
        $bbPeriod = (int) ($params['bb_period'] ?? 20);
        $bbStd = (float) ($params['bb_stddev'] ?? 2.0);
        $lookback = (int) ($params['breakout_lookback'] ?? 20);

        $macd = MACD::last($closes, $macdFast, $macdSlow, $macdSignal);
        $adx = ADX::last($highs, $lows, $closes, $adxPeriod);
        $bb = BollingerBands::last($closes, $bbPeriod, $bbStd);
        $volumeSma = count($volumes) >= $lookback
            ? array_sum(array_slice($volumes, -$lookback)) / $lookback
            : null;

        $priorHighs = count($highs) > 1 ? array_slice($highs, max(0, count($highs) - $lookback - 1), $lookback) : [];
        $priorLows = count($lows) > 1 ? array_slice($lows, max(0, count($lows) - $lookback - 1), $lookback) : [];

        $emaFast = EMA::last($closes, $emaFastPeriod);
        $emaSlow = EMA::last($closes, $emaSlowPeriod);
        $emaTrend = EMA::last($closes, $emaTrendPeriod);
        $close = (float) $closes[array_key_last($closes)];
        $trend = 'neutral';

        if ($emaFast !== null && $emaSlow !== null && $emaTrend !== null) {
            if ($emaFast > $emaSlow && $emaSlow > $emaTrend) {
                $trend = 'bullish';
            } elseif ($emaFast < $emaSlow && $emaSlow < $emaTrend) {
                $trend = 'bearish';
            }
        }

        $snapshot = new IndicatorSnapshot(
            close: $close,
            volume: (float) $volumes[array_key_last($volumes)],
            emaFast: $emaFast,
            emaSlow: $emaSlow,
            emaTrend: $emaTrend,
            rsi: RSI::last($closes, $rsiPeriod),
            macd: $macd['macd'],
            macdSignal: $macd['signal'],
            macdHistogram: $macd['histogram'],
            previousMacd: $macd['previous_macd'],
            previousMacdSignal: $macd['previous_signal'],
            atr: ATR::last($highs, $lows, $closes, $atrPeriod),
            adx: $adx['adx'],
            plusDi: $adx['plus_di'],
            minusDi: $adx['minus_di'],
            bbUpper: $bb['upper'],
            bbMiddle: $bb['middle'],
            bbLower: $bb['lower'],
            volumeSma: $volumeSma,
            lookbackHigh: $priorHighs === [] ? null : max($priorHighs),
            lookbackLow: $priorLows === [] ? null : min($priorLows),
            trend: $trend,
        );

        $this->memo[$key] = $snapshot;

        return $snapshot;
    }

    private function key(array $candles, array $params): string
    {
        $closes = Series::closes($candles);
        $priceHash = md5(implode(',', array_map(static fn (float $value): string => sprintf('%.8F', $value), $closes)));

        return count($candles) . ':' . $priceHash . ':' . md5(json_encode($params) ?: '');
    }
}
