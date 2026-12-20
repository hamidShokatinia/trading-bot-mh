-- Fix trade #641 (FILUSDT SHORT on 2026-11-02) that falsely recorded profit instead of Toobit's real -12% stop loss
UPDATE positions
SET status = 'SL_HIT',
    result = 'LOSS',
    close_price = 0.8718,
    leveraged_pnl_percent = -12.0,
    pnl_percent = -0.856,
    realized_pnl_usdt = -0.63,
    position_pnl_usdt = -0.63
WHERE id = 641 AND symbol = 'FILUSDT';
