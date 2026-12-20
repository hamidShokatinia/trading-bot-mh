-- ============================================================
-- Migration 001: BTB Setups Table
-- Purpose: Persist BTB setup lifecycle state for XAUUSD strategy
-- Run: One-time, additive (no existing data affected)
-- ============================================================

SET NAMES utf8mb4;

-- ── BTB Setup lifecycle tracking ──────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS btb_setups (
    id                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    -- Identity
    symbol                  VARCHAR(32)  NOT NULL DEFAULT 'XAUUSDT',
    timeframe               VARCHAR(8)   NOT NULL,
    direction               ENUM('LONG','SHORT') NOT NULL,

    -- Lifecycle state (10 states from BtbSetupStateMachine)
    status                  ENUM(
                                'DETECTED',
                                'QUALIFIED',
                                'WAITING_FOR_RETEST',
                                'RETEST_IN_PROGRESS',
                                'WAITING_FOR_CONFIRMATION',
                                'READY_FOR_EXECUTION',
                                'EXECUTING',
                                'ACTIVE',
                                'COMPLETED',
                                'INVALIDATED',
                                'EXPIRED'
                            ) NOT NULL DEFAULT 'DETECTED',

    -- Breakout candle
    breakout_candle_time    BIGINT UNSIGNED NOT NULL COMMENT 'Open time of breakout candle (unix ms)',
    breakout_high           DECIMAL(24,12) NOT NULL,
    breakout_low            DECIMAL(24,12) NOT NULL,
    breakout_close          DECIMAL(24,12) NOT NULL,

    -- Swing level that was broken
    swing_price             DECIMAL(24,12) NULL,
    swing_time              BIGINT UNSIGNED NULL,

    -- FVG data (3-candle Fair Value Gap)
    fvg_top                 DECIMAL(24,12) NULL COMMENT 'Top of FVG zone',
    fvg_bottom              DECIMAL(24,12) NULL COMMENT 'Bottom of FVG zone',
    fvg_direction           ENUM('BULLISH','BEARISH') NULL,
    fvg_gap_size            DECIMAL(24,12) NULL,
    fvg_filled              TINYINT(1) NOT NULL DEFAULT 0,
    fvg_data_json           JSON NULL COMMENT 'Full FVG candle data',

    -- Final Close validation
    final_close_valid       TINYINT(1) NOT NULL DEFAULT 0,
    final_close_pct         DECIMAL(8,6) NULL COMMENT 'Close position as % of range',
    final_close_score       TINYINT UNSIGNED NULL,

    -- Follow Through validation
    follow_through_valid    TINYINT(1) NOT NULL DEFAULT 0,
    follow_through_quality  TINYINT UNSIGNED NULL COMMENT '0=NONE 1=WEAK 2=STANDARD 3=STRONG 4=CONFIRMED',
    follow_through_data_json JSON NULL,

    -- BTB Reaction Zone
    zone_high               DECIMAL(24,12) NULL,
    zone_low                DECIMAL(24,12) NULL,

    -- Retracement structure
    retracement_type        ENUM('ONE_LEG_TO_LEG','ONE_TWO_TRADE','THREE_PUSH','CHOPPY','NONE') NULL,
    retracement_pivot_count TINYINT UNSIGNED NULL,
    retracement_data_json   JSON NULL,

    -- Entry levels (populated on READY_FOR_EXECUTION)
    entry_price             DECIMAL(24,12) NULL,
    stop_loss               DECIMAL(24,12) NULL,
    take_profit             DECIMAL(24,12) NULL,
    risk_reward             DECIMAL(8,4)   NULL,

    -- Setup quality and confidence
    setup_quality           TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0-100',
    confidence              TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0-100',

    -- Linked position (once executed)
    position_id             BIGINT UNSIGNED NULL,

    -- Timing
    invalidated_at          DATETIME NULL,
    invalidation_reason     VARCHAR(255) NULL,
    expires_at              DATETIME NULL,
    executed_at             DATETIME NULL,
    completed_at            DATETIME NULL,

    created_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    -- Prevent duplicate setups for same breakout candle on same TF/direction
    UNIQUE KEY uq_btb_setups_breakout (symbol, timeframe, direction, breakout_candle_time),

    -- Operational indexes
    KEY idx_btb_status       (status, expires_at),
    KEY idx_btb_symbol_tf    (symbol, timeframe, status),
    KEY idx_btb_created      (created_at),
    KEY idx_btb_position     (position_id),

    CONSTRAINT fk_btb_setups_position
        FOREIGN KEY (position_id) REFERENCES positions (id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='BTB (Breakout-Test-Breakout) XAUUSD setup lifecycle tracking';

-- ── Index for state machine queries ──────────────────────────────────────────
CREATE INDEX IF NOT EXISTS idx_btb_active_setups
    ON btb_setups (symbol, status, direction)
    COMMENT 'Fast lookup of active setups for entry monitoring';
