import React, { useState, useMemo } from 'react';
import { api } from '../services/api';

const ACTIVE_STRATEGIES = [
  {
    slug: 'martingale',
    name: 'Martingale DCA',
    subtitle: 'Multi-Step DCA Safety Orders + Dynamic Leverage',
    category: 'MEAN REVERSION DCA',
    tagColor: '#f59e0b',
    tagBg: 'rgba(245, 158, 11, 0.14)',
    description: 'RSI + Bollinger Band base entry with closed-candle anti-wick safety orders, weighted average entry & dynamic TP ratcheting, ATR volatility leverage, and hard cycle SL.',
    icon: (
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round">
        <path d="M3 17h4v4H3zM9 12h4v9H9zM15 7h4v14h-4z" />
      </svg>
    )
  },
  {
    slug: 'ny_session',
    name: 'NY Session',
    subtitle: '04:00-08:30 range, 09:30-11:00 propulsion entry',
    category: 'NY SESSION',
    tagColor: '#38bdf8',
    tagBg: 'rgba(56, 189, 248, 0.14)',
    description: 'Paper-only New York session: mark the 04:00-08:30 high and low, wait for a liquidity touch, structure shift, and second swing break, then target the opposite range level.',
    icon: (
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round">
        <circle cx="12" cy="12" r="9" />
        <path d="M12 7v5l3 2" />
      </svg>
    )
  }
];

export const getStrategyDetails = (strat) => {
  const rawSlug = (strat?.slug || '').toLowerCase().trim();
  const rawName = (strat?.name || strat?.strategy || strat?.title || '').trim();
  const lowerName = rawName.toLowerCase();

  if (rawSlug === 'martingale' || lowerName.includes('martingale')) {
    return { ...ACTIVE_STRATEGIES[0], title: rawName || ACTIVE_STRATEGIES[0].name, slug: 'martingale' };
  }

  if (rawSlug === 'ny_session' || lowerName.includes('ny session')) {
    return { ...ACTIVE_STRATEGIES[1], title: rawName || ACTIVE_STRATEGIES[1].name, slug: 'ny_session' };
  }

  const fallbackTitle = rawName || (rawSlug ? rawSlug.replace(/[_-]+/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase()) : 'Strategy');
  return {
    title: fallbackTitle,
    slug: rawSlug || 'strategy',
    subtitle: rawSlug ? `Engine Identifier: ${rawSlug}` : 'Strategy',
    category: 'STRATEGY',
    tagColor: '#64748b',
    tagBg: 'rgba(100, 116, 139, 0.12)',
    description: strat?.description || 'Execution strategy.',
    icon: (
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round">
        <circle cx="12" cy="12" r="10" />
        <polyline points="12 6 12 12 16 14" />
      </svg>
    )
  };
};

export const StrategyAnalytics = React.memo(({
  strategies = [],
  directions = {},
  strategiesMeta = null,
  onReload = null,
  addToast = null,
  onOpenSettings = null,
  selectedStrategies = [],
  onToggleFilterStrategy = null,
  onClearFilterStrategies = null,
}) => {
  const longData = directions?.long || { trades: 0, win_rate: 0, pnl: 0 };
  const shortData = directions?.short || { trades: 0, win_rate: 0, pnl: 0 };
  const totalDirectionPnl = Math.abs(longData.pnl) + Math.abs(shortData.pnl) || 1;
  const longPct = (Math.abs(longData.pnl) / totalDirectionPnl) * 100;

  const [statusOverrides, setStatusOverrides] = useState(() => api.getStrategyStatusOverrides());
  const [togglingKey, setTogglingKey] = useState(null);
  const [clearModalData, setClearModalData] = useState(null);
  const [clearTarget, setClearTarget] = useState('all');
  const [isClearing, setIsClearing] = useState(false);

  // Show catalog strategies in the operational fleet card
  const displayStrategies = useMemo(() => {
    const perfBySlug = new Map();
    (Array.isArray(strategies) ? strategies : []).forEach((s) => {
      const slug = (s.slug || s.strategy || '').toLowerCase().trim();
      if (slug) perfBySlug.set(slug, s);
    });

    const metaBySlug = new Map();
    const metaArray = Array.isArray(strategiesMeta)
      ? strategiesMeta
      : Object.values(strategiesMeta || {});
    metaArray.forEach((m) => {
      const slug = (m?.slug || '').toLowerCase().trim();
      if (slug) metaBySlug.set(slug, m);
    });

    return ACTIVE_STRATEGIES.map((core) => {
      const perf = perfBySlug.get(core.slug) || {};
      const meta = metaBySlug.get(core.slug) || {};

      const defaultLive = core.slug === 'martingale';
      const defaultPaper = core.liveOnly ? false : true;

      const liveOverride = statusOverrides[`${core.slug}:live`];
      const paperOverride = statusOverrides[`${core.slug}:paper`];

      const liveEnabled = liveOverride !== undefined
        ? Boolean(liveOverride)
        : (meta.live_enabled !== undefined ? Boolean(meta.live_enabled) : defaultLive);

      const paperEnabled = core.liveOnly
        ? false
        : (paperOverride !== undefined
          ? Boolean(paperOverride)
          : (meta.paper_enabled !== undefined ? Boolean(meta.paper_enabled) : defaultPaper));

      const isEnabled = liveEnabled || paperEnabled;

      return {
        ...core,
        ...perf,
        slug: core.slug,
        name: core.name,
        liveEnabled,
        paperEnabled,
        isEnabled,
        status: isEnabled ? 'active' : 'disabled',
        total_trades: parseInt(perf.total_trades || 0, 10),
        open_trades: parseInt(perf.open_trades || 0, 10),
        total_pnl: parseFloat(perf.total_pnl || 0),
        win_rate: perf.win_rate !== null && perf.win_rate !== undefined ? parseFloat(perf.win_rate) : null,
        profit_factor: perf.profit_factor || '—',
      };
    });
  }, [strategies, strategiesMeta, statusOverrides]);

  const handleBookToggle = async (slug, book, currentVal) => {
    const cleanSlug = slug.toLowerCase().trim();
    const cleanBook = book.toLowerCase().trim();
    const newVal = !currentVal;
    const key = `${cleanSlug}:${cleanBook}`;
    const details = getStrategyDetails({ slug: cleanSlug });

    setTogglingKey(key);
    setStatusOverrides((prev) => ({ ...prev, [key]: newVal }));
    api.setStrategyStatusOverride(cleanSlug, newVal, cleanBook);

    try {
      await api.toggleStrategy(cleanSlug, newVal, cleanBook);
      if (addToast) {
        addToast(
          `${details.title} [${cleanBook.toUpperCase()}] is now ${newVal ? 'ACTIVE' : 'OFF'}`,
          newVal ? 'success' : 'info'
        );
      }
      if (onReload) onReload();
    } catch (err) {
      if (addToast) addToast(`Failed to update ${cleanBook}: ${err.message}`, 'error');
    } finally {
      setTogglingKey(null);
    }
  };

  const handleClearHistoryConfirm = async () => {
    if (!clearModalData) return;
    setIsClearing(true);
    const { slug, name } = clearModalData;

    try {
      const res = await api.clearStrategyHistory(slug, clearTarget);
      if (addToast) {
        addToast(
          `Cleared ${clearTarget.toUpperCase()} history for ${name} (${res.deleted_positions || 0} positions, ${res.deleted_trades || 0} ledger records)`,
          'success'
        );
      }
      setClearModalData(null);
      if (onReload) onReload();
    } catch (err) {
      if (addToast) addToast(`Failed to clear strategy history: ${err.message}`, 'error');
    } finally {
      setIsClearing(false);
    }
  };

  const liveActiveCount = displayStrategies.filter((s) => s.liveEnabled).length;
  const paperActiveCount = displayStrategies.filter((s) => s.paperEnabled).length;

  return (
    <div>
      {/* Directional Long vs Short Bias */}
      <div className="panel" style={{ marginBottom: '1.25rem' }}>
        <div className="panel-header">
          <div>
            <h2 className="panel-title">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--accent-cyan)" strokeWidth="2.2">
                <circle cx="12" cy="12" r="10" />
                <path d="M16 12l-4-4-4 4M12 16V8" />
              </svg>
              Directional Execution Bias
            </h2>
            <span className="panel-subtitle">Long vs Short profitability comparison</span>
          </div>
        </div>

        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(280px, 1fr))', gap: '1.25rem', marginBottom: '1rem' }}>
          <div style={{ background: 'rgba(16, 185, 129, 0.05)', border: '1px solid rgba(16, 185, 129, 0.2)', borderRadius: '10px', padding: '1rem 1.25rem' }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '0.4rem' }}>
              <span className="side-long">LONG POSITIONS</span>
              <span style={{ fontSize: '1.2rem', fontWeight: 700, color: 'var(--bull-green)', fontFamily: 'var(--font-mono)' }}>
                ${parseFloat(longData.pnl || 0).toFixed(2)}
              </span>
            </div>
            <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: '0.78rem', color: 'var(--text-muted)', fontFamily: 'var(--font-mono)' }}>
              <span>Trades: {longData.trades}</span>
              <span>Win Rate: {longData.win_rate}%</span>
            </div>
          </div>

          <div style={{ background: 'rgba(244, 63, 94, 0.05)', border: '1px solid rgba(244, 63, 94, 0.2)', borderRadius: '10px', padding: '1rem 1.25rem' }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '0.4rem' }}>
              <span className="side-short">SHORT POSITIONS</span>
              <span style={{ fontSize: '1.2rem', fontWeight: 700, color: 'var(--bear-red)', fontFamily: 'var(--font-mono)' }}>
                ${parseFloat(shortData.pnl || 0).toFixed(2)}
              </span>
            </div>
            <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: '0.78rem', color: 'var(--text-muted)', fontFamily: 'var(--font-mono)' }}>
              <span>Trades: {shortData.trades}</span>
              <span>Win Rate: {shortData.win_rate}%</span>
            </div>
          </div>
        </div>

        <div style={{ width: '100%', height: '8px', borderRadius: '9999px', background: 'rgba(255,255,255,0.06)', overflow: 'hidden', display: 'flex' }}>
          <div style={{ width: `${longPct}%`, background: 'var(--bull-green)', transition: 'width 0.35s ease' }} />
          <div style={{ width: `${100 - longPct}%`, background: 'var(--bear-red)', transition: 'width 0.35s ease' }} />
        </div>
      </div>

      {/* Header with Live/Paper Summary */}
      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', flexWrap: 'wrap', gap: '0.75rem', marginBottom: '1rem', padding: '0 0.25rem' }}>
        <div>
          <h2 style={{ fontSize: '1.15rem', fontWeight: 700, color: 'var(--text-strong)', display: 'flex', alignItems: 'center', gap: '0.55rem' }}>
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--accent-cyan)" strokeWidth="2.2">
              <polygon points="12 2 2 7 12 12 22 7 12 2" />
              <polyline points="2 17 12 22 22 17" />
              <polyline points="2 12 12 17 22 12" />
            </svg>
            Active Strategies
          </h2>
          <span style={{ fontSize: '0.78rem', color: 'var(--text-dim)' }}>
            Toggle LIVE and PAPER execution independently per active strategy.
          </span>
        </div>

        <div style={{ display: 'flex', alignItems: 'center', gap: '0.55rem', flexWrap: 'wrap' }}>
          <span style={{
            fontSize: '0.72rem',
            padding: '0.25rem 0.65rem',
            borderRadius: '9999px',
            background: 'rgba(16, 185, 129, 0.12)',
            color: 'var(--bull-green)',
            fontFamily: 'var(--font-mono)',
            fontWeight: 700,
            border: '1px solid rgba(16, 185, 129, 0.28)'
          }}>
            LIVE: {liveActiveCount}/{displayStrategies.length}
          </span>
          <span style={{
            fontSize: '0.72rem',
            padding: '0.25rem 0.65rem',
            borderRadius: '9999px',
            background: 'rgba(56, 189, 248, 0.12)',
            color: 'var(--accent-cyan)',
            fontFamily: 'var(--font-mono)',
            fontWeight: 700,
            border: '1px solid rgba(56, 189, 248, 0.28)'
          }}>
            PAPER: {paperActiveCount}/{displayStrategies.length}
          </span>
        </div>
      </div>

      {/* Quick Config Bar */}
      {onOpenSettings && (
        <div
          style={{
            background: 'linear-gradient(90deg, rgba(56, 189, 248, 0.08) 0%, rgba(139, 92, 246, 0.06) 100%)',
            border: '1px solid rgba(56, 189, 248, 0.2)',
            borderRadius: '10px',
            padding: '0.75rem 1rem',
            marginBottom: '1.25rem',
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'space-between',
            flexWrap: 'wrap',
            gap: '0.75rem'
          }}
        >
          <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
            <span style={{ fontSize: '1.1rem' }}>⚙️</span>
            <div>
              <div style={{ fontSize: '0.82rem', fontWeight: 700, color: 'var(--text-strong)' }}>
                Strategy Parameter Configuration
              </div>
              <div style={{ fontSize: '0.72rem', color: 'var(--text-dim)' }}>
                Jump straight to strategy parameters in the inline config editor
              </div>
            </div>
          </div>

          <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', flexWrap: 'wrap' }}>
            <button
              type="button"
              className="btn"
              onClick={() => onOpenSettings('martingale')}
              style={{
                fontSize: '0.74rem',
                padding: '0.35rem 0.75rem',
                borderColor: 'rgba(245, 158, 11, 0.45)',
                color: '#f59e0b'
              }}
            >
              🪜 Config Martingale DCA
            </button>
            <button
              type="button"
              className="btn"
              onClick={() => onOpenSettings('ny_session')}
              style={{
                fontSize: '0.74rem',
                padding: '0.35rem 0.75rem',
                borderColor: 'rgba(56, 189, 248, 0.45)',
                color: '#38bdf8'
              }}
            >
              NY Session Config
            </button>
          </div>
        </div>
      )}

      {/* Active Strategy Filter Banner */}
      {selectedStrategies.length > 0 && (
        <div
          style={{
            background: 'linear-gradient(90deg, rgba(56, 189, 248, 0.12) 0%, rgba(99, 102, 241, 0.10) 100%)',
            border: '1px solid rgba(56, 189, 248, 0.35)',
            borderRadius: '10px',
            padding: '0.75rem 1rem',
            marginBottom: '1.25rem',
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'space-between',
            flexWrap: 'wrap',
            gap: '0.75rem'
          }}
        >
          <div style={{ display: 'flex', alignItems: 'center', gap: '0.65rem' }}>
            <span style={{ fontSize: '1.1rem' }}>🎯</span>
            <div style={{ fontSize: '0.82rem', fontWeight: 700, color: 'var(--text-strong)' }}>
              Active Multi-Select Filter:{' '}
              <span style={{ color: 'var(--accent-cyan)' }}>
                {selectedStrategies.map((s) => s.toUpperCase()).join(', ')}
              </span>
            </div>
          </div>
          {onClearFilterStrategies && (
            <button
              type="button"
              className="btn"
              onClick={onClearFilterStrategies}
              style={{ fontSize: '0.75rem', padding: '0.35rem 0.8rem' }}
            >
              ✕ Reset Filter
            </button>
          )}
        </div>
      )}

      {/* 2 Strategy Cards */}
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(340px, 1fr))', gap: '1.25rem' }}>
        {displayStrategies.map((strat) => {
          const pnl = strat.total_pnl;
          const isProfit = pnl >= 0;
          const tradesCount = strat.total_trades;
          const winRate = strat.win_rate;
          const openTrades = strat.open_trades;
          const isSelected = selectedStrategies.includes(strat.slug);
          const isLiveToggling = togglingKey === `${strat.slug}:live`;
          const isPaperToggling = togglingKey === `${strat.slug}:paper`;

          return (
            <div
              key={strat.slug}
              className="panel"
              style={{
                margin: 0,
                display: 'flex',
                flexDirection: 'column',
                justifyContent: 'space-between',
                position: 'relative',
                overflow: 'hidden',
                borderColor: isSelected ? 'var(--accent-cyan)' : `${strat.tagColor}40`,
                borderWidth: isSelected ? '2px' : '1px',
              }}
            >
              <div
                style={{
                  position: 'absolute',
                  top: 0,
                  left: 0,
                  right: 0,
                  height: '3px',
                  background: strat.isEnabled ? strat.tagColor : 'rgba(255, 255, 255, 0.15)'
                }}
              />

              <div>
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', gap: '0.75rem', marginBottom: '0.85rem', marginTop: '0.25rem', flexWrap: 'wrap' }}>
                  <div style={{ display: 'flex', alignItems: 'center', gap: '0.7rem' }}>
                    <div
                      style={{
                        width: '38px',
                        height: '38px',
                        borderRadius: '10px',
                        background: strat.tagBg,
                        color: strat.tagColor,
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'center',
                      }}
                    >
                      {strat.icon}
                    </div>
                    <div>
                      <h3 style={{ fontSize: '1.08rem', fontWeight: 700, color: 'var(--text-strong)', lineHeight: 1.2 }}>
                        {strat.name}
                      </h3>
                      <div style={{ display: 'flex', alignItems: 'center', gap: '0.45rem', marginTop: '0.2rem', flexWrap: 'wrap' }}>
                        <span
                          style={{
                            fontSize: '0.64rem',
                            fontFamily: 'var(--font-mono)',
                            color: 'var(--accent-cyan)',
                            background: 'rgba(56, 189, 248, 0.08)',
                            padding: '0.1rem 0.35rem',
                            borderRadius: '4px',
                            border: '1px solid rgba(56, 189, 248, 0.18)'
                          }}
                        >
                          slug: {strat.slug}
                        </span>
                        {openTrades > 0 && (
                          <span
                            style={{
                              fontSize: '0.64rem',
                              fontFamily: 'var(--font-mono)',
                              color: 'var(--bull-green)',
                              background: 'rgba(16, 185, 129, 0.12)',
                              padding: '0.1rem 0.35rem',
                              borderRadius: '4px',
                              fontWeight: 600
                            }}
                          >
                            ● {openTrades} Open
                          </span>
                        )}
                      </div>
                    </div>
                  </div>

                  {/* Independent LIVE & PAPER Book Switches */}
                  <div style={{ display: 'flex', alignItems: 'center', gap: '0.45rem' }}>
                    <button
                      type="button"
                      disabled={isLiveToggling}
                      onClick={() => handleBookToggle(strat.slug, 'live', strat.liveEnabled)}
                      className={`book-switch-btn ${strat.liveEnabled ? 'is-live-on' : 'is-off'}`}
                      title={`Toggle LIVE execution for ${strat.name}`}
                    >
                      <span className="book-switch-dot" />
                      <span>{isLiveToggling ? '...' : `LIVE: ${strat.liveEnabled ? 'ON' : 'OFF'}`}</span>
                    </button>

                    {!strat.liveOnly && (
                      <button
                        type="button"
                        disabled={isPaperToggling}
                        onClick={() => handleBookToggle(strat.slug, 'paper', strat.paperEnabled)}
                        className={`book-switch-btn ${strat.paperEnabled ? 'is-paper-on' : 'is-off'}`}
                        title={`Toggle PAPER simulation for ${strat.name}`}
                      >
                        <span className="book-switch-dot" />
                        <span>{isPaperToggling ? '...' : `PAPER: ${strat.paperEnabled ? 'ON' : 'OFF'}`}</span>
                      </button>
                    )}
                  </div>
                </div>

                <p style={{ fontSize: '0.76rem', color: 'var(--text-muted)', lineHeight: 1.45, marginBottom: '0.9rem' }}>
                  {strat.description}
                </p>

                {/* 2x2 Performance Grid */}
                <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '0.65rem', marginBottom: '1rem', fontFamily: 'var(--font-mono)', fontSize: '0.82rem' }}>
                  <div style={{ background: 'rgba(255,255,255,0.02)', padding: '0.6rem 0.8rem', borderRadius: '8px', border: '1px solid var(--border-subtle)' }}>
                    <div style={{ color: 'var(--text-dim)', fontSize: '0.68rem', letterSpacing: '0.04em' }}>TOTAL REALIZED PNL</div>
                    <div style={{ color: isProfit ? 'var(--bull-green)' : 'var(--bear-red)', fontWeight: 700, fontSize: '1.08rem', marginTop: '0.15rem' }}>
                      {tradesCount === 0 ? '$0.00' : `${isProfit ? '+' : ''}$${pnl.toFixed(2)}`}
                    </div>
                  </div>

                  <div style={{ background: 'rgba(255,255,255,0.02)', padding: '0.6rem 0.8rem', borderRadius: '8px', border: '1px solid var(--border-subtle)' }}>
                    <div style={{ color: 'var(--text-dim)', fontSize: '0.68rem', letterSpacing: '0.04em' }}>WIN RATE</div>
                    <div style={{ color: winRate !== null ? 'var(--text-strong)' : 'var(--text-dim)', fontWeight: 700, fontSize: '1.08rem', marginTop: '0.15rem' }}>
                      {winRate !== null ? `${winRate.toFixed(1)}%` : '—'}
                    </div>
                  </div>

                  <div style={{ background: 'rgba(255,255,255,0.02)', padding: '0.6rem 0.8rem', borderRadius: '8px', border: '1px solid var(--border-subtle)' }}>
                    <div style={{ color: 'var(--text-dim)', fontSize: '0.68rem', letterSpacing: '0.04em' }}>TRADES CLOSED</div>
                    <div style={{ color: 'var(--text-muted)', fontWeight: 600, fontSize: '0.95rem', marginTop: '0.15rem' }}>
                      {tradesCount}
                    </div>
                  </div>

                  <div style={{ background: 'rgba(255,255,255,0.02)', padding: '0.6rem 0.8rem', borderRadius: '8px', border: '1px solid var(--border-subtle)' }}>
                    <div style={{ color: 'var(--text-dim)', fontSize: '0.68rem', letterSpacing: '0.04em' }}>PROFIT FACTOR</div>
                    <div style={{ color: 'var(--text-muted)', fontWeight: 600, fontSize: '0.95rem', marginTop: '0.15rem' }}>
                      {strat.profit_factor}
                    </div>
                  </div>
                </div>
              </div>

              <div>
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', fontSize: '0.68rem', color: 'var(--text-dim)', marginBottom: '0.4rem', fontFamily: 'var(--font-mono)' }}>
                  <span>{tradesCount > 0 ? `Win Rate: ${winRate?.toFixed(1) || '0'}%` : 'Status: Ready'}</span>

                  <div style={{ display: 'flex', alignItems: 'center', gap: '0.45rem' }}>
                    {onOpenSettings && (
                      <button
                        type="button"
                        onClick={() => onOpenSettings(strat.slug)}
                        style={{
                          background: 'rgba(56, 189, 248, 0.08)',
                          border: '1px solid rgba(56, 189, 248, 0.28)',
                          color: 'var(--accent-cyan)',
                          fontSize: '0.68rem',
                          fontFamily: 'var(--font-mono)',
                          cursor: 'pointer',
                          padding: '0.15rem 0.45rem',
                          borderRadius: '4px',
                          fontWeight: 600
                        }}
                      >
                        ⚙️ Config
                      </button>
                    )}

                    {onToggleFilterStrategy && (
                      <button
                        type="button"
                        onClick={() => onToggleFilterStrategy(strat.slug)}
                        style={{
                          background: isSelected ? 'rgba(56, 189, 248, 0.22)' : 'rgba(255, 255, 255, 0.05)',
                          border: `1px solid ${isSelected ? 'rgba(56, 189, 248, 0.6)' : 'rgba(255, 255, 255, 0.14)'}`,
                          color: isSelected ? '#38bdf8' : 'var(--text-muted)',
                          fontSize: '0.68rem',
                          fontFamily: 'var(--font-mono)',
                          cursor: 'pointer',
                          padding: '0.15rem 0.45rem',
                          borderRadius: '4px',
                          fontWeight: 600
                        }}
                      >
                        {isSelected ? '✓ Filtered' : 'Filter'}
                      </button>
                    )}

                    <button
                      type="button"
                      onClick={() =>
                        setClearModalData({
                          slug: strat.slug,
                          name: strat.name,
                          openTrades,
                          tradesCount,
                          pnl
                        })
                      }
                      style={{
                        background: 'transparent',
                        border: 'none',
                        color: 'rgba(244, 63, 94, 0.78)',
                        fontSize: '0.7rem',
                        fontFamily: 'var(--font-mono)',
                        cursor: 'pointer',
                        padding: '0.15rem 0.35rem',
                        borderRadius: '4px'
                      }}
                    >
                      Clear History
                    </button>
                  </div>
                </div>

                <div style={{ width: '100%', height: '5px', background: 'rgba(255,255,255,0.06)', borderRadius: '3px', overflow: 'hidden' }}>
                  <div
                    style={{
                      width: tradesCount > 0 && winRate !== null ? `${Math.min(100, Math.max(0, winRate))}%` : strat.isEnabled ? '100%' : '0%',
                      height: '100%',
                      background: tradesCount > 0
                        ? `linear-gradient(90deg, #0284c7, ${strat.tagColor})`
                        : strat.isEnabled
                        ? 'rgba(56, 189, 248, 0.28)'
                        : 'rgba(255, 255, 255, 0.05)',
                      borderRadius: '3px',
                      transition: 'width 0.35s ease'
                    }}
                  />
                </div>
              </div>
            </div>
          );
        })}
      </div>

      {/* Clear Strategy History Confirmation Dialog */}
      {clearModalData && (
        <div
          className="modal-overlay"
          style={{ zIndex: 1100 }}
          onClick={(e) => {
            if (e.target === e.currentTarget && !isClearing) setClearModalData(null);
          }}
        >
          <div className="modal-dialog" style={{ maxWidth: '520px', borderColor: 'rgba(244, 63, 94, 0.4)' }}>
            <div className="modal-header" style={{ background: 'rgba(244, 63, 94, 0.08)' }}>
              <div>
                <h3 className="modal-title" style={{ margin: 0 }}>Clear History: {clearModalData.name}</h3>
                <span style={{ fontSize: '0.74rem', color: 'var(--text-muted)' }}>slug: {clearModalData.slug}</span>
              </div>
              <button
                type="button"
                onClick={() => !isClearing && setClearModalData(null)}
                style={{ background: 'transparent', border: 'none', color: 'var(--text-muted)', fontSize: '1.2rem', cursor: 'pointer' }}
              >
                ✕
              </button>
            </div>

            <div className="modal-body">
              <p style={{ fontSize: '0.82rem', color: 'var(--text-muted)', lineHeight: 1.5, marginBottom: '1rem' }}>
                Choose the scope of data to purge for <strong style={{ color: 'var(--text-strong)' }}>{clearModalData.name}</strong>:
              </p>

              <div style={{ display: 'flex', flexDirection: 'column', gap: '0.65rem', marginBottom: '1.15rem' }}>
                {[
                  { value: 'all', title: 'All Positions & Closed History', desc: 'Clears open trades, closed ledger, win rate, and realized PnL.' },
                  { value: 'open', title: 'Open Positions Only', desc: 'Clears active open positions for this strategy.' },
                  { value: 'closed', title: 'Closed Trades Ledger Only', desc: 'Wipes historical ledger while keeping open trades.' }
                ].map((opt) => (
                  <label
                    key={opt.value}
                    style={{
                      display: 'flex',
                      alignItems: 'center',
                      gap: '0.75rem',
                      background: clearTarget === opt.value ? 'rgba(244, 63, 94, 0.1)' : 'rgba(255, 255, 255, 0.03)',
                      border: `1px solid ${clearTarget === opt.value ? 'rgba(244, 63, 94, 0.4)' : 'var(--border-subtle)'}`,
                      borderRadius: '8px',
                      padding: '0.7rem 0.9rem',
                      cursor: 'pointer'
                    }}
                  >
                    <input
                      type="radio"
                      name="clearScope"
                      value={opt.value}
                      checked={clearTarget === opt.value}
                      onChange={(e) => setClearTarget(e.target.value)}
                    />
                    <div>
                      <div style={{ fontSize: '0.84rem', fontWeight: 700, color: 'var(--text-strong)' }}>{opt.title}</div>
                      <div style={{ fontSize: '0.72rem', color: 'var(--text-muted)' }}>{opt.desc}</div>
                    </div>
                  </label>
                ))}
              </div>
            </div>

            <div className="modal-footer">
              <button type="button" className="btn" disabled={isClearing} onClick={() => setClearModalData(null)}>
                Cancel
              </button>
              <button type="button" className="btn btn-danger" disabled={isClearing} onClick={handleClearHistoryConfirm}>
                {isClearing ? 'Clearing...' : 'Confirm & Clear History'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
});
