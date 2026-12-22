import React, { useState, useEffect, useRef, useCallback, useMemo } from 'react';
import { api } from './services/api';
import { ToobitWebSocketManager } from './services/websocket';
import { Navbar } from './components/Navbar';
import { Sidebar } from './components/Sidebar';
import { AppLockScreen } from './components/AppLockScreen';
import { StatCard } from './components/StatCard';
import { EquityChart } from './components/EquityChart';
import { DailyPnlChart } from './components/DailyPnlChart';
import { PositionsTable } from './components/PositionsTable';
import { ClosePositionModal } from './components/ClosePositionModal';
import { PanicCloseModal } from './components/PanicCloseModal';
import { TradeHistoryTable } from './components/TradeHistoryTable';
import { StrategyAnalytics } from './components/StrategyAnalytics';
import { LogViewer } from './components/LogViewer';
import { SettingsHub } from './components/SettingsHub';
import { SignalsHub } from './components/SignalsHub';
import { VersionModal } from './components/VersionModal';
import { ErrorBoundary } from './components/ErrorBoundary';

const STRATEGY_LABELS = {
  martingale: 'Martingale DCA',
};

const STAT_ICONS = {
  pnl: (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
      <path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6" />
    </svg>
  ),
  winRate: (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
      <circle cx="12" cy="12" r="10" />
      <path d="m9 12 2 2 4-4" />
    </svg>
  ),
  pf: (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
      <path d="M22 12h-4l-3 9L9 3l-3 9H2" />
    </svg>
  ),
  dd: (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
      <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z" />
    </svg>
  ),
  live: (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
      <circle cx="12" cy="12" r="10" />
      <path d="M16 8h-6a2 2 0 1 0 0 4h4a2 2 0 1 1 0 4H8" />
      <path d="M12 6v2m0 8v2" />
    </svg>
  ),
  paper: (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
      <rect width="20" height="14" x="2" y="5" rx="2" />
      <line x1="2" y1="10" x2="22" y2="10" />
    </svg>
  ),
};

export const App = () => {
  // App-load authentication state
  const [settingsToken, setSettingsToken] = useState(() => {
    try {
      return sessionStorage.getItem('settings_token') || '';
    } catch {
      return '';
    }
  });
  const [authChecked, setAuthChecked] = useState(false);
  const [isUnlocked, setIsUnlocked] = useState(false);
  const [settingsMeta, setSettingsMeta] = useState(null);
  const [modifiedConfigKeys, setModifiedConfigKeys] = useState([]);

  // Layout & navigation state
  const [activeView, setActiveView] = useState('overview');
  const [activeConfigGroup, setActiveConfigGroup] = useState('dashboard');
  const [sidebarCollapsed, setSidebarCollapsed] = useState(() => {
    try {
      return localStorage.getItem('sidebar_collapsed') === 'true';
    } catch {
      return false;
    }
  });
  const [mobileSidebarOpen, setMobileSidebarOpen] = useState(false);

  // Dashboard data & filter state
  const [data, setData] = useState(null);
  const [dataMode, setDataMode] = useState('all');
  const [strategyFilters, setStrategyFilters] = useState([]);
  const [refreshInterval, setRefreshInterval] = useState(15);
  const [isRefreshing, setIsRefreshing] = useState(false);
  const [wsStatus, setWsStatus] = useState('disconnected');
  const [livePrices, setLivePrices] = useState({});
  const [priceDirections, setPriceDirections] = useState({});
  const [selectedPositionForClose, setSelectedPositionForClose] = useState(null);
  const [closingPositionId, setClosingPositionId] = useState(null);
  const [isPanicCloseOpen, setIsPanicCloseOpen] = useState(false);
  const [isVersionOpen, setIsVersionOpen] = useState(false);
  const [toasts, setToasts] = useState([]);

  const wsManagerRef = useRef(null);

  const addToast = useCallback((message, type = 'success') => {
    const id = Date.now() + Math.random();
    setToasts((prev) => [...prev, { id, message, type }]);
    setTimeout(() => {
      setToasts((prev) => prev.filter((t) => t.id !== id));
    }, 4000);
  }, []);

  const handleLockApp = useCallback(() => {
    try {
      sessionStorage.removeItem('settings_token');
    } catch (_) { /* ignore */ }
    setSettingsToken('');
    setSettingsMeta(null);
    setIsUnlocked(false);
  }, []);

  const loadSettingsMeta = useCallback(async (token) => {
    if (!token) return false;
    try {
      const res = await api.fetchSettingsMeta(token);
      setSettingsMeta(res);
      if (res?.groups && Object.keys(res.groups).length > 0) {
        setActiveConfigGroup((prev) => (res.groups[prev] ? prev : Object.keys(res.groups)[0]));
      }
      return true;
    } catch (_) {
      return false;
    }
  }, []);

  // Verify existing session token on initial app load
  useEffect(() => {
    let cancelled = false;
    const verifyBootToken = async () => {
      if (!settingsToken) {
        if (!cancelled) {
          setIsUnlocked(false);
          setAuthChecked(true);
        }
        return;
      }
      const ok = await loadSettingsMeta(settingsToken);
      if (!cancelled) {
        if (ok) {
          setIsUnlocked(true);
        } else {
          try {
            sessionStorage.removeItem('settings_token');
          } catch (_) { /* ignore */ }
          setSettingsToken('');
          setIsUnlocked(false);
        }
        setAuthChecked(true);
      }
    };
    verifyBootToken();
    return () => { cancelled = true; };
  }, []); // run once at app load

  const handleAppUnlocked = useCallback(async (token) => {
    setSettingsToken(token);
    setIsUnlocked(true);
    setAuthChecked(true);
    await loadSettingsMeta(token);
  }, [loadSettingsMeta]);

  const strategyQuery = useMemo(
    () => (strategyFilters.length > 0 ? strategyFilters.join(',') : 'all'),
    [strategyFilters]
  );

  const loadData = useCallback(async (mode = dataMode, strategy = strategyQuery, isSilent = false, forceSync = false) => {
    if (!isUnlocked) return;
    if (!isSilent) setIsRefreshing(true);
    try {
      const res = await api.fetchDashboardData(mode, strategy, forceSync);
      setData(res.data);
      if (res.isMock && !isSilent) {
        addToast('Connected via Offline Simulation Mode (PHP offline)', 'info');
      }
    } catch (err) {
      addToast(err.message || 'Failed to fetch data', 'error');
    } finally {
      if (!isSilent) setIsRefreshing(false);
    }
  }, [isUnlocked, dataMode, strategyQuery, addToast]);

  // Initial load & mode / strategy filter change once unlocked
  useEffect(() => {
    if (!isUnlocked) return;
    loadData(dataMode, strategyQuery);
  }, [isUnlocked, dataMode, strategyQuery, loadData]);

  // Periodic Auto-refresh
  useEffect(() => {
    if (!isUnlocked || !refreshInterval || refreshInterval <= 0) return undefined;
    const timer = setInterval(() => {
      loadData(dataMode, strategyQuery, true);
    }, refreshInterval * 1000);
    return () => clearInterval(timer);
  }, [isUnlocked, refreshInterval, dataMode, strategyQuery, loadData]);

  // WebSocket Ticker Connection with batching
  useEffect(() => {
    if (!isUnlocked) return undefined;
    const wsUrl = data?.meta?.websocket_url || 'wss://stream.toobit.com/quote/ws/v1';
    const manager = new ToobitWebSocketManager(wsUrl);
    wsManagerRef.current = manager;

    const unsubStatus = manager.onStatusChange((status) => {
      setWsStatus(status);
      if (status === 'disconnected') {
        setLivePrices({});
        setPriceDirections({});
      }
    });

    const priceBuffer = { prices: {}, directions: {}, timer: null, resetTimer: null };

    const flushPriceUpdates = () => {
      priceBuffer.timer = null;
      if (Object.keys(priceBuffer.prices).length > 0) {
        const newPrices = { ...priceBuffer.prices };
        const newDirs = { ...priceBuffer.directions };
        priceBuffer.prices = {};
        priceBuffer.directions = {};

        setLivePrices((prev) => ({ ...prev, ...newPrices }));
        setPriceDirections((prev) => ({ ...prev, ...newDirs }));

        clearTimeout(priceBuffer.resetTimer);
        priceBuffer.resetTimer = setTimeout(() => {
          setPriceDirections((prev) => (Object.keys(prev).length === 0 ? prev : {}));
        }, 1200);
      }
    };

    const unsubPrice = manager.onPrice(({ symbol, price, direction }) => {
      priceBuffer.prices[symbol] = price;
      priceBuffer.directions[symbol] = direction;
      if (!priceBuffer.timer) {
        priceBuffer.timer = setTimeout(flushPriceUpdates, 160);
      }
    });

    manager.connect();

    return () => {
      if (priceBuffer.timer) clearTimeout(priceBuffer.timer);
      if (priceBuffer.resetTimer) clearTimeout(priceBuffer.resetTimer);
      unsubStatus();
      unsubPrice();
      manager.destroy();
    };
  }, [isUnlocked, data?.meta?.websocket_url]);

  // Subscribe symbols to WebSocket when data arrives
  useEffect(() => {
    if (isUnlocked && data && wsManagerRef.current) {
      const symbolsToWatch = [
        ...(data.meta?.symbols || []),
        ...(data.open_positions?.map((p) => p.symbol) || [])
      ];
      wsManagerRef.current.setSymbols(symbolsToWatch);
    }
  }, [isUnlocked, data]);

  const handleConfirmClose = useCallback(async (positionId, password = '') => {
    setClosingPositionId(positionId);
    try {
      const res = await api.closePosition(positionId, { password, settingsToken });
      if (res?.isMock) {
        setData((prev) => {
          if (!prev) return prev;
          const openList = Array.isArray(prev.open_positions) ? prev.open_positions : [];
          const target = openList.find((p) => p.id === positionId);
          const nextOpen = openList.filter((p) => p.id !== positionId);
          if (!target) {
            return { ...prev, open_positions: nextOpen };
          }
          const mark = parseFloat(livePrices[target.symbol] || target.mark_price || target.current_price || target.entry_price || 0);
          const closedRow = {
            ...target,
            status: 'CLOSED',
            close_price: mark,
            exit_price: mark,
            close_reason: 'MANUAL',
            closed_at: new Date().toISOString().replace('T', ' ').slice(0, 19)
          };
          return {
            ...prev,
            open_positions: nextOpen,
            recent_trades: [closedRow, ...(Array.isArray(prev.recent_trades) ? prev.recent_trades : [])]
          };
        });
        addToast(`Position #${positionId} closed (offline simulation)`, 'success');
        return;
      }

      const netUsdt = res?.position_pnl_usdt;
      const pnlSuffix = netUsdt !== undefined && netUsdt !== null
        ? ` (${Number(netUsdt) >= 0 ? '+' : ''}$${Number(netUsdt).toFixed(2)})`
        : '';
      addToast(`Position #${positionId} closed successfully${pnlSuffix}`, 'success');
      await loadData(dataMode, strategyQuery);
    } finally {
      setClosingPositionId(null);
    }
  }, [addToast, loadData, dataMode, strategyQuery, settingsToken, livePrices]);

  const handleConfirmPanicClose = useCallback(async (password) => {
    try {
      const res = await api.panicCloseAll(password);
      addToast(res.message || 'All positions liquidated successfully', 'success');
      setIsPanicCloseOpen(false);
      await loadData(dataMode, strategyQuery);
    } catch (err) {
      addToast(err.message || 'Panic close failed', 'error');
      throw err;
    }
  }, [addToast, loadData, dataMode, strategyQuery]);

  const handleOpenSettings = useCallback((group = null) => {
    if (group) {
      setActiveConfigGroup(group);
    }
    setActiveView('config');
  }, []);

  const handleSelectConfigGroup = useCallback((groupKey) => {
    setActiveConfigGroup(groupKey);
    setActiveView('config');
  }, []);

  const handleToggleSidebarCollapse = useCallback(() => {
    setSidebarCollapsed((prev) => {
      const next = !prev;
      try {
        localStorage.setItem('sidebar_collapsed', String(next));
      } catch (_) { /* ignore */ }
      return next;
    });
  }, []);

  const handleToggleFilterStrategy = useCallback((slug) => {
    const clean = slug.toLowerCase().trim();
    setStrategyFilters((prev) => (
      prev.includes(clean) ? prev.filter((s) => s !== clean) : [...prev, clean]
    ));
  }, []);

  const handleClearFilterStrategies = useCallback(() => {
    setStrategyFilters([]);
  }, []);

  const handleSettingsSaved = useCallback(() => {
    loadData(dataMode, strategyQuery);
    loadSettingsMeta(settingsToken);
  }, [loadData, loadSettingsMeta, dataMode, strategyQuery, settingsToken]);

  const meta = data?.meta || {};
  const balances = data?.balances || {};
  const openPositions = data?.open_positions || [];
  const trades = data?.recent_trades || [];
  const dailyPnl = data?.daily_pnl || [];
  const strategies = data?.strategies || [];
  const directions = data?.directions || {};
  const logs = data?.logs || [];

  const effectiveOverall = useMemo(() => {
    const raw = data?.overall || {};
    const wins = raw.winning_trades ?? (raw.wins || 0);
    const losses = raw.losing_trades ?? (raw.losses || 0);
    const breakevens = raw.breakeven_trades ?? (raw.breakevens || 0);
    const tradesCount = raw.total_trades ?? (wins + losses + breakevens);
    return {
      ...raw,
      total_trades: tradesCount,
      winning_trades: wins,
      losing_trades: losses,
      breakeven_trades: breakevens,
      wins,
      losses,
      breakevens
    };
  }, [data?.overall]);

  const filteredPositions = useMemo(() => {
    if (!strategyFilters.length) return openPositions;
    return openPositions.filter((p) => {
      const s = (p.strategy_slug || p.strategy || '').toLowerCase().trim();
      return strategyFilters.some((sel) => s === sel || s.includes(sel));
    });
  }, [openPositions, strategyFilters]);

  const filteredTrades = useMemo(() => {
    if (!strategyFilters.length) return trades;
    return trades.filter((t) => {
      const s = (t.strategy_slug || t.strategy || '').toLowerCase().trim();
      return strategyFilters.some((sel) => s === sel || s.includes(sel));
    });
  }, [trades, strategyFilters]);

  const handleReload = useCallback(() => {
    loadData(dataMode, strategyQuery, false, true);
  }, [loadData, dataMode, strategyQuery]);

  // Show boot splash while checking existing session token
  if (!authChecked) {
    return (
      <div className="app-viewport app-lock-viewport">
        <div className="bg-cyber-grid" />
        <div className="app-lock-boot">Verifying session...</div>
      </div>
    );
  }

  // Require password at app load
  if (!isUnlocked) {
    return <AppLockScreen onUnlocked={handleAppUnlocked} version="3.8.1" />;
  }

  const filterLabel = strategyFilters.map((s) => STRATEGY_LABELS[s] || s.toUpperCase()).join(', ');

  return (
    <div className="app-viewport">
      <div className="bg-cyber-grid" />
      <div className="bg-ambient-orb orb-1" />
      <div className="bg-ambient-orb orb-2" />

      <div className="dashboard-shell">
        <Sidebar
          activeView={activeView}
          activeConfigGroup={activeConfigGroup}
          onSelectView={setActiveView}
          onSelectConfigGroup={handleSelectConfigGroup}
          openPositionsCount={filteredPositions.length}
          tradesCount={filteredTrades.length}
          configFields={settingsMeta?.fields || []}
          modifiedKeys={modifiedConfigKeys}
          collapsed={sidebarCollapsed}
          onToggleCollapse={handleToggleSidebarCollapse}
          mobileOpen={mobileSidebarOpen}
          onCloseMobile={() => setMobileSidebarOpen(false)}
        />

        <main className="dashboard-main">
          <div className="container">
            <Navbar
              meta={meta}
              wsStatus={wsStatus}
              dataMode={dataMode}
              onDataModeChange={setDataMode}
              strategyFilters={strategyFilters}
              onStrategyFiltersChange={setStrategyFilters}
              strategies={strategies}
              strategiesMeta={data?.strategies_meta}
              refreshInterval={refreshInterval}
              onRefreshIntervalChange={setRefreshInterval}
              onRefreshNow={handleReload}
              isRefreshing={isRefreshing}
              onToggleMobileSidebar={() => setMobileSidebarOpen((v) => !v)}
              onLockApp={handleLockApp}
              onOpenVersion={() => setIsVersionOpen(true)}
            />

            {/* Multi-select Strategy Filter Active Banner */}
            {strategyFilters.length > 0 && activeView !== 'config' && (
              <div className="strategy-filter-banner">
                <div style={{ display: 'flex', alignItems: 'center', gap: '0.65rem' }}>
                  <span style={{ fontSize: '1.15rem' }}>🎯</span>
                  <div>
                    <div style={{ fontSize: '0.84rem', fontWeight: 700, color: 'var(--text-strong)', display: 'flex', alignItems: 'center', gap: '0.45rem', flexWrap: 'wrap' }}>
                      <span>Filtered Strategies:</span>
                      <span style={{ color: '#38bdf8' }}>{filterLabel}</span>
                    </div>
                    <div style={{ fontSize: '0.72rem', color: 'var(--text-dim)' }}>
                      Showing aggregated KPIs, positions, and ledger for the selected strategies.
                    </div>
                  </div>
                </div>

                <div style={{ display: 'flex', alignItems: 'center', gap: '0.6rem' }}>
                  {(strategyFilters.length === 1 && strategyFilters[0] === 'martingale') && (
                    <button
                      type="button"
                      className="btn"
                      onClick={() => handleOpenSettings(strategyFilters[0])}
                      style={{ fontSize: '0.74rem', padding: '0.3rem 0.65rem', borderColor: 'rgba(56, 189, 248, 0.4)', color: '#38bdf8' }}
                    >
                      ⚙️ Configure
                    </button>
                  )}
                  <button
                    type="button"
                    className="btn"
                    onClick={handleClearFilterStrategies}
                    style={{ fontSize: '0.74rem', padding: '0.3rem 0.65rem' }}
                  >
                    ✕ Clear Filter
                  </button>
                </div>
              </div>
            )}

            {/* High-level KPI Stats Grid (shown on terminal views) */}
            {activeView !== 'config' && (
              <div className="stats-grid">
                <StatCard
                  title="Total Realized PnL"
                  value={(() => {
                    const usd = parseFloat(effectiveOverall.realized_pnl_usdt ?? effectiveOverall.total_pnl_usdt ?? effectiveOverall.total_pnl ?? 0);
                    const pct = parseFloat(effectiveOverall.realized_pnl ?? effectiveOverall.total_pnl_percent ?? 0);
                    const usdStr = `${usd >= 0 ? '+' : '-'}$${Math.abs(usd).toFixed(2)}`;
                    const pctStr = `${pct >= 0 ? '+' : ''}${pct.toFixed(2)}%`;
                    return `${usdStr} (${pctStr})`;
                  })()}
                  meta={(() => {
                    const openUsd = parseFloat(effectiveOverall.unrealized_pnl_usdt ?? 0);
                    const openPct = parseFloat(effectiveOverall.unrealized_pnl ?? 0);
                    const pct = parseFloat(effectiveOverall.realized_pnl ?? effectiveOverall.total_pnl_percent ?? 0);
                    return `ROI: ${pct >= 0 ? '+' : ''}${pct.toFixed(2)}% | Open: ${openUsd >= 0 ? '+' : '-'}$${Math.abs(openUsd).toFixed(2)} (${openPct >= 0 ? '+' : ''}${openPct.toFixed(2)}%)`;
                  })()}
                  type={parseFloat(effectiveOverall.realized_pnl_usdt ?? effectiveOverall.total_pnl_usdt ?? effectiveOverall.total_pnl ?? 0) >= 0 ? 'bull' : 'bear'}
                  badgeText={`${effectiveOverall.total_trades || 0} Trades`}
                  icon={STAT_ICONS.pnl}
                />

                <StatCard
                  title="Win Rate Ratio"
                  value={`${effectiveOverall.win_rate ?? 0}% (${effectiveOverall.winning_trades || 0}/${effectiveOverall.total_trades || 0})`}
                  meta={`${effectiveOverall.winning_trades || 0}W / ${effectiveOverall.losing_trades || 0}L (${effectiveOverall.breakeven_trades || 0}BE)`}
                  type={parseFloat(effectiveOverall.win_rate || 0) >= 50 ? 'bull' : 'bear'}
                  badgeText="Accuracy"
                  icon={STAT_ICONS.winRate}
                />

                <StatCard
                  title="Profit Factor"
                  value={effectiveOverall.profit_factor ? parseFloat(effectiveOverall.profit_factor).toFixed(2) : '0.00'}
                  meta={(() => {
                    const expUsd = parseFloat(effectiveOverall.expectancy_usdt ?? effectiveOverall.expectancy ?? 0);
                    const expPct = parseFloat(effectiveOverall.expectancy ?? 0);
                    return `Exp: ${expUsd >= 0 ? '+' : '-'}$${Math.abs(expUsd).toFixed(2)} (${expPct >= 0 ? '+' : ''}${expPct.toFixed(2)}%) / trade`;
                  })()}
                  type="cyan"
                  badgeText="Edge"
                  icon={STAT_ICONS.pf}
                />

                <StatCard
                  title="Max Drawdown"
                  value={(() => {
                    const ddUsd = Math.abs(parseFloat(effectiveOverall.max_drawdown_usdt ?? 0));
                    const ddPct = Math.abs(parseFloat(effectiveOverall.max_drawdown ?? 0));
                    return `-$${ddUsd.toFixed(2)} (-${ddPct.toFixed(2)}%)`;
                  })()}
                  meta={(() => {
                    const winUsd = Math.abs(parseFloat(effectiveOverall.avg_win_usdt ?? effectiveOverall.avg_win ?? 0));
                    const winPct = Math.abs(parseFloat(effectiveOverall.avg_win ?? 0));
                    const lossUsd = Math.abs(parseFloat(effectiveOverall.avg_loss_usdt ?? effectiveOverall.avg_loss ?? 0));
                    const lossPct = Math.abs(parseFloat(effectiveOverall.avg_loss ?? 0));
                    return `Avg Win: +$${winUsd.toFixed(2)} (+${winPct.toFixed(2)}%) | Loss: -$${lossUsd.toFixed(2)} (-${lossPct.toFixed(2)}%)`;
                  })()}
                  type="warn"
                  badgeText="Risk Control"
                  icon={STAT_ICONS.dd}
                />

                <StatCard
                  title="Live Book Today"
                  value={`${(data?.today_live?.realized_usdt_sum ?? 0) >= 0 ? '+' : '-'}$${Math.abs(parseFloat(data?.today_live?.realized_usdt_sum ?? 0)).toFixed(2)}`}
                  meta={`${data?.today_live?.wins ?? 0}W / ${data?.today_live?.losses ?? 0}L · ${data?.today_live?.closed_count ?? 0} closed · ${(parseFloat(data?.today_live?.leveraged_pnl_sum ?? 0)).toFixed(2)}% lev`}
                  type={parseFloat(data?.today_live?.realized_usdt_sum ?? 0) >= 0 ? 'bull' : 'bear'}
                  badgeText="Live"
                  icon={STAT_ICONS.live}
                />

                <StatCard
                  title="Paper Book Today"
                  value={`${(data?.today_paper?.realized_usdt_sum ?? 0) >= 0 ? '+' : '-'}$${Math.abs(parseFloat(data?.today_paper?.realized_usdt_sum ?? 0)).toFixed(2)}`}
                  meta={`${data?.today_paper?.wins ?? 0}W / ${data?.today_paper?.losses ?? 0}L · ${data?.today_paper?.closed_count ?? 0} closed · ${(parseFloat(data?.today_paper?.leveraged_pnl_sum ?? 0)).toFixed(2)}% lev`}
                  type={parseFloat(data?.today_paper?.realized_usdt_sum ?? 0) >= 0 ? 'bull' : 'bear'}
                  badgeText="Paper"
                  icon={STAT_ICONS.paper}
                />

                <StatCard
                  title="Live Exchange Asset"
                  value={
                    balances.live?.available
                      ? `$${parseFloat(balances.live?.total_usdt ?? balances.live?.wallet_balance ?? 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
                      : (balances.live?.disabled
                        ? 'DISABLED'
                        : (balances.live?.error ? 'Exchange Error' : '$0.00'))
                  }
                  meta={
                    balances.live?.available
                      ? `Avail: $${parseFloat(balances.live?.available_usdt ?? balances.live?.available_balance ?? 0).toFixed(2)} ${balances.live?.asset || 'USDT'}${balances.live?.live_enabled === false || balances.live?.disabled ? ' | Live Book Off' : (balances.live?.orders_enabled === false ? ' | Gate Locked' : '')}`
                      : (balances.live?.disabled
                        ? 'Live trading mode disabled'
                        : (balances.live?.error ? (balances.live.error.length > 25 ? `${balances.live.error.slice(0, 22)}...` : balances.live.error) : 'Toobit Inactive'))
                  }
                  type={balances.live?.available ? 'bull' : (balances.live?.disabled ? 'neutral' : 'warn')}
                  badgeText={
                    balances.live?.available
                      ? (balances.live?.live_enabled === false || balances.live?.disabled
                        ? 'Live Book Off'
                        : (balances.live?.orders_enabled === false ? 'Live (Gate Locked)' : 'Toobit Live'))
                      : (balances.live?.disabled ? 'Live Disabled' : 'Toobit Live')
                  }
                  icon={STAT_ICONS.live}
                />

                <StatCard
                  title="Paper Margin Equity"
                  value={`$${parseFloat(balances.paper?.margin_balance ?? balances.paper?.total_usdt ?? 1000).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`}
                  meta={`Avail: $${parseFloat(balances.paper?.available_usdt ?? balances.paper?.available_balance ?? 1000).toFixed(2)} | uPnL: ${balances.paper?.unrealized_pnl >= 0 ? '+' : ''}$${parseFloat(balances.paper?.unrealized_pnl || 0).toFixed(2)}`}
                  type="neutral"
                  badgeText="Simulation"
                  icon={STAT_ICONS.paper}
                />
              </div>
            )}

            {/* Main View Content */}
            {activeView === 'overview' && (
              <div className="tab-content-smooth">
                <div className="charts-grid">
                  <EquityChart dailyData={dailyPnl} />
                  <DailyPnlChart dailyData={dailyPnl} />
                </div>

                <PositionsTable
                  positions={filteredPositions}
                  livePrices={livePrices}
                  priceDirections={priceDirections}
                  onClosePositionClick={setSelectedPositionForClose}
                  onPanicCloseClick={() => setIsPanicCloseOpen(true)}
                  closingPositionId={closingPositionId}
                />
              </div>
            )}

            {activeView === 'positions' && (
              <div className="tab-content-smooth">
                <PositionsTable
                  positions={filteredPositions}
                  livePrices={livePrices}
                  priceDirections={priceDirections}
                  onClosePositionClick={setSelectedPositionForClose}
                  onPanicCloseClick={() => setIsPanicCloseOpen(true)}
                  closingPositionId={closingPositionId}
                />
              </div>
            )}

            {activeView === 'trades' && (
              <div className="tab-content-smooth">
                <TradeHistoryTable trades={filteredTrades} />
              </div>
            )}

            {activeView === 'strategies' && (
              <div className="tab-content-smooth">
                <StrategyAnalytics
                  strategies={strategies}
                  directions={directions}
                  strategiesMeta={data?.strategies_meta}
                  selectedStrategies={strategyFilters}
                  onToggleFilterStrategy={handleToggleFilterStrategy}
                  onClearFilterStrategies={handleClearFilterStrategies}
                  onReload={handleReload}
                  addToast={addToast}
                  onOpenSettings={handleOpenSettings}
                />
              </div>
            )}

            {activeView === 'signals' && (
              <div className="tab-content-smooth">
                <ErrorBoundary fallbackTitle="Signal watch rendering error caught safely.">
                  <SignalsHub settingsToken={settingsToken} addToast={addToast} />
                </ErrorBoundary>
              </div>
            )}

            {activeView === 'logs' && (
              <div className="tab-content-smooth">
                <ErrorBoundary fallbackTitle="System Logs rendering error caught safely.">
                  <LogViewer logs={logs} activeBook={dataMode} trades={filteredTrades} />
                </ErrorBoundary>
              </div>
            )}

            {activeView === 'config' && (
              <div className="tab-content-smooth">
                <ErrorBoundary fallbackTitle="Configuration editor encountered an unexpected error.">
                  <SettingsHub
                    settingsToken={settingsToken}
                    meta={settingsMeta}
                    activeGroup={activeConfigGroup}
                    onSelectGroup={setActiveConfigGroup}
                    onMetaUpdate={setSettingsMeta}
                    onModifiedKeysChange={setModifiedConfigKeys}
                    onSaved={handleSettingsSaved}
                    onSessionExpired={handleLockApp}
                  />
                </ErrorBoundary>
              </div>
            )}
          </div>
        </main>
      </div>

      {/* Close Position Modal */}
      <ClosePositionModal
        position={selectedPositionForClose}
        isOpen={Boolean(selectedPositionForClose)}
        onClose={() => setSelectedPositionForClose(null)}
        onConfirmClose={handleConfirmClose}
        livePrice={selectedPositionForClose ? livePrices[selectedPositionForClose.symbol] : null}
        hasSettingsToken={Boolean(settingsToken)}
      />

      {/* Emergency Panic Close Modal */}
      <PanicCloseModal
        isOpen={isPanicCloseOpen}
        positions={filteredPositions}
        onClose={() => setIsPanicCloseOpen(false)}
        onConfirmPanicClose={handleConfirmPanicClose}
      />

      {/* Version Tracker & Changelog Modal */}
      <VersionModal
        isOpen={isVersionOpen}
        onClose={() => setIsVersionOpen(false)}
      />

      {/* Toast Alerts Container */}
      <div className="toast-container">
        {toasts.map((t) => (
          <div key={t.id} className={`toast ${t.type === 'error' ? 'toast-error' : 'toast-success'}`}>
            <span>{t.message}</span>
          </div>
        ))}
      </div>
    </div>
  );
};
