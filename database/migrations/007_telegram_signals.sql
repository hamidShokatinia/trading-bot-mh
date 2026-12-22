CREATE TABLE IF NOT EXISTS telegram_signal_channels (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    username VARCHAR(64) NOT NULL,
    title VARCHAR(191) NULL,
    status ENUM('candidate', 'watchlist', 'ignored') NOT NULL DEFAULT 'candidate',
    last_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    parse_hits INT UNSIGNED NOT NULL DEFAULT 0,
    message_count INT UNSIGNED NOT NULL DEFAULT 0,
    long_count INT UNSIGNED NOT NULL DEFAULT 0,
    short_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tg_signal_channel (username),
    KEY idx_tg_signal_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS telegram_signal_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    channel_id BIGINT UNSIGNED NOT NULL,
    telegram_message_id BIGINT UNSIGNED NOT NULL,
    posted_at DATETIME NULL,
    raw_text MEDIUMTEXT NOT NULL,
    parsed_json JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tg_signal_message (channel_id, telegram_message_id),
    KEY idx_tg_signal_msg_channel (channel_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS telegram_parsed_signals (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    channel_id BIGINT UNSIGNED NOT NULL,
    message_id BIGINT UNSIGNED NOT NULL,
    symbol VARCHAR(32) NOT NULL,
    side ENUM('LONG', 'SHORT') NOT NULL,
    entry_price DECIMAL(24,12) NULL,
    take_profit DECIMAL(24,12) NULL,
    stop_loss DECIMAL(24,12) NULL,
    confidence TINYINT UNSIGNED NOT NULL DEFAULT 0,
    paper_position_id BIGINT UNSIGNED NULL,
    status ENUM('parsed', 'opened', 'skipped', 'expired') NOT NULL DEFAULT 'parsed',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tg_parsed_message (message_id),
    KEY idx_tg_parsed_channel (channel_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
