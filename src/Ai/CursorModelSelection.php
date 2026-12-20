<?php

declare(strict_types=1);

namespace TradingBot\Ai;

/**
 * Maps configured Cursor slugs (IDE names like cursor-grok-4.6-high-fast)
 * onto Cloud Agents GET /v1/models ids + variant params.
 */
final class CursorModelSelection
{
    private const EFFORT_VALUES = ['xhigh', 'high', 'medium', 'low', 'max', 'minimal', 'extra-high'];
    private const SKIP_TOKENS = ['cursor'];
    private const BOOL_PARAM_TOKENS = ['fast', 'thinking'];

    /**
     * Cloud Agent ids that can be POSTed without a prior GET /v1/models round-trip.
     *
     * @var list<string>
     */
    private const DIRECT_CLOUD_IDS = [
        'grok-4.6',
        'claude-opus-5',
        'claude-sonnet-4',
        'gpt-5.6-sol',
    ];

    /**
     * Used only when GET /v1/models is unavailable.
     *
     * @var array<string, array{id: string, params: list<array{id: string, value: string}>}>
     */
    private const FALLBACK = [
        'cursor-grok-4.6-high-fast' => [
            'id' => 'grok-4.6',
            'params' => [
                ['id' => 'effort', 'value' => 'high'],
                ['id' => 'fast', 'value' => 'true'],
            ],
        ],
        'cursor-grok-4.6' => [
            'id' => 'grok-4.6',
            'params' => [
                ['id' => 'effort', 'value' => 'high'],
                ['id' => 'fast', 'value' => 'true'],
            ],
        ],
        'claude-opus-5-thinking-high' => [
            'id' => 'claude-opus-5',
            'params' => [
                ['id' => 'thinking', 'value' => 'true'],
                ['id' => 'effort', 'value' => 'high'],
            ],
        ],
        'claude-opus-5-thinking' => [
            'id' => 'claude-opus-5',
            'params' => [
                ['id' => 'thinking', 'value' => 'true'],
                ['id' => 'effort', 'value' => 'high'],
            ],
        ],
        'claude-4-sonnet' => [
            'id' => 'claude-sonnet-4',
            'params' => [
                ['id' => 'thinking', 'value' => 'true'],
            ],
        ],
        'claude-4-sonnet-thinking' => [
            'id' => 'claude-sonnet-4',
            'params' => [
                ['id' => 'thinking', 'value' => 'true'],
            ],
        ],
    ];

    /**
     * True when the configured string is already a Cloud Agent model id (no catalog needed).
     */
    public static function isDirectCloudId(string $configuredId): bool
    {
        $id = strtolower(trim($configuredId));
        if ($id === '') {
            return false;
        }

        return in_array($id, self::DIRECT_CLOUD_IDS, true);
    }

    /**
     * @param list<array<string, mixed>> $catalog
     * @return array{id: string, params: list<array{id: string, value: string}>}
     */
    public static function resolve(string $configuredId, array $catalog = []): array
    {
        $configuredId = trim($configuredId);
        if ($configuredId === '') {
            return ['id' => '', 'params' => []];
        }

        if (self::isDirectCloudId($configuredId) && $catalog === []) {
            return ['id' => $configuredId, 'params' => []];
        }

        $fromCatalog = self::resolveFromCatalog($configuredId, $catalog);
        if ($fromCatalog !== null) {
            return $fromCatalog;
        }

        return self::resolveHeuristic($configuredId);
    }

    /**
     * @param list<array<string, mixed>> $catalog
     */
    public static function isAvailable(string $configuredId, array $catalog): bool
    {
        return self::resolveFromCatalog($configuredId, $catalog) !== null;
    }

    /**
     * @param list<array<string, mixed>> $catalog
     * @return array{id: string, params: list<array{id: string, value: string}>}|null
     */
    public static function resolveFromCatalog(string $configuredId, array $catalog): ?array
    {
        $needle = strtolower(trim($configuredId));
        if ($needle === '' || $catalog === []) {
            return null;
        }

        $best = null;
        $bestScore = -1;

        foreach ($catalog as $model) {
            if (!is_array($model)) {
                continue;
            }
            $id = trim((string) ($model['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $idLower = strtolower($id);

            if ($idLower === $needle) {
                $candidate = ['id' => $id, 'params' => self::defaultParams($model), 'score' => 1000];
                if ($candidate['score'] > $bestScore) {
                    $best = $candidate;
                    $bestScore = $candidate['score'];
                }
            }

            foreach (self::aliases($model) as $alias) {
                if (strtolower($alias) === $needle) {
                    $candidate = ['id' => $id, 'params' => self::defaultParams($model), 'score' => 900];
                    if ($candidate['score'] > $bestScore) {
                        $best = $candidate;
                        $bestScore = $candidate['score'];
                    }
                }
            }

            $prefixes = array_merge([$id], self::aliases($model));
            foreach (self::variants($model) as $variant) {
                foreach ($prefixes as $prefix) {
                    foreach (self::composeCandidates($prefix, $variant['params']) as $slug) {
                        if ($slug === $needle || $slug === 'cursor-' . $needle || 'cursor-' . $slug === $needle) {
                            $score = 850;
                            if ($variant['is_default']) {
                                $score += 5;
                            }
                            if ($score > $bestScore) {
                                $best = ['id' => $id, 'params' => $variant['params'], 'score' => $score];
                                $bestScore = $score;
                            }
                        }
                    }
                }
            }

            $tokenMatch = self::matchByTokens($needle, $model);
            if ($tokenMatch !== null && $tokenMatch['score'] > $bestScore) {
                $best = $tokenMatch;
                $bestScore = $tokenMatch['score'];
            }
        }

        if ($best === null) {
            return null;
        }

        return ['id' => $best['id'], 'params' => $best['params']];
    }

    /**
     * @return array{id: string, params: list<array{id: string, value: string}>}
     */
    public static function resolveHeuristic(string $configuredId): array
    {
        $key = strtolower(trim($configuredId));
        if (isset(self::FALLBACK[$key])) {
            return self::FALLBACK[$key];
        }

        $stripped = $key;
        if (str_starts_with($stripped, 'cursor-')) {
            $stripped = substr($stripped, 7);
            if (isset(self::FALLBACK[$stripped])) {
                return self::FALLBACK[$stripped];
            }
            if (str_starts_with($stripped, 'grok-')) {
                return self::FALLBACK['cursor-grok-4.6-high-fast'];
            }
        }

        if (str_contains($key, 'opus-5')) {
            return self::FALLBACK['claude-opus-5-thinking-high'];
        }
        if (str_contains($key, 'sonnet') && str_contains($key, '4')) {
            return self::FALLBACK['claude-4-sonnet'];
        }
        if (str_contains($key, 'grok-4.6') || str_contains($key, 'grok-4-6')) {
            return self::FALLBACK['cursor-grok-4.6-high-fast'];
        }

        return ['id' => $configuredId, 'params' => []];
    }

    /**
     * @param array<string, mixed> $model
     * @return array{id: string, params: list<array{id: string, value: string}>, score: int}|null
     */
    private static function matchByTokens(string $needle, array $model): ?array
    {
        $id = trim((string) ($model['id'] ?? ''));
        if ($id === '') {
            return null;
        }

        $configured = self::tokens($needle);
        $catalogTokens = self::tokens($id);
        if ($catalogTokens === [] || $configured === []) {
            return null;
        }

        $configuredCore = [];
        foreach ($configured as $token) {
            if (!in_array($token, self::SKIP_TOKENS, true)) {
                $configuredCore[] = $token;
            }
        }
        foreach ($catalogTokens as $token) {
            if (!in_array($token, $configuredCore, true)) {
                return null;
            }
        }

        $remaining = self::tokenDiff($configuredCore, $catalogTokens);
        $wanted = self::tokensToWantedParams($remaining, $model);
        if ($wanted === null) {
            return null;
        }

        $equal = count($remaining) === 0 && count($configuredCore) === count($catalogTokens);
        $score = $equal ? (800 + count($catalogTokens)) : (100 + count($catalogTokens));

        return [
            'id' => $id,
            'params' => self::bestVariantParams($model, $wanted),
            'score' => $score,
        ];
    }

    /**
     * @param list<string> $tokens
     * @param array<string, mixed> $model
     * @return list<array{id: string, value: string}>|null
     */
    private static function tokensToWantedParams(array $tokens, array $model): ?array
    {
        $wanted = [];
        $defs = self::parameterDefs($model);
        foreach ($tokens as $token) {
            if (in_array($token, self::SKIP_TOKENS, true)) {
                continue;
            }
            $mapped = self::mapTokenToParam($token, $defs);
            if ($mapped === null) {
                return null;
            }
            $wanted[] = $mapped;
        }

        return $wanted;
    }

    /**
     * @param array<string, list<string>> $defs
     * @return array{id: string, value: string}|null
     */
    private static function mapTokenToParam(string $token, array $defs): ?array
    {
        if (in_array($token, self::BOOL_PARAM_TOKENS, true)) {
            if ($defs === [] || isset($defs[$token]) || in_array('true', $defs[$token] ?? [], true)) {
                return ['id' => $token, 'value' => 'true'];
            }
        }

        $matches = [];
        foreach ($defs as $defId => $values) {
            if (in_array($token, $values, true)) {
                $matches[] = $defId;
            }
        }
        if ($matches !== []) {
            foreach (['effort', 'reasoning', 'reasoning_effort'] as $preferred) {
                if (in_array($preferred, $matches, true)) {
                    return ['id' => $preferred, 'value' => $token];
                }
            }

            return ['id' => $matches[0], 'value' => $token];
        }

        if (in_array($token, self::EFFORT_VALUES, true)) {
            return ['id' => 'effort', 'value' => $token];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $model
     * @param list<array{id: string, value: string}> $wanted
     * @return list<array{id: string, value: string}>
     */
    private static function bestVariantParams(array $model, array $wanted): array
    {
        if ($wanted === []) {
            return self::defaultParams($model);
        }

        $best = null;
        $bestScore = -1;
        foreach (self::variants($model) as $variant) {
            $map = [];
            foreach ($variant['params'] as $param) {
                $map[strtolower($param['id'])] = strtolower($param['value']);
            }
            $ok = true;
            foreach ($wanted as $param) {
                $id = strtolower($param['id']);
                $val = strtolower($param['value']);
                if (($map[$id] ?? null) !== $val) {
                    $ok = false;
                    break;
                }
            }
            if (!$ok) {
                continue;
            }
            $score = $variant['is_default'] ? 10 : 1;
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $variant['params'];
            }
        }

        return $best ?? self::mergeWantedOntoDefault($model, $wanted);
    }

    /**
     * @param array<string, mixed> $model
     * @param list<array{id: string, value: string}> $wanted
     * @return list<array{id: string, value: string}>
     */
    private static function mergeWantedOntoDefault(array $model, array $wanted): array
    {
        $params = self::defaultParams($model);
        $byId = [];
        foreach ($params as $i => $param) {
            $byId[strtolower($param['id'])] = $i;
        }
        foreach ($wanted as $param) {
            $id = strtolower($param['id']);
            if (isset($byId[$id])) {
                $params[$byId[$id]]['value'] = $param['value'];
            } else {
                $params[] = $param;
            }
        }

        return array_values($params);
    }

    /**
     * @return list<string>
     */
    private static function tokens(string $value): array
    {
        $value = strtolower(trim($value));
        $parts = explode('-', $value);
        $out = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part !== '') {
                $out[] = $part;
            }
        }

        return $out;
    }

    /**
     * @param list<string> $from
     * @param list<string> $remove
     * @return list<string>
     */
    private static function tokenDiff(array $from, array $remove): array
    {
        $pool = $from;
        foreach ($remove as $token) {
            $idx = array_search($token, $pool, true);
            if ($idx === false) {
                continue;
            }
            unset($pool[$idx]);
            $pool = array_values($pool);
        }

        return $pool;
    }

    /**
     * @param array<string, mixed> $model
     * @return list<array{id: string, value: string}>
     */
    private static function defaultParams(array $model): array
    {
        foreach (self::variants($model) as $variant) {
            if ($variant['is_default']) {
                return $variant['params'];
            }
        }
        $variants = self::variants($model);
        if ($variants !== []) {
            return $variants[0]['params'];
        }

        return [];
    }

    /**
     * @param array<string, mixed> $model
     * @return list<string>
     */
    private static function aliases(array $model): array
    {
        $out = [];
        $raw = $model['aliases'] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        foreach ($raw as $alias) {
            $alias = trim((string) $alias);
            if ($alias !== '') {
                $out[] = $alias;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $model
     * @return list<array{display_name: string, is_default: bool, params: list<array{id: string, value: string}>}>
     */
    private static function variants(array $model): array
    {
        $out = [];
        $raw = $model['variants'] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        foreach ($raw as $variant) {
            if (!is_array($variant)) {
                continue;
            }
            $out[] = [
                'display_name' => trim((string) ($variant['display_name'] ?? $variant['displayName'] ?? '')),
                'is_default' => (bool) ($variant['is_default'] ?? $variant['isDefault'] ?? false),
                'params' => self::normalizeParams($variant['params'] ?? []),
            ];
        }

        return $out;
    }

    /**
     * @param mixed $raw
     * @return list<array{id: string, value: string}>
     */
    private static function normalizeParams(mixed $raw): array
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
            $value = trim((string) ($param['value'] ?? ''));
            if ($id === '') {
                continue;
            }
            $out[] = ['id' => $id, 'value' => $value];
        }

        return $out;
    }

    /**
     * @param list<array{id: string, value: string}> $params
     * @return list<string>
     */
    private static function composeCandidates(string $prefix, array $params): array
    {
        $prefix = strtolower($prefix);
        $tokens = [];
        foreach ($params as $param) {
            $pid = strtolower($param['id']);
            $val = strtolower($param['value']);
            if ($pid === 'context' || $pid === 'cyber') {
                continue;
            }
            if (in_array($pid, self::BOOL_PARAM_TOKENS, true)) {
                if ($val === 'true' || $val === '1') {
                    $tokens[] = $pid;
                }
                continue;
            }
            if ($val === '' || $val === 'false' || $val === 'none' || $val === 'default') {
                continue;
            }
            $tokens[] = $val;
        }

        $slugs = [$prefix];
        if ($tokens !== []) {
            $slugs[] = $prefix . '-' . implode('-', $tokens);
        }
        $withCursor = [];
        foreach ($slugs as $slug) {
            $withCursor[] = $slug;
            if (!str_starts_with($slug, 'cursor-')) {
                $withCursor[] = 'cursor-' . $slug;
            }
        }

        return array_values(array_unique($withCursor));
    }

    /**
     * @param array<string, mixed> $model
     * @return array<string, list<string>>
     */
    private static function parameterDefs(array $model): array
    {
        $out = [];
        $raw = $model['parameters'] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        foreach ($raw as $param) {
            if (!is_array($param)) {
                continue;
            }
            $id = strtolower(trim((string) ($param['id'] ?? '')));
            if ($id === '') {
                continue;
            }
            $values = [];
            $rawValues = $param['values'] ?? [];
            if (is_array($rawValues)) {
                foreach ($rawValues as $value) {
                    if (is_array($value)) {
                        $values[] = strtolower(trim((string) ($value['value'] ?? '')));
                    } else {
                        $values[] = strtolower(trim((string) $value));
                    }
                }
            }
            $out[$id] = array_values(array_filter($values, static fn (string $v): bool => $v !== ''));
        }

        return $out;
    }
}
