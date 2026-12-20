<?php

declare(strict_types=1);

namespace TradingBot\Strategies;

use TradingBot\Data\Candle;
use TradingBot\Indicators\ATR;
use TradingBot\Indicators\BollingerBands;
use TradingBot\Indicators\IndicatorCalculator;
use TradingBot\Indicators\RSI;
use TradingBot\Indicators\Series;
use TradingBot\Strategies\Martingale\MartingaleMath;

/**
 * Martingale DCA Signal Engine (Specification Sections 3 & 4).
 *
 * Evaluates Base Entry (Step 0) conditions on closed candles:
 * - RSI mean-reversion (<= oversold for LONG, >= overbought for SHORT)
 * - Optional Bollinger Band touch filter (close or low/high touches band)
 * - Optional Candle Reversal Confirmation (bullish/bearish reaction)
 * - Dynamic Volatility & Liquidation-Safe Leverage calculation.
 */
final class MartingaleStrategy implements StrategyInterface
{
    use GeneratesFromAnalyze;

    public function __construct(
        private readonly array $params = [],
        private readonly IndicatorCalculator $indicators = new IndicatorCalculator(),
    ) {
    }

    public function slug(): string
    {
        return 'martingale';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function analyze(string $symbol, string $timeframe, array $candles): StrategyResult
    {
        $rsiPeriod = max(2, (int) ($this->params['rsi_period'] ?? 14));
        $rsiOversold = (float) ($this->params['rsi_oversold'] ?? 30.0);
        $rsiOverbought = (float) ($this->params['rsi_overbought'] ?? 70.0);
        $bbPeriod = max(2, (int) ($this->params['bb_period'] ?? 20));
        $bbStddev = max(0.1, (float) ($this->params['bb_stddev'] ?? 2.0));
        $atrPeriod = max(2, (int) ($this->params['atr_period'] ?? 14));
        $bbFilterEnabled = filter_var($this->params['bb_filter_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $candleConfirmation = filter_var($this->params['candle_confirmation'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $directionMode = strtoupper(trim((string) ($this->params['direction_mode'] ?? 'ALL')));
        $signalMode = strtoupper(trim((string) ($this->params['signal_mode'] ?? 'NORMAL')));

        $maxSafetyOrders = max(0, (int) ($this->params['max_safety_orders'] ?? 5));
        $priceDeviationPct = max(0.01, (float) ($this->params['price_deviation_pct'] ?? 1.5));
        $stepScale = max(1.0, (float) ($this->params['step_scale'] ?? 1.3));
        $takeProfitPct = max(0.01, (float) ($this->params['take_profit_pct'] ?? 1.5));
        $cycleStopLossPct = max(0.01, (float) ($this->params['cycle_stop_loss_pct'] ?? 3.0));
        $dynamicLeverage = filter_var($this->params['dynamic_leverage'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $baseLeverage = max(1, (int) ($this->params['leverage'] ?? 10));
        $minLeverage = max(1, (int) ($this->params['min_leverage'] ?? 2));
        $maxLeverage = max($minLeverage, (int) ($this->params['max_leverage'] ?? 15));
        $refAtrPct = max(0.05, (float) ($this->params['ref_atr_pct'] ?? 1.0));
        $bufferFactor = max(0.1, min(0.99, (float) ($this->params['liquidation_buffer_factor'] ?? 0.85)));

        $closedCandles = self::closedCandles($candles, $timeframe);
        $minBars = max($rsiPeriod + 2, $bbPeriod + 1, $atrPeriod + 1, 22);
        if (count($closedCandles) < $minBars) {
            return StrategyResult::none([
                sprintf('Insufficient closed candle history (%d < %d)', count($closedCandles), $minBars),
            ]);
        }

        $closes = Series::closes($closedCandles);
        $highs = Series::highs($closedCandles);
        $lows = Series::lows($closedCandles);

        $rsi = RSI::last($closes, $rsiPeriod);
        $bb = BollingerBands::last($closes, $bbPeriod, $bbStddev);
        $atr = ATR::last($highs, $lows, $closes, $atrPeriod);

        if ($rsi === null || $atr === null || $atr <= 0.0) {
            return StrategyResult::none(['Indicators unavailable (RSI/ATR)']);
        }
        if ($bbFilterEnabled && ($bb['lower'] === null || $bb['upper'] === null)) {
            return StrategyResult::none(['Bollinger Bands unavailable']);
        }

        $lastIdx = count($closedCandles) - 1;
        /** @var Candle $candle */
        $candle = $closedCandles[$lastIdx];
        /** @var Candle $prev */
        $prev = $closedCandles[$lastIdx - 1];

        $allowLong = $directionMode === 'ALL' || $directionMode === 'LONG_ONLY';
        $allowShort = $directionMode === 'ALL' || $directionMode === 'SHORT_ONLY';

        $direction = null;
        $reasons = [];

        if ($allowLong && $rsi <= $rsiOversold) {
            $bbOk = !$bbFilterEnabled
                || ($candle->close <= (float) $bb['lower'] || $candle->low <= (float) $bb['lower']);
            $confirmOk = !$candleConfirmation
                || ($candle->close >= $candle->open || $candle->close > $prev->close);

            if ($bbOk && $confirmOk) {
                $direction = StrategyResult::LONG;
                $reasons[] = sprintf('RSI(%.1f) <= %.1f oversold', $rsi, $rsiOversold);
                if ($bbFilterEnabled) {
                    $reasons[] = sprintf('Price touched BB lower (%.6f)', (float) $bb['lower']);
                }
                if ($candleConfirmation) {
                    $reasons[] = 'Bullish candle reversal confirmed';
                }
            }
        }

        if ($direction === null && $allowShort && $rsi >= $rsiOverbought) {
            $bbOk = !$bbFilterEnabled
                || ($candle->close >= (float) $bb['upper'] || $candle->high >= (float) $bb['upper']);
            $confirmOk = !$candleConfirmation
                || ($candle->close <= $candle->open || $candle->close < $prev->close);

            if ($bbOk && $confirmOk) {
                $direction = StrategyResult::SHORT;
                $reasons[] = sprintf('RSI(%.1f) >= %.1f overbought', $rsi, $rsiOverbought);
                if ($bbFilterEnabled) {
                    $reasons[] = sprintf('Price touched BB upper (%.6f)', (float) $bb['upper']);
                }
                if ($candleConfirmation) {
                    $reasons[] = 'Bearish candle reversal confirmed';
                }
            }
        }

        if ($direction === null) {
            return StrategyResult::none([
                sprintf('No Martingale entry (RSI=%.1f)', $rsi),
            ], [
                'rsi' => $rsi,
                'atr' => $atr,
                'bb_upper' => $bb['upper'],
                'bb_lower' => $bb['lower'],
            ]);
        }

        if ($signalMode === 'INVERSE') {
            $direction = $direction === StrategyResult::LONG ? StrategyResult::SHORT : StrategyResult::LONG;
            $reasons[] = 'Inverted by INVERSE signal mode';
        }

        $entry = $candle->close;
        $tp = MartingaleMath::takeProfitPrice($direction, $entry, $takeProfitPct);
        $cycleSl = MartingaleMath::hardCycleStopLossPrice(
            $direction,
            $entry,
            $maxSafetyOrders,
            $priceDeviationPct,
            $stepScale,
            $cycleStopLossPct
        );

        $leverage = MartingaleMath::computeDynamicLeverage(
            $entry,
            $atr,
            $cycleSl,
            $dynamicLeverage,
            $baseLeverage,
            $refAtrPct,
            $bufferFactor,
            $minLeverage,
            $maxLeverage
        );

        $risk = abs($entry - $cycleSl);
        $reward = abs($tp - $entry);
        $rr = $risk > 0.0 ? ($reward / $risk) : 1.0;
        $reasons[] = sprintf('Dynamic Leverage %dx (ATR=%.3f%%)', $leverage, ($atr / max($entry, 1e-12)) * 100.0);

        return new StrategyResult(
            direction: $direction,
            confidence: 85,
            reasons: $reasons,
            entry: $entry,
            stopLoss: $cycleSl,
            takeProfit: $tp,
            riskReward: $rr,
            metadata: [
                'strategy' => 'Martingale DCA',
                'strategy_slug' => $this->slug(),
                'version' => $this->version(),
                'rsi' => $rsi,
                'atr' => $atr,
                'bb_upper' => $bb['upper'],
                'bb_middle' => $bb['middle'],
                'bb_lower' => $bb['lower'],
                'leverage' => $leverage,
                'candle_open_time' => $candle->openTime,
                'candle_close_time' => $candle->closeTime,
            ]
        );
    }

    /**
     * Returns only closed candles (drops an actively forming trailing candle if closeTime is in the future).
     *
     * @param list<Candle> $candles
     * @return list<Candle>
     */
    public static function closedCandles(array $candles, string $timeframe = '5m', ?int $nowMs = null): array
    {
        $normalized = [];
        foreach ($candles as $candle) {
            if ($candle instanceof Candle) {
                $normalized[] = $candle;
            }
        }
        if (count($normalized) < 2) {
            return $normalized;
        }

        $nowMs ??= (int) (microtime(true) * 1000);
        $tfMs = self::timeframeMilliseconds($timeframe);
        $last = $normalized[count($normalized) - 1];
        $effectiveCloseMs = $last->closeTime > $last->openTime
            ? $last->closeTime
            : ($last->openTime + $tfMs - 1);

        if ($effectiveCloseMs > $nowMs) {
            array_pop($normalized);
        }

        return $normalized;
    }

    public static function timeframeMilliseconds(string $timeframe): int
    {
        return match (strtolower(trim($timeframe))) {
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
            default => 300_000,
        };
    }
}
