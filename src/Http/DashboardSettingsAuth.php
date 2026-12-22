<?php

declare(strict_types=1);

namespace TradingBot\Http;

final class DashboardSettingsAuth
{
    public const TTL_SECONDS = 43200;

    public function ttlSeconds(): int
    {
        return self::TTL_SECONDS;
    }

    public function isConfigured(string $settingPass): bool
    {
        return trim($settingPass) !== '';
    }

    public function issueToken(string $dashboardToken, string $settingPass): string
    {
        $expires = time() + self::TTL_SECONDS;
        $nonce = bin2hex(random_bytes(8));
        $payload = $expires . ':' . $nonce;
        $signature = $this->sign($payload, $dashboardToken, $settingPass);

        return base64_encode($payload . ':' . $signature);
    }

    public function verifyToken(string $token, string $dashboardToken, string $settingPass): bool
    {
        $decoded = base64_decode(trim($token), true);

        if ($decoded === false || !str_contains($decoded, ':')) {
            return false;
        }

        $parts = explode(':', $decoded);

        if (count($parts) !== 3) {
            return false;
        }

        [$expires, $nonce, $signature] = $parts;
        $expiresAt = (int) $expires;

        if ($expiresAt < time() || $nonce === '') {
            return false;
        }

        $payload = $expires . ':' . $nonce;
        $expected = $this->sign($payload, $dashboardToken, $settingPass);

        return hash_equals($expected, $signature);
    }

    public function verifyPassword(string $provided, string $expected): bool
    {
        $provided = trim($provided);
        $expected = trim($expected);

        if ($expected === '' || $provided === '') {
            return false;
        }

        return hash_equals($expected, $provided);
    }

    private function sign(string $payload, string $dashboardToken, string $settingPass): string
    {
        return hash_hmac('sha256', $payload, $dashboardToken . '|' . $settingPass);
    }
}
