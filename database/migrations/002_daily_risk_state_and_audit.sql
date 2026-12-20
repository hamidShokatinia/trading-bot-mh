-- ============================================================
-- Migration 002: Daily Risk State Table
-- Purpose: Persist daily profit/loss state across restarts
-- Critical: This state must NEVER be reset on app restart.
-- Only reset on configured trading-day boundary.
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS daily_risk_state (
    id                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    -- Which trading book
    mode                    ENUM('live','paper','backtest') NOT NULL DEFAULT 'paper',

    -- The calendar trading date this row covers
    trading_date            DATE NOT NULL COMMENT 'e.g. 2026-11-15',

    -- Starting equity at day open (snapshot taken at reset boundary)
    starting_equity         DECIMAL(24,12) NOT NULL,

    -- Accumulated PnL (updated atomically after each trade close / position update)
    realized_pnl            DECIMAL(24,12) NOT NULL DEFAULT 0,
    realized_pnl_trades     INT UNSIGNED   NOT NULL DEFAULT 0 COMMENT 'Count of closed trades',

    -- Last recorded unrealized PnL snapshot (from position monitor)
    last_unrealized_pnl     DECIMAL(24,12) NOT NULL DEFAULT 0,
    last_unrealized_at      DATETIME NULL,

    -- Profit cap status
    profit_cap_pct          DECIMAL(8,4)   NOT NULL COMMENT 'Configured cap % (≤ 10%)',
    profit_cap_hit          TINYINT(1)     NOT NULL DEFAULT 0,
    profit_cap_hit_at       DATETIME NULL,
    profit_cap_hit_equity   DECIMAL(24,12) NULL,

    -- Loss limit status
    loss_limit_pct          DECIMAL(8,4)   NOT NULL DEFAULT 0 COMMENT 'Configured loss limit %',
    loss_limit_hit          TINYINT(1)     NOT NULL DEFAULT 0,
    loss_limit_hit_at       DATETIME NULL,
    loss_limit_hit_equity   DECIMAL(24,12) NULL,

    -- Emergency lockout (manual or automated)
    locked_out              TINYINT(1)     NOT NULL DEFAULT 0,
    locked_out_at           DATETIME NULL,
    locked_out_reason       VARCHAR(255)   NULL,

    -- Day boundary configuration (snapshot)
    day_reset_time          VARCHAR(5)     NOT NULL DEFAULT '00:00' COMMENT 'HH:MM UTC',

    created_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_daily_risk_mode_date (mode, trading_date),
    KEY idx_daily_risk_mode (mode, trading_date)

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Daily profit/loss risk state — persisted across restarts, reset only on day boundary';


-- ============================================================
-- Migration 003: Audit Log Table
-- Purpose: Immutable record of all sensitive system actions
-- ============================================================

CREATE TABLE IF NOT EXISTS audit_log (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    -- Who and what
    actor           VARCHAR(64)  NOT NULL DEFAULT 'system' COMMENT 'User, cron, API key alias',
    action          VARCHAR(100) NOT NULL COMMENT 'e.g. LIVE_TRADING_ENABLED, RISK_CONFIG_CHANGED',
    target_type     VARCHAR(64)  NULL COMMENT 'Entity type, e.g. position, order, config',
    target_id       VARCHAR(64)  NULL COMMENT 'Entity ID',

    -- State changes
    before_json     JSON NULL COMMENT 'State before change',
    after_json      JSON NULL COMMENT 'State after change',

    -- Request context
    ip_address      VARCHAR(45) NULL COMMENT 'IPv4 or IPv6',
    user_agent      VARCHAR(255) NULL,
    request_id      VARCHAR(64) NULL,

    -- Severity
    severity        ENUM('INFO','WARNING','CRITICAL') NOT NULL DEFAULT 'INFO',

    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    KEY idx_audit_created  (created_at),
    KEY idx_audit_action   (action),
    KEY idx_audit_actor    (actor),
    KEY idx_audit_target   (target_type, target_id)

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Immutable audit trail for all sensitive system actions';
