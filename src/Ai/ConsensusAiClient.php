<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use RuntimeException;
use Throwable;
use TradingBot\Support\Logger;

final class ConsensusAiClient implements GeminiClientInterface
{
    private const AVERAGE_KEYS = [
        'entry_price',
        'stop_loss',
        'take_profit',
        'entry_min',
        'entry_max',
        'take_profit_1',
        'take_profit_2',
        'take_profit_3',
        'confidence',
    ];

    public function __construct(
        private readonly Logger $logger,
        private readonly GeminiClientInterface $primary,
        private readonly GeminiClientInterface $secondary,
        private readonly string $primaryName = 'gemini',
        private readonly string $secondaryName = 'gpt',
    ) {
    }

    public function enabled(): bool
    {
        return $this->primary->enabled() && $this->secondary->enabled();
    }

    /**
     * @param array<string, mixed> $responseSchema
     * @return array{interaction_id: ?string, text: string, parsed: ?array, raw: array}
     */
    public function reviewTrade(string $systemInstruction, string $userInput, array $responseSchema): array
    {
        if (!$this->enabled()) {
            throw new RuntimeException('Consensus AI requires both providers to be enabled.');
        }

        $primaryResult = null;
        $secondaryResult = null;
        $primaryError = null;
        $secondaryError = null;

        try {
            $primaryResult = $this->primary->reviewTrade($systemInstruction, $userInput, $responseSchema);
        } catch (Throwable $exception) {
            $primaryError = $exception->getMessage();
        }

        try {
            $secondaryResult = $this->secondary->reviewTrade($systemInstruction, $userInput, $responseSchema);
        } catch (Throwable $exception) {
            $secondaryError = $exception->getMessage();
        }

        if ($primaryError !== null || $secondaryError !== null) {
            $this->logger->event('AI consensus provider error', [
                'label' => 'ai_consensus',
                'primary' => $this->primaryName,
                'secondary' => $this->secondaryName,
                'primary_error' => $primaryError,
                'secondary_error' => $secondaryError,
            ]);

            return $this->rejectResponse(
                'provider_error',
                [
                    $this->primaryName => $primaryResult,
                    $this->secondaryName => $secondaryResult,
                    'primary_error' => $primaryError,
                    'secondary_error' => $secondaryError,
                ]
            );
        }

        $primaryParsed = is_array($primaryResult['parsed'] ?? null) ? $primaryResult['parsed'] : null;
        $secondaryParsed = is_array($secondaryResult['parsed'] ?? null) ? $secondaryResult['parsed'] : null;

        if ($primaryParsed === null || $secondaryParsed === null) {
            $this->logger->event('AI consensus invalid parse', [
                'label' => 'ai_consensus',
                'primary' => $this->primaryName,
                'secondary' => $this->secondaryName,
                'primary_ok' => $primaryParsed !== null,
                'secondary_ok' => $secondaryParsed !== null,
            ]);

            return $this->rejectResponse(
                'provider_error',
                [
                    $this->primaryName => $primaryResult,
                    $this->secondaryName => $secondaryResult,
                ]
            );
        }

        $decisionA = strtoupper(trim((string) ($primaryParsed['decision'] ?? '')));
        $decisionB = strtoupper(trim((string) ($secondaryParsed['decision'] ?? '')));
        $sideA = $this->extractSide($primaryParsed);
        $sideB = $this->extractSide($secondaryParsed);

        if ($decisionA === '' || $decisionB === '' || $decisionA !== $decisionB || $sideA === '' || $sideB === '' || $sideA !== $sideB) {
            $this->logger->event('AI consensus disagree', [
                'label' => 'ai_consensus',
                'primary' => $this->primaryName,
                'secondary' => $this->secondaryName,
                'primary_decision' => $decisionA,
                'secondary_decision' => $decisionB,
                'primary_side' => $sideA,
                'secondary_side' => $sideB,
            ]);

            return $this->rejectResponse(
                'providers_disagree',
                [
                    $this->primaryName => $primaryResult,
                    $this->secondaryName => $secondaryResult,
                ]
            );
        }

        $merged = $this->mergeParsed($primaryParsed, $secondaryParsed, $decisionA, $sideA);
        $encoded = json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $text = is_string($encoded) ? $encoded : '';

        $interactionId = null;
        if (isset($primaryResult['interaction_id']) && is_string($primaryResult['interaction_id']) && $primaryResult['interaction_id'] !== '') {
            $interactionId = $primaryResult['interaction_id'];
        } elseif (isset($secondaryResult['interaction_id']) && is_string($secondaryResult['interaction_id']) && $secondaryResult['interaction_id'] !== '') {
            $interactionId = $secondaryResult['interaction_id'];
        }

        $raw = [
            'consensus' => true,
            $this->primaryName => $primaryResult['raw'] ?? $primaryResult,
            $this->secondaryName => $secondaryResult['raw'] ?? $secondaryResult,
            'merged' => $merged,
        ];

        $this->logger->event('AI consensus agree', [
            'label' => 'ai_consensus',
            'primary' => $this->primaryName,
            'secondary' => $this->secondaryName,
            'decision' => $decisionA,
            'side' => $sideA,
        ]);

        return [
            'interaction_id' => $interactionId,
            'text' => $text,
            'parsed' => $merged,
            'raw' => $raw,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function extractSide(array $payload): string
    {
        $side = strtoupper(trim((string) ($payload['side'] ?? '')));
        if ($side !== '') {
            return $side;
        }

        return strtoupper(trim((string) ($payload['direction'] ?? '')));
    }

    /**
     * @param array<string, mixed> $primary
     * @param array<string, mixed> $secondary
     * @return array<string, mixed>
     */
    public static function mergeParsed(array $primary, array $secondary, string $decision, string $side): array
    {
        $merged = $primary;

        foreach (self::AVERAGE_KEYS as $key) {
            $hasPrimary = array_key_exists($key, $primary) && is_numeric($primary[$key]);
            $hasSecondary = array_key_exists($key, $secondary) && is_numeric($secondary[$key]);
            if ($hasPrimary && $hasSecondary) {
                $merged[$key] = ((float) $primary[$key] + (float) $secondary[$key]) / 2.0;
                if ($key === 'confidence') {
                    $merged[$key] = (int) round((float) $merged[$key]);
                }
            } elseif ($hasSecondary && !$hasPrimary) {
                $merged[$key] = $secondary[$key];
            }
        }

        $merged['decision'] = $decision;
        if (isset($primary['side']) || isset($secondary['side'])) {
            $merged['side'] = $side;
        }
        if (isset($primary['direction']) || isset($secondary['direction'])) {
            $merged['direction'] = $side;
        }

        foreach (['leverage', 'timeframe', 'labels'] as $key) {
            if ((!array_key_exists($key, $merged) || $merged[$key] === '' || $merged[$key] === null || $merged[$key] === [])
                && array_key_exists($key, $secondary)
            ) {
                $merged[$key] = $secondary[$key];
            }
        }

        $rationaleA = trim((string) ($primary['rationale'] ?? ''));
        $rationaleB = trim((string) ($secondary['rationale'] ?? ''));
        if ($rationaleA !== '' && $rationaleB !== '') {
            $merged['rationale'] = substr($rationaleA . ' | ' . $rationaleB, 0, 240);
        } elseif ($rationaleB !== '') {
            $merged['rationale'] = substr($rationaleB, 0, 240);
        } else {
            $merged['rationale'] = substr($rationaleA, 0, 240);
        }

        return $merged;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array{interaction_id: ?string, text: string, parsed: ?array, raw: array}
     */
    private function rejectResponse(string $reason, array $raw): array
    {
        $parsed = [
            'decision' => 'REJECT',
            'side' => 'LONG',
            'direction' => 'LONG',
            'entry_price' => 0,
            'stop_loss' => 0,
            'take_profit' => 0,
            'entry_min' => 0,
            'entry_max' => 0,
            'take_profit_1' => 0,
            'take_profit_2' => 0,
            'take_profit_3' => 0,
            'confidence' => 0,
            'labels' => [$reason],
            'leverage' => '10',
            'timeframe' => '',
            'rationale' => $reason,
        ];
        $encoded = json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [
            'interaction_id' => null,
            'text' => is_string($encoded) ? $encoded : '',
            'parsed' => $parsed,
            'raw' => array_merge(['consensus' => true, 'reject_reason' => $reason], $raw),
        ];
    }
}
