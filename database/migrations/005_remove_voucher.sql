-- Migration 005: Remove Voucher mode and all Voucher-related rows from database

START TRANSACTION;

DELETE pu FROM position_updates pu
INNER JOIN positions p ON p.id = pu.position_id
WHERE LOWER(COALESCE(p.experiment_key, '')) LIKE 'voucher%';

DELETE f FROM fills f
INNER JOIN orders o ON o.id = f.order_id
LEFT JOIN positions p ON p.id = o.position_id
WHERE LOWER(f.mode) = 'voucher'
   OR LOWER(o.mode) = 'voucher'
   OR LOWER(COALESCE(o.strategy, '')) = 'voucher'
   OR LOWER(COALESCE(p.experiment_key, '')) LIKE 'voucher%';

DELETE o FROM orders o
LEFT JOIN positions p ON p.id = o.position_id
WHERE LOWER(o.mode) = 'voucher'
   OR LOWER(COALESCE(o.strategy, '')) = 'voucher'
   OR LOWER(COALESCE(p.experiment_key, '')) LIKE 'voucher%';

DELETE t FROM trades t
LEFT JOIN positions p ON p.id = t.position_id
WHERE LOWER(t.mode) = 'voucher'
   OR LOWER(t.strategy) = 'voucher'
   OR LOWER(COALESCE(p.experiment_key, '')) LIKE 'voucher%';

DELETE FROM funding_payments
WHERE LOWER(mode) = 'voucher'
   OR LOWER(COALESCE(strategy, '')) = 'voucher';

DELETE FROM balances WHERE LOWER(mode) = 'voucher';
DELETE FROM equity_snapshots WHERE LOWER(mode) = 'voucher';
DELETE FROM risk_events WHERE LOWER(mode) = 'voucher' OR LOWER(COALESCE(strategy, '')) = 'voucher';

DELETE FROM cursor_position_checks
WHERE LOWER(experiment_key) LIKE 'voucher%'
   OR LOWER(COALESCE(strategy_slug, '')) = 'voucher';

DELETE FROM ai_pending_entries
WHERE LOWER(experiment_key) LIKE 'voucher%'
   OR LOWER(COALESCE(strategy_slug, '')) = 'voucher';

DELETE FROM ai_reviews
WHERE LOWER(experiment_key) LIKE 'voucher%';

DELETE p FROM positions p
LEFT JOIN strategies s ON s.id = p.strategy_id
WHERE LOWER(COALESCE(p.experiment_key, '')) LIKE 'voucher%'
   OR LOWER(COALESCE(s.slug, '')) = 'voucher';

DELETE FROM strategy_configurations WHERE LOWER(strategy_slug) = 'voucher';
DELETE FROM strategies WHERE LOWER(slug) = 'voucher';

COMMIT;
