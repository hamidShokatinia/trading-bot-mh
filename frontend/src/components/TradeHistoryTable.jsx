import React, { useState, useMemo } from 'react';
import { exportTradesToCsv, calculateDuration, calculateRiskReward, getOutcome } from '../services/csvExport';

const TradeHistoryTableComponent = ({ trades = [] }) => {
  const [modeFilter, setModeFilter] = useState('ALL');
  const [strategyFilter, setStrategyFilter] = useState('ALL');
  const [outcomeFilter, setOutcomeFilter] = useState('ALL');
  const [searchQuery, setSearchQuery] = useState('');
  const [expandedTradeId, setExpandedTradeId] = useState(null);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(50);

  const getTradeMode = (t) => {
    const rawMode = String(t.mode || '').toLowerCase().trim();
    if (rawMode === 'live' || t.is_live) return 'live';
    return 'paper';
  };

  // Extract unique strategies
  const uniqueStrategies = useMemo(() => {
    const set = new Set();
    trades.forEach((t) => {
      if (t.strategy) set.add(t.strategy);
    });
    return Array.from(set);
  }, [trades]);

  // Helper extractors supporting both canonical and API alias keys
  const getExitPrice = (t) => {
    const val = t.exit_price ?? t.close_price ?? t.current_price ?? 0;
    return parseFloat(val || 0);
  };

  const getPnl = (t) => {
    const val = t.net_pnl_usdt ?? t.pnl ?? t.realized_pnl_usdt ?? t.position_pnl_usdt ?? 0;
    return parseFloat(val || 0);
  };

  const getPnlPercent = (t) => {
    const val = t.pnl_percent ?? t.leveraged_pnl_percent ?? 0;
    return parseFloat(val || 0);
  };

  const getCloseReason = (t) => {
    return t.close_reason || t.result || t.status || 'MANUAL';
  };

  // Filtered trades
  const filteredTrades = useMemo(() => {
    return trades.filter((t) => {
      if (modeFilter !== 'ALL' && getTradeMode(t) !== modeFilter) {
        return false;
      }
      if (strategyFilter !== 'ALL' && t.strategy !== strategyFilter) {
        return false;
      }
      const pnl = getPnl(t);
      if (outcomeFilter === 'WIN' && pnl <= 0) return false;
      if (outcomeFilter === 'LOSS' && pnl >= 0) return false;
      if (outcomeFilter === 'BREAKEVEN' && Math.abs(pnl) > 0.5) return false;

      if (searchQuery.trim()) {
        const query = searchQuery.toLowerCase();
        const matchSymbol = t.symbol?.toLowerCase().includes(query);
        const matchStrategy = t.strategy?.toLowerCase().includes(query);
        const matchReason = getCloseReason(t)?.toLowerCase().includes(query);
        if (!matchSymbol && !matchStrategy && !matchReason) return false;
      }

      return true;
    });
  }, [trades, modeFilter, strategyFilter, outcomeFilter, searchQuery]);

  const totalPages = useMemo(() => {
    if (perPage <= 0) return 1;
    return Math.max(1, Math.ceil(filteredTrades.length / perPage));
  }, [filteredTrades.length, perPage]);

  const safePage = Math.min(page, totalPages);
  const visibleTrades = useMemo(() => {
    if (perPage <= 0) return filteredTrades;
    const start = (safePage - 1) * perPage;
    return filteredTrades.slice(start, start + perPage);
  }, [filteredTrades, safePage, perPage]);

  // Client-side RFC 4180 / Excel UTF-8 CSV Export
  const handleExportCSV = () => {
    exportTradesToCsv(filteredTrades, 'trade_positions_history');
  };

  // Server-side Direct CSV Download
  const handleServerExport = () => {
    const token = localStorage.getItem('dashboard_token') || '';
    const params = new URLSearchParams({
      endpoint: 'export_trades_csv',
      mode: modeFilter !== 'ALL' ? modeFilter : 'all',
      strategy: strategyFilter !== 'ALL' ? strategyFilter : 'all'
    });
    if (token) params.set('token', token);
    window.open(`../api.php?${params.toString()}`, '_blank');
  };

  return (
    <div className="panel">
      <div className="panel-header" style={{ flexWrap: 'wrap', gap: '0.8rem' }}>
        <div>
          <h2 className="panel-title">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--accent-cyan)" strokeWidth="2.2">
              <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
              <polyline points="14 2 14 8 20 8" />
              <line x1="16" y1="13" x2="8" y2="13" />
              <line x1="16" y1="17" x2="8" y2="17" />
              <polyline points="10 9 9 9 8 9" />
            </svg>
            Trade Ledger & Positions History ({filteredTrades.length})
          </h2>
          <span className="panel-subtitle">
            Comprehensive audit trail with entry/exit, win/loss, TP/SL & timing metrics
          </span>
        </div>

        <div style={{ display: 'flex', gap: '0.6rem', flexWrap: 'wrap', alignItems: 'center' }}>
          {/* Search */}
          <input
            type="text"
            className="input-field"
            placeholder="Search symbol / strategy..."
            value={searchQuery}
            onChange={(e) => { setSearchQuery(e.target.value); setPage(1); }}
            style={{ width: '170px', padding: '0.35rem 0.65rem', fontSize: '0.78rem' }}
          />

          {/* Book / Mode filter */}
          <select
            className="select-box"
            value={modeFilter}
            onChange={(e) => { setModeFilter(e.target.value); setPage(1); }}
            style={{ fontSize: '0.78rem', padding: '0.35rem 0.5rem' }}
            title="Filter trade history by trading mode (Live / Paper)"
          >
            <option value="ALL">Mode: ALL</option>
            <option value="live">LIVE ONLY</option>
            <option value="paper">PAPER ONLY</option>
          </select>

          {/* Strategy filter */}
          <select
            className="select-box"
            value={strategyFilter}
            onChange={(e) => { setStrategyFilter(e.target.value); setPage(1); }}
            style={{ fontSize: '0.78rem', padding: '0.35rem 0.5rem' }}
          >
            <option value="ALL">Strategy: ALL</option>
            {uniqueStrategies.map((s) => (
              <option key={s} value={s}>{s}</option>
            ))}
          </select>

          {/* Outcome filter */}
          <select
            className="select-box"
            value={outcomeFilter}
            onChange={(e) => { setOutcomeFilter(e.target.value); setPage(1); }}
            style={{ fontSize: '0.78rem', padding: '0.35rem 0.5rem' }}
          >
            <option value="ALL">Outcome: ALL</option>
            <option value="WIN">WIN ONLY</option>
            <option value="LOSS">LOSS ONLY</option>
            <option value="BREAKEVEN">BREAKEVEN</option>
          </select>

          {/* Client-side Full CSV Download */}
          <button
            className="btn btn-primary"
            onClick={handleExportCSV}
            style={{
              padding: '0.35rem 0.75rem',
              fontSize: '0.78rem',
              fontWeight: 600,
              display: 'inline-flex',
              alignItems: 'center',
              gap: '6px'
            }}
            title="Download complete positions history as CSV (includes Assets, TP, SL, Win/Loss, Timing & Duration)"
          >
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2">
              <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
              <polyline points="7 10 12 15 17 10" />
              <line x1="12" y1="15" x2="12" y2="3" />
            </svg>
            Export CSV ({filteredTrades.length})
          </button>

          {/* Server-side Full DB Download */}
          <button
            className="btn"
            onClick={handleServerExport}
            style={{
              padding: '0.35rem 0.65rem',
              fontSize: '0.78rem',
              background: 'rgba(255, 255, 255, 0.05)',
              borderColor: 'rgba(255, 255, 255, 0.15)',
              color: 'var(--text-muted)'
            }}
            title="Download full database history directly from server stream"
          >
            ⚡ Server DB CSV
          </button>
        </div>
      </div>

      <div className="table-container">
        <table className="terminal-table">
          <thead>
            <tr>
              <th>ID</th>
              <th>Symbol</th>
              <th>Side</th>
              <th>Leverage</th>
              <th>Entry Price</th>
              <th>Break-Even</th>
              <th>Exit Price</th>
              <th>SL / TP</th>
              <th>Net PnL / Fees</th>
              <th>Strategy</th>
              <th>Exit Reason</th>
              <th>Duration</th>
              <th>Closed (IRST)</th>
              <th style={{ textAlign: 'center' }}>Details</th>
            </tr>
          </thead>
          <tbody>
              {visibleTrades.length === 0 ? (
              <tr>
                <td colSpan={14} style={{ textAlign: 'center', padding: '2.5rem', color: 'var(--text-dim)' }}>
                  No historical trade records match your filter criteria.
                </td>
              </tr>
            ) : (
              visibleTrades.map((t) => {
                const pnl = getPnl(t);
                const pnlPct = getPnlPercent(t);
                const entryPrice = parseFloat(t.entry_price || 0);
                const exitPrice = getExitPrice(t);
                const closeReason = getCloseReason(t);
                const outcome = getOutcome(pnl, t.result || closeReason);
                const isProfit = pnl >= 0;
                const isLong = String(t.side || 'LONG').toUpperCase() === 'LONG';
                const isTp = closeReason === 'TAKE_PROFIT' || closeReason === 'TP_HIT' || outcome === 'WIN';
                const isSl = closeReason === 'STOP_LOSS' || closeReason === 'SL_HIT' || outcome === 'LOSS';

                const openedAt = t.opened_at || t.created_at || '';
                const closedAt = t.closed_at || '';
                const durationInfo = calculateDuration(openedAt, closedAt);
                const stopLoss = t.stop_loss ? parseFloat(t.stop_loss) : null;
                const takeProfit = t.take_profit ? parseFloat(t.take_profit) : null;
                const rrRatio = calculateRiskReward(entryPrice, stopLoss, takeProfit, t.side);

                const isExpanded = expandedTradeId === t.id;

                return (
                  <React.Fragment key={t.id}>
                    <tr
                      onClick={() => setExpandedTradeId(isExpanded ? null : t.id)}
                      style={{
                        cursor: 'pointer',
                        background: isExpanded ? 'rgba(56, 189, 248, 0.05)' : undefined
                      }}
                      title="Click to view full position telemetry"
                    >
                      <td style={{ color: 'var(--text-dim)', fontFamily: 'var(--font-mono)' }}>#{t.id}</td>
                      <td style={{ fontWeight: 'bold', color: 'var(--text-strong)' }}>
                        <div style={{ display: 'flex', alignItems: 'center', gap: '0.45rem' }}>
                          <span>{t.symbol}</span>
                          <span style={{
                            fontSize: '0.62rem',
                            padding: '0.08rem 0.32rem',
                            borderRadius: '3px',
                            background: (t.mode?.toLowerCase() === 'live' || t.is_live)
                              ? 'rgba(16, 185, 129, 0.15)'
                              : 'rgba(56, 189, 248, 0.12)',
                            color: (t.mode?.toLowerCase() === 'live' || t.is_live)
                              ? 'var(--bull-green)'
                              : 'var(--accent-cyan)',
                            border: (t.mode?.toLowerCase() === 'live' || t.is_live)
                              ? '1px solid rgba(16, 185, 129, 0.3)'
                              : '1px solid rgba(56, 189, 248, 0.25)',
                            fontWeight: 700
                          }}>
                            {(t.mode?.toLowerCase() === 'live' || t.is_live) ? 'LIVE' : 'PAPER'}
                          </span>
                        </div>
                      </td>
                      <td>
                        <span className={isLong ? 'side-long' : 'side-short'}>
                          {t.side}
                        </span>
                      </td>
                      <td>{t.leverage}x</td>
                      <td>${entryPrice > 0 ? entryPrice.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 4 }) : '—'}</td>
                      <td style={{ fontFamily: 'var(--font-mono)', color: 'var(--accent-cyan)', fontSize: '0.8rem' }}>
                        {parseFloat(t.break_even_price || 0) > 0
                          ? `$${parseFloat(t.break_even_price).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 6 })}`
                          : '—'}
                      </td>
                      <td>${exitPrice > 0 ? exitPrice.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 4 }) : '—'}</td>

                      {/* SL / TP Column */}
                      <td>
                        <div style={{ fontSize: '0.74rem', display: 'flex', flexDirection: 'column', gap: '2px' }}>
                          <span style={{ color: stopLoss ? 'var(--bear-red)' : 'var(--text-dim)' }}>
                            SL: {stopLoss ? `$${stopLoss.toLocaleString()}` : '—'}
                          </span>
                          <span style={{ color: takeProfit ? 'var(--bull-green)' : 'var(--text-dim)' }}>
                            TP: {takeProfit ? `$${takeProfit.toLocaleString()}` : '—'}
                          </span>
                        </div>
                      </td>

                      {/* Net Realized PnL / Fees Column */}
                      <td>
                        <div style={{ display: 'flex', flexDirection: 'column', gap: '2px' }}>
                          <div style={{ color: isProfit ? 'var(--bull-green)' : 'var(--bear-red)', fontWeight: 'bold' }}>
                            {isProfit ? '+' : ''}${pnl.toFixed(2)}
                            <span style={{ fontSize: '0.72rem', marginLeft: '0.35rem', opacity: 0.85 }}>
                              ({isProfit ? '+' : ''}{pnlPct.toFixed(2)}%)
                            </span>
                          </div>
                          <span style={{ fontSize: '0.68rem', color: 'var(--text-dim)', fontFamily: 'var(--font-mono)' }}>
                            Fees: ${Math.abs(
                              t.total_fees !== undefined && t.total_fees !== null
                                ? (parseFloat(t.total_fees) || 0)
                                : ((parseFloat(t.open_fee || 0) || 0) + (parseFloat(t.close_fee || 0) || 0) + (parseFloat(t.funding_fee || 0) || 0))
                            ).toFixed(3)}
                          </span>
                        </div>
                      </td>

                      {/* Strategy */}
                      <td>
                        <span
                          style={{
                            color: 'var(--text-muted)',
                            fontSize: '0.74rem',
                            fontFamily: 'var(--font-mono)',
                            background: 'rgba(255, 255, 255, 0.04)',
                            padding: '0.15rem 0.45rem',
                            borderRadius: '4px',
                            border: '1px solid rgba(255, 255, 255, 0.08)',
                            whiteSpace: 'nowrap'
                          }}
                        >
                          {(() => {
                            const s = String(t.strategy_slug || t.strategy || 'Martingale DCA');
                            const map = {
                              martingale: 'Martingale DCA',
                              ny_session: 'NY Session',
                            };
                            return map[s.toLowerCase()] || s;
                          })()}
                        </span>
                      </td>

                      {/* Exit Reason */}
                      <td>
                        <span
                          style={{
                            fontSize: '0.7rem',
                            padding: '0.15rem 0.4rem',
                            borderRadius: '3px',
                            background: isTp
                              ? 'rgba(16, 185, 129, 0.12)'
                              : isSl
                              ? 'rgba(244, 63, 94, 0.12)'
                              : 'rgba(255, 255, 255, 0.05)',
                            color: isTp
                              ? 'var(--bull-green)'
                              : isSl
                              ? 'var(--bear-red)'
                              : '#94a3b8'
                          }}
                        >
                          {closeReason}
                        </span>
                      </td>

                      {/* Duration */}
                      <td>
                        <span style={{ fontSize: '0.75rem', color: 'var(--text-muted)', fontFamily: 'var(--font-mono)' }}>
                          ⏱️ {durationInfo.text}
                        </span>
                      </td>

                      {/* Timestamp */}
                      <td style={{ color: 'var(--text-dim)', fontSize: '0.74rem' }}>
                        {closedAt || '—'}
                      </td>

                      {/* Details toggle */}
                      <td style={{ textAlign: 'center', fontSize: '0.72rem', color: 'var(--accent-cyan)' }}>
                        {isExpanded ? '▲ Less' : '▼ More'}
                      </td>
                    </tr>

                    {/* Expandable Trade Telemetry Card */}
                    {isExpanded && (
                      <tr style={{ background: 'rgba(15, 23, 42, 0.65)' }}>
                        <td colSpan={14} style={{ padding: '0.85rem 1.25rem' }}>
                          <div style={{
                            display: 'grid',
                            gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))',
                            gap: '0.75rem',
                            background: 'var(--bg-elevated)',
                            padding: '0.85rem 1rem',
                            borderRadius: '6px',
                            border: '1px solid var(--border-subtle)',
                            fontSize: '0.78rem'
                          }}>
                            <div>
                              <div style={{ color: 'var(--text-dim)', fontSize: '0.7rem' }}>OPENED TIME (IRST)</div>
                              <div style={{ fontWeight: 600, color: 'var(--text-strong)' }}>{openedAt || '—'}</div>
                            </div>

                            <div>
                              <div style={{ color: 'var(--text-dim)', fontSize: '0.7rem' }}>CLOSED TIME (IRST)</div>
                              <div style={{ fontWeight: 600, color: 'var(--text-strong)' }}>{closedAt || '—'}</div>
                            </div>

                            <div>
                              <div style={{ color: 'var(--text-dim)', fontSize: '0.7rem' }}>HOLDING TIME</div>
                              <div style={{ fontWeight: 600, color: '#38bdf8' }}>{durationInfo.text}</div>
                            </div>

                            <div>
                              <div style={{ color: 'var(--text-dim)', fontSize: '0.7rem' }}>BREAK-EVEN PRICE</div>
                              <div style={{ fontWeight: 600, color: 'var(--accent-cyan)', fontFamily: 'var(--font-mono)' }}>
                                {parseFloat(t.break_even_price || 0) > 0 ? `$${parseFloat(t.break_even_price).toFixed(6)}` : '—'}
                              </div>
                            </div>

                            <div>
                              <div style={{ color: 'var(--text-dim)', fontSize: '0.7rem' }}>GROSS / NET PNL</div>
                              <div style={{ fontWeight: 600, fontFamily: 'var(--font-mono)' }}>
                                ${parseFloat(t.gross_pnl_usdt ?? pnl).toFixed(4)} / <span style={{ color: isProfit ? 'var(--bull-green)' : 'var(--bear-red)' }}>${pnl.toFixed(4)}</span>
                              </div>
                            </div>

                            <div>
                              <div style={{ color: 'var(--text-dim)', fontSize: '0.7rem' }}>FEES (OPEN / CLOSE / FUND)</div>
                              <div style={{ fontWeight: 600, fontFamily: 'var(--font-mono)', fontSize: '0.72rem' }}>
                                ${parseFloat(t.open_fee || 0).toFixed(4)} / ${parseFloat(t.close_fee || 0).toFixed(4)} / ${parseFloat(t.funding_fee || 0).toFixed(4)}
                              </div>
                            </div>

                            <div>
                              <div style={{ color: 'var(--text-dim)', fontSize: '0.7rem' }}>POSITION MARGIN</div>
                              <div style={{ fontWeight: 600 }}>${parseFloat(t.position_size || 100).toFixed(2)} USDT</div>
                            </div>

                            <div>
                              <div style={{ color: 'var(--text-dim)', fontSize: '0.7rem' }}>COIN QUANTITY</div>
                              <div style={{ fontWeight: 600 }}>{parseFloat(t.quantity || t.size || 0)} {t.symbol?.replace('USDT', '')}</div>
                            </div>

                            <div>
                              <div style={{ color: 'var(--text-dim)', fontSize: '0.7rem' }}>RISK : REWARD</div>
                              <div style={{ fontWeight: 600, color: '#f59e0b' }}>{rrRatio}</div>
                            </div>

                            <div>
                              <div style={{ color: 'var(--text-dim)', fontSize: '0.7rem' }}>EXECUTION MODE</div>
                              <div style={{ fontWeight: 600 }}>
                                {t.is_live
                                  ? '🔴 Toobit Live'
                                  : '🔵 Paper Simulation'}
                              </div>
                            </div>
                          </div>
                        </td>
                      </tr>
                    )}
                  </React.Fragment>
                );
              })
            )}
          </tbody>
        </table>
      </div>

      {filteredTrades.length > 0 && (
        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', flexWrap: 'wrap', gap: '0.75rem', marginTop: '0.85rem', fontSize: '0.78rem', color: 'var(--text-muted)' }}>
          <div>
            Showing {visibleTrades.length} of {filteredTrades.length} trades (Page {safePage} / {totalPages})
          </div>
          <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
            <select
              className="select-box"
              value={perPage}
              onChange={(e) => { setPerPage(Number(e.target.value)); setPage(1); }}
              style={{ fontSize: '0.75rem', padding: '0.25rem 0.5rem' }}
            >
              <option value={25}>25 / page</option>
              <option value={50}>50 / page</option>
              <option value={100}>100 / page</option>
            </select>
            <button
              type="button"
              className="btn"
              disabled={safePage <= 1}
              onClick={() => setPage((p) => Math.max(1, p - 1))}
              style={{ padding: '0.28rem 0.65rem', fontSize: '0.75rem' }}
            >
              Prev
            </button>
            <button
              type="button"
              className="btn"
              disabled={safePage >= totalPages}
              onClick={() => setPage((p) => Math.min(totalPages, p + 1))}
              style={{ padding: '0.28rem 0.65rem', fontSize: '0.75rem' }}
            >
              Next
            </button>
          </div>
        </div>
      )}
    </div>
  );
};

export const TradeHistoryTable = React.memo(TradeHistoryTableComponent);

