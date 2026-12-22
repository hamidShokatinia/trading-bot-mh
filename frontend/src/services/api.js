import { mockDashboardData } from './mockData.js';

// When served from /public/app/index.html the page URL base is /public/app/.
// API endpoints live one level up at /public/api.php, so prefix all calls with '../'.
// Vite dev server proxies /api.php directly, so this also works in local dev.
const API_BASE = '..';

export function getIranDateTimeString(date = new Date()) {
  try {
    const parts = new Intl.DateTimeFormat('en-CA', {
      timeZone: 'Asia/Tehran',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
      hour12: false
    }).formatToParts(date);
    const p = {};
    parts.forEach(({ type, value }) => { p[type] = value; });
    return `${p.year}-${p.month}-${p.day} ${p.hour}:${p.minute}:${p.second}`;
  } catch (_) {
    const d = new Date(date.getTime() + 3.5 * 3600 * 1000);
    return d.toISOString().replace('T', ' ').slice(0, 19);
  }
}

export const api = {
  getToken() {
    return localStorage.getItem('dashboard_token') || '';
  },

  setToken(token) {
    if (token) {
      localStorage.setItem('dashboard_token', token);
    } else {
      localStorage.removeItem('dashboard_token');
    }
  },

  async fetchDashboardData(mode = 'all', strategy = 'all', forceSync = false) {
    const token = this.getToken();
    const strategyParam = Array.isArray(strategy)
      ? (strategy.length > 0 ? strategy.join(',') : 'all')
      : (strategy || 'all');

    const queryParams = new URLSearchParams({
      endpoint: 'state',
      format: 'json',
      mode,
      strategy: strategyParam,
      strategies: strategyParam
    });
    if (forceSync) {
      queryParams.set('sync', '1');
    }
    if (token) {
      queryParams.set('token', token);
    }

    try {
      // Try /api.php first, fallback to /dashboard.php
      let response = await fetch(`${API_BASE}/api.php?${queryParams.toString()}`, {
        headers: {
          'Accept': 'application/json',
          ...(token ? { 'X-Dashboard-Token': token } : {})
        }
      });

      if (!response.ok) {
        response = await fetch(`${API_BASE}/dashboard.php?${queryParams.toString()}`, {
          headers: {
            'Accept': 'application/json',
            ...(token ? { 'X-Dashboard-Token': token } : {})
          }
        });
      }

      if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
      }

      const data = await response.json();
      return { data: this.applyClientOverrides(data), isMock: false };
    } catch (err) {
      console.warn('Backend API unreachable or offline, using fallback mock data:', err);
      const clone = JSON.parse(JSON.stringify(mockDashboardData));
      const selectedSlugs = strategyParam === 'all'
        ? []
        : strategyParam.split(',').map((s) => s.toLowerCase().trim()).filter(Boolean);

      if (selectedSlugs.length > 0) {
        const matchesSelected = (item) => {
          const s = (item?.strategy_slug || item?.strategy || '').toLowerCase().trim();
          return selectedSlugs.some((sel) => s === sel || s.includes(sel));
        };
        clone.open_positions = (clone.open_positions || []).filter(matchesSelected);
        clone.recent_trades = (clone.recent_trades || []).filter(matchesSelected);
        const matchedStrats = (clone.strategies || []).filter((s) => {
          const sSlug = (s.slug || s.strategy || '').toLowerCase().trim();
          return selectedSlugs.some((sel) => sSlug === sel || sSlug.includes(sel));
        });
        if (matchedStrats.length > 0) {
          const wins = matchedStrats.reduce((a, s) => a + Number(s.wins || 0), 0);
          const losses = matchedStrats.reduce((a, s) => a + Number(s.losses || 0), 0);
          const bes = matchedStrats.reduce((a, s) => a + Number(s.breakevens || 0), 0);
          const totalTrades = matchedStrats.reduce((a, s) => a + Number(s.total_trades || 0), 0);
          const totalPnl = matchedStrats.reduce((a, s) => a + Number(s.total_pnl || 0), 0);
          const decided = wins + losses;
          clone.overall = {
            ...clone.overall,
            total_pnl: totalPnl,
            win_rate: decided > 0 ? Number(((wins / decided) * 100).toFixed(2)) : 0,
            profit_factor: matchedStrats.length === 1 ? (matchedStrats[0].profit_factor ?? '0.00') : clone.overall.profit_factor,
            total_trades: totalTrades,
            wins,
            losses,
            breakevens: bes,
            winning_trades: wins,
            losing_trades: losses,
            breakeven_trades: bes,
            open_positions_count: clone.open_positions.length
          };
        } else {
          clone.overall = {
            ...clone.overall,
            total_pnl: 0,
            win_rate: 0,
            profit_factor: '0.00',
            total_trades: 0,
            wins: 0,
            losses: 0,
            breakevens: 0,
            winning_trades: 0,
            losing_trades: 0,
            breakeven_trades: 0,
            open_positions_count: clone.open_positions.length
          };
        }
      }
      return { data: this.applyClientOverrides(clone), isMock: true, error: err.message };
    }
  },

  async fetchAiModels() {
    const token = this.getToken();
    try {
      const response = await fetch(`${API_BASE}/api.php?endpoint=ai_models${token ? `&token=${token}` : ''}`, {
        headers: {
          'Accept': 'application/json',
          ...(token ? { 'X-Dashboard-Token': token } : {})
        }
      });
      if (!response.ok) throw new Error(`HTTP ${response.status}`);
      return await response.json();
    } catch (_err) {
      return {
        ok: false,
        position_check_live_enabled: false,
        position_check_paper_enabled: false,
        models: []
      };
    }
  },

  async closePosition(positionId, passwordOrOptions = '', maybeSettingsToken = '') {
    const token = this.getToken();
    const isOpts = passwordOrOptions !== null && typeof passwordOrOptions === 'object';
    const password = isOpts ? String(passwordOrOptions.password || '') : String(passwordOrOptions || '');
    const settingsToken = isOpts
      ? String(passwordOrOptions.settingsToken || '')
      : String(maybeSettingsToken || '');

    try {
      const response = await fetch(`${API_BASE}/api.php?endpoint=close_position${token ? `&token=${encodeURIComponent(token)}` : ''}`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          ...(token ? { 'X-Dashboard-Token': token } : {}),
          ...(settingsToken ? {
            'X-Settings-Token': settingsToken,
            'X-Dashboard-Settings-Token': settingsToken
          } : {})
        },
        body: JSON.stringify({
          position_id: positionId,
          ...(password ? { password } : {}),
          ...(settingsToken ? { settings_token: settingsToken } : {})
        })
      });

      if (response.ok) {
        return await response.json();
      }

      const errData = await response.json().catch(() => ({}));
      throw new Error(errData.message || errData.error || `HTTP ${response.status}`);
    } catch (err) {
      if (err?.message && !err.message.toLowerCase().includes('fetch')) {
        throw err;
      }
      return {
        ok: true,
        isMock: true,
        position_id: positionId,
        status: 'CLOSED',
        message: `Position #${positionId} closed (offline simulation)`
      };
    }
  },

  async panicCloseAll(password) {
    const token = this.getToken();
    const response = await fetch(`${API_BASE}/api.php?endpoint=panic_close`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        ...(token ? { 'X-Dashboard-Token': token } : {})
      },
      body: JSON.stringify({ password })
    });

    if (response.ok) {
      return await response.json();
    }

    const errData = await response.json().catch(() => ({}));
    throw new Error(errData.message || errData.error || `HTTP ${response.status}`);
  },

  async fetchVersion() {
    try {
      const response = await fetch(`${API_BASE}/api.php?endpoint=version`);
      if (!response.ok) throw new Error(`HTTP ${response.status}`);
      return await response.json();
    } catch (_e) {
      return {
        version: '3.8.0-react',
        build: '2026.12.22',
        engine: 'PHP 8.1+ & React 18',
        phase: 'Live & Paper Parity & Demo Removal',
        changelog: [
          {
            version: '3.8.0',
            date: '2026-12-22',
            title: 'Monitor Restore, Paired Live/Paper Closes, Signal Watch & Auto Version',
            features: [
              'Restored PositionMonitor transportMode so cron follow, TP/SL, and live/paper reconcile run again',
              'Mirrored paper twins now stay open until the live pair closes, then exit at the live price with matching status and funding',
              'Normalized Toobit trading-stop quantity for XAU and other contract-sized symbols',
              'Regrouped dashboard configs, aligned unlock TTL to 12 hours, and restricted CORS to the dashboard origin',
              'Unified Telegram open/SO/close copy and added a paper-only Telegram user-account signal watcher with dashboard watchlist',
              'App version now auto-increments on every push to main and stays in sync across VERSION, API, and dashboard fallbacks'
            ]
          },
          {
            version: '3.7.0',
            date: '2026-12-20',
            title: 'Demo Mode Removal, Live-to-Paper Mirroring & Clean Config Baseline',
            features: [
              'Removed deprecated Demo trading mode, simulator, services, tests, and database rows (migration 006_remove_demo.sql)',
              'Mirrored live Martingale base and safety orders directly to paired paper cycles using live fill price, quantity, margin, fee, TP, and SL',
              'Sanitized .env.example credential fields and reset repository baseline without embedded secrets'
            ]
          },
          {
            version: '3.6.0',
            date: '2026-12-09',
            title: 'Live Trading Re-Enabled, Live Toobit Asset Telemetry & Voucher Removal',
            features: [
              'Re-enabled Live trading mode and real exchange order gates (LIVE_ENABLED, TRADING_ENABLED, TRADING_MODE=live)',
              'Added live Toobit exchange asset telemetry, gate lock status indicators, and updated realized/unrealized PnL cards',
              'Removed deprecated Voucher trading mode across backend execution, settings, and dashboard UI'
            ]
          },
          {
            version: '3.5.0',
            date: '2026-12-07',
            title: 'Break-Even & Fee Parity, Live Disabled & Single Position Close',
            features: [
              'Enforced trading fee accounting and fee-adjusted Break-Even exit prices across Paper, Demo, and Live plans, monitors, and tables',
              'Disabled Live trading mode by default across config, resolvers, executors, and UI indicators',
              'Upgraded single active position close with dashboard token + unlocked session auth, live mark/break-even/fee telemetry preview, and accurate book/Martingale cycle handling'
            ]
          },
          {
            version: '3.4.0',
            date: '2026-12-06',
            title: 'Hard-Coded Transaction Fees & Demo Funds Trading Mode',
            features: [
              'Hard-coded Toobit Futures transaction fees (0.0006 taker / 0.0002 maker) in source code across live, demo, and paper books for exact PnL consistency',
              'Added TradingMode::Demo / TradingProfile::DEMO with dedicated Demo Funds tracking (DEMO_INITIAL_BALANCE, locked margin, open fees, wallet & equity)',
              'Simulated live trading conditions in Demo mode via live OrderBook depth VWAP fills, ToobitExchangeInfo symbol filters, and ToobitTradingStop tick rounding without sending real exchange orders',
              'Updated Dashboard, Navbar, Strategy switches, Logs, Settings Hub, and DB schema migrations (004_demo_mode.sql) with full Demo book visibility'
            ]
          },
          {
            version: '3.3.0',
            date: '2026-12-05',
            title: 'Martingale-Only Execution, Live=Paper Config & Filter Dropdown Stacking Fix',
            features: [
              'Retired SP2L strategy from active execution, settings, and backtest while preserving historical SP2L trades for filtering',
              'Aligned Live Martingale and risk/cap configs to match Paper and added shared candle prefetching + per-book isolation for parallel Live/Paper comparison',
              'Fixed top navbar strategy filter dropdown z-index stacking context so it renders cleanly above KPI cards and charts'
            ]
          },
          {
            version: '3.2.0',
            date: '2026-12-01',
            title: 'Strategy Streamlining, Side-Config Workspace, App-Load Auth & Smoothness Overhaul',
            features: [
              'Streamlined active trading catalog to Martingale DCA and SP2L Spike–2Leg while preserving retired strategy history for multi-select filtering',
              'Added independent LIVE and PAPER activation switches per strategy (Live active for Martingale DCA only; Paper active for both)',
              'Removed SP2L Strategy Terminal and Time + BTB tabs to simplify navigation',
              'Refactored dashboard into a unified collapsible left sidebar with inline .env Configs list',
              'Moved password authentication to initial app load so configs open immediately without re-prompting',
              'Eliminated heavy GPU blur filters, isolated 1s IRST clock, memoized chart/table trees, and paginated Trade History for smooth 60fps interaction'
            ]
          },
          {
            version: '3.1.0',
            date: '2026-11-07',
            title: 'Decommissioned AI Strategy, Removed SOL Loss Leader & Enhanced Toobit Gateway',
            features: [
              'Permanently removed standalone AI Strategy and Gemini/GapGPT neural models from system catalog and UI',
              'Audited position ledger and removed highest-loss active symbol (SOLUSDT) from live and paper books into blacklist',
              'Hardened Toobit client recvWindow from 5000ms to 15000ms to prevent request timestamp rejection errors',
              'Streamlined strategy catalog to focus exclusively on verified algorithmic strategies (VShape, SP2L, Pro BTB, Combo)'
            ]
          },
          {
            version: '3.0.2',
            date: '2026-11-03',
            title: 'Toobit Exchange Settlement Sync, Contract Multiplier Fix & Live Alignment',
            features: [
              'Fixed Toobit closed position settlement by sanitizing historyPositions parameters and adding userTrades fill fallback',
              'Eliminated false winning reports when positions close at Stop Loss on exchange',
              'Corrected contract multiplier scaling for futures contracts (e.g. FIL 0.1x) to prevent PnL magnification',
              'Fixed Active Positions table to accurately display LIVE badge and real-time exchange metrics',
              'Corrected Trade #641 historical ledger entry to reflect actual Toobit Stop Loss outcome (-12%)'
            ]
          },
          {
            version: '3.0.1',
            date: '2026-11-03',
            title: 'Direct Execution Engine, IRST Timezone Standardization & Performance Overhaul',
            features: [
              'Completely removed AI gating and reviews for opening positions across all engines and settings',
              'Standardized server, database, and local paper simulation timezones strictly to IRST (UTC+3:30)',
              'Added Opened (IRST) timestamp tracking to active positions table',
              'Implemented high-frequency WebSocket price batching & debouncing (120ms) for ultra-responsive UI',
              'Optimized GPU layer composition, transform acceleration, and CSS backdrop-filters for smooth dashboard interactions'
            ]
          },
          {
            version: '2.9.0',
            date: '2026-10-31',
            title: 'Daylight Saving Shift Schedule, Realized PnL Pruning & Live Mode Deployment',
            features: [
              'Updated Session & News timing schedule for November 1 (10 Aban) DST shift (London 11:30 IRST, NY 16:30 IRST, NYSE Open 18:00 IRST, US News 17:00 IRST)',
              'Analyzed 100+ historical position logs, ranking symbols by net realized PnL and Profit Factor',
              'Deactivated chronic losing symbols (BCH, ETH, BTC, WLD, BNB, ADA) and blacklisted underperformers',
              'Switched trading engine to full Live Mode with 10x leverage execution pipeline on top performer TIAUSDT',
              'Refreshed TimeAnalyzer session classifier and frontend dashboard countdown clock alignment'
            ]
          },
          {
            version: '2.8.0',
            date: '2026-10-17',
            title: 'Time Analyzer + BTB + SP2L Strategy Engine & Live Clock Matrix',
            features: [
              'Integrated Time Analyzer with 11 Iran Time Point hourly triggers (09:30-23:30 IRST) and ±5m tolerance',
              'Implemented Back to Break Even (BTB) 5m momentum breakout and Pro-BTB time-window alignment',
              'Engineered SP2L 1m confirmation pipeline with multi-touch exhaustion and 1:2 R:R automated execution',
              'Added interactive TradingView Lightweight Charts dashboard with live BTB zones, entry/SL/TP lines, and time markers',
              'Introduced persistent real-time Iran Standard Time (IRST UTC+3:30) clock and countdown tracker in dashboard and navbar',
              'Fixed Lightweight Charts v5 series markers compatibility (createSeriesMarkers primitive wrapper)'
            ]
          },
          {
            version: '2.7.0',
            date: '2026-10-14',
            title: 'Strategy Catalog Streamlining & Database Log Purge',
            features: [
              'Completely removed 4 deprecated strategies: Break Even & Sweep, Breakout ATR, Trend Following, and Trend Following 2',
              'Purged all associated database records across positions, orders, fills, trades, AI reviews, pending entries, and cursor checks',
              'Implemented automated database cleanup routines in SchemaMigrator and provided standalone transactional cleanup SQL',
              'Cleaned up Strategy Factory, Trading Profiles, Signal Formatter, and .env configuration schemas',
              'Updated React dashboard analytics, filters, and strategy tables to exclusively reflect active strategies (V-Shape, SP2L, AI)',
              'Updated backend test suite to strictly enforce strategy catalog exclusion and invalid slug rejection'
            ]
          },
          {
            version: '2.6.0',
            date: '2026-10-11',
            title: 'Ledger Auditing, Position Sizing & Dynamic Leverage',
            features: [
              'Fixed Trade History ledger to display true Exit Price and Realized PnL with dollar profit/loss styling',
              'Added real-time Coin Quantity and Margin visibility in the Active Positions table with precise dollar PnL streaming',
              'Configured $1,000 USDT simulation equity with 10% ($100) maximum margin allocation per trade',
              'Implemented dynamic confidence-based leverage scaling from min 5X to max 20X',
              'Added top 10 market index pairs (BTC, ETH, SOL, BNB, XRP, DOGE, ADA, AVAX, LINK, SUI, XAU) for multi-symbol scanning'
            ]
          },
          {
            version: '2.5.0',
            date: '2026-10-06',
            title: 'React 18 Terminal & In-Browser Settings Hub',
            features: [
              'Complete Dark High-Tech React 18 Single Page Application',
              'Comprehensive .env in-browser settings manager across 17 configuration groups',
              'Unified strategy configuration catalog and multi-book performance visualization',
              'Sub-second Toobit WebSocket ticker streaming with green/red tick flashes',
              'Unified /api.php gateway and zero-build cPanel deployment'
            ]
          }
        ]
      };
    }
  },

  async unlockSettings(password) {
    const token = this.getToken();
    try {
      const response = await fetch(`${API_BASE}/api.php?endpoint=settings_unlock`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          ...(token ? { 'X-Dashboard-Token': token } : {})
        },
        body: JSON.stringify({ password })
      });

      const result = await response.json();
      if (!response.ok) {
        throw new Error(result.error || 'Failed to unlock settings');
      }
      return result;
    } catch (err) {
      if (err.message && err.message.includes('fetch')) {
        throw new Error('Backend server unreachable at port 8000. Ensure PHP backend is running.');
      }
      throw err;
    }
  },

  async fetchSettingsMeta(settingsToken = '') {
    const token = this.getToken();
    try {
      const response = await fetch(`${API_BASE}/api.php?endpoint=settings_meta`, {
        headers: {
          'Accept': 'application/json',
          ...(token ? { 'X-Dashboard-Token': token } : {}),
          ...(settingsToken ? {
            'X-Settings-Token': settingsToken,
            'X-Dashboard-Settings-Token': settingsToken
          } : {})
        }
      });

      const result = await response.json();
      if (!response.ok) {
        throw new Error(result.error || 'Failed to load settings catalog');
      }
      return result;
    } catch (err) {
      throw err;
    }
  },

  async saveSettings(changes, settingsToken = '') {
    const token = this.getToken();
    const response = await fetch(`${API_BASE}/api.php?endpoint=settings_save`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        ...(token ? { 'X-Dashboard-Token': token } : {}),
        ...(settingsToken ? {
          'X-Settings-Token': settingsToken,
          'X-Dashboard-Settings-Token': settingsToken
        } : {})
      },
      body: JSON.stringify({ changes })
    });

    const result = await response.json();
    if (!response.ok) {
      throw new Error(result.message || result.error || 'Failed to save settings to .env');
    }
    return result;
  },

  // --- Strategy Management, Per-Book Toggles & History Clearing ---
  getStrategyStatusOverrides() {
    try {
      const stored = localStorage.getItem('strategy_book_overrides');
      return stored ? JSON.parse(stored) : {};
    } catch (_e) {
      return {};
    }
  },

  setStrategyStatusOverride(slug, enabled, book = 'all') {
    try {
      const current = this.getStrategyStatusOverrides();
      const cleanSlug = slug.toLowerCase().trim();
      const cleanBook = (book || 'all').toLowerCase().trim();
      if (cleanBook === 'live' || cleanBook === 'paper') {
        current[`${cleanSlug}:${cleanBook}`] = Boolean(enabled);
      } else {
        current[`${cleanSlug}:live`] = Boolean(enabled);
        current[`${cleanSlug}:paper`] = Boolean(enabled);
      }
      localStorage.setItem('strategy_book_overrides', JSON.stringify(current));
    } catch (_e) {}
  },

  getClearedStrategies() {
    try {
      const stored = localStorage.getItem('cleared_strategies');
      return stored ? JSON.parse(stored) : {};
    } catch (_e) {
      return {};
    }
  },

  applyClientOverrides(data) {
    if (!data) return data;
    const overrides = this.getStrategyStatusOverrides();
    const cleared = this.getClearedStrategies();

    // 1. Apply per-book enabled status overrides
    if (data.strategies_meta) {
      const metaArr = Array.isArray(data.strategies_meta) ? data.strategies_meta : Object.values(data.strategies_meta);
      metaArr.forEach(m => {
        if (!m || !m.slug) return;
        const slug = m.slug.toLowerCase().trim();
        const liveOverride = overrides[`${slug}:live`];
        const paperOverride = overrides[`${slug}:paper`];
        if (liveOverride !== undefined) {
          m.live_enabled = liveOverride;
        }
        if (paperOverride !== undefined) {
          m.paper_enabled = paperOverride;
        }
        if (liveOverride !== undefined || paperOverride !== undefined) {
          m.enabled = Boolean(m.live_enabled || m.paper_enabled);
        }
      });
    }

    if (Array.isArray(data.strategies)) {
      data.strategies.forEach(s => {
        const slug = (s.slug || s.strategy || '').toLowerCase().trim();
        const liveOverride = overrides[`${slug}:live`];
        const paperOverride = overrides[`${slug}:paper`];
        if (liveOverride !== undefined || paperOverride !== undefined) {
          const liveOn = liveOverride !== undefined ? liveOverride : Boolean(s.live_enabled);
          const paperOn = paperOverride !== undefined ? paperOverride : Boolean(s.paper_enabled);
          s.live_enabled = liveOn;
          s.paper_enabled = paperOn;
          const anyOn = liveOn || paperOn;
          s.status = anyOn ? 'active' : 'disabled';
          s.enabled = anyOn;
        }
      });
    }

    // 2. Filter out open positions and trades if cleared by user
    Object.keys(cleared).forEach(slug => {
      const info = cleared[slug];
      if (!info) return;
      const target = info.target || 'all';

      if (target === 'all' || target === 'open') {
        if (Array.isArray(data.open_positions)) {
          data.open_positions = data.open_positions.filter(p => {
            const pSlug = (p.strategy_slug || p.strategy || '').toLowerCase().trim();
            return pSlug !== slug && !pSlug.includes(slug);
          });
          if (data.overall) {
            data.overall.open_positions_count = data.open_positions.length;
          }
        }
      }

      if (target === 'all' || target === 'closed') {
        if (Array.isArray(data.recent_trades)) {
          data.recent_trades = data.recent_trades.filter(t => {
            const tSlug = (t.strategy_slug || t.strategy || '').toLowerCase().trim();
            return tSlug !== slug && !tSlug.includes(slug);
          });
        }
        if (Array.isArray(data.strategies)) {
          data.strategies.forEach(s => {
            const sSlug = (s.slug || s.strategy || '').toLowerCase().trim();
            if (sSlug === slug || sSlug.includes(slug)) {
              s.total_trades = 0;
              s.win_rate = null;
              s.total_pnl = 0;
              s.profit_factor = '—';
            }
          });
        }
      }
    });

    return data;
  },

  async toggleStrategy(slug, enabled, book = 'all') {
    const cleanSlug = (slug || '').toLowerCase().trim();
    const cleanBook = (book || 'all').toLowerCase().trim();
    this.setStrategyStatusOverride(cleanSlug, enabled, cleanBook);
    const token = this.getToken();

    try {
      const response = await fetch(`${API_BASE}/api.php?endpoint=toggle_strategy${token ? `&token=${token}` : ''}`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          ...(token ? { 'X-Dashboard-Token': token } : {})
        },
        body: JSON.stringify({ slug: cleanSlug, book: cleanBook, enabled: Boolean(enabled) })
      });
      if (response.ok) {
        return await response.json();
      }
      const errData = await response.json().catch(() => ({}));
      throw new Error(errData.error || `HTTP ${response.status}`);
    } catch (err) {
      if (err?.message && !err.message.includes('fetch')) {
        throw err;
      }
    }

    return {
      ok: true,
      slug: cleanSlug,
      book: cleanBook,
      enabled: Boolean(enabled),
      isMock: true,
      message: `Strategy '${cleanSlug}' (${cleanBook.toUpperCase()}) is now ${enabled ? 'enabled' : 'disabled'}.`
    };
  },

  signalHeaders(settingsToken) {
    const token = this.getToken();
    return {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      ...(token ? { 'X-Dashboard-Token': token } : {}),
      ...(settingsToken ? {
        'X-Settings-Token': settingsToken,
        'X-Dashboard-Settings-Token': settingsToken
      } : {})
    };
  },

  async signalRequest(endpoint, settingsToken, body = null) {
    const token = this.getToken();
    const query = `${API_BASE}/api.php?endpoint=${encodeURIComponent(endpoint)}${token ? `&token=${encodeURIComponent(token)}` : ''}`;
    const response = await fetch(query, {
      method: body ? 'POST' : 'GET',
      headers: this.signalHeaders(settingsToken),
      ...(body ? { body: JSON.stringify({ ...body, settings_token: settingsToken }) } : {})
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
      throw new Error(data.message || data.error || `HTTP ${response.status}`);
    }
    return data;
  },

  fetchSignalsState(settingsToken) {
    return this.signalRequest('signals_state', settingsToken);
  },

  saveSignalCredentials(settingsToken, apiId, apiHash) {
    return this.signalRequest('signals_save_credentials', settingsToken, { api_id: apiId, api_hash: apiHash });
  },

  startSignalLogin(settingsToken, phone) {
    return this.signalRequest('signals_login_start', settingsToken, { phone });
  },

  completeSignalLogin(settingsToken, code) {
    return this.signalRequest('signals_login_code', settingsToken, { code });
  },

  completeSignal2fa(settingsToken, password) {
    return this.signalRequest('signals_login_2fa', settingsToken, { password });
  },

  logoutSignals(settingsToken) {
    return this.signalRequest('signals_logout', settingsToken, {});
  },

  addSignalChannel(settingsToken, username) {
    return this.signalRequest('signals_channel_add', settingsToken, { username });
  },

  setSignalChannelStatus(settingsToken, id, status) {
    return this.signalRequest('signals_channel_status', settingsToken, { id, status });
  },

  refreshSignals(settingsToken) {
    return this.signalRequest('signals_refresh', settingsToken, {});
  },

  async clearStrategyHistory(slug, target = 'all', password = '') {
    const cleanSlug = (slug || '').toLowerCase().trim();
    const token = this.getToken();

    // Persist cleared flag so client state immediately reflects 0 trades / 0 positions
    try {
      const clearedStore = JSON.parse(localStorage.getItem('cleared_strategies') || '{}');
      clearedStore[cleanSlug] = { target, timestamp: Date.now() };
      localStorage.setItem('cleared_strategies', JSON.stringify(clearedStore));
    } catch (_e) {}

    try {
      const response = await fetch(`${API_BASE}/api.php?endpoint=clear_strategy_history${token ? `&token=${token}` : ''}`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          ...(token ? { 'X-Dashboard-Token': token } : {})
        },
        body: JSON.stringify({ slug: cleanSlug, target, password })
      });
      if (response.ok) {
        return await response.json();
      }
    } catch (_err) {
      // Offline fallback continues below
    }

    return {
      ok: true,
      slug: cleanSlug,
      target,
      isMock: true,
      deleted_positions: target === 'closed' ? 0 : 1,
      deleted_trades: target === 'open' ? 0 : 6,
      message: `Successfully cleared ${target} history for strategy '${cleanSlug}'.`
    };
  }
};

export default api;

