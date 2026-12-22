<?php

declare(strict_types=1);

namespace TradingBot\Telegram;

use RuntimeException;
use TradingBot\Support\Config;
use Throwable;

/**
 * Telegram user-account (MTProto) client for reading signal channels.
 * Session and credentials stay under storage/telegram, never public/.
 */
final class TelegramUserClient
{
    public function __construct(
        private readonly string $root,
        private readonly Config $config,
    ) {
    }

    public function libraryAvailable(): bool
    {
        return PHP_VERSION_ID >= 80200
            && PHP_INT_SIZE === 8
            && class_exists(\danog\MadelineProto\API::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $creds = $this->credentials();

        return [
            'library_available' => $this->libraryAvailable(),
            'api_configured' => $creds['api_id'] !== '' && $creds['api_hash'] !== '',
            'authorized' => $this->isAuthorized(),
            'login_step' => $this->loginState()['step'] ?? 'idle',
            'phone_masked' => $this->maskPhone($this->configuredPhone()),
        ];
    }

    public function saveCredentials(string $apiId, string $apiHash): void
    {
        $apiId = trim($apiId);
        $apiHash = trim($apiHash);
        if ($apiId === '' || $apiHash === '') {
            throw new RuntimeException('Telegram api_id and api_hash are required.');
        }

        $this->ensureDir();
        file_put_contents($this->credentialsPath(), json_encode([
            'api_id' => $apiId,
            'api_hash' => $apiHash,
        ], JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    public function startLogin(string $phone): array
    {
        $phone = trim($phone);
        if ($phone === '') {
            $phone = $this->configuredPhone();
        }
        if ($phone === '') {
            throw new RuntimeException('Phone number is required.');
        }

        $api = $this->api();
        $api->phoneLogin($phone);
        $this->writeLoginState(['step' => 'code', 'phone' => $phone]);

        return $this->status();
    }

    public function completeCode(string $code): array
    {
        $code = trim($code);
        if ($code === '') {
            throw new RuntimeException('Login code is required.');
        }

        $api = $this->api();
        $authorization = $api->completePhoneLogin($code);
        $type = is_array($authorization) ? (string) ($authorization['_'] ?? '') : '';
        if ($type === 'account.password') {
            $this->writeLoginState(['step' => '2fa', 'phone' => $this->loginState()['phone'] ?? '']);

            return $this->status();
        }

        $this->writeLoginState(['step' => 'authorized']);

        return $this->status();
    }

    public function complete2fa(string $password): array
    {
        $password = trim($password);
        if ($password === '') {
            throw new RuntimeException('Two-factor password is required.');
        }

        $this->api()->complete2falogin($password);
        $this->writeLoginState(['step' => 'authorized']);

        return $this->status();
    }

    public function logout(): array
    {
        try {
            if ($this->libraryAvailable() && is_file($this->sessionPath())) {
                $this->api()->logout();
            }
        } catch (Throwable) {
        }

        foreach ([$this->sessionPath(), $this->loginStatePath()] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        return $this->status();
    }

    public function isAuthorized(): bool
    {
        if (!$this->libraryAvailable() || !$this->statusCredentialsReady()) {
            return false;
        }

        try {
            $self = $this->api()->getSelf();

            return is_array($self) && !empty($self['id']);
        } catch (Throwable) {
            return ($this->loginState()['step'] ?? '') === 'authorized';
        }
    }

    /**
     * @return list<array{id: int, date: int, text: string}>
     */
    public function fetchChannelMessages(string $username, int $minId = 0, int $limit = 20): array
    {
        $username = ltrim(trim($username), '@');
        $history = $this->api()->messages->getHistory([
            'peer' => $username,
            'offset_id' => 0,
            'offset_date' => 0,
            'add_offset' => 0,
            'limit' => max(1, min(50, $limit)),
            'max_id' => 0,
            'min_id' => max(0, $minId),
            'hash' => 0,
        ]);

        $messages = [];
        foreach (($history['messages'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            $text = trim((string) ($row['message'] ?? ''));
            if ($id <= 0 || $text === '') {
                continue;
            }
            $messages[] = [
                'id' => $id,
                'date' => (int) ($row['date'] ?? time()),
                'text' => $text,
            ];
        }

        usort($messages, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return $messages;
    }

    private function api(): object
    {
        if (!$this->libraryAvailable()) {
            throw new RuntimeException('MadelineProto needs PHP 8.2+ 64-bit and composer install before the Telegram user session can start.');
        }

        $creds = $this->credentials();
        if ($creds['api_id'] === '' || $creds['api_hash'] === '') {
            throw new RuntimeException('Save Telegram api_id and api_hash from my.telegram.org before login.');
        }

        $this->ensureDir();
        if (class_exists(\danog\MadelineProto\Settings::class)) {
            $settings = new \danog\MadelineProto\Settings();
            if (method_exists($settings, 'getAppInfo')) {
                $settings->getAppInfo()
                    ->setApiId((int) $creds['api_id'])
                    ->setApiHash($creds['api_hash']);

                return new \danog\MadelineProto\API($this->sessionPath(), $settings);
            }
        }

        $settings = [
            'app_info' => [
                'api_id' => (int) $creds['api_id'],
                'api_hash' => $creds['api_hash'],
            ],
        ];

        return new \danog\MadelineProto\API($this->sessionPath(), $settings);
    }

    /**
     * @return array{api_id: string, api_hash: string}
     */
    private function credentials(): array
    {
        $fromFile = [];
        if (is_file($this->credentialsPath())) {
            $decoded = json_decode((string) file_get_contents($this->credentialsPath()), true);
            if (is_array($decoded)) {
                $fromFile = $decoded;
            }
        }

        $fileId = trim((string) ($fromFile['api_id'] ?? ''));
        $fileHash = trim((string) ($fromFile['api_hash'] ?? ''));

        return [
            'api_id' => $fileId !== '' ? $fileId : trim((string) $this->config->get('telegram.api_id', '')),
            'api_hash' => $fileHash !== '' ? $fileHash : trim((string) $this->config->get('telegram.api_hash', '')),
        ];
    }

    private function configuredPhone(): string
    {
        $fromState = trim((string) ($this->loginState()['phone'] ?? ''));
        if ($fromState !== '') {
            return $fromState;
        }

        return trim((string) $this->config->get('telegram.phone', ''));
    }

    private function statusCredentialsReady(): bool
    {
        $creds = $this->credentials();

        return $creds['api_id'] !== '' && $creds['api_hash'] !== '';
    }

    /**
     * @return array<string, mixed>
     */
    private function loginState(): array
    {
        if (!is_file($this->loginStatePath())) {
            return ['step' => 'idle'];
        }
        $decoded = json_decode((string) file_get_contents($this->loginStatePath()), true);

        return is_array($decoded) ? $decoded : ['step' => 'idle'];
    }

    /**
     * @param array<string, mixed> $state
     */
    private function writeLoginState(array $state): void
    {
        $this->ensureDir();
        file_put_contents($this->loginStatePath(), json_encode($state, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    private function ensureDir(): void
    {
        $dir = $this->dir();
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create storage/telegram.');
        }
    }

    private function dir(): string
    {
        return $this->root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'telegram';
    }

    private function sessionPath(): string
    {
        return $this->dir() . DIRECTORY_SEPARATOR . 'session.madeline';
    }

    private function credentialsPath(): string
    {
        return $this->dir() . DIRECTORY_SEPARATOR . 'credentials.json';
    }

    private function loginStatePath(): string
    {
        return $this->dir() . DIRECTORY_SEPARATOR . 'login_state.json';
    }

    private function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) < 4) {
            return $phone === '' ? '' : '****';
        }

        return str_repeat('*', max(0, strlen($digits) - 4)) . substr($digits, -4);
    }
}
