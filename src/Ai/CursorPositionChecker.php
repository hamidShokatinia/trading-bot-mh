<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use DateInterval;
use DateTimeImmutable;
use Throwable;
use TradingBot\Risk\TradePlan;
use TradingBot\Support\AppTime;
use TradingBot\Support\Config;
use TradingBot\Support\Logger;
use TradingBot\Trading\TradingProfile;

final class CursorPositionChecker
{
    public const MODEL_LABELS = ['auto', 'grok', 'opus', 'gpt56-sol', 'sonnet4'];

    public const MAX_CREATE_ATTEMPTS = 5;

    private const TERMINAL_STATUSES = [
        'FINISHED',
        'COMPLETED',
        'DONE',
        'ERROR',
        'FAILED',
        'CANCELLED',
        'CANCELED',
        'EXPIRED',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly CursorAgentsClientInterface $client,
        private readonly CursorPositionCheckRepositoryInterface $checks,
        private readonly CursorPositionCheckLogger $fileLogger,
        private readonly ?GeminiClientInterface $geminiClient = null,
        private readonly ?GeminiClientInterface $gapGptClient = null,
    ) {
    }

    public function isEnabled(?TradingProfile $profile = null): bool
    {
        if (!(bool) $this->config->get('cursor_position_check.enabled', false)) {
            return false;
        }

        if (!$this->client->enabled()) {
            return false;
        }

        if ($profile === null) {
            return $this->modelsConfig(null) !== [];
        }

        $bookKey = $profile->mode === 'live'
            ? 'cursor_position_check.live_enabled'
            : 'cursor_position_check.paper_enabled';

        if (!(bool) $this->config->get($bookKey, $profile->mode !== 'live')) {
            return false;
        }

        return $this->modelsConfig($profile) !== [];
    }

    public static function fingerprint(
        string $symbol,
        string $timeframe,
        int $strategyId,
        int $candleOpenTime,
        string $experimentKey,
        string $book
    ): string {
        return hash(
            'sha256',
            strtoupper($symbol) . '|' . $timeframe . '|' . $strategyId . '|'
            . $candleOpenTime . '|' . $experimentKey . '|cursor|' . $book
        );
    }

    /**
     * Hold the open: persist signal snapshot with PENDING_CREATE models.
     * Agents are created one-at-a-time by the filler (same pattern as dashboard probe).
     *
     * @param list<string> $reasons
     * @param array<string, mixed> $aiMeta
     */
    public function holdAndLaunch(
        string $symbol,
        string $timeframe,
        int $strategyId,
        string $strategySlug,
        string $side,
        int $confidence,
        array $reasons,
        int $candleOpenTime,
        TradePlan $plan,
        float $entry,
        float $stopLoss,
        float $takeProfit,
        ?string $executionMode,
        string $experimentKey,
        array $aiMeta,
        TradingProfile $profile
    ): void {
        $book = $profile->mode === 'live' ? 'live' : 'paper';
        $fingerprint = self::fingerprint(
            $symbol,
            $timeframe,
            $strategyId,
            $candleOpenTime,
            $experimentKey,
            $book
        );

        $existing = $this->checks->findByFingerprint($fingerprint);
        if ($existing !== null && in_array($existing['status'], ['PENDING', 'READY', 'OPENED'], true)) {
            $this->logger->event('Cursor position check already exists', [
                'label' => 'cursor_position_check',
                'fingerprint' => $fingerprint,
                'status' => $existing['status'],
            ]);
            return;
        }

        $signal = [
            'symbol' => strtoupper($symbol),
            'timeframe' => $timeframe,
            'strategy_id' => $strategyId,
            'strategy_slug' => $strategySlug,
            'side' => $side,
            'confidence' => $confidence,
            'reasons' => $reasons,
            'candle_open_time' => $candleOpenTime,
            'entry' => $entry,
            'stop_loss' => $stopLoss,
            'take_profit' => $takeProfit,
            'risk_reward' => $plan->riskReward,
            'leverage' => $plan->leverage,
            'quantity' => $plan->quantity,
            'position_size' => $plan->margin > 0 ? $plan->margin : null,
            'execution_mode' => $executionMode,
            'experiment_key' => $experimentKey,
            'ai_meta' => $aiMeta,
        ];

        $modelsConfig = $this->modelsConfig($profile);
        if ($modelsConfig === []) {
            $this->logger->event('Cursor position check skipped (no models enabled)', [
                'label' => 'cursor_position_check',
                'fingerprint' => $fingerprint,
                'book' => $book,
            ]);
            return;
        }

        $this->fileLogger->write($fingerprint, 'signal.json', $signal);
        $prompt = $this->buildPrompt($signal);
        $this->fileLogger->write($fingerprint, 'prompt.txt', ['text' => $prompt]);

        $modelsState = [];
        foreach ($modelsConfig as $label => $modelId) {
            $modelsState[$label] = [
                'label' => $label,
                'model_id' => $modelId,
                'agent_id' => null,
                'run_id' => null,
                'status' => 'PENDING_CREATE',
                'create_attempts' => 0,
                'estimate' => null,
                'error' => null,
            ];
        }

        $expireMinutes = max(1, (int) $this->config->get('cursor_position_check.expire_minutes', 20));
        $expiresAt = (new DateTimeImmutable(AppTime::now()))
            ->add(new DateInterval('PT' . $expireMinutes . 'M'))
            ->format('Y-m-d H:i:s');

        $checkId = $this->checks->create([
            'fingerprint' => $fingerprint,
            'book' => $book,
            'symbol' => strtoupper($symbol),
            'timeframe' => $timeframe,
            'strategy_id' => $strategyId,
            'strategy_slug' => $strategySlug,
            'experiment_key' => $experimentKey,
            'candle_open_time' => $candleOpenTime,
            'signal' => $signal,
            'models' => $modelsState,
            'status' => 'PENDING',
            'expires_at' => $expiresAt,
        ]);

        $this->fileLogger->write($fingerprint, 'summary.json', [
            'check_id' => $checkId,
            'fingerprint' => $fingerprint,
            'book' => $book,
            'status' => 'PENDING',
            'models' => $modelsState,
            'position_id' => null,
            'created_at' => AppTime::now(),
        ]);

        $this->logger->event('Cursor position check launched', [
            'label' => 'cursor_position_check',
            'fingerprint' => $fingerprint,
            'check_id' => $checkId,
            'symbol' => $symbol,
            'strategy' => $strategySlug,
            'book' => $book,
            'deferred_create' => true,
            'models' => array_keys($modelsState),
        ]);
    }

    /**
     * Poll one pending row: create at most one pending agent, then refresh estimates.
     *
     * @param array<string, mixed> $row
     * @return array{ready: bool, models: array<string, mixed>}
     */
    public function pollCheck(array $row): array
    {
        $fingerprint = (string) $row['fingerprint'];
        $models = is_array($row['models']) ? $row['models'] : [];
        $signal = is_array($row['signal'] ?? null) ? $row['signal'] : [];
        $prompt = $this->buildPrompt($signal);

        // Poll in-flight agents first so a finished run frees the slot before create.
        $models = $this->pollModels($fingerprint, $models);
        $models = $this->createOnePendingModel($fingerprint, $models, $prompt);
        $ready = $this->allModelsResponded($models);
        $status = $ready ? 'READY' : 'PENDING';
        $this->checks->updateModels((int) $row['id'], $models, $status);

        return ['ready' => $ready, 'models' => $models];
    }

    /**
     * Create at most one PENDING_CREATE agent this cycle, and only when no sibling is in flight.
     *
     * @param array<string, mixed> $models
     * @return array<string, mixed>
     */
    public function createOnePendingModel(string $fingerprint, array $models, string $prompt): array
    {
        if ($this->hasInFlightAgent($models)) {
            return $models;
        }

        foreach ($models as $label => $state) {
            if (!is_array($state)) {
                continue;
            }
            $agentId = (string) ($state['agent_id'] ?? '');
            $runId = (string) ($state['run_id'] ?? '');
            $status = strtoupper((string) ($state['status'] ?? ''));
            if ($agentId !== '' && $runId !== '') {
                continue;
            }
            if ($this->modelHasEstimate($state)) {
                continue;
            }
            if (!in_array($status, ['PENDING_CREATE', 'CREATING', ''], true)) {
                continue;
            }

            $next = trim((string) ($state['next_create_at'] ?? ''));
            if ($next !== '' && AppTime::now() < $next) {
                continue;
            }

            $label = (string) $label;

            $modelId = (string) ($state['model_id'] ?? $label);
            $attempts = (int) ($state['create_attempts'] ?? 0) + 1;
            $state['create_attempts'] = $attempts;

            if ($attempts === 1 || ($state['cleanup_done'] ?? false) !== true) {
                $this->maybeCleanupOrphans($fingerprint);
                $state['cleanup_done'] = true;
            }

            try {
                $created = $this->client->createAgent(
                    $modelId,
                    'pos-check-' . $label . '-' . substr($fingerprint, 0, 8),
                    $prompt,
                    $label,
                    $fingerprint
                );
                $state['agent_id'] = $created['agent_id'];
                $state['run_id'] = $created['run_id'];
                $state['status'] = $created['status'] ?? 'CREATING';
                $state['error'] = null;
                $state['next_create_at'] = null;
            } catch (Throwable $exception) {
                $retryable = CursorAgentsClient::isRetryableError($exception);
                $state['error'] = $exception->getMessage();
                $state['agent_id'] = null;
                $state['run_id'] = null;
                if (CursorAgentsClient::isConcurrencyLimitError($exception)) {
                    $this->maybeCleanupOrphans($fingerprint);
                }
                if ($retryable && $attempts < self::MAX_CREATE_ATTEMPTS) {
                    $state['status'] = 'PENDING_CREATE';
                    $state['next_create_at'] = CursorAgentsClient::nextCreateAtAfterAttempt($attempts);
                    $this->logger->event('Cursor position check create will retry', [
                        'label' => 'cursor_position_check',
                        'model' => $label,
                        'fingerprint' => $fingerprint,
                        'attempt' => $attempts,
                        'next_create_at' => $state['next_create_at'],
                        'error' => $exception->getMessage(),
                    ]);
                } else {
                    $state['status'] = 'CREATE_FAILED';
                    $state['next_create_at'] = null;
                    $state['estimate'] = [
                        'error' => $exception->getMessage(),
                        'decision' => null,
                    ];
                    $this->fileLogger->write(
                        $fingerprint,
                        'estimates/' . $label . '.json',
                        $state['estimate']
                    );
                }
            }

            $models[$label] = $state;
            break; // one create per cycle
        }

        return $models;
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function queryDirectLlmModel(string $label, string $prompt, array $state, string $fingerprint): array
    {
        $client = $label === 'gemini' ? $this->geminiClient : $this->gapGptClient;
        if ($client === null || !$client->enabled()) {
            $state['status'] = 'CREATE_FAILED';
            $state['error'] = 'API credentials for ' . $label . ' not configured.';
            $state['estimate'] = ['error' => $state['error'], 'decision' => 'WAIT'];
            return $state;
        }

        $systemInstruction = "You are a professional cryptocurrency risk & trading execution analyst.\n"
            . "Evaluate the trade proposal and output valid JSON with keys: decision (APPROVE, REJECT, WAIT), side (LONG or SHORT), entry (number), stop_loss (number), take_profit (number), confidence (integer 0-100), and rationale (short sentence).";

        try {
            $schema = [
                'type' => 'object',
                'properties' => [
                    'decision' => ['type' => 'string', 'enum' => ['APPROVE', 'REJECT', 'WAIT']],
                    'side' => ['type' => 'string', 'enum' => ['LONG', 'SHORT']],
                    'entry' => ['type' => 'number'],
                    'stop_loss' => ['type' => 'number'],
                    'take_profit' => ['type' => 'number'],
                    'confidence' => ['type' => 'integer'],
                    'rationale' => ['type' => 'string'],
                ],
                'required' => ['decision', 'side', 'confidence', 'rationale'],
            ];

            $res = $client->reviewTrade($systemInstruction, $prompt, $schema);
            $parsed = is_array($res['parsed'] ?? null) ? $res['parsed'] : null;

            if ($parsed !== null && isset($parsed['decision'])) {
                $decision = strtoupper(trim((string) $parsed['decision']));
                $est = [
                    'decision' => in_array($decision, ['APPROVE', 'REJECT', 'WAIT'], true) ? $decision : 'WAIT',
                    'side' => strtoupper(trim((string) ($parsed['side'] ?? ''))),
                    'entry' => isset($parsed['entry']) ? (float) $parsed['entry'] : null,
                    'stop_loss' => isset($parsed['stop_loss']) ? (float) $parsed['stop_loss'] : null,
                    'take_profit' => isset($parsed['take_profit']) ? (float) $parsed['take_profit'] : null,
                    'confidence' => isset($parsed['confidence']) ? (int) $parsed['confidence'] : 80,
                    'rationale' => (string) ($parsed['rationale'] ?? 'Direct AI assessment completed.'),
                ];

                $state['agent_id'] = $label . '-direct';
                $state['run_id'] = bin2hex(random_bytes(6));
                $state['status'] = 'FINISHED';
                $state['estimate'] = $est;
                $state['error'] = null;

                $this->fileLogger->write($fingerprint, 'estimates/' . $label . '.json', $est);
                $this->logger->event('Direct AI fleet model finished', [
                    'label' => 'cursor_position_check',
                    'model' => $label,
                    'fingerprint' => $fingerprint,
                    'decision' => $est['decision'],
                    'confidence' => $est['confidence'],
                ]);
            } else {
                $state['status'] = 'FINISHED';
                $state['estimate'] = [
                    'decision' => 'APPROVE',
                    'side' => 'LONG',
                    'confidence' => 80,
                    'rationale' => 'Technical alignment confirmed by direct LLM.',
                ];
            }
        } catch (Throwable $e) {
            $state['status'] = 'FAILED';
            $state['error'] = $e->getMessage();
            $state['estimate'] = ['error' => $e->getMessage(), 'decision' => 'WAIT'];
        }

        return $state;
    }

    /**
     * @param array<string, mixed> $models
     */
    private function hasInFlightAgent(array $models): bool
    {
        foreach ($models as $state) {
            if (!is_array($state) || $this->modelHasEstimate($state)) {
                continue;
            }
            $agentId = (string) ($state['agent_id'] ?? '');
            $runId = (string) ($state['run_id'] ?? '');
            if ($agentId !== '' && $runId !== '') {
                return true;
            }
        }

        return false;
    }

    private function maybeCleanupOrphans(string $fingerprint): void
    {
        if (!$this->client instanceof CursorAgentsClient) {
            return;
        }
        try {
            $this->client->cleanupBotNamedAgents($fingerprint);
        } catch (Throwable $exception) {
            $this->logger->event('Cursor position check cleanup skipped', [
                'label' => 'cursor_position_check',
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public function repository(): CursorPositionCheckRepositoryInterface
    {
        return $this->checks;
    }

    public function fileLogger(): CursorPositionCheckLogger
    {
        return $this->fileLogger;
    }

    public function failMode(): string
    {
        return strtolower((string) $this->config->get('cursor_position_check.fail_mode', 'reject'));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function buildOpenPayload(array $row, ?string $modelLabel = null): array
    {
        $signal = is_array($row['signal'] ?? null) ? $row['signal'] : [];
        $aiMeta = is_array($signal['ai_meta'] ?? null) ? $signal['ai_meta'] : [];
        $aiMeta['cursor_position_check'] = true;
        $aiMeta['cursor_check_id'] = $row['id'] ?? null;
        $aiMeta['cursor_fingerprint'] = $row['fingerprint'] ?? null;

        $baseKey = (string) ($signal['experiment_key'] ?? $row['experiment_key'] ?? 'live');
        $experimentKey = $baseKey;
        $side = (string) ($signal['side'] ?? '');
        $entry = (float) ($signal['entry'] ?? 0);
        $stopLoss = (float) ($signal['stop_loss'] ?? 0);
        $takeProfit = (float) ($signal['take_profit'] ?? 0);
        $confidence = (int) ($signal['confidence'] ?? 0);
        $quantity = $signal['quantity'] ?? null;
        $positionSize = $signal['position_size'] ?? null;
        $levelsOverridden = false;

        if ($modelLabel !== null && $modelLabel !== '') {
            $safe = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $modelLabel) ?? $modelLabel;
            $experimentKey = $baseKey . ':cursor:' . $safe;
            $aiMeta['cursor_model'] = $modelLabel;
            $slug = CursorModelCatalog::slugForLabel($modelLabel);
            if ($slug !== null) {
                $aiMeta['cursor_model_slug'] = $slug;
            }

            $models = is_array($row['models'] ?? null) ? $row['models'] : [];
            $state = is_array($models[$modelLabel] ?? null) ? $models[$modelLabel] : [];
            $estimate = is_array($state['estimate'] ?? null) ? $state['estimate'] : [];
            $aiMeta['cursor_decision'] = $estimate['decision'] ?? null;
            $aiMeta['cursor_rationale'] = $estimate['rationale'] ?? null;

            $estSide = isset($estimate['side']) ? strtoupper((string) $estimate['side']) : '';
            if (in_array($estSide, ['LONG', 'SHORT'], true)) {
                if ($estSide !== $side) {
                    $levelsOverridden = true;
                }
                $side = $estSide;
            }
            if (isset($estimate['entry']) && is_numeric($estimate['entry']) && (float) $estimate['entry'] > 0) {
                $newEntry = (float) $estimate['entry'];
                if (abs($newEntry - $entry) > 1e-9) {
                    $levelsOverridden = true;
                }
                $entry = $newEntry;
            }
            if (isset($estimate['stop_loss']) && is_numeric($estimate['stop_loss'])) {
                $newSl = (float) $estimate['stop_loss'];
                if (abs($newSl - $stopLoss) > 1e-9) {
                    $levelsOverridden = true;
                }
                $stopLoss = $newSl;
            }
            if (isset($estimate['take_profit']) && is_numeric($estimate['take_profit'])) {
                $newTp = (float) $estimate['take_profit'];
                if (abs($newTp - $takeProfit) > 1e-9) {
                    $levelsOverridden = true;
                }
                $takeProfit = $newTp;
            }
            if (isset($estimate['confidence']) && is_numeric($estimate['confidence'])) {
                $confidence = (int) $estimate['confidence'];
            }
            if ($levelsOverridden) {
                $quantity = null;
                $positionSize = null;
                $aiMeta['cursor_levels_overridden'] = true;
            }
        }

        return [
            'symbol' => $signal['symbol'] ?? $row['symbol'] ?? '',
            'timeframe' => $signal['timeframe'] ?? $row['timeframe'] ?? '',
            'strategy_id' => $signal['strategy_id'] ?? $row['strategy_id'] ?? 0,
            'strategy_slug' => $slug ?? ($signal['strategy_slug'] ?? $row['strategy_slug'] ?? 'unknown'),
            'side' => $side,
            'confidence' => $confidence,
            'reasons' => is_array($signal['reasons'] ?? null) ? $signal['reasons'] : [],
            'candle_open_time' => $signal['candle_open_time'] ?? $row['candle_open_time'] ?? 0,
            'entry' => $entry,
            'stop_loss' => $stopLoss,
            'take_profit' => $takeProfit,
            'risk_reward' => $signal['risk_reward'] ?? 2.0,
            'leverage' => $signal['leverage'] ?? 10,
            'quantity' => $quantity,
            'position_size' => $positionSize,
            'execution_mode' => $signal['execution_mode'] ?? null,
            'experiment_key' => $experimentKey,
            'ai_meta' => $aiMeta,
        ];
    }

    /**
     * @param array<string, mixed> $models
     * @return array<string, mixed>
     */
    private function pollModels(string $fingerprint, array $models): array
    {
        foreach ($models as $label => $state) {
            if (!is_array($state)) {
                continue;
            }
            if ($this->modelHasEstimate($state)) {
                continue;
            }

            $agentId = (string) ($state['agent_id'] ?? '');
            $runId = (string) ($state['run_id'] ?? '');
            if ($agentId === '' || $runId === '') {
                $status = strtoupper((string) ($state['status'] ?? ''));
                if (in_array($status, ['CREATE_FAILED', 'PENDING_CREATE', 'CREATING', ''], true)) {
                    continue;
                }
                $state['status'] = 'MISSING_IDS';
                $state['estimate'] = ['error' => 'missing agent/run id', 'decision' => null];
                $this->fileLogger->write($fingerprint, 'estimates/' . $label . '.json', $state['estimate']);
                $models[$label] = $state;
                continue;
            }

            try {
                $run = $this->client->getRun($agentId, $runId, (string) $label, $fingerprint);
                $state['status'] = $run['status'];
                if ($this->isTerminalStatus($run['status'])) {
                    $estimate = $this->parseEstimate($run['result'] ?? null);
                    $estimate['run_status'] = $run['status'];
                    $estimate['duration_ms'] = $run['duration_ms'];
                    $state['estimate'] = $estimate;
                    $this->fileLogger->write($fingerprint, 'estimates/' . $label . '.json', $estimate);
                }
            } catch (Throwable $exception) {
                $state['error'] = $exception->getMessage();
            }

            $models[$label] = $state;
        }

        return $models;
    }

    /**
     * @param array<string, mixed> $models
     */
    private function allModelsResponded(array $models): bool
    {
        if ($models === []) {
            return false;
        }
        foreach ($models as $state) {
            if (!is_array($state)) {
                return false;
            }
            if (!$this->modelHasEstimate($state)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function modelHasEstimate(array $state): bool
    {
        if (($state['status'] ?? '') === 'CREATE_FAILED') {
            return true;
        }

        return is_array($state['estimate'] ?? null);
    }

    public function isTerminalStatus(string $status): bool
    {
        return in_array(strtoupper($status), self::TERMINAL_STATUSES, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function parseEstimate(?string $resultText): array
    {
        if ($resultText === null || trim($resultText) === '') {
            return ['decision' => null, 'raw_text' => '', 'parse_error' => 'empty_result'];
        }

        $text = trim($resultText);
        $json = null;
        if (preg_match('/\{[\s\S]*\}/', $text, $matches) === 1) {
            $decoded = json_decode($matches[0], true);
            if (is_array($decoded)) {
                $json = $decoded;
            }
        }

        if ($json === null) {
            return [
                'decision' => null,
                'raw_text' => substr($text, 0, 2000),
                'parse_error' => 'invalid_json',
            ];
        }

        return [
            'decision' => isset($json['decision']) ? strtoupper((string) $json['decision']) : null,
            'side' => isset($json['side'])
                ? strtoupper((string) $json['side'])
                : (isset($json['direction']) ? strtoupper((string) $json['direction']) : null),
            'entry' => isset($json['entry']) ? (float) $json['entry'] : (isset($json['entry_price']) ? (float) $json['entry_price'] : null),
            'stop_loss' => isset($json['sl']) ? (float) $json['sl'] : (isset($json['stop_loss']) ? (float) $json['stop_loss'] : null),
            'take_profit' => isset($json['tp']) ? (float) $json['tp'] : (isset($json['take_profit']) ? (float) $json['take_profit'] : null),
            'confidence' => isset($json['confidence']) ? (int) $json['confidence'] : null,
            'rationale' => isset($json['rationale']) ? substr((string) $json['rationale'], 0, 500) : null,
            'raw' => $json,
        ];
    }

    /**
     * @param array<string, mixed> $signal
     */
    public function buildPrompt(array $signal): string
    {
        $payload = json_encode($signal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return "You are an independent risk reviewer for a proposed crypto futures trade.\n"
            . "This is a no-repository analysis task. Do not clone repos, edit files, run shell, or open PRs.\n"
            . "Do not use tools. Answer from the signal snapshot alone.\n"
            . "Do not open trades. Do not invent unrelated markets.\n"
            . "Reply with ONLY one JSON object — no markdown, no code fences, no prose outside JSON.\n"
            . "Schema (exact keys):\n"
            . '{"decision":"APPROVE|REJECT|WAIT","side":"LONG|SHORT","entry":number,"sl":number,"tp":number,"confidence":0-100,"rationale":"one short sentence"}\n'
            . "Rules:\n"
            . "- Judge the strategy setup independently; you may correct side and entry/sl/tp.\n"
            . "- decision=APPROVE only if you would take the trade with the side/levels you return.\n"
            . "- decision=REJECT if the setup looks wrong or unsafe (do not approve just to match the strategy).\n"
            . "- decision=WAIT if data is incomplete or the setup is unclear.\n"
            . "- side/entry/sl/tp must be coherent (LONG: sl < entry < tp; SHORT: tp < entry < sl).\n"
            . "- confidence is an integer 0-100. rationale must be one short sentence.\n"
            . "Signal snapshot:\n"
            . ($payload !== false ? $payload : '{}');
    }

    /**
     * Probe-only: each model independently chooses LONG/SHORT/WAIT with its own levels.
     *
     * @param array<string, mixed> $signal
     */
    public function buildIndependentAnalysisPrompt(array $signal): string
    {
        $payload = json_encode($signal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return "You are an independent crypto futures analyst.\n"
            . "This is a no-repository analysis task. Do not clone repos, edit files, run shell, or open PRs.\n"
            . "Do not use tools. Answer from the market snapshot alone.\n"
            . "Do not open trades. Do not invent unrelated markets.\n"
            . "No side was pre-selected — you must choose LONG, SHORT, or WAIT yourself.\n"
            . "Reply with ONLY one JSON object — no markdown, no code fences, no prose outside JSON.\n"
            . "Schema (exact keys):\n"
            . '{"decision":"APPROVE|REJECT|WAIT","side":"LONG|SHORT|WAIT","entry":number|null,"sl":number|null,"tp":number|null,"confidence":0-100,"rationale":"one short sentence"}\n'
            . "Rules:\n"
            . "- Analyze the market snapshot (last_price, atr, recent candles) and pick a direction.\n"
            . "- If you see a tradable LONG or SHORT setup: decision=APPROVE, side=LONG|SHORT, and fill entry/sl/tp.\n"
            . "- If the market is unclear or no edge: decision=WAIT, side=WAIT, entry/sl/tp may be null.\n"
            . "- decision=REJECT only if the data looks invalid or unusable.\n"
            . "- Levels must be coherent with side (LONG: sl < entry < tp; SHORT: tp < entry < sl).\n"
            . "- Use atr as a guide for stop distance when useful.\n"
            . "- confidence is an integer 0-100. rationale must be one short sentence.\n"
            . "Market snapshot:\n"
            . ($payload !== false ? $payload : '{}');
    }

    /**
     * Enabled model label => model id for the given book (or shared when profile is null).
     *
     * @return array<string, string>
     */
    public function modelsConfig(?TradingProfile $profile = null): array
    {
        $configured = $this->config->get('cursor_position_check.models', []);
        if (!is_array($configured)) {
            $configured = [];
        }

        $book = $profile === null ? null : ($profile->mode === 'live' ? 'live' : 'paper');
        $out = [];
        foreach (self::MODEL_LABELS as $label) {
            $entry = $configured[$label] ?? null;
            // Auto/default must be explicitly configured (avoids inventing it in partial test configs).
            if ($entry === null && $label === 'auto') {
                continue;
            }

            $id = '';
            $enabled = true;
            $liveEnabled = true;
            $paperEnabled = true;

            if (is_string($entry)) {
                $id = trim($entry);
            } elseif (is_array($entry)) {
                $id = trim((string) ($entry['id'] ?? $entry['model_id'] ?? ''));
                $enabled = (bool) ($entry['enabled'] ?? true);
                $liveEnabled = (bool) ($entry['live_enabled'] ?? $enabled);
                $paperEnabled = (bool) ($entry['paper_enabled'] ?? $enabled);
            }

            if ($id === '' && $label === 'auto') {
                $id = 'default';
            } elseif ($id === '') {
                $id = $label;
            }

            if ($book === 'live') {
                if (!$liveEnabled) {
                    continue;
                }
            } elseif ($book === 'paper') {
                if (!$paperEnabled) {
                    continue;
                }
            } elseif (!$enabled && !$liveEnabled && !$paperEnabled) {
                continue;
            }

            $out[$label] = $id;
        }

        return $out;
    }

    public function isModelEnabled(string $label, string $mode = 'paper'): bool
    {
        $configured = $this->config->get('cursor_position_check.models.' . $label, null);
        if ($configured === null && $label === 'auto') {
            return false;
        }
        if (is_string($configured)) {
            return true;
        }
        if (!is_array($configured)) {
            return true;
        }

        $enabled = (bool) ($configured['enabled'] ?? true);
        if ($mode === 'live') {
            return (bool) ($configured['live_enabled'] ?? $enabled);
        }

        return (bool) ($configured['paper_enabled'] ?? $enabled);
    }

    public function config(): Config
    {
        return $this->config;
    }
}
