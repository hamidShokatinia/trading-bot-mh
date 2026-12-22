<?php

declare(strict_types=1);

namespace TradingBot\Http;

use RuntimeException;
use Throwable;
use TradingBot\Strategies\Martingale\MartingaleMath;
use TradingBot\Support\Application;
use TradingBot\Support\Config;
use TradingBot\Support\EnvFileWriter;
use TradingBot\Support\Helpers;

final class DashboardSettingsHandler
{
    private array $catalog;

    public function __construct(
        private readonly Application $app,
        private readonly Config $config,
        private readonly DashboardHandler $dashboard,
        private readonly DashboardSettingsAuth $auth,
        string $catalogPath,
    ) {
        $loaded = require $catalogPath;

        if (!is_array($loaded) || !isset($loaded['groups'], $loaded['fields'])) {
            throw new RuntimeException('Invalid dashboard settings catalog.');
        }

        $this->catalog = $loaded;
    }

    public function handle(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        if (!$this->dashboard->isAuthorized()) {
            $this->respond(401, ['error' => 'unauthorized']);

            return;
        }

        if (!$this->auth->isConfigured((string) $this->config->get('dashboard.setting_pass', ''))) {
            $this->respond(503, ['error' => 'settings_disabled']);

            return;
        }

        $action = strtolower(trim((string) ($_GET['action'] ?? '')));

        try {
            match ($action) {
                'meta' => $this->handleMeta(),
                'unlock' => $this->handleUnlock(),
                'save' => $this->handleSave(),
                default => $this->respond(400, ['error' => 'invalid_action']),
            };
        } catch (Throwable $exception) {
            $this->app->logger()->exception('Dashboard settings failed', $exception);
            $this->respond(500, ['error' => 'settings_failed', 'message' => $exception->getMessage()]);
        }
    }

    private function handleMeta(): void
    {
        if (!$this->hasSettingsToken()) {
            $this->respond(403, ['error' => 'settings_locked']);

            return;
        }

        $keys = $this->allowedKeys();
        $writer = $this->envWriter();
        $values = $this->withProfileDisplayDefaults($writer->readValues($keys));

        $this->respond(200, [
            'groups' => $this->catalog['groups'],
            'fields' => $this->catalog['fields'],
            'values' => $values,
            'env_path' => basename($writer->path()),
            'balances' => $this->availableBalancesForSettings($values),
        ]);
    }

    /**
     * @param array<string, string> $values
     * @return array<string, string>
     */
    private function withProfileDisplayDefaults(array $values): array
    {
        $legacyMode = strtolower(trim((string) (Helpers::envString('TRADING_MODE', 'paper'))));
        $legacyLive = $legacyMode === 'live';

        if (($values['TRADING_MODE'] ?? '') === '') {
            $values['TRADING_MODE'] = $legacyMode !== '' ? $legacyMode : 'paper';
        }
        if (($values['TRADING_ENABLED'] ?? '') === '' && !Helpers::envDefined('TRADING_ENABLED')) {
            $values['TRADING_ENABLED'] = 'false';
        }
        if (($values['LIVE_ENABLED'] ?? '') === '' && !Helpers::envDefined('LIVE_ENABLED')) {
            $values['LIVE_ENABLED'] = $legacyLive ? 'true' : 'false';
        }
        if (($values['PAPER_ENABLED'] ?? '') === '' && !Helpers::envDefined('PAPER_ENABLED')) {
            $values['PAPER_ENABLED'] = $legacyLive ? 'false' : 'true';
        }

        $sharedSymbols = (string) ($values['SYMBOLS'] ?? '');
        foreach (['LIVE_SYMBOLS', 'PAPER_SYMBOLS'] as $key) {
            if (($values[$key] ?? '') === '') {
                $values[$key] = $sharedSymbols;
            }
        }

        $pairs = [
            'LIVE_DEFAULT_LEVERAGE' => 'DEFAULT_LEVERAGE',
            'PAPER_DEFAULT_LEVERAGE' => 'DEFAULT_LEVERAGE',
            'LIVE_MAX_OPEN_POSITIONS' => 'MAX_OPEN_POSITIONS',
            'PAPER_MAX_OPEN_POSITIONS' => 'MAX_OPEN_POSITIONS',
            'LIVE_MIN_SIGNAL_CONFIDENCE' => 'MIN_SIGNAL_CONFIDENCE',
            'PAPER_MIN_SIGNAL_CONFIDENCE' => 'MIN_SIGNAL_CONFIDENCE',
            'LIVE_RISK_REWARD' => 'RISK_REWARD',
            'PAPER_RISK_REWARD' => 'RISK_REWARD',
            'LIVE_ATR_SL_MULTIPLIER' => 'ATR_SL_MULTIPLIER',
            'PAPER_ATR_SL_MULTIPLIER' => 'ATR_SL_MULTIPLIER',
            'LIVE_POSITION_SIZE' => 'POSITION_SIZE',
            'PAPER_POSITION_SIZE' => 'POSITION_SIZE',
            'LIVE_SIZING_MODE' => 'SIZING_MODE',
            'PAPER_SIZING_MODE' => 'SIZING_MODE',
            'LIVE_RISK_PER_TRADE_PERCENT' => 'RISK_PER_TRADE_PERCENT',
            'PAPER_RISK_PER_TRADE_PERCENT' => 'RISK_PER_TRADE_PERCENT',
            'LIVE_MAX_RISK_PERCENT' => 'MAX_RISK_PERCENT',
            'PAPER_MAX_RISK_PERCENT' => 'MAX_RISK_PERCENT',
            'LIVE_INITIAL_BALANCE' => 'INITIAL_BALANCE',
            'PAPER_INITIAL_BALANCE' => 'INITIAL_BALANCE',
            'PAPER_VIRTUAL_EQUITY' => 'VIRTUAL_EQUITY',
            'LIVE_ONE_POSITION_PER_SYMBOL' => 'ONE_POSITION_PER_SYMBOL',
            'PAPER_ONE_POSITION_PER_SYMBOL' => 'ONE_POSITION_PER_SYMBOL',
            'LIVE_MAX_PROFIT_PERCENT' => 'MAX_PROFIT_PERCENT',
            'LIVE_MIN_PROFIT_PERCENT' => 'MIN_PROFIT_PERCENT',
            'LIVE_MIN_PROFIT_PROTECTION_ENABLED' => 'MIN_PROFIT_PROTECTION_ENABLED',
            'LIVE_MAX_LOSS_PERCENT' => 'MAX_LOSS_PERCENT',
            'LIVE_LOSS_CAP_CLOSE_ENABLED' => 'LOSS_CAP_CLOSE_ENABLED',
            'LIVE_PROFIT_CAP_CLOSE_ENABLED' => 'PROFIT_CAP_CLOSE_ENABLED',
            'LIVE_PROFIT_CAP_CLOSE_FEE_COVER_RATIO' => 'PROFIT_CAP_CLOSE_FEE_COVER_RATIO',
            'LIVE_OPEN_POSITION_POLL_ENABLED' => 'OPEN_POSITION_POLL_ENABLED',
            'LIVE_OPEN_POSITION_POLL_INTERVAL_SECONDS' => 'OPEN_POSITION_POLL_INTERVAL_SECONDS',
            'LIVE_OPEN_POSITION_POLL_BUDGET_SECONDS' => 'OPEN_POSITION_POLL_BUDGET_SECONDS',
            'PAPER_OPEN_POSITION_POLL_ENABLED' => 'OPEN_POSITION_POLL_ENABLED',
            'PAPER_OPEN_POSITION_POLL_INTERVAL_SECONDS' => 'OPEN_POSITION_POLL_INTERVAL_SECONDS',
            'PAPER_OPEN_POSITION_POLL_BUDGET_SECONDS' => 'OPEN_POSITION_POLL_BUDGET_SECONDS',
            'PAPER_PROFIT_CAP_CLOSE_FEE_COVER_RATIO' => 'PROFIT_CAP_CLOSE_FEE_COVER_RATIO',
        ];

        foreach ($pairs as $profileKey => $fallbackKey) {
            if (($values[$profileKey] ?? '') !== '') {
                continue;
            }
            if (($values[$fallbackKey] ?? '') !== '') {
                $values[$profileKey] = $values[$fallbackKey];
                continue;
            }
            $shared = Helpers::envString($fallbackKey, '');
            if ($shared !== '') {
                $values[$profileKey] = $shared;
            }
        }

        $transportDefaults = [
            'LIVE_OPEN_POSITION_WS_ENABLED' => 'true',
            'PAPER_OPEN_POSITION_WS_ENABLED' => 'true',
            'LIVE_OPEN_POSITION_WS_SECONDS' => '57',
            'PAPER_OPEN_POSITION_WS_SECONDS' => '57',
            'LIVE_MARTINGALE_ENABLED' => 'true',
            'PAPER_MARTINGALE_ENABLED' => 'true',
            'LIVE_MARTINGALE_DIRECTION_MODE' => Helpers::envString('MARTINGALE_DIRECTION_MODE', 'ALL'),
            'PAPER_MARTINGALE_DIRECTION_MODE' => Helpers::envString('MARTINGALE_DIRECTION_MODE', 'ALL'),
            'MARTINGALE_TIMEFRAME' => '5m',
            'MARTINGALE_SYMBOLS' => '',
            'LIVE_MARTINGALE_BASE_ORDER_SIZE' => '5.0',
            'PAPER_MARTINGALE_BASE_ORDER_SIZE' => '5.0',
            'LIVE_MARTINGALE_SAFETY_ORDER_SIZE' => '5.0',
            'PAPER_MARTINGALE_SAFETY_ORDER_SIZE' => '5.0',
            'MARTINGALE_MAX_SAFETY_ORDERS' => '5',
            'MARTINGALE_PRICE_DEVIATION_PCT' => '1.5',
            'MARTINGALE_STEP_SCALE' => '1.3',
            'MARTINGALE_VOLUME_SCALE' => '1.2',
            'MARTINGALE_TAKE_PROFIT_PCT' => '1.5',
            'MARTINGALE_CYCLE_STOP_LOSS_PCT' => '3.0',
            'LIVE_MARTINGALE_MAX_CYCLE_ALLOCATION' => '200.0',
            'PAPER_MARTINGALE_MAX_CYCLE_ALLOCATION' => '200.0',
            'LIVE_MARTINGALE_MAX_CONCURRENT_CYCLES' => '3',
            'PAPER_MARTINGALE_MAX_CONCURRENT_CYCLES' => '3',
            'MARTINGALE_SYMBOL_COOLDOWN_MINUTES' => '30',
            'MARTINGALE_DYNAMIC_LEVERAGE' => 'true',
            'MARTINGALE_LEVERAGE' => '10',
            'MARTINGALE_MIN_LEVERAGE' => '2',
            'MARTINGALE_MAX_LEVERAGE' => '15',
            'MARTINGALE_RSI_PERIOD' => '14',
            'MARTINGALE_RSI_OVERSOLD' => '30.0',
            'MARTINGALE_RSI_OVERBOUGHT' => '70.0',
            'MARTINGALE_BB_FILTER_ENABLED' => 'true',
            'MARTINGALE_CANDLE_CONFIRMATION' => 'true',
            'MARTINGALE_MAX_PROFIT_PERCENT' => '20.0',
            'MARTINGALE_MAX_LOSS_PERCENT' => '0.0',
            'MARTINGALE_PROFIT_CAP_CLOSE_ENABLED' => 'true',
            'MARTINGALE_LOSS_CAP_CLOSE_ENABLED' => 'false',
            'MARTINGALE_IGNORE_BOOK_DAILY_CAPS' => 'true',
            'MARTINGALE_IGNORE_TRADING_HOURS' => 'true',
        ];
        foreach ($transportDefaults as $key => $default) {
            if (($values[$key] ?? '') === '') {
                $values[$key] = $default;
            }
        }

        return $values;
    }

    private function handleUnlock(): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->respond(405, ['error' => 'method_not_allowed']);

            return;
        }

        $body = $this->readJsonBody();
        $password = trim((string) ($body['password'] ?? ''));
        $expected = trim((string) $this->config->get('dashboard.setting_pass', ''));

        if (!$this->auth->verifyPassword($password, $expected)) {
            $this->respond(403, ['error' => 'invalid_password']);

            return;
        }

        $token = $this->auth->issueToken(
            $this->dashboardToken(),
            $expected
        );

        $this->respond(200, [
            'ok' => true,
            'settings_token' => $token,
            'expires_in' => $this->auth->ttlSeconds(),
        ]);
    }

    private function handleSave(): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->respond(405, ['error' => 'method_not_allowed']);

            return;
        }

        if (!$this->hasSettingsToken()) {
            $this->respond(403, ['error' => 'settings_locked']);

            return;
        }

        $body = $this->readJsonBody();
        $changes = $body['changes'] ?? null;

        if (!is_array($changes) || $changes === []) {
            $this->respond(400, ['error' => 'no_changes']);

            return;
        }

        $allowed = array_fill_keys($this->allowedKeys(), true);
        $validated = [];
        $fieldMap = $this->fieldMap();

        foreach ($changes as $key => $value) {
            $key = strtoupper(trim((string) $key));

            if (!isset($allowed[$key])) {
                $this->respond(400, ['error' => 'invalid_key', 'key' => $key]);

                return;
            }

            if (!is_string($value) && !is_int($value) && !is_float($value) && !is_bool($value)) {
                $this->respond(400, ['error' => 'invalid_value', 'key' => $key]);

                return;
            }

            $validated[$key] = $this->normalizeValue($fieldMap[$key], (string) $value);
        }

        $this->enforceOpenPositionTransportExclusivity($validated);

        $writer = $this->envWriter();
        if (isset($validated['LIVE_ENABLED'])) {
            $enableLive = $this->isTruthyEnv($validated['LIVE_ENABLED']);
            if ($enableLive) {
                if (!isset($validated['TRADING_ENABLED'])) {
                    $validated['TRADING_ENABLED'] = 'true';
                }
                if (!isset($validated['TRADING_MODE'])) {
                    $currentMode = strtolower(trim((string) ($writer->readValues(['TRADING_MODE'])['TRADING_MODE'] ?? Helpers::envString('TRADING_MODE', 'paper'))));
                    if ($currentMode !== 'live') {
                        $validated['TRADING_MODE'] = 'live';
                        $currentBookFlags = $writer->readValues(['PAPER_ENABLED']);
                        if (($currentBookFlags['PAPER_ENABLED'] ?? '') === '') {
                            $validated['PAPER_ENABLED'] = $currentMode === 'paper'
                                ? 'true'
                                : (Helpers::envBool('PAPER_ENABLED', false) ? 'true' : 'false');
                        }
                    }
                }
            } else {
                if (!isset($validated['TRADING_ENABLED'])) {
                    $validated['TRADING_ENABLED'] = 'false';
                }
                if (!isset($validated['TRADING_MODE'])) {
                    $currentMode = strtolower(trim((string) ($writer->readValues(['TRADING_MODE'])['TRADING_MODE'] ?? Helpers::envString('TRADING_MODE', 'paper'))));
                    if ($currentMode === 'live') {
                        $validated['TRADING_MODE'] = 'paper';
                    }
                }
            }
        }

        $capacityError = $this->validateMartingaleCapacity($writer, $validated);
        if ($capacityError !== null) {
            $this->respond(422, $capacityError);

            return;
        }

        if ($validated !== []) {
            $writer->updateValues($validated);
        }

        $this->app->logger()->info('Dashboard settings updated', [
            'keys' => array_keys($validated),
        ]);

        $responseValues = $writer->readValues(array_keys($validated));

        $this->respond(200, [
            'ok' => true,
            'updated' => array_keys($validated),
            'values' => $responseValues,
        ]);
    }

    private function normalizeValue(array $field, string $value): string
    {
        $type = (string) ($field['type'] ?? 'string');
        if ($type !== 'text') {
            $value = trim($value);
        } else {
            $value = str_replace("\r\n", "\n", $value);
            $value = trim($value);
        }

        if (!empty($field['optional']) && $value === '') {
            return '';
        }

        $normalized = match ($type) {
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false',
            'int' => (string) (int) $value,
            'float' => (string) (float) $value,
            'list' => implode(',', array_values(array_filter(array_map(
                static fn (string $item): string => strtoupper(trim($item)),
                explode(',', $value)
            ), static fn (string $item): bool => $item !== ''))),
            'enum' => $this->normalizeEnum($field, $value),
            'time' => $this->normalizeTime($value),
            'text' => $value,
            default => $value,
        };

        $this->assertFieldConstraints($field, $normalized);

        return $normalized;
    }

    private function normalizeTime(string $value): string
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($value), $matches)) {
            throw new RuntimeException('Invalid time value.');
        }

        $hour = max(0, min(23, (int) $matches[1]));
        $minute = max(0, min(59, (int) $matches[2]));

        return sprintf('%02d:%02d', $hour, $minute);
    }

    private function assertFieldConstraints(array $field, string $value): void
    {
        if (!empty($field['optional']) && $value === '') {
            return;
        }

        $type = (string) ($field['type'] ?? 'string');

        if (($type === 'int' || $type === 'float') && isset($field['min']) && is_numeric($field['min'])) {
            $min = (float) $field['min'];
            if ((float) $value < $min) {
                throw new RuntimeException('Value below minimum.');
            }
        }

        if (($type === 'int' || $type === 'float') && isset($field['max']) && is_numeric($field['max'])) {
            $max = (float) $field['max'];
            if ((float) $value > $max) {
                throw new RuntimeException('Value above maximum.');
            }
        }
    }

    private function normalizeEnum(array $field, string $value): string
    {
        $options = array_map('strval', $field['options'] ?? []);
        $lowerOptions = array_map('strtolower', $options);
        $candidate = strtolower($value);

        foreach ($options as $index => $option) {
            if (strtolower((string) $option) === $candidate) {
                return (string) $option;
            }
        }

        if ($options !== []) {
            throw new RuntimeException('Invalid enum value.');
        }

        return $value;
    }

    private function fieldMap(): array
    {
        $map = [];

        foreach ($this->catalog['fields'] as $field) {
            $map[(string) $field['key']] = $field;
        }

        return $map;
    }

    private function allowedKeys(): array
    {
        return array_map(
            static fn (array $field): string => (string) $field['key'],
            $this->catalog['fields']
        );
    }

    private function envWriter(): EnvFileWriter
    {
        return new EnvFileWriter($this->app->root() . DIRECTORY_SEPARATOR . '.env');
    }

    private function hasSettingsToken(): bool
    {
        $token = trim((string) (
            $_SERVER['HTTP_X_SETTINGS_TOKEN']
            ?? $_SERVER['REDIRECT_HTTP_X_SETTINGS_TOKEN']
            ?? $_SERVER['HTTP_X_DASHBOARD_SETTINGS_TOKEN']
            ?? $_SERVER['REDIRECT_HTTP_X_DASHBOARD_SETTINGS_TOKEN']
            ?? ''
        ));

        if ($token === '') {
            return false;
        }

        return $this->auth->verifyToken(
            $token,
            $this->dashboardToken(),
            (string) $this->config->get('dashboard.setting_pass', '')
        );
    }

    private function enforceOpenPositionTransportExclusivity(array &$validated): void
    {
        foreach (['LIVE', 'PAPER'] as $prefix) {
            $pollKey = $prefix . '_OPEN_POSITION_POLL_ENABLED';
            $wsKey = $prefix . '_OPEN_POSITION_WS_ENABLED';
            if (!array_key_exists($pollKey, $validated) && !array_key_exists($wsKey, $validated)) {
                continue;
            }

            $pollOn = array_key_exists($pollKey, $validated)
                ? $this->isTruthyEnv($validated[$pollKey])
                : null;
            $wsOn = array_key_exists($wsKey, $validated)
                ? $this->isTruthyEnv($validated[$wsKey])
                : null;

            if ($wsOn === true) {
                $validated[$pollKey] = 'false';
            } elseif ($pollOn === true) {
                $validated[$wsKey] = 'false';
            }
        }
    }

    private function isTruthyEnv(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @param array<string, string> $values
     * @return array{live_available_usdt: ?float, paper_available_usdt: float}
     */
    private function availableBalancesForSettings(array $values): array
    {
        $liveAvailable = null;
        try {
            $balance = $this->app->services()->exchange()->getBalance();
            if ($balance->available >= 0.0) {
                $liveAvailable = round((float) $balance->available, 4);
            }
        } catch (Throwable) {
            $liveAvailable = null;
        }

        $paperInitial = (float) ($values['PAPER_INITIAL_BALANCE']
            ?? $values['PAPER_VIRTUAL_EQUITY']
            ?? $this->config->get('trading.paper.initial_balance', 1000.0));
        if ($paperInitial <= 0.0) {
            $paperInitial = 1000.0;
        }
        $paperAvailable = $paperInitial;
        try {
            $paper = $this->app->services()->dashboardRepository()->paperEquity($paperInitial);
            $paperAvailable = max(0.0, round(((float) ($paper['initial_balance'] ?? $paperInitial)) + ((float) ($paper['closed_pnl_usdt'] ?? 0.0)), 4));
        } catch (Throwable) {
            $paperAvailable = $paperInitial;
        }

        return [
            'live_available_usdt' => $liveAvailable,
            'paper_available_usdt' => $paperAvailable,
        ];
    }

    /**
     * Validate Martingale sizing capacity against available USDT (Specification Section 8.3).
     *
     * @param array<string, string> $validated
     * @return array<string, mixed>|null
     */
    private function validateMartingaleCapacity(EnvFileWriter $writer, array $validated): ?array
    {
        $sizingKeys = [
            'LIVE_MARTINGALE_ENABLED',
            'PAPER_MARTINGALE_ENABLED',
            'LIVE_MARTINGALE_BASE_ORDER_SIZE',
            'PAPER_MARTINGALE_BASE_ORDER_SIZE',
            'LIVE_MARTINGALE_SAFETY_ORDER_SIZE',
            'PAPER_MARTINGALE_SAFETY_ORDER_SIZE',
            'LIVE_MARTINGALE_MAX_CONCURRENT_CYCLES',
            'PAPER_MARTINGALE_MAX_CONCURRENT_CYCLES',
            'MARTINGALE_MAX_SAFETY_ORDERS',
            'MARTINGALE_VOLUME_SCALE',
        ];
        if (array_intersect(array_keys($validated), $sizingKeys) === []) {
            return null;
        }

        $existing = $this->withProfileDisplayDefaults($writer->readValues($this->allowedKeys()));
        $merged = array_merge($existing, $validated);
        $balances = $this->availableBalancesForSettings($merged);

        $maxSo = max(0, (int) ($merged['MARTINGALE_MAX_SAFETY_ORDERS'] ?? 5));
        $volScale = max(0.1, (float) ($merged['MARTINGALE_VOLUME_SCALE'] ?? 1.2));

        foreach (['LIVE' => 'live_available_usdt', 'PAPER' => 'paper_available_usdt'] as $prefix => $balKey) {
            $bookEnabled = $this->isTruthyEnv((string) ($merged[$prefix . '_MARTINGALE_ENABLED'] ?? 'false'));
            if (!$bookEnabled) {
                continue;
            }

            $available = $balances[$balKey];
            if ($available === null) {
                continue;
            }

            $base = (float) ($merged[$prefix . '_MARTINGALE_BASE_ORDER_SIZE'] ?? 5.0);
            $safety = (float) ($merged[$prefix . '_MARTINGALE_SAFETY_ORDER_SIZE'] ?? 5.0);
            $concurrent = max(1, (int) ($merged[$prefix . '_MARTINGALE_MAX_CONCURRENT_CYCLES'] ?? 3));
            $summary = MartingaleMath::capacitySummary($base, $safety, $maxSo, $volScale, $concurrent, $available);

            if ($summary['exceeds_available']) {
                return [
                    'error' => 'martingale_capacity_exceeded',
                    'book' => strtolower($prefix),
                    'message' => sprintf(
                        '%s Martingale Total Margin (%.2f USDT) exceeds Available USDT (%.2f USDT). Max safe base order size: %.2f USDT.',
                        ucfirst(strtolower($prefix)),
                        $summary['total_margin'],
                        $available,
                        (float) ($summary['max_safe_base_size'] ?? 0.0)
                    ),
                    'summary' => $summary,
                    'fields' => [
                        $prefix . '_MARTINGALE_BASE_ORDER_SIZE',
                        $prefix . '_MARTINGALE_SAFETY_ORDER_SIZE',
                        $prefix . '_MARTINGALE_MAX_CONCURRENT_CYCLES',
                        'MARTINGALE_MAX_SAFETY_ORDERS',
                        'MARTINGALE_VOLUME_SCALE',
                    ],
                ];
            }
        }

        return null;
    }

    private function dashboardToken(): string
    {
        return trim((string) $this->config->get('dashboard.token', ''));
    }

    private function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');

        if ($raw === false || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function respond(int $status, array $payload): void
    {
        http_response_code($status);
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        echo $json === false ? '{"error":"encode_failed"}' : $json;
    }
}
