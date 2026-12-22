<?php

declare(strict_types=1);

namespace TradingBot\Reports;

use TradingBot\Notifications\NotificationService;
use TradingBot\Support\AppTime;
use TradingBot\Support\Config;
use TradingBot\Support\CronLock;
use TradingBot\Support\Logger;
use Throwable;

final class DailyStatusService
{
    public function __construct(
        private readonly string $root,
        private readonly Config $config,
        private readonly DashboardRepository $dashboard,
        private readonly DailyStatusFormatter $formatter,
        private readonly NotificationService $notifications,
        private readonly Logger $logger,
        private readonly CronLock $lock,
    ) {
    }

    public function maybeSend(bool $echo = true): void
    {
        $day = AppTime::previousTradingDay();
        if ($this->alreadySent($day)) {
            return;
        }

        if (!$this->lock->acquire('daily_status', 120)) {
            if ($echo) {
                echo '[' . AppTime::now() . '] Daily status already running' . PHP_EOL;
            }

            return;
        }

        try {
            if ($this->alreadySent($day)) {
                return;
            }

            $token = trim((string) $this->config->get('telegram.bot_token', ''));
            $chatId = trim((string) $this->config->get('telegram.chat_id', ''));
            if ($token === '' || $chatId === '') {
                if ($echo) {
                    echo 'Daily status skipped: Telegram is not configured' . PHP_EOL;
                }

                return;
            }

            $text = $this->formatter->render($day, $this->bookSnapshot('live'), $this->bookSnapshot('sim'));
            $message = $this->notifications->sendMessage($text);
            $this->markSent($day);
            $this->logger->info('Midnight daily status sent', [
                'day' => $day,
                'telegram_id' => $message->id,
            ]);
            if ($echo) {
                echo 'Daily status sent for ' . $day . ' id=' . $message->id . PHP_EOL;
            }
        } catch (Throwable $exception) {
            $this->logger->exception('Midnight daily status failed', $exception, ['day' => $day]);
            if ($echo) {
                echo 'DAILY STATUS FAILED: ' . $exception->getMessage() . PHP_EOL;
            }
        } finally {
            $this->lock->release('daily_status');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function bookSnapshot(string $mode): array
    {
        $stats = $this->dashboard->bookStatsBetween(
            $mode,
            AppTime::startOfPreviousDay(),
            AppTime::startOfDay()
        );
        $initial = $mode === 'live'
            ? (float) $this->config->get('trading.live.initial_balance', $this->config->get('trading.initial_balance', 0))
            : (float) $this->config->get(
                'trading.paper.initial_balance',
                $this->config->get('trading.paper_initial_balance', $this->config->get('trading.initial_balance', 1000.0))
            );
        $equity = $this->dashboard->paperEquity(max(0.0, $initial), $mode === 'live' ? 'live' : 'sim');

        return $stats + [
            'open_count' => $this->dashboard->openCount($mode),
            'open_pnl_usdt' => (float) ($equity['open_pnl_usdt'] ?? 0),
            'equity' => (float) ($equity['equity'] ?? 0),
        ];
    }

    private function alreadySent(string $day): bool
    {
        $path = $this->stampPath();
        if (!is_file($path)) {
            return false;
        }

        return trim((string) file_get_contents($path)) === $day;
    }

    private function markSent(string $day): void
    {
        $dir = dirname($this->stampPath());
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }

        file_put_contents($this->stampPath(), $day, LOCK_EX);
    }

    private function stampPath(): string
    {
        return $this->root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'daily_status_sent.txt';
    }
}
