<?php

declare(strict_types=1);

namespace TradingBot\Ai;

interface CursorAgentsClientInterface
{
    public function enabled(): bool;

    /**
     * @return array{agent_id: string, run_id: string, status: ?string, raw: array}
     */
    public function createAgent(
        string $modelId,
        string $name,
        string $promptText,
        string $modelLabel = '',
        ?string $logKey = null
    ): array;

    /**
     * @return array{status: string, result: ?string, duration_ms: ?int, raw: array}
     */
    public function getRun(
        string $agentId,
        string $runId,
        string $modelLabel = '',
        ?string $logKey = null
    ): array;

    /**
     * Recommended Cloud Agent models from GET /v1/models.
     *
     * @return list<array<string, mixed>>
     */
    public function listModels(?string $logKey = null): array;
}
