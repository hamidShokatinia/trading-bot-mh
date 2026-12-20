<?php

declare(strict_types=1);

namespace TradingBot\Indicators;

final class IndicatorSnapshot
{
    public function __construct(
        public readonly float $close,
        public readonly float $volume,
        public readonly ?float $emaFast,
        public readonly ?float $emaSlow,
        public readonly ?float $emaTrend,
        public readonly ?float $rsi,
        public readonly ?float $macd,
        public readonly ?float $macdSignal,
        public readonly ?float $macdHistogram,
        public readonly ?float $previousMacd,
        public readonly ?float $previousMacdSignal,
        public readonly ?float $atr,
        public readonly ?float $adx,
        public readonly ?float $plusDi,
        public readonly ?float $minusDi,
        public readonly ?float $bbUpper,
        public readonly ?float $bbMiddle,
        public readonly ?float $bbLower,
        public readonly ?float $volumeSma,
        public readonly ?float $lookbackHigh,
        public readonly ?float $lookbackLow,
        public readonly string $trend,
    ) {
    }

    public function macdBullish(): bool
    {
        return $this->macd !== null && $this->macd > 0;
    }

    public function macdBearish(): bool
    {
        return $this->macd !== null && $this->macd < 0;
    }

    public function macdBullishCrossover(): bool
    {
        return $this->previousMacd !== null
            && $this->previousMacdSignal !== null
            && $this->macd !== null
            && $this->macdSignal !== null
            && $this->previousMacd <= $this->previousMacdSignal
            && $this->macd > $this->macdSignal;
    }

    public function macdBearishCrossover(): bool
    {
        return $this->previousMacd !== null
            && $this->previousMacdSignal !== null
            && $this->macd !== null
            && $this->macdSignal !== null
            && $this->previousMacd >= $this->previousMacdSignal
            && $this->macd < $this->macdSignal;
    }
}
