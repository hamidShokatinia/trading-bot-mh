<?php

declare(strict_types=1);

namespace TradingBot\Http;

use TradingBot\Support\Application;
use TradingBot\Support\Config;
use TradingBot\Telegram\TelegramSignalRepository;
use TradingBot\Telegram\TelegramSignalWatcher;
use TradingBot\Telegram\TelegramUserClient;
use Throwable;

final class DashboardSignalsHandler
{
    /** @var array<string, mixed>|null */
    private ?array $cachedBody = null;

    public function __construct(
        private readonly Application $app,
        private readonly Config $config,
        private readonly DashboardHandler $dashboard,
        private readonly DashboardSettingsAuth $auth,
        private readonly TelegramUserClient $client,
        private readonly TelegramSignalRepository $repository,
        private readonly TelegramSignalWatcher $watcher,
    ) {
    }

    public function handle(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        if (!$this->dashboard->isAuthorized()) {
            $this->respond(401, ['error' => 'unauthorized']);

            return;
        }

        if (!$this->hasSettingsToken()) {
            $this->respond(403, ['error' => 'settings_locked', 'message' => 'Unlock the terminal to manage signal watch.']);

            return;
        }

        $action = strtolower(trim((string) ($_GET['signals_action'] ?? $_GET['action'] ?? 'state')));

        try {
            match ($action) {
                'state', 'signals_state' => $this->respond(200, ['ok' => true] + $this->watcher->dashboardState()),
                'save_credentials' => $this->saveCredentials(),
                'login_start' => $this->loginStart(),
                'login_code' => $this->loginCode(),
                'login_2fa' => $this->login2fa(),
                'logout' => $this->respond(200, ['ok' => true, 'session' => $this->client->logout()]),
                'channel_add' => $this->channelAdd(),
                'channel_status' => $this->channelStatus(),
                'refresh' => $this->refresh(),
                default => $this->respond(400, ['error' => 'invalid_action']),
            };
        } catch (Throwable $exception) {
            $this->app->logger()->exception('Signals dashboard action failed', $exception, [
                'action' => $action,
            ]);
            $this->respond(400, ['error' => 'signals_failed', 'message' => $exception->getMessage()]);
        }
    }

    private function saveCredentials(): void
    {
        $body = $this->body();
        $this->client->saveCredentials((string) ($body['api_id'] ?? ''), (string) ($body['api_hash'] ?? ''));
        $this->respond(200, ['ok' => true, 'session' => $this->client->status()]);
    }

    private function loginStart(): void
    {
        $body = $this->body();
        $this->respond(200, ['ok' => true, 'session' => $this->client->startLogin((string) ($body['phone'] ?? ''))]);
    }

    private function loginCode(): void
    {
        $body = $this->body();
        $this->respond(200, ['ok' => true, 'session' => $this->client->completeCode((string) ($body['code'] ?? ''))]);
    }

    private function login2fa(): void
    {
        $body = $this->body();
        $this->respond(200, ['ok' => true, 'session' => $this->client->complete2fa((string) ($body['password'] ?? ''))]);
    }

    private function channelAdd(): void
    {
        $body = $this->body();
        $username = (string) ($body['username'] ?? '');
        if (trim($username) === '') {
            $this->respond(400, ['error' => 'invalid_channel']);

            return;
        }
        $channel = $this->repository->upsertChannel($username, isset($body['title']) ? (string) $body['title'] : null, 'candidate');
        $this->respond(200, ['ok' => true, 'channel' => $channel, 'channels' => $this->repository->listChannels()]);
    }

    private function channelStatus(): void
    {
        $body = $this->body();
        $id = (int) ($body['id'] ?? 0);
        $status = (string) ($body['status'] ?? '');
        if ($id < 1) {
            $this->respond(400, ['error' => 'invalid_channel']);

            return;
        }
        $this->repository->setChannelStatus($id, $status);
        $this->respond(200, ['ok' => true, 'channels' => $this->repository->listChannels()]);
    }

    private function refresh(): void
    {
        $this->watcher->run(false);
        $this->respond(200, ['ok' => true] + $this->watcher->dashboardState());
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        if ($this->cachedBody !== null) {
            return $this->cachedBody;
        }

        $raw = file_get_contents('php://input');
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        $this->cachedBody = is_array($decoded) ? $decoded : [];

        return $this->cachedBody;
    }

    private function hasSettingsToken(): bool
    {
        $body = $this->body();
        $token = trim((string) (
            $_SERVER['HTTP_X_SETTINGS_TOKEN']
            ?? $_SERVER['REDIRECT_HTTP_X_SETTINGS_TOKEN']
            ?? $_SERVER['HTTP_X_DASHBOARD_SETTINGS_TOKEN']
            ?? $_SERVER['REDIRECT_HTTP_X_DASHBOARD_SETTINGS_TOKEN']
            ?? $body['settings_token']
            ?? ''
        ));

        if ($token === '') {
            return false;
        }

        return $this->auth->verifyToken(
            $token,
            trim((string) $this->config->get('dashboard.token', '')),
            (string) $this->config->get('dashboard.setting_pass', '')
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function respond(int $status, array $payload): void
    {
        http_response_code($status);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
