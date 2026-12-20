<?php

declare(strict_types=1);

namespace TradingBot\Support;

final class DailyProfitHalt
{
    public function __construct(private readonly string $path)
    {
    }

    public function isActive(): bool
    {
        if (!is_file($this->path)) {
            return false;
        }

        $raw = file_get_contents($this->path);
        if ($raw === false || trim($raw) === '') {
            return false;
        }

        $data = json_decode($raw, true);

        return is_array($data)
            && ($data['calendar_day'] ?? '') === AppTime::calendarDay(time());
    }

    public function activate(): void
    {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('Unable to create halt directory.');
        }

        file_put_contents($this->path, json_encode([
            'calendar_day' => AppTime::calendarDay(time()),
            'triggered_at' => AppTime::now(),
        ], JSON_UNESCAPED_UNICODE));
    }

    public function clear(): void
    {
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }
}
