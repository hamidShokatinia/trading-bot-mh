<?php

declare(strict_types=1);

namespace TradingBot\Ai;

final class AiDecision
{
    public const APPROVE = 'APPROVE';
    public const REJECT = 'REJECT';
    public const WAIT = 'WAIT';

    /**
     * @param list<string> $labels
     */
    public function __construct(
        public readonly string $decision,
        public readonly string $side,
        public readonly float $entryPrice,
        public readonly float $stopLoss,
        public readonly float $takeProfit,
        public readonly int $confidence,
        public readonly array $labels,
        public readonly string $rationale,
        public readonly ?string $interactionId = null,
        public readonly ?array $rawResponse = null,
    ) {
    }

    public function isApprove(): bool
    {
        return $this->decision === self::APPROVE;
    }

    public function isReject(): bool
    {
        return $this->decision === self::REJECT;
    }

    public function isWait(): bool
    {
        return $this->decision === self::WAIT;
    }

    public function isValidLevels(): bool
    {
        if ($this->entryPrice <= 0 || $this->stopLoss <= 0 || $this->takeProfit <= 0) {
            return false;
        }

        if ($this->side === 'LONG') {
            return $this->stopLoss < $this->entryPrice && $this->takeProfit > $this->entryPrice;
        }

        if ($this->side === 'SHORT') {
            return $this->stopLoss > $this->entryPrice && $this->takeProfit < $this->entryPrice;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload, ?string $interactionId = null, ?array $raw = null): ?self
    {
        $decision = strtoupper(trim((string) ($payload['decision'] ?? '')));
        $side = strtoupper(trim((string) ($payload['side'] ?? '')));
        if (!in_array($decision, [self::APPROVE, self::REJECT, self::WAIT], true)) {
            return null;
        }
        if (!in_array($side, ['LONG', 'SHORT'], true)) {
            return null;
        }

        $labels = [];
        if (isset($payload['labels']) && is_array($payload['labels'])) {
            foreach ($payload['labels'] as $label) {
                $text = trim((string) $label);
                if ($text !== '') {
                    $labels[] = substr($text, 0, 64);
                }
            }
        }

        $decisionObj = new self(
            $decision,
            $side,
            (float) ($payload['entry_price'] ?? 0),
            (float) ($payload['stop_loss'] ?? 0),
            (float) ($payload['take_profit'] ?? 0),
            max(0, min(100, (int) ($payload['confidence'] ?? 0))),
            array_values(array_unique($labels)),
            substr(trim((string) ($payload['rationale'] ?? '')), 0, 240),
            $interactionId,
            $raw
        );

        if ($decision !== self::REJECT && !$decisionObj->isValidLevels()) {
            return null;
        }

        return $decisionObj;
    }
}
