<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use RuntimeException;
use Throwable;
use TradingBot\Data\Candle;
use TradingBot\Data\MarketDataProvider;
use TradingBot\Indicators\ATR;
use TradingBot\Indicators\Series;
use TradingBot\Support\AppTime;
use TradingBot\Support\Config;
use TradingBot\Support\Logger;
use TradingBot\Trading\TradingProfile;

/**
 * Dashboard connectivity probe: live market sample → Cursor models → estimates.
 * Never opens trades and never writes cursor_position_checks rows.
 */
final class CursorModelProbe
{
    private const LOG_DIR = 'logs/cursor-probe';

    private const MAX_CREATE_ATTEMPTS = 5;

    public function __construct(
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly MarketDataProvider $market,
        private readonly CursorPositionChecker $checker,
        private readonly CursorAgentsClientInterface $client,
        private readonly string $rootPath,
    ) {
    }

    /**
     * Lightweight meta for dashboard payload (no live probe results).
     *
     * @return array{enabled: bool, client_enabled: bool, models: list<string>, configured: array<string, string>, timeframes: list<string>}
     */
    public function meta(?TradingProfile $profile = null): array
    {
        $models = $this->checker->modelsConfig($profile);
        $timeframes = $this->config->get('market.timeframes', ['1m', '5m', '15m', '1h']);
        if (!is_array($timeframes) || $timeframes === []) {
            $timeframes = ['1m', '5m', '15m', '1h'];
        }

        return [
            'enabled' => $this->checker->isEnabled($profile) && $this->client->enabled(),
            'client_enabled' => $this->client->enabled(),
            'models' => array_keys($models),
            'configured' => $models,
            'timeframes' => array_values(array_map('strval', $timeframes)),
        ];
    }

    /**
     * Fetch Cloud Agent models from Cursor API and compare to configured IDs.
     *
     * @return array{
     *   models: list<array<string, mixed>>,
     *   configured: array<string, string>,
     *   configured_status: array<string, array{id: string, available: bool, resolved_id: string, resolved_params: list<array{id: string, value: string}>}>
     * }
     */
    public function listApiModels(?TradingProfile $profile = null): array
    {
        $configured = $this->checker->modelsConfig($profile);
        $models = $this->client->listModels('dashboard-models');

        $status = [];
        foreach ($configured as $label => $modelId) {
            $id = trim((string) $modelId);
            $resolved = $id !== '' ? CursorModelSelection::resolve($id, $models) : ['id' => '', 'params' => []];
            $status[(string) $label] = [
                'id' => $id,
                'available' => $id !== '' && (
                    CursorModelCatalog::isAutoDefaultId($id)
                    || CursorModelSelection::isDirectCloudId($id)
                    || CursorModelSelection::isAvailable($id, $models)
                ),
                'resolved_id' => CursorModelCatalog::isAutoDefaultId($id) ? 'default' : $resolved['id'],
                'resolved_params' => CursorModelCatalog::isAutoDefaultId($id) ? [] : $resolved['params'],
                'auto_default' => CursorModelCatalog::isAutoDefaultId($id) || $label === 'auto',
            ];
        }

        return [
            'models' => $models,
            'configured' => $configured,
            'configured_status' => $status,
        ];
    }

    /**
     * @return array{probe_id: string, signal: array<string, mixed>, models: array<string, mixed>, ready: bool}
     */
    public function start(
        string $symbol,
        string $timeframe,
        TradingProfile $profile
    ): array {
        if (!$this->client->enabled()) {
            throw new RuntimeException('cursor_client_disabled');
        }

        $symbol = strtoupper(trim($symbol));
        $timeframe = trim($timeframe);

        $allowed = $this->config->get('market.symbols', []);
        if (!is_array($allowed)) {
            $allowed = [];
        }
        $allowedUpper = array_map(
            static fn ($s): string => strtoupper(trim((string) $s)),
            $allowed
        );
        if ($symbol === '' || !in_array($symbol, $allowedUpper, true)) {
            throw new RuntimeException('invalid_symbol');
        }

        $allowedTf = $this->config->get('market.timeframes', ['1m', '5m', '15m', '1h']);
        if (!is_array($allowedTf)) {
            $allowedTf = ['1m', '5m', '15m', '1h'];
        }
        $allowedTf = array_map('strval', $allowedTf);
        if ($timeframe === '' || !in_array($timeframe, $allowedTf, true)) {
            throw new RuntimeException('invalid_timeframe');
        }

        $modelsConfig = $this->checker->modelsConfig($profile);
        if ($modelsConfig === []) {
            throw new RuntimeException('no_enabled_models');
        }

        $ticker = $this->market->getTicker($symbol);
        $lastPrice = (float) $ticker->price;
        if ($lastPrice <= 0) {
            throw new RuntimeException('invalid_ticker_price');
        }

        /** @var list<Candle> $candles */
        $candles = $this->market->getCandles($symbol, $timeframe, 100);
        if (count($candles) < 20) {
            throw new RuntimeException('insufficient_candles');
        }

        $atrPeriod = (int) $this->config->get('indicators.atr_period', 14);
        $atr = ATR::last(
            Series::highs($candles),
            Series::lows($candles),
            Series::closes($candles),
            $atrPeriod
        );
        $last = $candles[array_key_last($candles)];
        $candleOpenTime = (int) $last->openTime;

        $recent = array_slice($candles, -20);
        $compactCandles = [];
        foreach ($recent as $candle) {
            $compactCandles[] = [
                't' => (int) $candle->openTime,
                'o' => round((float) $candle->open, 6),
                'h' => round((float) $candle->high, 6),
                'l' => round((float) $candle->low, 6),
                'c' => round((float) $candle->close, 6),
            ];
        }

        $signal = [
            'symbol' => $symbol,
            'timeframe' => $timeframe,
            'strategy_id' => 0,
            'strategy_slug' => 'dashboard_probe',
            'side' => null,
            'confidence' => null,
            'reasons' => ['dashboard_probe', 'independent_analysis'],
            'candle_open_time' => $candleOpenTime,
            'last_price' => $lastPrice,
            'entry' => null,
            'stop_loss' => null,
            'take_profit' => null,
            'risk_reward' => (float) $this->config->get('trading.risk_reward', 2.0),
            'leverage' => (int) $this->config->get('trading.default_leverage', 10),
            'execution_mode' => 'probe',
            'experiment_key' => 'dashboard:cursor_probe',
            'ai_meta' => [
                'cursor_probe' => true,
                'independent_analysis' => true,
                'atr' => $atr,
                'atr_period' => $atrPeriod,
                'candles' => $compactCandles,
            ],
        ];

        $prompt = $this->checker->buildIndependentAnalysisPrompt($signal);
        $probeId = bin2hex(random_bytes(8));
        $logKey = 'probe:' . $probeId;
        $models = [];

        foreach ($modelsConfig as $label => $modelId) {
            $label = (string) $label;
            $models[$label] = [
                'label' => $label,
                'model_id' => (string) $modelId,
                'agent_name' => substr('probe-' . $symbol . '-' . $label . '-' . $probeId, 0, 100),
                'agent_id' => '',
                'run_id' => '',
                'status' => 'PENDING_CREATE',
                'create_attempts' => 0,
                'next_create_at' => null,
                'estimate' => null,
                'error' => null,
            ];
        }

        $state = [
            'probe_id' => $probeId,
            'created_at' => AppTime::now(),
            'updated_at' => AppTime::now(),
            'book' => $profile->mode === 'live' ? 'live' : 'paper',
            'signal' => $signal,
            'prompt' => $prompt,
            'models' => $models,
            'ready' => false,
            'log_key' => $logKey,
        ];
        $this->save($probeId, $state);

        $this->logger->event('Cursor probe started', [
            'label' => 'cursor_probe',
            'probe_id' => $probeId,
            'symbol' => $symbol,
            'timeframe' => $timeframe,
            'last_price' => $lastPrice,
            'models' => array_keys($models),
        ]);

        return $this->publicState($state);
    }

    /**
     * @return array{probe_id: string, signal: array<string, mixed>, models: array<string, mixed>, ready: bool}
     */
    public function poll(string $probeId): array
    {
        $probeId = preg_replace('/[^a-f0-9]/', '', strtolower(trim($probeId))) ?? '';
        if ($probeId === '' || strlen($probeId) < 8) {
            throw new RuntimeException('invalid_probe_id');
        }

        $state = $this->load($probeId);
        if ($state === null) {
            throw new RuntimeException('probe_not_found');
        }

        if (!empty($state['ready'])) {
            return $this->publicState($state);
        }

        $models = is_array($state['models'] ?? null) ? $state['models'] : [];
        $logKey = (string) ($state['log_key'] ?? ('probe:' . $probeId));
        $prompt = (string) ($state['prompt'] ?? '');

        // Pass 1: poll any in-flight agents (never create while one is live).
        foreach ($models as $label => $modelState) {
            if (!is_array($modelState) || $this->modelResolved($modelState)) {
                continue;
            }
            $agentId = (string) ($modelState['agent_id'] ?? '');
            $runId = (string) ($modelState['run_id'] ?? '');
            if ($agentId === '' || $runId === '') {
                continue;
            }

            try {
                $run = $this->client->getRun($agentId, $runId, (string) $label, $logKey);
                $modelState['status'] = (string) ($run['status'] ?? '');
                if ($this->checker->isTerminalStatus($modelState['status'])) {
                    $estimate = $this->checker->parseEstimate($run['result'] ?? null);
                    $estimate['run_status'] = $modelState['status'];
                    $estimate['duration_ms'] = $run['duration_ms'] ?? null;
                    $modelState['estimate'] = $estimate;
                    $modelState['error'] = null;
                    $modelState['next_create_at'] = null;
                }
            } catch (Throwable $exception) {
                $modelState['error'] = $exception->getMessage();
                if (!CursorAgentsClient::isRetryableError($exception)) {
                    $this->logger->exception('Cursor probe poll failed', $exception, [
                        'label' => 'cursor_probe',
                        'model' => $label,
                        'probe_id' => $probeId,
                    ]);
                }
            }
            $models[$label] = $modelState;
        }

        // Pass 2: create next model only when no agent is in flight.
        if (!$this->hasInFlightAgent($models)) {
            foreach ($models as $label => $modelState) {
                if (!is_array($modelState) || $this->modelResolved($modelState)) {
                    continue;
                }
                $agentId = (string) ($modelState['agent_id'] ?? '');
                $runId = (string) ($modelState['run_id'] ?? '');
                $status = strtoupper((string) ($modelState['status'] ?? ''));
                if ($agentId !== '' && $runId !== '') {
                    continue;
                }
                if (!in_array($status, ['PENDING_CREATE', 'CREATING', ''], true)) {
                    $modelState['status'] = 'MISSING_IDS';
                    $modelState['estimate'] = ['decision' => null, 'error' => 'missing agent/run id'];
                    $models[$label] = $modelState;
                    continue;
                }
                if (!$this->canAttemptCreate($modelState)) {
                    $models[$label] = $modelState;
                    continue;
                }

                $models[$label] = $this->createPendingModel(
                    $modelState,
                    (string) $label,
                    $prompt,
                    $logKey,
                    (string) ($state['probe_id'] ?? $probeId)
                );
                break; // one create per poll
            }
        }

        $state['models'] = $models;
        $state['ready'] = $this->allResolved($models);
        $state['updated_at'] = AppTime::now();
        $this->save($probeId, $state);

        return $this->publicState($state);
    }

    /**
     * @param array<string, mixed> $models
     */
    private function hasInFlightAgent(array $models): bool
    {
        foreach ($models as $state) {
            if (!is_array($state) || $this->modelResolved($state)) {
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

    /**
     * @param array<string, mixed> $modelState
     */
    private function canAttemptCreate(array $modelState): bool
    {
        $next = trim((string) ($modelState['next_create_at'] ?? ''));
        if ($next === '') {
            return true;
        }

        return AppTime::now() >= $next;
    }

    /**
     * @param array<string, mixed> $models
     */
    private function allResolved(array $models): bool
    {
        if ($models === []) {
            return false;
        }
        foreach ($models as $state) {
            if (!is_array($state) || !$this->modelResolved($state)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $modelState
     * @return array<string, mixed>
     */
    private function createPendingModel(
        array $modelState,
        string $label,
        string $prompt,
        string $logKey,
        string $probeId
    ): array {
        if ($prompt === '') {
            $modelState['status'] = 'CREATE_FAILED';
            $modelState['error'] = 'missing probe prompt';
            $modelState['estimate'] = ['decision' => null, 'error' => 'missing probe prompt'];

            return $modelState;
        }

        $modelId = (string) ($modelState['model_id'] ?? $label);
        $name = (string) ($modelState['agent_name'] ?? '');
        if ($name === '') {
            $name = substr('probe-' . $label . '-' . $probeId, 0, 100);
        }

        $attempts = (int) ($modelState['create_attempts'] ?? 0) + 1;
        $modelState['create_attempts'] = $attempts;

        if ($attempts === 1 || ($modelState['cleanup_done'] ?? false) !== true) {
            $this->maybeCleanupOrphans($logKey);
            $modelState['cleanup_done'] = true;
        }

        try {
            $created = $this->client->createAgent($modelId, $name, $prompt, $label, $logKey);
            $modelState['agent_id'] = (string) ($created['agent_id'] ?? '');
            $modelState['run_id'] = (string) ($created['run_id'] ?? '');
            $modelState['status'] = (string) ($created['status'] ?? 'CREATING');
            $modelState['error'] = null;
            $modelState['next_create_at'] = null;
            if ($modelState['agent_id'] === '' || $modelState['run_id'] === '') {
                $modelState['status'] = 'CREATE_FAILED';
                $modelState['error'] = 'missing agent/run id';
                $modelState['estimate'] = [
                    'decision' => null,
                    'error' => 'missing agent/run id',
                ];
            }
        } catch (Throwable $exception) {
            $retryable = CursorAgentsClient::isRetryableError($exception);
            $modelState['error'] = $exception->getMessage();
            $modelState['agent_id'] = '';
            $modelState['run_id'] = '';
            if (CursorAgentsClient::isConcurrencyLimitError($exception)) {
                $this->maybeCleanupOrphans($logKey);
            }
            if ($retryable && $attempts < self::MAX_CREATE_ATTEMPTS) {
                $modelState['status'] = 'PENDING_CREATE';
                $modelState['next_create_at'] = CursorAgentsClient::nextCreateAtAfterAttempt($attempts);
                $this->logger->event('Cursor probe create will retry', [
                    'label' => 'cursor_probe',
                    'model' => $label,
                    'probe_id' => $probeId,
                    'attempt' => $attempts,
                    'next_create_at' => $modelState['next_create_at'],
                    'error' => $exception->getMessage(),
                ]);
            } else {
                $modelState['status'] = 'CREATE_FAILED';
                $modelState['next_create_at'] = null;
                $modelState['estimate'] = [
                    'decision' => null,
                    'error' => $exception->getMessage(),
                ];
                $this->logger->exception('Cursor probe create failed', $exception, [
                    'label' => 'cursor_probe',
                    'model' => $label,
                    'probe_id' => $probeId,
                    'attempt' => $attempts,
                ]);
            }
        }

        return $modelState;
    }

    private function maybeCleanupOrphans(string $logKey): void
    {
        if (!$this->client instanceof CursorAgentsClient) {
            return;
        }
        try {
            $this->client->cleanupBotNamedAgents($logKey);
        } catch (Throwable $exception) {
            $this->logger->event('Cursor probe cleanup skipped', [
                'label' => 'cursor_probe',
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private function modelResolved(array $state): bool
    {
        $status = strtoupper((string) ($state['status'] ?? ''));
        if (in_array($status, ['CREATE_FAILED', 'MISSING_IDS'], true)) {
            return true;
        }

        return is_array($state['estimate'] ?? null);
    }

    /**
     * @param array<string, mixed> $state
     * @return array{probe_id: string, signal: array<string, mixed>, models: array<string, mixed>, ready: bool}
     */
    private function publicState(array $state): array
    {
        $modelsOut = [];
        $models = is_array($state['models'] ?? null) ? $state['models'] : [];
        foreach ($models as $label => $modelState) {
            if (!is_array($modelState)) {
                continue;
            }
            $estimate = is_array($modelState['estimate'] ?? null) ? $modelState['estimate'] : null;
            $modelsOut[(string) $label] = [
                'label' => (string) $label,
                'model_id' => (string) ($modelState['model_id'] ?? ''),
                'status' => (string) ($modelState['status'] ?? ''),
                'error' => $modelState['error'] ?? ($estimate['error'] ?? null),
                'create_attempts' => (int) ($modelState['create_attempts'] ?? 0),
                'next_create_at' => $modelState['next_create_at'] ?? null,
                'decision' => $estimate['decision'] ?? null,
                'side' => $estimate['side'] ?? null,
                'entry' => $estimate['entry'] ?? null,
                'stop_loss' => $estimate['stop_loss'] ?? null,
                'take_profit' => $estimate['take_profit'] ?? null,
                'confidence' => $estimate['confidence'] ?? null,
                'rationale' => $estimate['rationale'] ?? null,
                'duration_ms' => $estimate['duration_ms'] ?? null,
                'parse_error' => $estimate['parse_error'] ?? null,
                'has_estimate' => $estimate !== null,
            ];
        }

        $signal = is_array($state['signal'] ?? null) ? $state['signal'] : [];
        // Do not dump full candle history into the dashboard JSON repeatedly.
        if (isset($signal['ai_meta']) && is_array($signal['ai_meta'])) {
            $meta = $signal['ai_meta'];
            if (isset($meta['candles']) && is_array($meta['candles'])) {
                $meta['candle_count'] = count($meta['candles']);
                unset($meta['candles']);
            }
            $signal['ai_meta'] = $meta;
        }

        return [
            'probe_id' => (string) ($state['probe_id'] ?? ''),
            'signal' => $signal,
            'models' => $modelsOut,
            'ready' => (bool) ($state['ready'] ?? false),
        ];
    }

    /**
     * @param array<string, mixed> $state
     */
    private function save(string $probeId, array $state): void
    {
        $dir = $this->probeDir();
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException('probe_dir_unavailable');
        }
        $path = $dir . DIRECTORY_SEPARATOR . $probeId . '.json';
        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('probe_encode_failed');
        }
        if (file_put_contents($path, $json) === false) {
            throw new RuntimeException('probe_write_failed');
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function load(string $probeId): ?array
    {
        $path = $this->probeDir() . DIRECTORY_SEPARATOR . $probeId . '.json';
        if (!is_file($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function probeDir(): string
    {
        return rtrim($this->rootPath, DIRECTORY_SEPARATOR . '/')
            . DIRECTORY_SEPARATOR
            . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, self::LOG_DIR);
    }
}
