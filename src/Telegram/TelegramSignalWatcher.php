<?php

declare(strict_types=1);

namespace TradingBot\Telegram;

use TradingBot\Data\MarketDataProvider;
use TradingBot\Notifications\NotificationService;
use TradingBot\Notifications\SignalFormatter;
use TradingBot\Repository\PositionRepositoryInterface;
use TradingBot\Repository\StrategyRepositoryInterface;
use TradingBot\Support\AppTime;
use TradingBot\Support\Config;
use TradingBot\Support\Logger;
use TradingBot\Trading\PaperTrader;
use TradingBot\Trading\Position;
use Throwable;

final class TelegramSignalWatcher
{
    public function __construct(
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly TelegramUserClient $client,
        private readonly TelegramSignalRepository $repository,
        private readonly TelegramSignalParser $parser,
        private readonly StrategyRepositoryInterface $strategies,
        private readonly PositionRepositoryInterface $positions,
        private readonly PaperTrader $paperTrader,
        private readonly MarketDataProvider $market,
        private readonly NotificationService $notifications,
        private readonly SignalFormatter $formatter,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function dashboardState(): array
    {
        return [
            'session' => $this->client->status(),
            'enabled' => (bool) $this->config->get('signal_watch.enabled', false),
            'paper_auto_trade' => (bool) $this->config->get('signal_watch.paper_auto_trade', false),
            'watchlist_count' => $this->safeWatchlistCount(),
            'channels' => $this->safeChannels(),
            'messages' => $this->safeMessages(),
            'parsed' => $this->safeParsed(),
        ];
    }

    public function run(bool $echo = true): void
    {
        $enabled = (bool) $this->config->get('signal_watch.enabled', false);
        if (!$enabled) {
            if ($echo) {
                echo 'Signal watch disabled' . PHP_EOL;
            }

            return;
        }

        if (!$this->client->isAuthorized()) {
            $this->logger->info('Signal watch skipped: Telegram user session is not authorized');
            if ($echo) {
                echo 'Signal watch skipped: Telegram user session is not authorized' . PHP_EOL;
            }

            return;
        }

        $channels = $this->repository->listChannels();
        if ($channels === []) {
            if ($echo) {
                echo 'Signal watch idle: empty watchlist' . PHP_EOL;
            }

            return;
        }

        foreach ($channels as $channel) {
            if (($channel['status'] ?? '') === 'ignored') {
                continue;
            }
            $this->pollChannel($channel, $echo);
        }
    }

    /**
     * @param array<string, mixed> $channel
     */
    private function pollChannel(array $channel, bool $echo): void
    {
        $username = (string) ($channel['username'] ?? '');
        $channelId = (int) ($channel['id'] ?? 0);
        $minId = (int) ($channel['last_message_id'] ?? 0);
        if ($username === '' || $channelId < 1) {
            return;
        }

        try {
            $messages = $this->client->fetchChannelMessages($username, $minId, 25);
        } catch (Throwable $exception) {
            $this->logger->exception('Signal watch channel fetch failed', $exception, [
                'channel' => $username,
            ]);

            return;
        }

        foreach ($messages as $message) {
            $parsed = $this->parser->parse($message['text']);
            $postedAt = AppTime::now();
            try {
                $postedAt = (new \DateTimeImmutable('@' . $message['date']))
                    ->setTimezone(new \DateTimeZone('Asia/Tehran'))
                    ->format('Y-m-d H:i:s');
            } catch (Throwable) {
            }

            $messageRowId = $this->repository->storeMessage(
                $channelId,
                $message['id'],
                $postedAt,
                $message['text'],
                $parsed
            );
            $this->repository->markChannelProgress(
                $channelId,
                $message['id'],
                $parsed !== null,
                $parsed['side'] ?? null
            );

            if ($parsed === null) {
                continue;
            }

            $parsedId = $this->repository->storeParsedSignal($channelId, $messageRowId, $parsed);
            if (($channel['status'] ?? '') !== 'watchlist') {
                continue;
            }

            $opened = $this->maybeOpenPaper($channel, $parsed, $parsedId);
            if ($echo) {
                echo sprintf(
                    '  [Signal] %s %s %s %s',
                    $username,
                    $parsed['symbol'],
                    $parsed['side'],
                    $opened ? 'PAPER OPEN' : 'parsed'
                ) . PHP_EOL;
            }
        }
    }

    /**
     * @param array<string, mixed> $channel
     * @param array<string, mixed> $parsed
     */
    private function maybeOpenPaper(array $channel, array $parsed, int $parsedId): bool
    {
        if (!(bool) $this->config->get('signal_watch.paper_auto_trade', false)) {
            return false;
        }
        if (!(bool) $this->config->get('trading.paper.enabled', $this->config->get('trading.paper_enabled', false))) {
            $this->repository->markParsedSkipped($parsedId);

            return false;
        }

        $symbol = (string) $parsed['symbol'];
        $experimentKey = 'sim:telegram_signal:' . (string) $channel['username'];
        if ($this->positions->hasOpenSymbol($symbol, 'telegram_signal', $experimentKey)) {
            $this->repository->markParsedSkipped($parsedId);

            return false;
        }

        try {
            $strategy = $this->repository->ensureStrategyId();
        } catch (Throwable) {
            $strategy = $this->ensureStrategy();
        }
        if ($strategy === null || $strategy < 1) {
            $this->repository->markParsedSkipped($parsedId);

            return false;
        }

        try {
            $mark = (float) $this->market->getTicker($symbol)->price;
        } catch (Throwable) {
            $mark = (float) ($parsed['entry'] ?? 0.0);
        }
        $entry = (float) ($parsed['entry'] ?? 0.0);
        if ($entry <= 0.0) {
            $entry = $mark;
        }
        if ($entry <= 0.0) {
            $this->repository->markParsedSkipped($parsedId);

            return false;
        }

        $side = (string) $parsed['side'];
        $tp = (float) ($parsed['take_profit'] ?? 0.0);
        $sl = (float) ($parsed['stop_loss'] ?? 0.0);
        if ($tp <= 0.0) {
            $tp = $side === 'SHORT' ? $entry * 0.985 : $entry * 1.015;
        }
        if ($sl <= 0.0) {
            $sl = $side === 'SHORT' ? $entry * 1.015 : $entry * 0.985;
        }

        $leverage = max(1, (int) $this->config->get('signal_watch.leverage', 5));
        $margin = max(1.0, (float) $this->config->get('signal_watch.position_size', 25.0));
        $qty = ($margin * $leverage) / $entry;
        $rr = abs($tp - $entry) / max(1e-12, abs($entry - $sl));

        $position = $this->paperTrader->open([
            'symbol' => $symbol,
            'side' => $side,
            'timeframe' => 'signal',
            'strategy_id' => $strategy,
            'strategy_slug' => 'telegram_signal',
            'confidence' => (int) $parsed['confidence'],
            'risk_reward' => $rr,
            'leverage' => $leverage,
            'reasons' => [
                'Telegram signal from @' . (string) $channel['username'],
                'Paper-only watchlist entry',
            ],
            'candle_open_time' => time(),
            'entry_price' => $entry,
            'stop_loss' => $sl,
            'take_profit' => $tp,
            'current_price' => $mark > 0.0 ? $mark : $entry,
            'quantity' => $qty,
            'position_size' => $margin,
            'experiment_key' => $experimentKey,
            'margin_mode' => 'ISOLATED',
        ]);

        $this->repository->markParsedOpened($parsedId, $position->id);
        $this->logger->event('Telegram signal paper position opened', [
            'book' => 'paper',
            'position_id' => $position->id,
            'symbol' => $symbol,
            'side' => $side,
            'channel' => $channel['username'],
            'experiment_key' => $experimentKey,
        ]);

        try {
            $notice = $this->notifications->sendMessage($this->formatter->opened($position));
            if ($notice->id > 0) {
                $this->positions->setTelegramMessageId($position->id, $notice->id);
            }
        } catch (Throwable $exception) {
            $this->logger->exception('Telegram signal paper open notice failed', $exception, [
                'position_id' => $position->id,
            ]);
        }

        return true;
    }

    private function ensureStrategy(): ?int
    {
        $record = $this->strategies->findBySlug('telegram_signal');
        if ($record !== null) {
            return $record->id;
        }

        return null;
    }

    private function safeWatchlistCount(): int
    {
        try {
            return $this->repository->watchlistCount();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function safeChannels(): array
    {
        try {
            return $this->repository->listChannels();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function safeMessages(): array
    {
        try {
            return $this->repository->recentMessages();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function safeParsed(): array
    {
        try {
            return $this->repository->recentParsed();
        } catch (Throwable) {
            return [];
        }
    }
}
