import React from 'react';
import { exportPositionsToCsv } from '../services/csvExport';

const PositionsTableComponent = ({
  positions = [],
  livePrices = {},
  priceDirections = {},
  onClosePositionClick,
  onPanicCloseClick,
  closingPositionId = null
}) => {
  if (!positions || positions.length === 0) {
    return (
      <div className="panel" style={{ textAlign: 'center', padding: '3.5rem 1.5rem' }}>
        <div style={{
          width: '56px',
          height: '56px',
          borderRadius: '50%',
          background: 'rgba(56, 189, 248, 0.08)',
          display: 'grid',
          placeItems: 'center',
          margin: '0 auto 1.25rem',
          border: '1px solid rgba(56, 189, 248, 0.2)'
        }}>
          <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="var(--accent-cyan)" strokeWidth="2">
            <circle cx="12" cy="12" r="10" />
            <path d="m4.93 4.93 4.24 4.24" />
            <path d="m14.83 9.17 4.24-4.24" />
            <path d="m14.83 14.83 4.24 4.24" />
            <path d="m9.17 14.83-4.24 4.24" />
          </svg>
        </div>
        <h3 style={{ fontSize: '1.05rem', fontWeight: 600, marginBottom: '0.4rem' }}>
          No Active Positions
        </h3>
        <p style={{ color: 'var(--text-muted)', fontSize: '0.82rem', maxWidth: '420px', margin: '0 auto' }}>
          All strategy scanners are operational. New orders will execute automatically when technical criteria are fulfilled.
        </p>
      </div>
    );
  }

  return (
    <div className="panel">
      <div className="panel-header" style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
        <div>
          <h2 className="panel-title">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--accent-cyan)" strokeWidth="2.2">
              <path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6" />
            </svg>
            Active Positions ({positions.length})
          </h2>
          <span className="panel-subtitle">Real-time open risk & unrealized PnL</span>
        </div>

        <div style={{ display: 'flex', gap: '0.6rem', alignItems: 'center', flexWrap: 'wrap' }}>
          {positions.length > 0 && (
            <button
              type="button"
              className="btn"
              onClick={() => exportPositionsToCsv(positions, livePrices)}
              style={{
                padding: '0.45rem 0.85rem',
                fontSize: '0.8rem',
                fontWeight: 600,
                background: 'rgba(56, 189, 248, 0.12)',
                borderColor: 'rgba(56, 189, 248, 0.35)',
                color: 'var(--accent-cyan)',
                display: 'inline-flex',
                alignItems: 'center',
                gap: '6px',
                cursor: 'pointer'
              }}
              title="Export active open positions to CSV (includes live mark price, TP/SL & unrealized PnL)"
            >
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2">
                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
                <polyline points="7 10 12 15 17 10" />
                <line x1="12" y1="15" x2="12" y2="3" />
              </svg>
              Export CSV ({positions.length})
            </button>
          )}

          {positions.length > 0 && onPanicCloseClick && (
            <button
              type="button"
              className="btn btn-danger"
              onClick={onPanicCloseClick}
              style={{
                padding: '0.45rem 0.9rem',
                fontSize: '0.8rem',
                fontWeight: 700,
                background: 'linear-gradient(135deg, rgba(239, 68, 68, 0.95) 0%, rgba(185, 28, 28, 1) 100%)',
                border: '1px solid #ef4444',
                boxShadow: '0 0 14px rgba(239, 68, 68, 0.4)',
                display: 'inline-flex',
                alignItems: 'center',
                gap: '6px',
                cursor: 'pointer'
              }}
              title="Emergency liquidate all open positions simultaneously"
            >
              <span>🚨</span> Panic Close All ({positions.length})
            </button>
          )}
        </div>
      </div>

      <div className="table-container">
        <table className="terminal-table">
          <thead>
            <tr>
              <th>Symbol</th>
              <th>Side</th>
              <th>Leverage</th>
              <th>Size</th>
              <th>Entry Price</th>
              <th>Break-Even</th>
              <th>Mark Price</th>
              <th>Stop Loss</th>
              <th>Take Profit</th>
              <th>Unrealized PnL (USDT)</th>
              <th>Strategy</th>
              <th>Opened (IRST)</th>
              <th style={{ textAlign: 'right' }}>Action</th>
            </tr>
          </thead>
          <tbody>
            {positions.map((pos) => {
              const wsMark = parseFloat(livePrices[pos.symbol] || 0);
              const hasWsMark = Number.isFinite(wsMark) && wsMark > 0;
              const liveMark = hasWsMark
                ? wsMark
                : parseFloat(pos.mark_price || pos.current_price || pos.entry_price || 0);
              const direction = priceDirections[pos.symbol];
              const entry = parseFloat(pos.entry_price || 1);
              const lev = parseFloat(pos.leverage || 1);
              const takerRate = 0.0006;

              // Resolve quantity and margin with proper fallback
              const posMargin = parseFloat(pos.position_size || 0);
              let posQty = parseFloat(pos.quantity || pos.size || 0);
              if (posQty <= 0 && posMargin > 0 && entry > 0) {
                posQty = (posMargin * lev) / entry;
              }
              const effectiveMargin = posMargin > 0 ? posMargin : (posQty > 0 ? (posQty * entry / lev) : 100);

              const isLong = pos.side?.toUpperCase() === 'LONG';
              const grossUsd = posQty > 0
                ? (isLong ? (liveMark - entry) : (entry - liveMark)) * posQty
                : ((isLong ? (liveMark - entry) : (entry - liveMark)) / entry) * lev * effectiveMargin;
              const hasExchangeUpnl = Boolean(pos.is_live)
                && pos.exchange_unrealized_pnl !== null
                && pos.exchange_unrealized_pnl !== undefined
                && Number.isFinite(Number(pos.exchange_unrealized_pnl));
              const unrealizedUsd = (!hasWsMark && hasExchangeUpnl)
                ? parseFloat(pos.exchange_unrealized_pnl)
                : grossUsd;
              const openFeeAbs = pos.open_fee !== undefined && pos.open_fee !== null
                ? Math.abs(parseFloat(pos.open_fee))
                : (entry * posQty * takerRate);
              const estCloseFeeAbs = liveMark > 0 && posQty > 0 ? (liveMark * posQty * takerRate) : (entry * posQty * takerRate);
              const fundingFee = parseFloat(pos.funding_fee || 0);
              const totalFeeCostAbs = openFeeAbs + estCloseFeeAbs + Math.abs(fundingFee < 0 ? fundingFee : 0);
              const netUsd = unrealizedUsd - openFeeAbs - estCloseFeeAbs + fundingFee;
              const unrealizedPct = effectiveMargin > 0 ? (unrealizedUsd / effectiveMargin) * 100 : 0;

              let breakEvenPrice = parseFloat(pos.break_even_price || 0);
              if (!(breakEvenPrice > 0) && entry > 0) {
                if (posQty > 0) {
                  breakEvenPrice = isLong
                    ? ((entry * posQty) + openFeeAbs + Math.abs(fundingFee)) / (posQty * (1 - takerRate))
                    : Math.max(0, ((entry * posQty) - openFeeAbs - Math.abs(fundingFee)) / (posQty * (1 + takerRate)));
                } else {
                  breakEvenPrice = isLong
                    ? (entry * (1 + takerRate)) / (1 - takerRate)
                    : (entry * (1 - takerRate)) / (1 + takerRate);
                }
              }

              const isProfit = unrealizedUsd >= 0;

              const rawMode = String(pos.mode || '').toLowerCase();
              const posMode = (rawMode === 'live' || pos.is_live) ? 'live' : 'paper';

              return (
                <tr key={pos.id}>
                  <td>
                    <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', fontWeight: 'bold' }}>
                      <span style={{ color: 'var(--text-strong)' }}>{pos.symbol}</span>
                      <span style={{
                        fontSize: '0.65rem',
                        padding: '0.1rem 0.35rem',
                        borderRadius: '3px',
                        background: posMode === 'live' ? 'rgba(16, 185, 129, 0.15)' : 'rgba(255,255,255,0.06)',
                        color: posMode === 'live' ? 'var(--bull-green)' : 'var(--text-muted)',
                        border: posMode === 'live' ? '1px solid rgba(16, 185, 129, 0.3)' : 'none',
                        fontWeight: 700
                      }}>
                        {posMode.toUpperCase()}
                      </span>
                    </div>
                  </td>
                  <td>
                    <span className={isLong ? 'side-long' : 'side-short'}>
                      {pos.side}
                    </span>
                  </td>
                  <td>{pos.leverage}x</td>
                  <td>
                    <div style={{ display: 'flex', flexDirection: 'column', gap: '0.15rem' }}>
                      <span style={{ fontWeight: 600, color: 'var(--text-strong)', fontFamily: 'var(--font-mono)' }}>
                        {posQty > 0 ? (posQty >= 1 ? posQty.toFixed(2) : posQty.toFixed(4)) : (posMargin > 0 ? `$${posMargin.toFixed(0)}` : '-')}
                        {posQty > 0 && (
                          <span style={{ fontSize: '0.72rem', color: 'var(--text-dim)', marginLeft: '0.25rem' }}>
                            {String(pos.symbol || '').replace(/USDT$/, '')}
                          </span>
                        )}
                      </span>
                      {posMargin > 0 && (
                        <span style={{ fontSize: '0.7rem', color: 'var(--text-muted)' }}>
                          ${posMargin.toFixed(2)} margin
                        </span>
                      )}
                    </div>
                  </td>
                  <td>${parseFloat(pos.entry_price).toLocaleString()}</td>
                  <td style={{ fontFamily: 'var(--font-mono)', color: 'var(--accent-cyan)', fontSize: '0.82rem' }} title="Fee-adjusted break-even exit price">
                    ${breakEvenPrice > 0 ? breakEvenPrice.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 6 }) : '—'}
                  </td>
                  <td>
                    <span
                      className={direction === 'up' ? 'tick-up' : direction === 'down' ? 'tick-down' : ''}
                      style={{ padding: '0.15rem 0.35rem', borderRadius: '4px', fontWeight: 'bold' }}
                    >
                      ${liveMark.toLocaleString()}
                    </span>
                  </td>
                  <td style={{ color: 'var(--bear-red)' }}>
                    {pos.stop_loss ? `$${parseFloat(pos.stop_loss).toLocaleString()}` : '-'}
                  </td>
                  <td style={{ color: 'var(--bull-green)' }}>
                    {pos.take_profit ? `$${parseFloat(pos.take_profit).toLocaleString()}` : '-'}
                  </td>
                  <td>
                    <div style={{ display: 'flex', flexDirection: 'column', gap: '2px' }}>
                      <div style={{ color: isProfit ? 'var(--bull-green)' : 'var(--bear-red)', fontWeight: 'bold' }}>
                        {isProfit ? '+' : '-'}${Math.abs(unrealizedUsd).toFixed(2)}
                        <span style={{ fontSize: '0.72rem', marginLeft: '0.4rem', opacity: 0.85 }}>
                          ({unrealizedPct >= 0 ? '+' : ''}{unrealizedPct.toFixed(2)}%)
                        </span>
                      </div>
                      <span style={{ fontSize: '0.68rem', color: 'var(--text-dim)', fontFamily: 'var(--font-mono)' }}>
                        Net: {netUsd >= 0 ? '+' : '-'}${Math.abs(netUsd).toFixed(2)} · Fees: -${totalFeeCostAbs.toFixed(3)}
                      </span>
                    </div>
                  </td>
                  <td>
                    <span
                      style={{
                        color: 'var(--text-muted)',
                        fontSize: '0.74rem',
                        fontFamily: 'var(--font-mono)',
                        background: 'rgba(255, 255, 255, 0.04)',
                        padding: '0.2rem 0.5rem',
                        borderRadius: '4px',
                        border: '1px solid rgba(255, 255, 255, 0.08)',
                        whiteSpace: 'nowrap'
                      }}
                    >
                      {(() => {
                        const s = String(pos.strategy_slug || pos.strategy || 'Martingale DCA');
                        const map = {
                          martingale: 'Martingale DCA',
                          ny_session: 'NY Session',
                        };
                        return map[s.toLowerCase()] || s;
                      })()}
                    </span>
                  </td>
                  <td>
                    <span
                      style={{
                        fontSize: '0.74rem',
                        color: 'var(--text-dim)',
                        fontFamily: 'var(--font-mono)',
                        whiteSpace: 'nowrap'
                      }}
                      title="Opened Time in IRST (+03:30)"
                    >
                      {pos.opened_at ? (pos.opened_at.includes(' ') ? pos.opened_at.split(' ')[1] : pos.opened_at) : '—'}
                    </span>
                  </td>
                  <td style={{ textAlign: 'right' }}>
                    <button
                      type="button"
                      className="btn btn-danger"
                      style={{ padding: '0.25rem 0.65rem', fontSize: '0.74rem' }}
                      disabled={closingPositionId === pos.id}
                      title={`Close active position #${pos.id} (${pos.symbol})`}
                      onClick={() => onClosePositionClick(pos)}
                    >
                      {closingPositionId === pos.id ? 'Closing...' : 'Close'}
                    </button>
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
    </div>
  );
};

export const PositionsTable = React.memo(PositionsTableComponent);

