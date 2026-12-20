<?php

declare(strict_types=1);

namespace TradingBot\Ai;

use RuntimeException;
use Throwable;
use TradingBot\Support\AppTime;
use TradingBot\Support\Logger;

final class CursorAgentsClient implements CursorAgentsClientInterface
{
    public const RETRYABLE_CODE = 28;

    private readonly string $baseUrl;

    /** @var list<array<string, mixed>>|null */
    private ?array $modelsCatalog = null;

    public function __construct(
        private readonly Logger $logger,
        string $apiBase,
        private readonly string $apiKey = '',
        private readonly string $proxySecret = '',
        private readonly int $timeoutSeconds = 60,
        private readonly ?CursorWorkerRequestLogger $workerLogger = null,
    ) {
        $this->baseUrl = self::normalizeBaseUrl($apiBase);
    }

    /**
     * Whether a transport/HTTP failure should be retried on a later poll cycle.
     */
    public static function isRetryableError(Throwable $exception): bool
    {
        if (self::isConcurrencyLimitError($exception)) {
            return true;
        }
        $code = (int) $exception->getCode();
        if ($code === self::RETRYABLE_CODE || $code === 504 || $code === 502 || $code === 503) {
            return true;
        }
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'timed out')
            || str_contains($message, 'timeout')
            || str_contains($message, '0 bytes received')
            || str_contains($message, 'retryable')
            || str_contains($message, 'upstream timed out')
            || str_contains($message, 'operation timed out');
    }

    /**
     * Cursor plan concurrency / Ultra simultaneous-agent limit.
     */
    public static function isConcurrencyLimitError(Throwable $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'upgrade to ultra')
            || str_contains($message, 'simultaneously')
            || str_contains($message, 'reached the limit')
            || str_contains($message, 'run more cloud agents')
            || (str_contains($message, 'cloud agents') && str_contains($message, 'limit'));
    }

    /**
     * Cooldown seconds after a failed create attempt (1-based attempt number).
     */
    public static function createBackoffSeconds(int $attempt): int
    {
        $schedule = [30, 60, 120, 120, 180];
        $idx = max(0, min(count($schedule) - 1, $attempt - 1));

        return $schedule[$idx];
    }

    public static function nextCreateAtAfterAttempt(int $attempt): string
    {
        return AppTime::fromUnix(time() + self::createBackoffSeconds($attempt));
    }

    public function enabled(): bool
    {
        return $this->baseUrl !== '';
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public static function normalizeBaseUrl(string $apiBase): string
    {
        $base = rtrim(trim($apiBase), '/');
        if ($base === '') {
            return '';
        }
        if (str_ends_with(strtolower($base), '/v1')) {
            return $base;
        }

        return $base . '/v1';
    }

    /**
     * @return array{agent_id: string, run_id: string, status: ?string, raw: array}
     */
    public function createAgent(
        string $modelId,
        string $name,
        string $promptText,
        string $modelLabel = '',
        ?string $logKey = null
    ): array {
        if (!$this->enabled()) {
            throw new RuntimeException('Cursor API base URL is not configured.');
        }

        $label = $modelLabel !== '' ? $modelLabel : 'unknown';
        $useDefaultModel = CursorModelCatalog::isAutoDefaultId($modelId)
            || strtolower($label) === 'auto';

        $selection = $useDefaultModel
            ? ['id' => 'default', 'params' => []]
            : $this->resolveModelSelection($modelId, $logKey);

        // No-repo analysis: omit repos/env. mode=plan is closest to ask/analyze-only.
        $body = [
            'prompt' => ['text' => $promptText],
            'name' => substr($name, 0, 100),
            'mode' => 'plan',
        ];
        // Omit model entirely so Cursor resolves user → team → system default.
        if (!$useDefaultModel) {
            $modelPayload = ['id' => $selection['id']];
            if ($selection['params'] !== []) {
                $modelPayload['params'] = $selection['params'];
            }
            $body['model'] = $modelPayload;
        }

        $url = $this->baseUrl . '/agents';
        $prefix = $this->logPrefix($logKey, 'create');

        $this->logWorkerRequest($label, $prefix . '.request.json', [
            'method' => 'POST',
            'path' => '/v1/agents',
            'url' => $url,
            'model_id' => $modelId,
            'resolved_model_id' => $useDefaultModel ? null : $selection['id'],
            'resolved_params' => $useDefaultModel ? [] : $selection['params'],
            'auto_default' => $useDefaultModel,
            'model_label' => $label,
            'body' => $body,
            'ts' => gmdate('c'),
        ]);
        $this->logger->event('Cursor worker request', [
            'label' => 'cursor_worker',
            'model' => $label,
            'model_label' => $label,
            'model_id' => $modelId,
            'resolved_model_id' => $useDefaultModel ? null : $selection['id'],
            'auto_default' => $useDefaultModel,
            'method' => 'POST',
            'path' => '/v1/agents',
            'fingerprint' => $logKey !== null ? substr((string) $logKey, 0, 8) : null,
            'phase' => 'request',
        ]);

        $started = microtime(true);
        try {
            $raw = $this->request('POST', $url, $body, $label);
            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $this->logWorkerRequest($label, $prefix . '.response.json', [
                'ok' => true,
                'status' => 200,
                'model_label' => $label,
                'duration_ms' => $durationMs,
                'body' => $raw,
                'ts' => gmdate('c'),
            ]);
            $this->logger->event('Cursor worker response', [
                'label' => 'cursor_worker',
                'model' => $label,
                'model_label' => $label,
                'method' => 'POST',
                'path' => '/v1/agents',
                'ok' => true,
                'status' => 200,
                'duration_ms' => $durationMs,
                'agent_id' => (string) ($raw['agent']['id'] ?? ''),
                'run_id' => (string) ($raw['run']['id'] ?? ''),
                'fingerprint' => $logKey !== null ? substr((string) $logKey, 0, 8) : null,
                'phase' => 'response',
            ]);
        } catch (Throwable $exception) {
            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $this->logWorkerRequest($label, $prefix . '.response.json', [
                'ok' => false,
                'status' => (int) $exception->getCode(),
                'model_label' => $label,
                'duration_ms' => $durationMs,
                'error' => $exception->getMessage(),
                'ts' => gmdate('c'),
            ]);
            $this->logger->event('Cursor worker response', [
                'label' => 'cursor_worker',
                'model' => $label,
                'model_label' => $label,
                'method' => 'POST',
                'path' => '/v1/agents',
                'ok' => false,
                'status' => (int) $exception->getCode(),
                'duration_ms' => $durationMs,
                'error' => $exception->getMessage(),
                'fingerprint' => $logKey !== null ? substr((string) $logKey, 0, 8) : null,
                'phase' => 'response',
            ]);
            throw $exception;
        }

        $agentId = (string) ($raw['agent']['id'] ?? '');
        $runId = (string) ($raw['run']['id'] ?? '');
        if ($agentId === '' || $runId === '') {
            throw new RuntimeException('Cursor create agent response missing agent/run id.');
        }

        return [
            'agent_id' => $agentId,
            'run_id' => $runId,
            'status' => isset($raw['run']['status']) ? (string) $raw['run']['status'] : null,
            'raw' => $raw,
        ];
    }

    /**
     * @return array{status: string, result: ?string, duration_ms: ?int, raw: array}
     */
    public function getRun(
        string $agentId,
        string $runId,
        string $modelLabel = '',
        ?string $logKey = null
    ): array {
        if (!$this->enabled()) {
            throw new RuntimeException('Cursor API base URL is not configured.');
        }

        $label = $modelLabel !== '' ? $modelLabel : 'unknown';
        $path = '/v1/agents/' . rawurlencode($agentId) . '/runs/' . rawurlencode($runId);
        $url = $this->baseUrl . '/agents/' . rawurlencode($agentId) . '/runs/' . rawurlencode($runId);
        $prefix = $this->logPrefix($logKey, 'run');

        $this->logWorkerRequest($label, $prefix . '.request.json', [
            'method' => 'GET',
            'path' => $path,
            'url' => $url,
            'model_label' => $label,
            'agent_id' => $agentId,
            'run_id' => $runId,
            'ts' => gmdate('c'),
        ]);
        $this->logger->event('Cursor worker request', [
            'label' => 'cursor_worker',
            'model' => $label,
            'model_label' => $label,
            'method' => 'GET',
            'path' => $path,
            'agent_id' => $agentId,
            'run_id' => $runId,
            'fingerprint' => $logKey !== null ? substr((string) $logKey, 0, 8) : null,
            'phase' => 'request',
        ]);

        $started = microtime(true);
        try {
            $raw = $this->request('GET', $url, null, $label);
            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $this->logWorkerRequest($label, $prefix . '.response.json', [
                'ok' => true,
                'status' => 200,
                'model_label' => $label,
                'duration_ms' => $durationMs,
                'body' => $raw,
                'ts' => gmdate('c'),
            ]);
            $this->logger->event('Cursor worker response', [
                'label' => 'cursor_worker',
                'model' => $label,
                'model_label' => $label,
                'method' => 'GET',
                'path' => $path,
                'ok' => true,
                'status' => 200,
                'duration_ms' => $durationMs,
                'agent_id' => $agentId,
                'run_id' => $runId,
                'run_status' => isset($raw['status']) ? strtoupper((string) $raw['status']) : null,
                'fingerprint' => $logKey !== null ? substr((string) $logKey, 0, 8) : null,
                'phase' => 'response',
            ]);
        } catch (Throwable $exception) {
            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $this->logWorkerRequest($label, $prefix . '.response.json', [
                'ok' => false,
                'status' => (int) $exception->getCode(),
                'model_label' => $label,
                'duration_ms' => $durationMs,
                'error' => $exception->getMessage(),
                'ts' => gmdate('c'),
            ]);
            $this->logger->event('Cursor worker response', [
                'label' => 'cursor_worker',
                'model' => $label,
                'model_label' => $label,
                'method' => 'GET',
                'path' => $path,
                'ok' => false,
                'status' => (int) $exception->getCode(),
                'duration_ms' => $durationMs,
                'agent_id' => $agentId,
                'run_id' => $runId,
                'error' => $exception->getMessage(),
                'fingerprint' => $logKey !== null ? substr((string) $logKey, 0, 8) : null,
                'phase' => 'response',
            ]);
            throw $exception;
        }

        $result = $raw['result'] ?? null;
        if (is_array($result)) {
            $result = isset($result['text']) ? (string) $result['text'] : json_encode($result);
        } elseif ($result !== null) {
            $result = (string) $result;
        }

        return [
            'status' => strtoupper((string) ($raw['status'] ?? 'UNKNOWN')),
            'result' => is_string($result) ? $result : null,
            'duration_ms' => isset($raw['durationMs']) ? (int) $raw['durationMs'] : null,
            'raw' => $raw,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listModels(?string $logKey = null): array
    {
        if (!$this->enabled()) {
            throw new RuntimeException('Cursor API base URL is not configured.');
        }

        $url = $this->baseUrl . '/models';
        $prefix = $this->logPrefix($logKey, 'models');
        $this->logWorkerRequest('models', $prefix . '.request.json', [
            'method' => 'GET',
            'path' => '/v1/models',
            'url' => $url,
            'ts' => gmdate('c'),
        ]);
        $this->logger->event('Cursor worker request', [
            'label' => 'cursor_worker',
            'model' => 'models',
            'model_label' => 'models',
            'method' => 'GET',
            'path' => '/v1/models',
            'fingerprint' => $logKey !== null ? substr((string) $logKey, 0, 8) : null,
            'phase' => 'request',
        ]);

        $started = microtime(true);
        try {
            $raw = $this->request('GET', $url, null, 'models');
            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $models = self::normalizeModelsResponse($raw);
            $this->modelsCatalog = $models;
            $this->logWorkerRequest('models', $prefix . '.response.json', [
                'ok' => true,
                'status' => 200,
                'duration_ms' => $durationMs,
                'count' => count($models),
                'body' => $raw,
                'ts' => gmdate('c'),
            ]);
            $this->logger->event('Cursor worker response', [
                'label' => 'cursor_worker',
                'model' => 'models',
                'model_label' => 'models',
                'method' => 'GET',
                'path' => '/v1/models',
                'ok' => true,
                'status' => 200,
                'duration_ms' => $durationMs,
                'count' => count($models),
                'fingerprint' => $logKey !== null ? substr((string) $logKey, 0, 8) : null,
                'phase' => 'response',
            ]);

            return $models;
        } catch (Throwable $exception) {
            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $this->logWorkerRequest('models', $prefix . '.response.json', [
                'ok' => false,
                'status' => (int) $exception->getCode(),
                'duration_ms' => $durationMs,
                'error' => $exception->getMessage(),
                'ts' => gmdate('c'),
            ]);
            $this->logger->event('Cursor worker response', [
                'label' => 'cursor_worker',
                'model' => 'models',
                'model_label' => 'models',
                'method' => 'GET',
                'path' => '/v1/models',
                'ok' => false,
                'status' => (int) $exception->getCode(),
                'duration_ms' => $durationMs,
                'error' => $exception->getMessage(),
                'fingerprint' => $logKey !== null ? substr((string) $logKey, 0, 8) : null,
                'phase' => 'response',
            ]);
            throw $exception;
        }
    }

    /**
     * @return list<array{id: string, name: string, status: string, raw: array<string, mixed>}>
     */
    public function listAgents(int $limit = 20, ?string $logKey = null): array
    {
        if (!$this->enabled()) {
            throw new RuntimeException('Cursor API base URL is not configured.');
        }
        $limit = max(1, min(50, $limit));
        $url = $this->baseUrl . '/agents?limit=' . $limit;
        $raw = $this->request('GET', $url, null, 'agents');
        $items = $raw['items'] ?? $raw['agents'] ?? [];
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = trim((string) ($item['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $out[] = [
                'id' => $id,
                'name' => trim((string) ($item['name'] ?? '')),
                'status' => strtoupper((string) ($item['status'] ?? '')),
                'raw' => $item,
            ];
        }

        return $out;
    }

    public function archiveAgent(string $agentId, string $modelLabel = 'cleanup'): void
    {
        if (!$this->enabled() || trim($agentId) === '') {
            return;
        }
        $url = $this->baseUrl . '/agents/' . rawurlencode($agentId) . '/archive';
        try {
            $this->request('POST', $url, null, $modelLabel);
        } catch (Throwable $exception) {
            $this->logger->event('Cursor archive agent failed', [
                'label' => 'cursor_worker',
                'agent_id' => $agentId,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public function deleteAgent(string $agentId, string $modelLabel = 'cleanup'): void
    {
        if (!$this->enabled() || trim($agentId) === '') {
            return;
        }
        $url = $this->baseUrl . '/agents/' . rawurlencode($agentId);
        try {
            $this->request('DELETE', $url, null, $modelLabel);
        } catch (Throwable $exception) {
            $this->logger->event('Cursor delete agent failed', [
                'label' => 'cursor_worker',
                'agent_id' => $agentId,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Archive/delete bot-named agents (probe-* / pos-check-*) to free concurrency slots.
     *
     * @return int number cleaned
     */
    public function cleanupBotNamedAgents(?string $logKey = null): int
    {
        try {
            $agents = $this->listAgents(30, $logKey);
        } catch (Throwable $exception) {
            $this->logger->event('Cursor cleanup list failed', [
                'label' => 'cursor_worker',
                'error' => $exception->getMessage(),
            ]);

            return 0;
        }

        $cleaned = 0;
        foreach ($agents as $agent) {
            $name = strtolower($agent['name']);
            if ($name === '' || (!str_starts_with($name, 'probe-') && !str_starts_with($name, 'pos-check-'))) {
                continue;
            }
            $status = $agent['status'];
            // Prefer archive for non-terminal; delete if already finished/failed.
            if (in_array($status, ['FINISHED', 'COMPLETED', 'DONE', 'ERROR', 'FAILED', 'CANCELLED', 'CANCELED', 'EXPIRED'], true)) {
                $this->deleteAgent($agent['id'], 'cleanup');
            } else {
                $this->archiveAgent($agent['id'], 'cleanup');
            }
            $cleaned++;
            if ($cleaned >= 10) {
                break;
            }
        }
        if ($cleaned > 0) {
            $this->logger->event('Cursor bot agents cleaned', [
                'label' => 'cursor_worker',
                'cleaned' => $cleaned,
                'fingerprint' => $logKey !== null ? substr((string) $logKey, 0, 8) : null,
            ]);
        }

        return $cleaned;
    }

    /**
     * Normalize GET /v1/models (items) or legacy /v0/models (models string list).
     *
     * @param array<string, mixed> $raw
     * @return list<array{
     *   id: string,
     *   display_name: string,
     *   aliases: list<string>,
     *   parameters: list<array{id: string, values: list<string>}>,
     *   variants: list<array{display_name: string, is_default: bool, params: list<array{id: string, value: string}>}>
     * }>
     */
    public static function normalizeModelsResponse(array $raw): array
    {
        $out = [];
        $seen = [];

        $items = $raw['items'] ?? null;
        if (is_array($items)) {
            foreach ($items as $item) {
                if (is_string($item)) {
                    $id = trim($item);
                    if ($id === '' || isset($seen[$id])) {
                        continue;
                    }
                    $seen[$id] = true;
                    $out[] = [
                        'id' => $id,
                        'display_name' => $id,
                        'aliases' => [],
                        'parameters' => [],
                        'variants' => [],
                    ];
                    continue;
                }
                if (!is_array($item)) {
                    continue;
                }
                $id = trim((string) ($item['id'] ?? ''));
                if ($id === '' || isset($seen[$id])) {
                    continue;
                }
                $display = trim((string) ($item['displayName'] ?? $item['display_name'] ?? $id));
                $aliases = [];
                $rawAliases = $item['aliases'] ?? [];
                if (is_array($rawAliases)) {
                    foreach ($rawAliases as $alias) {
                        $alias = trim((string) $alias);
                        if ($alias !== '' && $alias !== $id) {
                            $aliases[] = $alias;
                        }
                    }
                }
                $seen[$id] = true;
                $out[] = [
                    'id' => $id,
                    'display_name' => $display !== '' ? $display : $id,
                    'aliases' => array_values(array_unique($aliases)),
                    'parameters' => self::normalizeParameterDefs($item['parameters'] ?? []),
                    'variants' => self::normalizeVariants($item['variants'] ?? []),
                ];
            }
        }

        $legacy = $raw['models'] ?? null;
        if (is_array($legacy)) {
            foreach ($legacy as $item) {
                $id = is_string($item) ? trim($item) : trim((string) (is_array($item) ? ($item['id'] ?? '') : ''));
                if ($id === '' || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $out[] = [
                    'id' => $id,
                    'display_name' => $id,
                    'aliases' => [],
                    'parameters' => [],
                    'variants' => [],
                ];
            }
        }

        return $out;
    }

    /**
     * @param mixed $raw
     * @return list<array{id: string, values: list<string>}>
     */
    private static function normalizeParameterDefs(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $param) {
            if (!is_array($param)) {
                continue;
            }
            $id = trim((string) ($param['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $values = [];
            $rawValues = $param['values'] ?? [];
            if (is_array($rawValues)) {
                foreach ($rawValues as $value) {
                    if (is_array($value)) {
                        $values[] = trim((string) ($value['value'] ?? ''));
                    } else {
                        $values[] = trim((string) $value);
                    }
                }
            }
            $out[] = [
                'id' => $id,
                'values' => array_values(array_filter($values, static fn (string $v): bool => $v !== '')),
            ];
        }

        return $out;
    }

    /**
     * @param mixed $raw
     * @return list<array{display_name: string, is_default: bool, params: list<array{id: string, value: string}>}>
     */
    private static function normalizeVariants(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $variant) {
            if (!is_array($variant)) {
                continue;
            }
            $params = [];
            $rawParams = $variant['params'] ?? [];
            if (is_array($rawParams)) {
                foreach ($rawParams as $param) {
                    if (!is_array($param)) {
                        continue;
                    }
                    $pid = trim((string) ($param['id'] ?? ''));
                    if ($pid === '') {
                        continue;
                    }
                    $params[] = [
                        'id' => $pid,
                        'value' => trim((string) ($param['value'] ?? '')),
                    ];
                }
            }
            $out[] = [
                'display_name' => trim((string) ($variant['displayName'] ?? $variant['display_name'] ?? '')),
                'is_default' => (bool) ($variant['isDefault'] ?? $variant['is_default'] ?? false),
                'params' => $params,
            ];
        }

        return $out;
    }

    /**
     * @return array{id: string, params: list<array{id: string, value: string}>}
     */
    private function resolveModelSelection(string $modelId, ?string $logKey = null): array
    {
        if (CursorModelCatalog::isAutoDefaultId($modelId)) {
            return ['id' => 'default', 'params' => []];
        }

        // Direct Cloud Agent ids skip GET /v1/models so create is one POST, not GET+POST.
        if (CursorModelSelection::isDirectCloudId($modelId)) {
            return CursorModelSelection::resolve($modelId, []);
        }

        return CursorModelSelection::resolve($modelId, $this->modelsCatalog($logKey));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function modelsCatalog(?string $logKey = null): array
    {
        if ($this->modelsCatalog !== null) {
            return $this->modelsCatalog;
        }

        try {
            $this->modelsCatalog = $this->listModels($logKey !== null ? $logKey . ':models' : 'catalog');
        } catch (Throwable $exception) {
            $this->logger->error('Cursor model catalog unavailable; using heuristic ids', [
                'label' => 'cursor_worker',
                'error' => $exception->getMessage(),
            ]);
            $this->modelsCatalog = [];
        }

        return $this->modelsCatalog;
    }

    /**
     * @param array<string, mixed>|null $jsonBody
     * @return array<string, mixed>
     */
    private function request(string $method, string $url, ?array $jsonBody = null, string $modelLabel = ''): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('Unable to initialize Cursor HTTP client.');
        }

        // Empty Expect disables curl's 100-continue on large POST bodies (hangs proxies).
        $headers = ['Accept: application/json', 'Expect:'];
        if (trim($this->apiKey) !== '') {
            $headers[] = 'Authorization: Basic ' . base64_encode($this->apiKey . ':');
        }
        if (trim($this->proxySecret) !== '') {
            $headers[] = 'X-Proxy-Secret: ' . $this->proxySecret;
        }
        if (trim($modelLabel) !== '') {
            $headers[] = 'X-Model-Label: ' . $modelLabel;
        }

        $timeout = max(5, $this->timeoutSeconds);
        $methodUpper = strtoupper($method);
        if ($methodUpper === 'POST') {
            $timeout = min($timeout, 60);
        } else {
            $timeout = min($timeout, 15);
        }

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => min(15, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CUSTOMREQUEST => $methodUpper,
            CURLOPT_USERAGENT => 'TradingBot-CursorPositionCheck/1.0',
            CURLOPT_HTTPHEADER => $headers,
        ];

        if ($jsonBody !== null) {
            $encoded = json_encode($jsonBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                throw new RuntimeException('Unable to encode Cursor request body.');
            }
            $options[CURLOPT_POSTFIELDS] = $encoded;
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_HTTPHEADER] = $headers;
        }

        curl_setopt_array($handle, $options);
        $body = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        if ($body === false || $errno !== 0) {
            $this->logger->error('Cursor API transport error', [
                'label' => 'cursor_worker',
                'url' => $url,
                'model_label' => $modelLabel,
                'error' => $error,
                'errno' => $errno,
                'retryable' => true,
            ]);
            // Curl 28 = timeout; also treat empty-body hangs as retryable.
            $code = $errno !== 0 ? $errno : self::RETRYABLE_CODE;
            throw new RuntimeException('Cursor API transport error: ' . $error, $code);
        }

        $rawBody = (string) $body;
        if ($rawBody === '' && $status === 0) {
            $this->logger->error('Cursor API empty response', [
                'label' => 'cursor_worker',
                'url' => $url,
                'model_label' => $modelLabel,
                'retryable' => true,
            ]);
            throw new RuntimeException(
                'Cursor API transport error: Operation timed out with 0 bytes received',
                self::RETRYABLE_CODE
            );
        }

        $decoded = json_decode($rawBody, true);
        if ($status < 200 || $status >= 300) {
            $message = self::formatApiErrorMessage($decoded, $rawBody);
            $err = new RuntimeException('Cursor API HTTP ' . $status . ': ' . $message, $status);
            $retryable = in_array($status, [502, 503, 504], true) || self::isConcurrencyLimitError($err);
            $this->logger->error('Cursor API HTTP error', [
                'label' => 'cursor_worker',
                'url' => $url,
                'model_label' => $modelLabel,
                'status' => $status,
                'error' => $message,
                'retryable' => $retryable,
            ]);
            $suffix = $retryable ? ' (retryable)' : '';
            throw new RuntimeException('Cursor API HTTP ' . $status . ': ' . $message . $suffix, $status);
        }

        if ($rawBody === '' || $decoded === null) {
            return [];
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('Cursor API returned invalid JSON.');
        }

        return $decoded;
    }

    /**
     * Build a human-readable API error string without casting arrays to string.
     *
     * @param mixed $decoded
     */
    public static function formatApiErrorMessage(mixed $decoded, string $rawBody): string
    {
        if (is_string($decoded) && trim($decoded) !== '') {
            return self::truncateErrorText($decoded);
        }

        if (!is_array($decoded)) {
            $raw = trim($rawBody);

            return $raw !== '' ? self::truncateErrorText($raw) : 'unknown_error';
        }

        $error = $decoded['error'] ?? null;
        if (is_array($error)) {
            if (isset($error['message']) && (is_string($error['message']) || is_numeric($error['message']))) {
                $parts = [trim((string) $error['message'])];
                if (isset($error['code']) && (is_string($error['code']) || is_numeric($error['code']))) {
                    $parts[] = '(' . trim((string) $error['code']) . ')';
                }
                $joined = trim(implode(' ', array_filter($parts, static fn (string $p): bool => $p !== '')));
                if ($joined !== '') {
                    return self::truncateErrorText($joined);
                }
            }
            $encoded = json_encode($error, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($encoded) && $encoded !== '' && $encoded !== '[]' && $encoded !== '{}') {
                return self::truncateErrorText($encoded);
            }
        } elseif (is_string($error) && trim($error) !== '') {
            return self::truncateErrorText($error);
        }

        $message = $decoded['message'] ?? null;
        if (is_string($message) && trim($message) !== '') {
            return self::truncateErrorText($message);
        }
        if (is_array($message)) {
            $encoded = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($encoded) && $encoded !== '') {
                return self::truncateErrorText($encoded);
            }
        }

        $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($encoded) && $encoded !== '' && $encoded !== '[]' && $encoded !== '{}') {
            return self::truncateErrorText($encoded);
        }

        $raw = trim($rawBody);

        return $raw !== '' ? self::truncateErrorText($raw) : 'unknown_error';
    }

    private static function truncateErrorText(string $text): string
    {
        $text = trim($text);
        if (strlen($text) <= 500) {
            return $text;
        }

        return substr($text, 0, 497) . '...';
    }

    private function logPrefix(?string $logKey, string $action): string
    {
        $stamp = gmdate('Ymd-His');
        $key = $logKey !== null && $logKey !== ''
            ? preg_replace('/[^a-zA-Z0-9._-]+/', '_', substr($logKey, 0, 8))
            : 'nokey';
        if ($key === null || $key === '') {
            $key = 'nokey';
        }

        return $stamp . '_' . $key . '_' . $action;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function logWorkerRequest(string $modelLabel, string $filename, array $data): void
    {
        if ($this->workerLogger === null) {
            return;
        }
        try {
            $this->workerLogger->write($modelLabel, $filename, $data);
        } catch (Throwable $exception) {
            $this->logger->error('Cursor worker request log write failed', [
                'label' => 'cursor_worker',
                'model_label' => $modelLabel,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
