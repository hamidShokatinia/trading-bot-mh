import React, { useMemo, useState, useEffect, useCallback, useRef } from 'react';

const THEME_KEY = 'terminal-theme';

const getInitialTheme = () => {
  if (typeof document === 'undefined') return 'dark';
  const attr = document.documentElement.getAttribute('data-theme');
  if (attr === 'light' || attr === 'dark') return attr;
  try {
    const stored = localStorage.getItem(THEME_KEY);
    if (stored === 'light' || stored === 'dark') return stored;
  } catch (_) { /* ignore */ }
  return 'dark';
};

const ACTIVE_STRATEGY_OPTIONS = [
  { slug: 'martingale', label: 'Martingale DCA', icon: '🪜', active: true },
  { slug: 'ny_session', label: 'NY Session', icon: '🗽', active: true },
];

const formatIranTime = () => {
  try {
    return new Intl.DateTimeFormat('en-GB', {
      timeZone: 'Asia/Tehran',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
      hour12: false,
    }).format(new Date());
  } catch {
    const now = new Date();
    const utcMs = now.getTime() + now.getTimezoneOffset() * 60000;
    const iranDate = new Date(utcMs + 3.5 * 3600 * 1000);
    const pad = (n) => String(n).padStart(2, '0');
    return `${pad(iranDate.getHours())}:${pad(iranDate.getMinutes())}:${pad(iranDate.getSeconds())}`;
  }
};

// Isolated 1s clock so parent Navbar never re-renders every second
const IranClock = React.memo(() => {
  const [liveIranTime, setLiveIranTime] = useState(formatIranTime);

  useEffect(() => {
    const timer = setInterval(() => {
      setLiveIranTime(formatIranTime());
    }, 1000);
    return () => clearInterval(timer);
  }, []);

  return (
    <span
      className="badge"
      style={{
        background: 'linear-gradient(135deg, rgba(250, 204, 21, 0.14), rgba(56, 189, 248, 0.12))',
        color: '#facc15',
        borderColor: 'rgba(250, 204, 21, 0.4)',
        fontFamily: 'var(--font-mono)',
        fontSize: '0.78rem',
        fontWeight: 700,
        letterSpacing: '0.5px',
        display: 'inline-flex',
        alignItems: 'center',
        gap: '0.35rem'
      }}
      title="Live Iran Standard Time (IRST / Asia/Tehran, UTC+3:30)"
    >
      <span className="badge-pulse" style={{ backgroundColor: '#facc15', boxShadow: '0 0 8px #facc15' }} />
      <span>⏱️ {liveIranTime || '--:--:--'}</span>
      <span style={{ color: '#94a3b8', fontSize: '0.65rem', fontWeight: 600 }}>IRST</span>
    </span>
  );
});

const StrategyMultiSelect = React.memo(({ options, selectedSlugs = [], onChange }) => {
  const [open, setOpen] = useState(false);
  const wrapRef = useRef(null);

  useEffect(() => {
    if (!open) return undefined;
    const onDocClick = (e) => {
      if (wrapRef.current && !wrapRef.current.contains(e.target)) {
        setOpen(false);
      }
    };
    document.addEventListener('mousedown', onDocClick);
    return () => document.removeEventListener('mousedown', onDocClick);
  }, [open]);

  const toggleSlug = (slug) => {
    const clean = slug.toLowerCase().trim();
    if (selectedSlugs.includes(clean)) {
      onChange(selectedSlugs.filter((s) => s !== clean));
    } else {
      onChange([...selectedSlugs, clean]);
    }
  };

  const buttonLabel = useMemo(() => {
    if (!selectedSlugs || selectedSlugs.length === 0) {
      return '🌐 Strategies: ALL';
    }
    if (selectedSlugs.length === 1) {
      const opt = options.find((o) => o.slug === selectedSlugs[0]);
      return `${opt?.icon || '🎯'} ${opt?.label || selectedSlugs[0].toUpperCase()}`;
    }
    return `🎯 ${selectedSlugs.length} Strategies`;
  }, [selectedSlugs, options]);

  const activeOpts = useMemo(() => options.filter((o) => o.active), [options]);

  return (
    <div ref={wrapRef} className="multi-select-wrap">
      <button
        type="button"
        className={`select-box multi-select-trigger ${selectedSlugs.length > 0 ? 'has-filter' : ''}`}
        onClick={() => setOpen((v) => !v)}
        title="Multi-select active strategies"
      >
        <span>{buttonLabel}</span>
        <span className="multi-select-caret">{open ? '▴' : '▾'}</span>
      </button>

      {selectedSlugs.length > 0 && (
        <button
          type="button"
          className="multi-select-clear-x"
          onClick={() => onChange([])}
          title="Clear strategy filter (show ALL)"
        >
          ✕
        </button>
      )}

      {open && (
        <div className="multi-select-popover">
          <div className="multi-select-actions">
            <button type="button" onClick={() => onChange(activeOpts.map((o) => o.slug))}>
              Select All
            </button>
            <button type="button" onClick={() => onChange([])}>
              Reset
            </button>
          </div>

          <div className="multi-select-group-title">ACTIVE STRATEGIES</div>
          {activeOpts.map((opt) => {
            const checked = selectedSlugs.includes(opt.slug);
            return (
              <label key={opt.slug} className={`multi-select-option ${checked ? 'checked' : ''}`}>
                <input
                  type="checkbox"
                  checked={checked}
                  onChange={() => toggleSlug(opt.slug)}
                />
                <span>{opt.icon} {opt.label}</span>
              </label>
            );
          })}
        </div>
      )}
    </div>
  );
});

export const Navbar = React.memo(({
  meta = {},
  wsStatus = 'disconnected',
  dataMode = 'all',
  onDataModeChange,
  strategyFilters = [],
  onStrategyFiltersChange,
  strategies = [],
  strategiesMeta = [],
  refreshInterval,
  onRefreshIntervalChange,
  onRefreshNow,
  isRefreshing,
  onToggleMobileSidebar,
  onLockApp,
  onOpenVersion
}) => {
  const isLive = Boolean(meta.live_enabled) && (meta.trading_mode === 'live' || Boolean(meta.live_orders_ready));
  const isLiveAssetOnly = !isLive && Boolean(meta.live_enabled);
  const modeBadgeClass = (isLive || isLiveAssetOnly) ? 'badge-live' : 'badge-paper';
  const modeBadgeLabel = isLive
    ? (meta.paper_enabled ? 'LIVE + PAPER' : 'LIVE TRADING')
    : (isLiveAssetOnly ? 'PAPER + LIVE READY' : 'PAPER TRADING (LIVE DISABLED)');
  const version = (meta.version ? String(meta.version).replace(/-react$/, '') : '3.8.5');
  const [theme, setTheme] = useState(getInitialTheme);

  const applyTheme = useCallback((next) => {
    document.documentElement.setAttribute('data-theme', next);
    try {
      localStorage.setItem(THEME_KEY, next);
    } catch (_) { /* ignore */ }
    setTheme(next);
  }, []);

  useEffect(() => {
    applyTheme(getInitialTheme());
  }, [applyTheme]);

  const toggleTheme = () => {
    applyTheme(theme === 'light' ? 'dark' : 'light');
  };

  const mergedStrategyOptions = useMemo(() => {
    const map = new Map();
    ACTIVE_STRATEGY_OPTIONS.forEach((o) => map.set(o.slug, { ...o }));

    const metaList = Array.isArray(strategiesMeta) ? strategiesMeta : Object.values(strategiesMeta || {});
    metaList.forEach((m) => {
      const slug = (m?.slug || '').toLowerCase().trim();
      if (!slug || !map.has(slug)) return;
      const existing = map.get(slug);
      map.set(slug, {
        ...existing,
        label: existing?.label || m.name || slug,
        active: true,
      });
    });

    return Array.from(map.values());
  }, [strategiesMeta]);

  return (
    <header className="terminal-header">
      <div className="brand-section">
        <button
          type="button"
          className="btn mobile-sidebar-trigger"
          onClick={onToggleMobileSidebar}
          aria-label="Open menu & configs"
          title="Menu & Configs"
        >
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2">
            <line x1="3" y1="6" x2="21" y2="6" />
            <line x1="3" y1="12" x2="21" y2="12" />
            <line x1="3" y1="18" x2="21" y2="18" />
          </svg>
        </button>

        <div className="brand-logo">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round">
            <polyline points="22 7 13.5 15.5 8.5 10.5 2 17" />
            <polyline points="16 7 22 7 22 13" />
          </svg>
        </div>
        <div>
          <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
            <h1 className="brand-title">
              CRYPTO<span>TERMINAL</span>
            </h1>
            <button
              onClick={onOpenVersion}
              style={{
                background: 'rgba(56, 189, 248, 0.15)',
                color: 'var(--accent-cyan)',
                border: '1px solid rgba(56, 189, 248, 0.3)',
                padding: '0.1rem 0.45rem',
                borderRadius: '4px',
                fontSize: '0.68rem',
                fontWeight: 700,
                fontFamily: 'var(--font-mono)',
                cursor: 'pointer'
              }}
              title="Track release changes & system build"
            >
              v{version}
            </button>
          </div>
          <div className="brand-subtitle">Martingale DCA and NY Session</div>
        </div>
      </div>

      <div className="status-badges">
        <button
          className="badge"
          onClick={onOpenVersion}
          style={{
            background: 'linear-gradient(135deg, rgba(56, 189, 248, 0.12), rgba(16, 185, 129, 0.12))',
            color: '#38bdf8',
            borderColor: 'rgba(56, 189, 248, 0.35)',
            cursor: 'pointer'
          }}
          title="Click to track version changes"
        >
          <span className="badge-pulse" style={{ backgroundColor: '#38bdf8', boxShadow: '0 0 8px #38bdf8' }} />
          BUILD v{version}
        </button>

        <IranClock />

        <span className={`badge ${modeBadgeClass}`}>
          <span className="badge-pulse" />
          {modeBadgeLabel}
        </span>

        <span className="badge" style={{
          background: wsStatus.includes('connected') ? 'rgba(16, 185, 129, 0.12)' : 'rgba(245, 158, 11, 0.12)',
          color: wsStatus.includes('connected') ? '#10b981' : '#f59e0b',
          borderColor: wsStatus.includes('connected') ? 'rgba(16, 185, 129, 0.25)' : 'rgba(245, 158, 11, 0.25)'
        }}>
          <span className="badge-pulse" style={{
            backgroundColor: wsStatus.includes('connected') ? '#10b981' : '#f59e0b',
            boxShadow: `0 0 8px ${wsStatus.includes('connected') ? '#10b981' : '#f59e0b'}`
          }} />
          FEED: {wsStatus === 'connected' ? 'TOOBIT WS' : wsStatus === 'connected-sim' ? 'PULSE SIM' : 'OFFLINE'}
        </span>
      </div>

      <div className="header-actions">
        <select
          className="select-box"
          value={dataMode}
          onChange={(e) => onDataModeChange(e.target.value)}
          title="Filter data mode (Book)"
        >
          <option value="all">Book: ALL</option>
          <option value="paper">Book: PAPER</option>
          <option value="live">{meta.live_enabled ? 'Book: LIVE' : 'Book: LIVE (DISABLED)'}</option>
        </select>

        <StrategyMultiSelect
          options={mergedStrategyOptions}
          selectedSlugs={strategyFilters}
          onChange={onStrategyFiltersChange}
        />

        <select
          className="select-box"
          value={refreshInterval}
          onChange={(e) => onRefreshIntervalChange(Number(e.target.value))}
          title="Auto-refresh rate"
        >
          <option value={10}>Auto: 10s</option>
          <option value={15}>Auto: 15s</option>
          <option value={30}>Auto: 30s</option>
          <option value={60}>Auto: 60s</option>
          <option value={0}>Auto: Off</option>
        </select>

        <button
          className="btn"
          onClick={onRefreshNow}
          disabled={isRefreshing}
          title="Refresh Data"
        >
          <svg
            width="14"
            height="14"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="2.5"
            strokeLinecap="round"
            strokeLinejoin="round"
            style={{ animation: isRefreshing ? 'spin 0.8s linear infinite' : 'none' }}
          >
            <path d="M21.5 2v6h-6M2.5 22v-6h6M2 11.5a10 10 0 0 1 18.8-4.3M22 12.5a10 10 0 0 1-18.8 4.2" />
          </svg>
          Sync
        </button>

        <button
          className="btn theme-toggle-btn"
          onClick={toggleTheme}
          title={theme === 'light' ? 'Switch to dark mode' : 'Switch to light mode'}
          aria-label={theme === 'light' ? 'Switch to dark mode' : 'Switch to light mode'}
        >
          {theme === 'light' ? (
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round">
              <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z" />
            </svg>
          ) : (
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round">
              <circle cx="12" cy="12" r="5" />
              <line x1="12" y1="1" x2="12" y2="3" />
              <line x1="12" y1="21" x2="12" y2="23" />
              <line x1="4.22" y1="4.22" x2="5.64" y2="5.64" />
              <line x1="18.36" y1="18.36" x2="19.78" y2="19.78" />
              <line x1="1" y1="12" x2="3" y2="12" />
              <line x1="21" y1="12" x2="23" y2="12" />
              <line x1="4.22" y1="19.78" x2="5.64" y2="18.36" />
              <line x1="18.36" y1="5.64" x2="19.78" y2="4.22" />
            </svg>
          )}
        </button>

        {onLockApp && (
          <button
            type="button"
            className="btn"
            onClick={onLockApp}
            title="Lock terminal & require password"
          >
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2">
              <rect x="3" y="11" width="18" height="11" rx="2" ry="2" />
              <path d="M7 11V7a5 5 0 0 1 10 0v4" />
            </svg>
            Lock
          </button>
        )}
      </div>
    </header>
  );
});
