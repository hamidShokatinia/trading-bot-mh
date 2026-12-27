-- Cleanup script: Purge all non-active strategies, Voucher mode records, and their historical data
-- Active strategies retained: martingale, ny_session

START TRANSACTION;

-- 1. Delete position updates for positions linked to non-active strategies or voucher book
DELETE pu FROM position_updates pu
INNER JOIN positions p ON p.id = pu.position_id
LEFT JOIN strategies s ON s.id = p.strategy_id
WHERE LOWER(COALESCE(p.experiment_key, '')) LIKE 'voucher%'
   OR s.slug IS NULL
   OR s.slug NOT IN ('martingale', 'ny_session');

-- 2. Delete fills for orders linked to non-active strategies or voucher mode
DELETE f FROM fills f
INNER JOIN orders o ON o.id = f.order_id
LEFT JOIN positions p ON p.id = o.position_id
LEFT JOIN strategies s ON s.id = p.strategy_id
WHERE LOWER(f.mode) = 'voucher'
   OR LOWER(o.mode) = 'voucher'
   OR LOWER(COALESCE(p.experiment_key, '')) LIKE 'voucher%'
   OR (o.strategy IS NOT NULL AND o.strategy <> '' AND LOWER(o.strategy) NOT IN ('martingale', 'martingale dca', 'ny_session', 'ny session'))
   OR (s.slug IS NOT NULL AND s.slug NOT IN ('martingale', 'ny_session'));

-- 3. Delete orders for non-active strategies or voucher mode
DELETE o FROM orders o
LEFT JOIN positions p ON p.id = o.position_id
LEFT JOIN strategies s ON s.id = p.strategy_id
WHERE LOWER(o.mode) = 'voucher'
   OR LOWER(COALESCE(p.experiment_key, '')) LIKE 'voucher%'
   OR (o.strategy IS NOT NULL AND o.strategy <> '' AND LOWER(o.strategy) NOT IN ('martingale', 'martingale dca', 'ny_session', 'ny session'))
   OR (s.slug IS NOT NULL AND s.slug NOT IN ('martingale', 'ny_session'));

-- 4. Delete trades for non-active strategies or voucher mode
DELETE t FROM trades t
LEFT JOIN positions p ON p.id = t.position_id
WHERE LOWER(t.mode) = 'voucher'
   OR LOWER(COALESCE(p.experiment_key, '')) LIKE 'voucher%'
   OR LOWER(t.strategy) NOT IN ('martingale', 'martingale dca', 'ny_session', 'ny session');

-- 5. Delete cursor checks for non-active strategies or voucher book
DELETE cpc FROM cursor_position_checks cpc
LEFT JOIN strategies s ON s.id = cpc.strategy_id
WHERE LOWER(cpc.experiment_key) LIKE 'voucher%'
   OR (cpc.strategy_slug IS NOT NULL AND cpc.strategy_slug <> '' AND LOWER(cpc.strategy_slug) NOT IN ('martingale', 'ny_session'))
   OR (s.slug IS NOT NULL AND s.slug NOT IN ('martingale', 'ny_session'));

-- 6. Delete AI pending entries for non-active strategies or voucher book
DELETE ape FROM ai_pending_entries ape
LEFT JOIN strategies s ON s.id = ape.strategy_id
WHERE LOWER(ape.experiment_key) LIKE 'voucher%'
   OR (ape.strategy_slug IS NOT NULL AND ape.strategy_slug <> '' AND LOWER(ape.strategy_slug) NOT IN ('martingale', 'ny_session'))
   OR (s.slug IS NOT NULL AND s.slug NOT IN ('martingale', 'ny_session'));

-- 7. Delete AI reviews for non-active strategies or voucher book
DELETE ar FROM ai_reviews ar
LEFT JOIN strategies s ON s.id = ar.strategy_id
WHERE LOWER(ar.experiment_key) LIKE 'voucher%'
   OR s.slug IS NULL
   OR s.slug NOT IN ('martingale', 'ny_session');

-- 8. Delete positions for non-active strategies or voucher book
DELETE p FROM positions p
LEFT JOIN strategies s ON s.id = p.strategy_id
WHERE LOWER(COALESCE(p.experiment_key, '')) LIKE 'voucher%'
   OR s.slug IS NULL
   OR s.slug NOT IN ('martingale', 'ny_session');

-- 9. Delete voucher ledger/balance/risk rows
DELETE FROM funding_payments WHERE LOWER(mode) = 'voucher' OR LOWER(COALESCE(strategy, '')) = 'voucher';
DELETE FROM balances WHERE LOWER(mode) = 'voucher';
DELETE FROM equity_snapshots WHERE LOWER(mode) = 'voucher';
DELETE FROM risk_events WHERE LOWER(mode) = 'voucher' OR LOWER(COALESCE(strategy, '')) = 'voucher';

-- 10. Delete non-active strategy configurations
DELETE FROM strategy_configurations
WHERE strategy_slug NOT IN ('martingale', 'ny_session');

-- 11. Delete non-active strategies from the catalog
DELETE FROM strategies
WHERE slug NOT IN ('martingale', 'ny_session');

COMMIT;

-- 12. Drop Gold BTB setup tracking table (retired strategy)
DROP TABLE IF EXISTS btb_setups;
