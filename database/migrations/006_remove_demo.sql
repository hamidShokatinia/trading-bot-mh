-- Migration 006: Remove Demo account/mode and all Demo-related rows from database

START TRANSACTION;

DELETE pu FROM position_updates pu
INNER JOIN positions p ON p.id = pu.position_id
WHERE LOWER(COALESCE(p.experiment_key, '')) LIKE 'demo%';

DELETE f FROM fills f
INNER JOIN orders o ON o.id = f.order_id
LEFT JOIN positions p ON p.id = o.position_id
WHERE LOWER(f.mode) = 'demo'
   OR LOWER(o.mode) = 'demo'
   OR LOWER(COALESCE(p.experiment_key, '')) LIKE 'demo%';

DELETE o FROM orders o
LEFT JOIN positions p ON p.id = o.position_id
WHERE LOWER(o.mode) = 'demo'
   OR LOWER(COALESCE(p.experiment_key, '')) LIKE 'demo%';

DELETE t FROM trades t
LEFT JOIN positions p ON p.id = t.position_id
WHERE LOWER(t.mode) = 'demo'
   OR LOWER(COALESCE(p.experiment_key, '')) LIKE 'demo%';

DELETE FROM funding_payments WHERE LOWER(mode) = 'demo';
DELETE FROM balances WHERE LOWER(mode) = 'demo';
DELETE FROM equity_snapshots WHERE LOWER(mode) = 'demo';
DELETE FROM risk_events WHERE LOWER(mode) = 'demo';

DELETE FROM martingale_cycles WHERE LOWER(mode) = 'demo';
DELETE FROM cursor_position_checks WHERE LOWER(book) = 'demo' OR LOWER(experiment_key) LIKE 'demo%';
DELETE FROM ai_pending_entries WHERE LOWER(experiment_key) LIKE 'demo%';
DELETE FROM ai_reviews WHERE LOWER(experiment_key) LIKE 'demo%';

DELETE FROM positions WHERE LOWER(COALESCE(experiment_key, '')) LIKE 'demo%';

ALTER TABLE martingale_cycles
    MODIFY COLUMN mode ENUM('live', 'paper') NOT NULL DEFAULT 'live';

ALTER TABLE cursor_position_checks
    MODIFY COLUMN book ENUM('live', 'paper') NOT NULL;

COMMIT;
