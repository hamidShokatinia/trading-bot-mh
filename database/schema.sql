SET NAMES utf8mb4;
SET time_zone = '+03:30';

CREATE TABLE IF NOT EXISTS strategies (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    slug VARCHAR(50) NOT NULL,
    description TEXT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    configuration_json JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_strategies_slug (slug),
    KEY idx_strategies_enabled (enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS positions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    symbol VARCHAR(32) NOT NULL,
    side ENUM('LONG', 'SHORT') NOT NULL,
    timeframe VARCHAR(8) NOT NULL,
    strategy_id BIGINT UNSIGNED NOT NULL,
    confidence TINYINT UNSIGNED NOT NULL,
    risk_reward DECIMAL(8,4) NOT NULL,
    leverage SMALLINT UNSIGNED NOT NULL,
    reasons_json JSON NOT NULL,
    telegram_message_id BIGINT NULL,
    candle_open_time BIGINT UNSIGNED NOT NULL,
    entry_price DECIMAL(24,12) NOT NULL,
    stop_loss DECIMAL(24,12) NOT NULL,
    take_profit DECIMAL(24,12) NOT NULL,
    current_price DECIMAL(24,12) NOT NULL,
    quantity DECIMAL(24,12) NULL,
    position_size DECIMAL(24,12) NULL,
    exchange_order_id VARCHAR(64) NULL,
    exchange_symbol VARCHAR(64) NULL,
    open_fee DECIMAL(24,12) NULL,
    close_fee DECIMAL(24,12) NULL,
    funding_fee DECIMAL(24,12) NULL,
    realized_pnl_usdt DECIMAL(24,12) NULL,
    position_pnl_usdt DECIMAL(24,12) NULL,
    margin_mode VARCHAR(16) NULL,
    experiment_key VARCHAR(64) NOT NULL DEFAULT 'live',
    ai_reviewed TINYINT(1) NOT NULL DEFAULT 0,
    ai_decision VARCHAR(16) NULL,
    ai_adjusted TINYINT(1) NOT NULL DEFAULT 0,
    ai_labels_json JSON NULL,
    ai_rationale TEXT NULL,
    ai_review_id BIGINT UNSIGNED NULL,
    status ENUM('OPEN', 'TP_HIT', 'SL_HIT', 'CLOSED', 'EXPIRED', 'CLOSED_BY_USER') NOT NULL DEFAULT 'OPEN',
    closed_at DATETIME NULL,
    close_price DECIMAL(24,12) NULL,
    pnl_percent DECIMAL(16,8) NULL,
    leveraged_pnl_percent DECIMAL(16,8) NULL,
    result ENUM('WIN', 'LOSS', 'BREAKEVEN', 'EXPIRED') NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_positions_duplicate (symbol, timeframe, strategy_id, candle_open_time, side, experiment_key),
    KEY idx_positions_status (status),
    KEY idx_positions_symbol_status (symbol, status),
    KEY idx_positions_strategy_id (strategy_id),
    KEY idx_positions_created_at (created_at),
    CONSTRAINT fk_positions_strategy FOREIGN KEY (strategy_id) REFERENCES strategies (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_reviews (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    fingerprint VARCHAR(191) NOT NULL,
    symbol VARCHAR(32) NOT NULL,
    timeframe VARCHAR(8) NOT NULL,
    strategy_id BIGINT UNSIGNED NOT NULL,
    experiment_key VARCHAR(64) NOT NULL,
    candle_open_time BIGINT UNSIGNED NOT NULL,
    strategy_side ENUM('LONG', 'SHORT') NOT NULL,
    strategy_entry DECIMAL(24,12) NOT NULL,
    strategy_stop_loss DECIMAL(24,12) NOT NULL,
    strategy_take_profit DECIMAL(24,12) NOT NULL,
    ai_decision VARCHAR(16) NOT NULL,
    ai_side ENUM('LONG', 'SHORT') NOT NULL,
    ai_entry DECIMAL(24,12) NOT NULL,
    ai_stop_loss DECIMAL(24,12) NOT NULL,
    ai_take_profit DECIMAL(24,12) NOT NULL,
    ai_confidence TINYINT UNSIGNED NOT NULL DEFAULT 0,
    labels_json JSON NULL,
    rationale TEXT NULL,
    interaction_id VARCHAR(128) NULL,
    raw_response_json JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ai_reviews_fingerprint (fingerprint),
    KEY idx_ai_reviews_created (created_at),
    KEY idx_ai_reviews_symbol (symbol, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_pending_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    review_id BIGINT UNSIGNED NOT NULL,
    fingerprint VARCHAR(191) NOT NULL,
    symbol VARCHAR(32) NOT NULL,
    timeframe VARCHAR(8) NOT NULL,
    strategy_id BIGINT UNSIGNED NOT NULL,
    strategy_slug VARCHAR(50) NULL,
    experiment_key VARCHAR(64) NOT NULL,
    candle_open_time BIGINT UNSIGNED NOT NULL DEFAULT 0,
    side ENUM('LONG', 'SHORT') NOT NULL,
    entry_price DECIMAL(24,12) NOT NULL,
    stop_loss DECIMAL(24,12) NOT NULL,
    take_profit DECIMAL(24,12) NOT NULL,
    confidence TINYINT UNSIGNED NOT NULL,
    risk_reward DECIMAL(8,4) NOT NULL,
    leverage SMALLINT UNSIGNED NOT NULL,
    quantity DECIMAL(24,12) NULL,
    position_size DECIMAL(24,12) NULL,
    reasons_json JSON NULL,
    labels_json JSON NULL,
    rationale TEXT NULL,
    status ENUM('PENDING', 'FILLED', 'EXPIRED', 'CANCELLED') NOT NULL DEFAULT 'PENDING',
    expires_at DATETIME NOT NULL,
    filled_position_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_ai_pending_status (status, expires_at),
    KEY idx_ai_pending_fingerprint (fingerprint),
    CONSTRAINT fk_ai_pending_review FOREIGN KEY (review_id) REFERENCES ai_reviews (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cursor_position_checks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    fingerprint VARCHAR(191) NOT NULL,
    book ENUM('live', 'paper') NOT NULL,
    symbol VARCHAR(32) NOT NULL,
    timeframe VARCHAR(8) NOT NULL,
    strategy_id BIGINT UNSIGNED NOT NULL,
    strategy_slug VARCHAR(50) NULL,
    experiment_key VARCHAR(64) NOT NULL,
    candle_open_time BIGINT UNSIGNED NOT NULL DEFAULT 0,
    signal_json JSON NOT NULL,
    models_json JSON NOT NULL,
    status ENUM('PENDING', 'READY', 'OPENED', 'EXPIRED', 'FAILED', 'REJECTED') NOT NULL DEFAULT 'PENDING',
    opened_position_id BIGINT UNSIGNED NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cursor_check_fp (fingerprint),
    KEY idx_cursor_check_status (status, expires_at),
    KEY idx_cursor_check_book (book, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS position_updates (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    position_id BIGINT UNSIGNED NOT NULL,
    price DECIMAL(24,12) NOT NULL,
    price_change_percent DECIMAL(16,8) NOT NULL,
    leveraged_pnl_percent DECIMAL(16,8) NOT NULL,
    telegram_message_id BIGINT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_position_updates_position_created (position_id, created_at),
    CONSTRAINT fk_position_updates_position FOREIGN KEY (position_id) REFERENCES positions (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO strategies (name, slug, description, enabled, configuration_json)
VALUES
    ('Martingale DCA', 'martingale', 'Multi-step Dollar-Cost Averaging (DCA) Martingale with dynamic leverage and ATR/RSI/BB signals', 1, JSON_OBJECT()),
    ('NY Session', 'ny_session', 'Paper-only New York session liquidity, structure shift, and propulsion-block entries', 1, JSON_OBJECT())
ON DUPLICATE KEY UPDATE
    name = VALUES(name),
    description = VALUES(description);

CREATE TABLE IF NOT EXISTS orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    client_order_id VARCHAR(64) NOT NULL,
    exchange_order_id VARCHAR(64) NULL,
    strategy VARCHAR(64) NULL,
    symbol VARCHAR(32) NOT NULL,
    side VARCHAR(16) NOT NULL,
    type VARCHAR(16) NOT NULL,
    status VARCHAR(16) NOT NULL,
    quantity DECIMAL(24,12) NOT NULL,
    filled_quantity DECIMAL(24,12) NOT NULL DEFAULT 0,
    requested_price DECIMAL(24,12) NULL,
    fill_price DECIMAL(24,12) NULL,
    stop_price DECIMAL(24,12) NULL,
    stop_loss DECIMAL(24,12) NULL,
    take_profit DECIMAL(24,12) NULL,
    leverage SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    mode VARCHAR(16) NOT NULL DEFAULT 'paper',
    reject_reason VARCHAR(255) NULL,
    position_id BIGINT UNSIGNED NULL,
    metadata_json JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_orders_client_order_id (client_order_id),
    KEY idx_orders_symbol_status (symbol, status),
    KEY idx_orders_strategy (strategy),
    KEY idx_orders_mode (mode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fills (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    fill_id VARCHAR(64) NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    client_order_id VARCHAR(64) NOT NULL,
    symbol VARCHAR(32) NOT NULL,
    side VARCHAR(16) NOT NULL,
    quantity DECIMAL(24,12) NOT NULL,
    fill_price DECIMAL(24,12) NOT NULL,
    fee DECIMAL(24,12) NOT NULL DEFAULT 0,
    slippage DECIMAL(24,12) NOT NULL DEFAULT 0,
    liquidity VARCHAR(16) NOT NULL DEFAULT 'taker',
    mode VARCHAR(16) NOT NULL DEFAULT 'paper',
    metadata_json JSON NULL,
    filled_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fills_fill_id (fill_id),
    KEY idx_fills_order_id (order_id),
    KEY idx_fills_symbol (symbol)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS trades (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    trade_id VARCHAR(64) NOT NULL,
    strategy VARCHAR(64) NOT NULL,
    symbol VARCHAR(32) NOT NULL,
    side VARCHAR(16) NOT NULL,
    quantity DECIMAL(24,12) NOT NULL,
    requested_price DECIMAL(24,12) NOT NULL,
    fill_price DECIMAL(24,12) NOT NULL,
    fees DECIMAL(24,12) NOT NULL DEFAULT 0,
    slippage DECIMAL(24,12) NOT NULL DEFAULT 0,
    funding DECIMAL(24,12) NOT NULL DEFAULT 0,
    gross_pnl DECIMAL(24,12) NOT NULL DEFAULT 0,
    net_pnl DECIMAL(24,12) NOT NULL DEFAULT 0,
    order_id BIGINT UNSIGNED NULL,
    position_id BIGINT UNSIGNED NULL,
    mode VARCHAR(16) NOT NULL DEFAULT 'paper',
    opened_at DATETIME NOT NULL,
    closed_at DATETIME NOT NULL,
    metadata_json JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trades_trade_id (trade_id),
    KEY idx_trades_strategy_symbol (strategy, symbol),
    KEY idx_trades_closed_at (closed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS funding_payments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    symbol VARCHAR(32) NOT NULL,
    position_id BIGINT UNSIGNED NULL,
    strategy VARCHAR(64) NULL,
    funding_rate DECIMAL(24,12) NOT NULL,
    mark_price DECIMAL(24,12) NOT NULL,
    quantity DECIMAL(24,12) NOT NULL,
    payment DECIMAL(24,12) NOT NULL,
    mode VARCHAR(16) NOT NULL DEFAULT 'paper',
    settled_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_funding_symbol_settled (symbol, settled_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS balances (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    mode VARCHAR(16) NOT NULL DEFAULT 'paper',
    currency VARCHAR(16) NOT NULL DEFAULT 'USDT',
    available DECIMAL(24,12) NOT NULL,
    total DECIMAL(24,12) NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_balances_mode_currency (mode, currency)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS equity_snapshots (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    mode VARCHAR(16) NOT NULL DEFAULT 'paper',
    cash DECIMAL(24,12) NOT NULL,
    equity DECIMAL(24,12) NOT NULL,
    peak_equity DECIMAL(24,12) NOT NULL,
    unrealized_pnl DECIMAL(24,12) NOT NULL DEFAULT 0,
    realized_pnl_today DECIMAL(24,12) NOT NULL DEFAULT 0,
    total_exposure DECIMAL(24,12) NOT NULL DEFAULT 0,
    open_trades INT UNSIGNED NOT NULL DEFAULT 0,
    drawdown DECIMAL(16,8) NOT NULL DEFAULT 0,
    snapshot_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_equity_mode_snapshot (mode, snapshot_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS risk_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_type VARCHAR(64) NOT NULL,
    reason VARCHAR(255) NOT NULL,
    strategy VARCHAR(64) NULL,
    symbol VARCHAR(32) NULL,
    mode VARCHAR(16) NOT NULL DEFAULT 'paper',
    order_id VARCHAR(64) NULL,
    context_json JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_risk_events_created (created_at),
    KEY idx_risk_events_type (event_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS strategy_configurations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    strategy_slug VARCHAR(64) NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    configuration_json JSON NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_strategy_configurations_slug (strategy_slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS market_snapshots (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    symbol VARCHAR(32) NOT NULL,
    timeframe VARCHAR(8) NULL,
    mark_price DECIMAL(24,12) NULL,
    funding_rate DECIMAL(24,12) NULL,
    bid DECIMAL(24,12) NULL,
    ask DECIMAL(24,12) NULL,
    payload_json JSON NULL,
    snapshot_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_market_snapshots_symbol_time (symbol, snapshot_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS martingale_cycles (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cycle_id VARCHAR(64) NOT NULL UNIQUE,
    symbol VARCHAR(32) NOT NULL,
    side ENUM('LONG', 'SHORT') NOT NULL,
    state ENUM('IDLE', 'ACTIVE', 'AVERAGING', 'CLOSING', 'COMPLETED') NOT NULL DEFAULT 'IDLE',
    step INT UNSIGNED NOT NULL DEFAULT 0,
    base_order_size DECIMAL(16, 4) NOT NULL DEFAULT 5.0000,
    safety_order_size DECIMAL(16, 4) NOT NULL DEFAULT 5.0000,
    max_safety_orders INT UNSIGNED NOT NULL DEFAULT 5,
    price_deviation_pct DECIMAL(8, 4) NOT NULL DEFAULT 1.5000,
    step_scale DECIMAL(8, 4) NOT NULL DEFAULT 1.3000,
    volume_scale DECIMAL(8, 4) NOT NULL DEFAULT 1.2000,
    take_profit_pct DECIMAL(8, 4) NOT NULL DEFAULT 1.5000,
    cycle_stop_loss_pct DECIMAL(8, 4) NOT NULL DEFAULT 3.0000,
    max_cycle_allocation DECIMAL(16, 4) NOT NULL DEFAULT 100.0000,
    allocated_margin DECIMAL(16, 4) NOT NULL DEFAULT 0.0000,
    total_quantity DECIMAL(24, 8) NOT NULL DEFAULT 0.00000000,
    weighted_avg_price DECIMAL(24, 8) NOT NULL DEFAULT 0.00000000,
    base_entry_price DECIMAL(24, 8) NULL,
    current_take_profit DECIMAL(24, 8) NULL,
    cycle_stop_loss_price DECIMAL(24, 8) NULL,
    tp_order_id VARCHAR(64) NULL,
    last_fill_price DECIMAL(24, 8) NULL,
    last_step_at BIGINT UNSIGNED NULL,
    last_step_candle_time BIGINT UNSIGNED NULL,
    active_position_id BIGINT UNSIGNED NULL,
    mode ENUM('live', 'paper') NOT NULL DEFAULT 'live',
    context_data JSON NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_mtg_symbol (symbol),
    INDEX idx_mtg_state (state),
    INDEX idx_mtg_pos (active_position_id),
    INDEX idx_mtg_mode (mode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
