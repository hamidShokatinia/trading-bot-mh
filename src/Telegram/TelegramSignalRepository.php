<?php

declare(strict_types=1);

namespace TradingBot\Telegram;

use PDO;

final class TelegramSignalRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listChannels(): array
    {
        $stmt = $this->pdo->query(
            'SELECT * FROM telegram_signal_channels ORDER BY FIELD(status, "watchlist", "candidate", "ignored"), username ASC'
        );

        return $stmt === false ? [] : ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function findChannelByUsername(string $username): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM telegram_signal_channels WHERE username = :username LIMIT 1');
        $stmt->execute(['username' => $this->normalizeUsername($username)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function upsertChannel(string $username, ?string $title = null, string $status = 'candidate'): array
    {
        $username = $this->normalizeUsername($username);
        $existing = $this->findChannelByUsername($username);
        if ($existing !== null) {
            if ($title !== null && $title !== '') {
                $upd = $this->pdo->prepare('UPDATE telegram_signal_channels SET title = :title WHERE id = :id');
                $upd->execute(['title' => $title, 'id' => $existing['id']]);
            }

            return $this->findChannelByUsername($username) ?? $existing;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO telegram_signal_channels (username, title, status) VALUES (:username, :title, :status)'
        );
        $stmt->execute([
            'username' => $username,
            'title' => $title,
            'status' => $this->normalizeStatus($status),
        ]);

        return $this->findChannelByUsername($username) ?? ['username' => $username, 'status' => $status];
    }

    public function setChannelStatus(int $id, string $status): void
    {
        $stmt = $this->pdo->prepare('UPDATE telegram_signal_channels SET status = :status WHERE id = :id');
        $stmt->execute(['status' => $this->normalizeStatus($status), 'id' => $id]);
    }

    public function markChannelProgress(int $id, int $lastMessageId, bool $parsed, ?string $side): void
    {
        $sql = 'UPDATE telegram_signal_channels
                SET last_message_id = GREATEST(last_message_id, :last_id),
                    message_count = message_count + 1';
        if ($parsed) {
            $sql .= ', parse_hits = parse_hits + 1';
            if ($side === 'LONG') {
                $sql .= ', long_count = long_count + 1';
            } elseif ($side === 'SHORT') {
                $sql .= ', short_count = short_count + 1';
            }
        }
        $sql .= ' WHERE id = :id';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['last_id' => $lastMessageId, 'id' => $id]);
    }

    public function storeMessage(int $channelId, int $telegramMessageId, ?string $postedAt, string $rawText, ?array $parsed): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO telegram_signal_messages (channel_id, telegram_message_id, posted_at, raw_text, parsed_json)
             VALUES (:channel_id, :telegram_message_id, :posted_at, :raw_text, :parsed_json)
             ON DUPLICATE KEY UPDATE raw_text = VALUES(raw_text), parsed_json = VALUES(parsed_json)'
        );
        $stmt->execute([
            'channel_id' => $channelId,
            'telegram_message_id' => $telegramMessageId,
            'posted_at' => $postedAt,
            'raw_text' => $rawText,
            'parsed_json' => $parsed !== null ? json_encode($parsed, JSON_UNESCAPED_UNICODE) : null,
        ]);

        $find = $this->pdo->prepare(
            'SELECT id FROM telegram_signal_messages WHERE channel_id = :channel_id AND telegram_message_id = :telegram_message_id LIMIT 1'
        );
        $find->execute(['channel_id' => $channelId, 'telegram_message_id' => $telegramMessageId]);

        return (int) $find->fetchColumn();
    }

    public function storeParsedSignal(int $channelId, int $messageId, array $parsed, string $status = 'parsed'): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO telegram_parsed_signals
                (channel_id, message_id, symbol, side, entry_price, take_profit, stop_loss, confidence, status)
             VALUES
                (:channel_id, :message_id, :symbol, :side, :entry_price, :take_profit, :stop_loss, :confidence, :status)
             ON DUPLICATE KEY UPDATE status = VALUES(status)'
        );
        $stmt->execute([
            'channel_id' => $channelId,
            'message_id' => $messageId,
            'symbol' => $parsed['symbol'],
            'side' => $parsed['side'],
            'entry_price' => $parsed['entry'],
            'take_profit' => $parsed['take_profit'],
            'stop_loss' => $parsed['stop_loss'],
            'confidence' => $parsed['confidence'],
            'status' => $status,
        ]);

        $find = $this->pdo->prepare('SELECT id FROM telegram_parsed_signals WHERE message_id = :message_id LIMIT 1');
        $find->execute(['message_id' => $messageId]);

        return (int) $find->fetchColumn();
    }

    public function markParsedOpened(int $parsedId, int $positionId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE telegram_parsed_signals SET status = "opened", paper_position_id = :position_id WHERE id = :id'
        );
        $stmt->execute(['position_id' => $positionId, 'id' => $parsedId]);
    }

    public function markParsedSkipped(int $parsedId): void
    {
        $stmt = $this->pdo->prepare('UPDATE telegram_parsed_signals SET status = "skipped" WHERE id = :id');
        $stmt->execute(['id' => $parsedId]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recentMessages(int $limit = 40): array
    {
        $limit = max(1, min(100, $limit));
        $stmt = $this->pdo->query(
            "SELECT m.*, c.username, c.status AS channel_status
             FROM telegram_signal_messages m
             INNER JOIN telegram_signal_channels c ON c.id = m.channel_id
             ORDER BY m.id DESC
             LIMIT {$limit}"
        );

        return $stmt === false ? [] : ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recentParsed(int $limit = 40): array
    {
        $limit = max(1, min(100, $limit));
        $stmt = $this->pdo->query(
            "SELECT p.*, c.username, c.status AS channel_status
             FROM telegram_parsed_signals p
             INNER JOIN telegram_signal_channels c ON c.id = p.channel_id
             ORDER BY p.id DESC
             LIMIT {$limit}"
        );

        return $stmt === false ? [] : ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function ensureStrategyId(): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM strategies WHERE slug = :slug LIMIT 1');
        $stmt->execute(['slug' => 'telegram_signal']);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }

        $insert = $this->pdo->prepare(
            'INSERT INTO strategies (name, slug, description, enabled, configuration_json)
             VALUES (:name, :slug, :description, 1, JSON_OBJECT())'
        );
        $insert->execute([
            'name' => 'Telegram Signal Watch',
            'slug' => 'telegram_signal',
            'description' => 'Paper-only positions opened from watched Telegram signal channels',
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function watchlistCount(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM telegram_signal_channels WHERE status = "watchlist"');

        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    public function normalizeUsername(string $username): string
    {
        $username = trim($username);
        $username = preg_replace('#^https?://t\.me/#i', '', $username) ?? $username;
        $username = ltrim($username, '@');

        return strtolower($username);
    }

    private function normalizeStatus(string $status): string
    {
        $status = strtolower(trim($status));

        return in_array($status, ['candidate', 'watchlist', 'ignored'], true) ? $status : 'candidate';
    }
}
