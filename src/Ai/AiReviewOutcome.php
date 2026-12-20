<?php

declare(strict_types=1);

namespace TradingBot\Ai;

final class AiReviewOutcome
{
    public const BYPASS = 'BYPASS';
    public const APPROVE = 'APPROVE';
    public const REJECT = 'REJECT';
    public const WAIT = 'WAIT';

    public function __construct(
        public readonly string $action,
        public readonly ?AiDecision $decision = null,
        public readonly bool $cached = false,
        public readonly ?int $reviewId = null,
        public readonly bool $adjusted = false,
    ) {
    }

    public static function bypass(): self
    {
        return new self(self::BYPASS);
    }

    public function shouldOpen(): bool
    {
        return $this->action === self::APPROVE || $this->action === self::BYPASS;
    }

    public function shouldReject(): bool
    {
        return $this->action === self::REJECT;
    }

    public function shouldWait(): bool
    {
        return $this->action === self::WAIT;
    }
}
