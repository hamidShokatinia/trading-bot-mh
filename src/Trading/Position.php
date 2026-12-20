<?php

declare(strict_types=1);

namespace TradingBot\Trading;

final class Position
{
    public const OPEN = 'OPEN';
    public const TP_HIT = 'TP_HIT';
    public const SL_HIT = 'SL_HIT';
    public const CLOSED = 'CLOSED';
    public const CLOSED_BY_USER = 'CLOSED_BY_USER';
    public const EXPIRED = 'EXPIRED';

    public function __construct(
        public readonly int $id,
        public readonly string $symbol,
        public readonly string $side,
        public readonly string $timeframe,
        public readonly int $strategyId,
        public readonly int $confidence,
        public readonly float $riskReward,
        public readonly int $leverage,
        public readonly array $reasons,
        public readonly ?int $telegramMessageId,
        public readonly int $candleOpenTime,
        public readonly float $entryPrice,
        public readonly float $stopLoss,
        public readonly float $takeProfit,
        public readonly float $currentPrice,
        public readonly string $status,
        public readonly string $openedAt,
        public readonly ?string $closedAt,
        public readonly ?float $closePrice,
        public readonly ?float $pnlPercent,
        public readonly ?float $leveragedPnlPercent,
        public readonly ?string $result,
        public readonly ?string $lastUpdateSentAt,
        public readonly ?string $strategySlug = null,
        public readonly ?float $quantity = null,
        public readonly ?string $exchangeOrderId = null,
        public readonly ?string $exchangeSymbol = null,
        public readonly ?float $openFee = null,
        public readonly ?float $closeFee = null,
        public readonly ?float $fundingFee = null,
        public readonly ?float $realizedPnlUsdt = null,
        public readonly ?float $positionPnlUsdt = null,
        public readonly ?string $marginMode = null,
        public readonly string $experimentKey = 'live',
        public readonly ?float $marginUsed = null,
        public readonly ?float $accountEquityAfter = null,
        public readonly ?float $accountReturnPercent = null,
        public readonly array $diagnostics = [],
        public readonly bool $aiReviewed = false,
        public readonly ?string $aiDecision = null,
        public readonly bool $aiAdjusted = false,
        public readonly array $aiLabels = [],
        public readonly ?string $aiRationale = null,
        public readonly ?int $aiReviewId = null,
    ) {
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function hasExchangeOrder(): bool
    {
        return trim((string) ($this->exchangeOrderId ?? '')) !== '';
    }

    /** True when this row is an exchange live trade (non-empty exchange_order_id; sim ignored). */
    public function isExchangeLive(): bool
    {
        if (!$this->hasExchangeOrder()) {
            return false;
        }

        $key = strtolower(trim($this->experimentKey));

        return !str_starts_with($key, 'sim:');
    }

    public function isPaper(): bool
    {
        return $this->book() === 'sim';
    }

    public function book(): string
    {
        return $this->isExchangeLive() ? 'live' : 'sim';
    }

    public function isolatedMarginUsdt(float $fallback): float
    {
        $stored = $this->marginUsed;
        $qty = (float) ($this->quantity ?? 0);
        $entry = $this->entryPrice;
        $leverage = max(1, $this->leverage);

        if ($stored !== null && $stored > 0 && $entry > 0 && $qty > 0) {
            $notional = $qty * $entry;
            if ($notional > 0.0 && abs($stored - $notional) / max($stored, $notional) < 0.25) {
                return $stored / $leverage;
            }

            return $stored;
        }

        if ($stored !== null && $stored > 0) {
            return $stored;
        }

        return $fallback;
    }

    public function withTelegramMessageId(int $messageId): self
    {
        return $this->with(['telegramMessageId' => $messageId]);
    }

    public function with(array $overrides): self
    {
        return new self(
            $overrides['id'] ?? $this->id,
            $overrides['symbol'] ?? $this->symbol,
            $overrides['side'] ?? $this->side,
            $overrides['timeframe'] ?? $this->timeframe,
            $overrides['strategyId'] ?? $this->strategyId,
            $overrides['confidence'] ?? $this->confidence,
            $overrides['riskReward'] ?? $this->riskReward,
            $overrides['leverage'] ?? $this->leverage,
            $overrides['reasons'] ?? $this->reasons,
            array_key_exists('telegramMessageId', $overrides) ? $overrides['telegramMessageId'] : $this->telegramMessageId,
            $overrides['candleOpenTime'] ?? $this->candleOpenTime,
            $overrides['entryPrice'] ?? $this->entryPrice,
            $overrides['stopLoss'] ?? $this->stopLoss,
            $overrides['takeProfit'] ?? $this->takeProfit,
            $overrides['currentPrice'] ?? $this->currentPrice,
            $overrides['status'] ?? $this->status,
            $overrides['openedAt'] ?? $this->openedAt,
            array_key_exists('closedAt', $overrides) ? $overrides['closedAt'] : $this->closedAt,
            array_key_exists('closePrice', $overrides) ? $overrides['closePrice'] : $this->closePrice,
            array_key_exists('pnlPercent', $overrides) ? $overrides['pnlPercent'] : $this->pnlPercent,
            array_key_exists('leveragedPnlPercent', $overrides) ? $overrides['leveragedPnlPercent'] : $this->leveragedPnlPercent,
            array_key_exists('result', $overrides) ? $overrides['result'] : $this->result,
            array_key_exists('lastUpdateSentAt', $overrides) ? $overrides['lastUpdateSentAt'] : $this->lastUpdateSentAt,
            array_key_exists('strategySlug', $overrides) ? $overrides['strategySlug'] : $this->strategySlug,
            array_key_exists('quantity', $overrides) ? $overrides['quantity'] : $this->quantity,
            array_key_exists('exchangeOrderId', $overrides) ? $overrides['exchangeOrderId'] : $this->exchangeOrderId,
            array_key_exists('exchangeSymbol', $overrides) ? $overrides['exchangeSymbol'] : $this->exchangeSymbol,
            array_key_exists('openFee', $overrides) ? $overrides['openFee'] : $this->openFee,
            array_key_exists('closeFee', $overrides) ? $overrides['closeFee'] : $this->closeFee,
            array_key_exists('fundingFee', $overrides) ? $overrides['fundingFee'] : $this->fundingFee,
            array_key_exists('realizedPnlUsdt', $overrides) ? $overrides['realizedPnlUsdt'] : $this->realizedPnlUsdt,
            array_key_exists('positionPnlUsdt', $overrides) ? $overrides['positionPnlUsdt'] : $this->positionPnlUsdt,
            array_key_exists('marginMode', $overrides) ? $overrides['marginMode'] : $this->marginMode,
            array_key_exists('experimentKey', $overrides) ? (string) $overrides['experimentKey'] : $this->experimentKey,
            array_key_exists('marginUsed', $overrides) ? $overrides['marginUsed'] : $this->marginUsed,
            array_key_exists('accountEquityAfter', $overrides) ? $overrides['accountEquityAfter'] : $this->accountEquityAfter,
            array_key_exists('accountReturnPercent', $overrides) ? $overrides['accountReturnPercent'] : $this->accountReturnPercent,
            array_key_exists('diagnostics', $overrides) ? (array) $overrides['diagnostics'] : $this->diagnostics,
            array_key_exists('aiReviewed', $overrides) ? (bool) $overrides['aiReviewed'] : $this->aiReviewed,
            array_key_exists('aiDecision', $overrides) ? $overrides['aiDecision'] : $this->aiDecision,
            array_key_exists('aiAdjusted', $overrides) ? (bool) $overrides['aiAdjusted'] : $this->aiAdjusted,
            array_key_exists('aiLabels', $overrides) ? (array) $overrides['aiLabels'] : $this->aiLabels,
            array_key_exists('aiRationale', $overrides) ? $overrides['aiRationale'] : $this->aiRationale,
            array_key_exists('aiReviewId', $overrides) ? $overrides['aiReviewId'] : $this->aiReviewId,
        );
    }
}
