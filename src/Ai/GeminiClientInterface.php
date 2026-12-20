<?php

declare(strict_types=1);

namespace TradingBot\Ai;

interface GeminiClientInterface
{
    public function enabled(): bool;

    /**
     * @param array<string, mixed> $responseSchema
     * @return array{interaction_id: ?string, text: string, parsed: ?array, raw: array}
     */
    public function reviewTrade(string $systemInstruction, string $userInput, array $responseSchema): array;
}
