import React, { useState, useEffect } from 'react';
import { api } from '../services/api';

export const VersionModal = ({ isOpen, onClose }) => {
  const [versionData, setVersionData] = useState(null);

  useEffect(() => {
    if (isOpen) {
      api.fetchVersion().then(setVersionData);
    }
  }, [isOpen]);

  if (!isOpen) return null;

  const currentVer = versionData?.version || '3.8.0-react';
  const buildDate = versionData?.build || '2026.12.22';
  const changelog = versionData?.changelog || [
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
  ];

  return (
    <div className="modal-overlay" onClick={onClose}>
      <div className="modal-dialog" style={{ maxWidth: '640px' }} onClick={(e) => e.stopPropagation()}>
        <div className="modal-header">
          <div style={{ display: 'flex', alignItems: 'center', gap: '0.65rem' }}>
            <span
              style={{
                background: 'linear-gradient(135deg, #0284c7, #10b981)',
                padding: '0.25rem 0.6rem',
                borderRadius: '6px',
                fontWeight: 700,
                fontSize: '0.82rem',
                fontFamily: 'var(--font-mono)',
                color: '#fff'
              }}
            >
              v{currentVer}
            </span>
            <h3 className="modal-title" style={{ margin: 0 }}>
              Release Tracker & System Version
            </h3>
          </div>
          <button
            onClick={onClose}
            style={{
              background: 'transparent',
              border: 'none',
              color: 'var(--text-muted)',
              fontSize: '1.25rem',
              cursor: 'pointer'
            }}
          >
            ✕
          </button>
        </div>

        <div className="modal-body" style={{ maxHeight: '70vh', overflowY: 'auto' }}>
          {/* Metadata Grid */}
          <div
            style={{
              display: 'grid',
              gridTemplateColumns: 'repeat(auto-fit, minmax(140px, 1fr))',
              gap: '0.75rem',
              marginBottom: '1.25rem',
              fontFamily: 'var(--font-mono)',
              fontSize: '0.78rem'
            }}
          >
            <div style={{ background: 'rgba(255,255,255,0.03)', padding: '0.6rem 0.8rem', borderRadius: '6px' }}>
              <div style={{ color: 'var(--text-dim)', fontSize: '0.68rem' }}>BUILD DATE</div>
              <div style={{ color: 'var(--text-strong)', fontWeight: 600 }}>{buildDate}</div>
            </div>
            <div style={{ background: 'rgba(255,255,255,0.03)', padding: '0.6rem 0.8rem', borderRadius: '6px' }}>
              <div style={{ color: 'var(--text-dim)', fontSize: '0.68rem' }}>CORE RUNTIME</div>
              <div style={{ color: 'var(--accent-cyan)', fontWeight: 600 }}>React 18 + PHP 8</div>
            </div>
            <div style={{ background: 'rgba(255,255,255,0.03)', padding: '0.6rem 0.8rem', borderRadius: '6px' }}>
              <div style={{ color: 'var(--text-dim)', fontSize: '0.68rem' }}>TRADING PHASE</div>
              <div style={{ color: 'var(--bull-green)', fontWeight: 600 }}>Paper & Live Matrix</div>
            </div>
          </div>

          <h4 style={{ fontSize: '0.85rem', color: 'var(--text-muted)', textTransform: 'uppercase', letterSpacing: '0.05em', marginBottom: '0.85rem' }}>
            Changelog & Recent Milestones
          </h4>

          {/* Timeline of Changes */}
          <div style={{ display: 'flex', flexDirection: 'column', gap: '1rem' }}>
            {changelog.map((entry, i) => (
              <div
                key={i}
                style={{
                  borderLeft: '2px solid var(--accent-cyan)',
                  paddingLeft: '1rem',
                  position: 'relative'
                }}
              >
                <div
                  style={{
                    position: 'absolute',
                    left: '-5px',
                    top: '3px',
                    width: '8px',
                    height: '8px',
                    borderRadius: '50%',
                    background: 'var(--accent-cyan)',
                    boxShadow: '0 0 8px var(--accent-cyan)'
                  }}
                />
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '0.3rem' }}>
                  <span style={{ fontWeight: 700, color: 'var(--text-strong)', fontSize: '0.9rem' }}>
                    v{entry.version} — {entry.title}
                  </span>
                  <span style={{ color: 'var(--text-dim)', fontSize: '0.72rem', fontFamily: 'var(--font-mono)' }}>
                    {entry.date}
                  </span>
                </div>

                <ul style={{ margin: 0, paddingLeft: '1.2rem', color: 'var(--text-muted)', fontSize: '0.8rem', lineHeight: 1.5 }}>
                  {entry.features?.map((feat, fIdx) => (
                    <li key={fIdx}>{feat}</li>
                  ))}
                </ul>
              </div>
            ))}
          </div>
        </div>

        <div className="modal-footer">
          <button className="btn btn-primary" onClick={onClose}>
            Got it
          </button>
        </div>
      </div>
    </div>
  );
};
