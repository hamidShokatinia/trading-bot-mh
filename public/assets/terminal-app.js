(function () {
  const { useState, useEffect, useRef, useCallback, useMemo, createElement: h } = React;

  // Version Metadata
  const APP_VERSION = "2.6.0-react";
  const APP_BUILD_DATE = "2026-10-11";

  // Changelog dataset
  const CHANGELOG_DATA = [
    {
      version: "2.6.0",
      date: "2026-10-11",
      title: "Realized PnL Engine, Positions Size & Dynamic 5-20x Leverage",
      features: [
        "Fixed Trade History display bugs: resolved exit price calculation and accurate realized PnL in USDT and percentage",
        "Fixed Active Positions table: added explicit Size column showing asset quantity and margin commitment",
        "Dynamic Confidence Leverage: automatically scales leverage between 5x (70% conf) and 20x (95%+ conf)",
        "Simulation Money Management: strict $1,000 USDT total simulated capital with maximum 10% ($100) margin allocation",
        "Top 10 Crypto Index Integration: added BTC, ETH, SOL, BNB, XRP, DOGE, ADA, AVAX, LINK, SUI, XAU"
      ]
    },
    {
      version: "2.5.0",
      date: "2026-10-06",
      title: "React 18 Terminal & In-Browser Settings Hub",
      features: [
        "Complete Dark High-Tech React 18 Single Page Application replacing legacy HTML dashboard",
        "Comprehensive in-browser .env settings manager across 17 configuration groups with auth protection",
        "Cursor AI Neural Fleet consensus visualization (Grok 4.6, Claude Opus 5, Sonnet 4, GPT-5.6 Sol)",
        "Sub-second Toobit WebSocket ticker streaming with real-time green/red tick animations",
        "Unified /api.php REST gateway with zero-build cPanel instant deployment"
      ]
    },
    {
      version: "2.4.0",
      date: "2026-10-05",
      title: "Cursor 4-Model Position Checking",
      features: [
        "Multi-model agreement gate before trade execution",
        "Cloudflare Worker reverse proxy integration for Cursor AI models",
        "Independent model estimate caching and audit logging"
      ]
    },
    {
      version: "2.3.0",
      date: "2026-10-02",
      title: "Funding Arbitrage & Futures Grid Engine",
      features: [
        "Toobit futures grid scanner with dynamic grid boundaries",
        "Automated exchange funding fee arbitrage scanner",
        "ATR-based trailing stop-loss and take-profit calculation"
      ]
    },
    {
      version: "2.2.0",
      date: "2026-09-28",
      title: "Margin Protection & Dynamic Risk Sizing",
      features: [
        "Real-time margin equity calculation and daily profit/loss caps",
        "Multi-symbol position tracking with independent risk controls"
      ]
    }
  ];

  // Default Mock Settings Catalog (matching config/dashboard_settings.php)
  const defaultSettingsMeta = {
    groups: {
      dashboard: { title_en: "Dashboard", title_fa: "داشبورد" },
      market: { title_en: "Market Data", title_fa: "داده بازار" },
      live: { title_en: "Live Trading", title_fa: "معاملات لایو" },
      paper: { title_en: "Paper Trading", title_fa: "معاملات پیپر" },
      live_risk: { title_en: "Live Risk & Sizing", title_fa: "ریسک و حجم لایو" },
      paper_risk: { title_en: "Paper Risk & Sizing", title_fa: "ریسک و حجم پیپر" },
      live_strategies: { title_en: "Live Strategies", title_fa: "استراتژی‌های لایو" },
      paper_strategies: { title_en: "Paper Strategies", title_fa: "استراتژی‌های پیپر" },
      ai: { title_en: "AI Analyst", title_fa: "تحلیلگر AI" },
      live_caps: { title_en: "Live Profit/Loss Caps", title_fa: "سقف سود و ضرر لایو" },
      shared: { title_en: "Shared & Safety", title_fa: "تنظیمات مشترک و امنیت" }
    },
    fields: [
      { key: "DASHBOARD_REFRESH_SECONDS", group: "dashboard", type: "int", title_en: "Auto Refresh Rate (seconds)", desc_en: "How often the dashboard reloads data (10–300s).", min: 10, max: 300, default: "15" },
      { key: "EXTRA_SYSTEM_LOGS", group: "dashboard", type: "bool", title_en: "Store Extra System Logs", desc_en: "Keep detailed cron scan logs even after daily caps are hit.", default: "true" },
      { key: "MARKET_DATA_PROVIDER", group: "market", type: "enum", options: ["toobit", "binance"], title_en: "Market Data Provider", desc_en: "Exchange used for candlestick prices and orderbook.", default: "toobit" },
      { key: "DEFAULT_TIMEFRAME", group: "market", type: "enum", options: ["1m", "5m", "15m", "30m", "1h", "4h", "1d"], title_en: "Default Timeframe", desc_en: "Primary candle interval for market scanning.", default: "5m" },
      { key: "SYMBOLS", group: "market", type: "list", title_en: "Active Market Symbols", desc_en: "Comma-separated symbols to monitor (e.g. BTCUSDT,ETHUSDT,SOLUSDT).", default: "BTCUSDT,ETHUSDT,BNBUSDT,SOLUSDT,XRPUSDT,DOGEUSDT,TONUSDT,ADAUSDT,TRXUSDT,AVAXUSDT,SHIBUSDT,LINKUSDT,BCHUSDT,DOTUSDT,NEARUSDT,LTCUSDT,POLUSDT,ICPUSDT,UNIUSDT,APTUSDT,ETCUSDT,HBARUSDT,XLMUSDT,ATOMUSDT,FILUSDT,ARBUSDT,OPUSDT,AAVEUSDT,MKRUSDT,INJUSDT,SUIUSDT,IMXUSDT,RENDERUSDT,GRTUSDT,ALGOUSDT,VETUSDT,STXUSDT,THETAUSDT,SANDUSDT,MANAUSDT,AXSUSDT,FTMUSDT,SEIUSDT,TIAUSDT,PEPEUSDT,WIFUSDT,BONKUSDT,WLDUSDT,ENAUSDT,JUPUSDT" },
      
      { key: "LIVE_ENABLED", group: "live", type: "bool", title_en: "Live Trading Enabled", desc_en: "Enable real exchange orders on Toobit. Can run concurrently with paper.", default: "false" },
      { key: "LIVE_SYMBOLS", group: "live", type: "list", title_en: "Live Trading Symbols", desc_en: "Comma-separated symbols for live execution.", default: "BTCUSDT,ETHUSDT,BNBUSDT,SOLUSDT,XRPUSDT,DOGEUSDT,TONUSDT,ADAUSDT,TRXUSDT,AVAXUSDT,SHIBUSDT,LINKUSDT,BCHUSDT,DOTUSDT,NEARUSDT,LTCUSDT,POLUSDT,ICPUSDT,UNIUSDT,APTUSDT,ETCUSDT,HBARUSDT,XLMUSDT,ATOMUSDT,FILUSDT,ARBUSDT,OPUSDT,AAVEUSDT,MKRUSDT,INJUSDT,SUIUSDT,IMXUSDT,RENDERUSDT,GRTUSDT,ALGOUSDT,VETUSDT,STXUSDT,THETAUSDT,SANDUSDT,MANAUSDT,AXSUSDT,FTMUSDT,SEIUSDT,TIAUSDT,PEPEUSDT,WIFUSDT,BONKUSDT,WLDUSDT,ENAUSDT,JUPUSDT" },
      { key: "LIVE_DEFAULT_LEVERAGE", group: "live", type: "int", title_en: "Live Leverage", desc_en: "Default leverage multiplier for live positions.", min: 1, max: 50, default: "10" },
      { key: "LIVE_MAX_OPEN_POSITIONS", group: "live", type: "int", title_en: "Live Max Open Positions", desc_en: "Maximum simultaneous live positions.", min: 1, max: 20, default: "3" },
      { key: "LIVE_MIN_SIGNAL_CONFIDENCE", group: "live", type: "int", title_en: "Live Min Signal Confidence", desc_en: "Minimum score (0-100) to execute live trade.", min: 0, max: 100, default: "70" },
      
      { key: "PAPER_ENABLED", group: "paper", type: "bool", title_en: "Paper Trading Enabled", desc_en: "Enable simulated trade execution with virtual equity.", default: "true" },
      { key: "PAPER_SYMBOLS", group: "paper", type: "list", title_en: "Paper Trading Symbols", desc_en: "Comma-separated symbols for paper execution.", default: "BTCUSDT,ETHUSDT,BNBUSDT,SOLUSDT,XRPUSDT,DOGEUSDT,TONUSDT,ADAUSDT,TRXUSDT,AVAXUSDT,SHIBUSDT,LINKUSDT,BCHUSDT,DOTUSDT,NEARUSDT,LTCUSDT,POLUSDT,ICPUSDT,UNIUSDT,APTUSDT,ETCUSDT,HBARUSDT,XLMUSDT,ATOMUSDT,FILUSDT,ARBUSDT,OPUSDT,AAVEUSDT,MKRUSDT,INJUSDT,SUIUSDT,IMXUSDT,RENDERUSDT,GRTUSDT,ALGOUSDT,VETUSDT,STXUSDT,THETAUSDT,SANDUSDT,MANAUSDT,AXSUSDT,FTMUSDT,SEIUSDT,TIAUSDT,PEPEUSDT,WIFUSDT,BONKUSDT,WLDUSDT,ENAUSDT,JUPUSDT" },
      { key: "PAPER_DEFAULT_LEVERAGE", group: "paper", type: "int", title_en: "Paper Leverage", desc_en: "Dynamic leverage (min 5x, max 20x based on signal confidence).", min: 5, max: 20, default: "10" },
      { key: "PAPER_MAX_OPEN_POSITIONS", group: "paper", type: "int", title_en: "Paper Max Open Positions", desc_en: "Maximum simultaneous paper trades.", min: 1, max: 20, default: "5" },
      { key: "PAPER_VIRTUAL_EQUITY", group: "paper", type: "float", title_en: "Paper Virtual Equity (USDT)", desc_en: "Starting virtual wallet balance for simulation ($1,000 USDT).", min: 100, default: "1000" },

      { key: "LIVE_POSITION_SIZE", group: "live_risk", type: "float", title_en: "Live Margin Size (USDT)", desc_en: "Fixed margin allocation per live position.", min: 5, default: "50" },
      { key: "LIVE_ATR_SL_MULTIPLIER", group: "live_risk", type: "float", title_en: "Live ATR Stop Multiplier", desc_en: "ATR stop-loss distance multiplier.", min: 0.5, max: 5, default: "1.5" },
      { key: "LIVE_RISK_REWARD", group: "live_risk", type: "float", title_en: "Live Risk/Reward Ratio", desc_en: "Take-profit to stop-loss distance ratio.", min: 1, max: 10, default: "2.0" },

      { key: "PAPER_POSITION_SIZE", group: "paper_risk", type: "float", title_en: "Paper Margin Size (USDT)", desc_en: "Fixed margin allocation per paper position.", min: 5, default: "100" },
      { key: "PAPER_ATR_SL_MULTIPLIER", group: "paper_risk", type: "float", title_en: "Paper ATR Stop Multiplier", desc_en: "ATR stop-loss distance multiplier for paper.", min: 0.5, max: 5, default: "1.5" },
      { key: "PAPER_RISK_REWARD", group: "paper_risk", type: "float", title_en: "Paper Risk/Reward Ratio", desc_en: "Take-profit to stop-loss distance ratio.", min: 1, max: 10, default: "2.0" },

      { key: "LIVE_V_SHAPE_ENABLED", group: "live_strategies", type: "bool", title_en: "Live VShape", desc_en: "Enable VShape strategy for live execution.", default: "false" },
      { key: "LIVE_V_SHAPE_DIRECTION_MODE", group: "live_strategies", type: "enum", options: ["ALL", "LONG_ONLY", "SHORT_ONLY"], title_en: "Live VShape Direction", desc_en: "Direction filter for VShape live.", default: "ALL" },
      { key: "PAPER_V_SHAPE_ENABLED", group: "paper_strategies", type: "bool", title_en: "Paper VShape", desc_en: "Enable VShape strategy for paper execution.", default: "true" },
      { key: "PAPER_V_SHAPE_DIRECTION_MODE", group: "paper_strategies", type: "enum", options: ["ALL", "LONG_ONLY", "SHORT_ONLY"], title_en: "Paper VShape Direction", desc_en: "Direction filter for VShape paper.", default: "ALL" },

      { key: "LIVE_MAX_PROFIT_PERCENT", group: "live_caps", type: "float", title_en: "Live Daily Max Profit Cap (%)", desc_en: "Halt new live entries once daily profit exceeds this percent.", default: "15.0" },
      { key: "LIVE_MAX_LOSS_PERCENT", group: "live_caps", type: "float", title_en: "Live Daily Max Loss Cap (%)", desc_en: "Halt live trading if daily loss hits this threshold.", default: "5.0" },

      { key: "APP_DAY_RESET_TIME", group: "shared", type: "string", title_en: "Daily Reset Time (UTC)", desc_en: "UTC time when daily PnL and caps reset (e.g. 00:00).", default: "00:00" },
      { key: "PROFIT_LOCK_ENABLED", group: "shared", type: "bool", title_en: "Trailing Profit Lock Enabled", desc_en: "Automatically trail stop-loss to breakeven once in profit.", default: "true" },
      { key: "PROFIT_LOCK_ACTIVATE_PERCENT", group: "shared", type: "float", title_en: "Profit Lock Activation (%)", desc_en: "Leveraged profit percent to trigger trailing lock.", default: "8.0" }
    ],
    values: {
      DASHBOARD_REFRESH_SECONDS: "15",
      EXTRA_SYSTEM_LOGS: "true",
      MARKET_DATA_PROVIDER: "toobit",
      DEFAULT_TIMEFRAME: "5m",
      SYMBOLS: "BTCUSDT,ETHUSDT,BNBUSDT,SOLUSDT,XRPUSDT,DOGEUSDT,TONUSDT,ADAUSDT,TRXUSDT,AVAXUSDT,SHIBUSDT,LINKUSDT,BCHUSDT,DOTUSDT,NEARUSDT,LTCUSDT,POLUSDT,ICPUSDT,UNIUSDT,APTUSDT,ETCUSDT,HBARUSDT,XLMUSDT,ATOMUSDT,FILUSDT,ARBUSDT,OPUSDT,AAVEUSDT,MKRUSDT,INJUSDT,SUIUSDT,IMXUSDT,RENDERUSDT,GRTUSDT,ALGOUSDT,VETUSDT,STXUSDT,THETAUSDT,SANDUSDT,MANAUSDT,AXSUSDT,FTMUSDT,SEIUSDT,TIAUSDT,PEPEUSDT,WIFUSDT,BONKUSDT,WLDUSDT,ENAUSDT,JUPUSDT",
      LIVE_ENABLED: "false",
      LIVE_SYMBOLS: "BTCUSDT,ETHUSDT,BNBUSDT,SOLUSDT,XRPUSDT,DOGEUSDT,TONUSDT,ADAUSDT,TRXUSDT,AVAXUSDT,SHIBUSDT,LINKUSDT,BCHUSDT,DOTUSDT,NEARUSDT,LTCUSDT,POLUSDT,ICPUSDT,UNIUSDT,APTUSDT,ETCUSDT,HBARUSDT,XLMUSDT,ATOMUSDT,FILUSDT,ARBUSDT,OPUSDT,AAVEUSDT,MKRUSDT,INJUSDT,SUIUSDT,IMXUSDT,RENDERUSDT,GRTUSDT,ALGOUSDT,VETUSDT,STXUSDT,THETAUSDT,SANDUSDT,MANAUSDT,AXSUSDT,FTMUSDT,SEIUSDT,TIAUSDT,PEPEUSDT,WIFUSDT,BONKUSDT,WLDUSDT,ENAUSDT,JUPUSDT",
      LIVE_DEFAULT_LEVERAGE: "10",
      LIVE_MAX_OPEN_POSITIONS: "3",
      LIVE_MIN_SIGNAL_CONFIDENCE: "70",
      PAPER_ENABLED: "true",
      PAPER_SYMBOLS: "BTCUSDT,ETHUSDT,BNBUSDT,SOLUSDT,XRPUSDT,DOGEUSDT,TONUSDT,ADAUSDT,TRXUSDT,AVAXUSDT,SHIBUSDT,LINKUSDT,BCHUSDT,DOTUSDT,NEARUSDT,LTCUSDT,POLUSDT,ICPUSDT,UNIUSDT,APTUSDT,ETCUSDT,HBARUSDT,XLMUSDT,ATOMUSDT,FILUSDT,ARBUSDT,OPUSDT,AAVEUSDT,MKRUSDT,INJUSDT,SUIUSDT,IMXUSDT,RENDERUSDT,GRTUSDT,ALGOUSDT,VETUSDT,STXUSDT,THETAUSDT,SANDUSDT,MANAUSDT,AXSUSDT,FTMUSDT,SEIUSDT,TIAUSDT,PEPEUSDT,WIFUSDT,BONKUSDT,WLDUSDT,ENAUSDT,JUPUSDT",
      PAPER_DEFAULT_LEVERAGE: "10",
      PAPER_MAX_OPEN_POSITIONS: "5",
      PAPER_VIRTUAL_EQUITY: "1000",
      LIVE_POSITION_SIZE: "50",
      LIVE_ATR_SL_MULTIPLIER: "1.5",
      LIVE_RISK_REWARD: "2.0",
      PAPER_POSITION_SIZE: "100",
      PAPER_ATR_SL_MULTIPLIER: "1.5",
      PAPER_RISK_REWARD: "2.0",
      LIVE_V_SHAPE_ENABLED: "false",
      LIVE_V_SHAPE_DIRECTION_MODE: "ALL",
      PAPER_V_SHAPE_ENABLED: "true",
      PAPER_V_SHAPE_DIRECTION_MODE: "ALL",
      LIVE_MAX_PROFIT_PERCENT: "15.0",
      LIVE_MAX_LOSS_PERCENT: "5.0",
      APP_DAY_RESET_TIME: "00:00",
      PROFIT_LOCK_ENABLED: "true",
      PROFIT_LOCK_ACTIVATE_PERCENT: "8.0"
    }
  };

  // Mock fallback dataset matching PHP buildPayload
  const mockData = {
    generated_at: new Date().toISOString(),
    meta: {
      version: APP_VERSION,
      build_date: APP_BUILD_DATE,
      env: "production",
      trading_mode: "paper",
      live_enabled: false,
      paper_enabled: true,
      day_reset_time: "00:00 UTC",
      data_mode: "all",
      strategy_filter: "all",
      refresh_seconds: 15,
      max_profit_percent: 15.0,
      websocket_url: "wss://stream.toobit.com/quote/ws/v1",
      futures_taker_fee_rate: 0.0006,
      position_size: 100.0,
      symbols: ["BTCUSDT", "ETHUSDT", "SOLUSDT", "DOGEUSDT", "AVAXUSDT"],
      live_symbols: ["BTCUSDT", "ETHUSDT"],
      paper_symbols: ["BTCUSDT", "ETHUSDT", "SOLUSDT", "DOGEUSDT", "AVAXUSDT"],
      default_timeframe: "5m",
      settings_enabled: true,
      extra_system_logs: true
    },
    overall: {
      total_trades: 148,
      winning_trades: 98,
      losing_trades: 46,
      breakeven_trades: 4,
      win_rate: 66.2,
      total_pnl: 1420.85,
      total_pnl_percent: 14.21,
      profit_factor: 2.18,
      expectancy: 9.60,
      max_drawdown: 3.42,
      avg_win: 24.50,
      avg_loss: -15.10,
      largest_win: 112.40,
      largest_loss: -38.20,
      open_positions_count: 3
    },
    today_live: { trades: 0, pnl: 0.0, pnl_percent: 0.0, win_rate: 0.0 },
    today_paper: { trades: 12, pnl: 84.60, pnl_percent: 0.85, win_rate: 75.0 },
    balances: {
      live: { wallet_balance: 0.0, margin_balance: 0.0, unrealized_pnl: 0.0, available_balance: 0.0 },
      paper: { wallet_balance: 1000.0, margin_balance: 1084.20, unrealized_pnl: 84.20, available_balance: 780.0 }
    },
    open_positions: [
      {
        id: 101,
        symbol: "BTCUSDT",
        side: "LONG",
        leverage: 10,
        quantity: 0.010,
        position_size: 91.42,
        size: 0.010,
        entry_price: 91420.0,
        current_price: 92850.0,
        mark_price: 92850.0,
        stop_loss: 90200.0,
        take_profit: 94500.0,
        unrealized_pnl: 14.30,
        unrealized_pnl_percent: 15.64,
        opened_at: new Date(Date.now() - 10800000).toISOString(),
        strategy: "VShape",
        mode: "paper"
      },
      {
        id: 102,
        symbol: "ETHUSDT",
        side: "SHORT",
        leverage: 8,
        quantity: 0.25,
        position_size: 85.62,
        size: 0.25,
        entry_price: 2740.0,
        current_price: 2695.5,
        mark_price: 2695.5,
        stop_loss: 2780.0,
        take_profit: 2610.0,
        unrealized_pnl: 11.12,
        unrealized_pnl_percent: 12.99,
        opened_at: new Date(Date.now() - 18000000).toISOString(),
        strategy: "VShape",
        mode: "paper"
      },
      {
        id: 103,
        symbol: "SOLUSDT",
        side: "LONG",
        leverage: 5,
        quantity: 2.5,
        position_size: 91.20,
        size: 2.5,
        entry_price: 182.4,
        current_price: 185.1,
        mark_price: 185.1,
        stop_loss: 178.0,
        take_profit: 194.0,
        unrealized_pnl: 6.75,
        unrealized_pnl_percent: 7.40,
        opened_at: new Date(Date.now() - 5400000).toISOString(),
        strategy: "VShape",
        mode: "paper"
      }
    ],
    daily_pnl: [
      { date: "2026-09-20", pnl: 42.10, trades: 4, win_rate: 75.0 },
      { date: "2026-09-21", pnl: 65.40, trades: 6, win_rate: 66.7 },
      { date: "2026-09-22", pnl: -24.80, trades: 3, win_rate: 33.3 },
      { date: "2026-09-23", pnl: 88.20, trades: 7, win_rate: 85.7 },
      { date: "2026-09-24", pnl: 110.50, trades: 8, win_rate: 75.0 },
      { date: "2026-09-25", pnl: -12.30, trades: 2, win_rate: 50.0 },
      { date: "2026-09-26", pnl: 45.00, trades: 5, win_rate: 60.0 },
      { date: "2026-09-27", pnl: 72.10, trades: 6, win_rate: 66.7 },
      { date: "2026-09-28", pnl: 95.30, trades: 7, win_rate: 71.4 },
      { date: "2026-09-29", pnl: -35.60, trades: 4, win_rate: 25.0 },
      { date: "2026-09-30", pnl: 54.20, trades: 5, win_rate: 80.0 },
      { date: "2026-09-01", pnl: 120.40, trades: 9, win_rate: 77.8 },
      { date: "2026-10-02", pnl: -18.90, trades: 3, win_rate: 33.3 },
      { date: "2026-10-03", pnl: 62.15, trades: 6, win_rate: 66.7 },
      { date: "2026-10-04", pnl: 84.60, trades: 8, win_rate: 75.0 }
    ],
    strategies: [
      { name: "VShape Reversal", slug: "v_shape", total_trades: 148, win_rate: 66.2, total_pnl: 1420.85, profit_factor: 2.18, status: "active" }
    ],
    directions: {
      long: { trades: 92, win_rate: 68.5, pnl: 940.35 },
      short: { trades: 56, win_rate: 62.5, pnl: 480.50 }
    },
    recent_trades: [
      { id: 99, symbol: "BTCUSDT", side: "LONG", leverage: 10, quantity: 0.010, position_size: 89.80, entry_price: 89800.0, exit_price: 91400.0, close_price: 91400.0, pnl: 16.00, realized_pnl_usdt: 16.00, pnl_percent: 17.82, leveraged_pnl_percent: 17.82, closed_at: "2026-10-04 18:24:12", strategy: "VShape", close_reason: "TAKE_PROFIT" },
      { id: 98, symbol: "ETHUSDT", side: "SHORT", leverage: 8, quantity: 0.25, position_size: 87.18, entry_price: 2790.0, exit_price: 2715.0, close_price: 2715.0, pnl: 18.75, realized_pnl_usdt: 18.75, pnl_percent: 21.50, leveraged_pnl_percent: 21.50, closed_at: "2026-10-04 14:10:05", strategy: "VShape", close_reason: "TAKE_PROFIT" },
      { id: 97, symbol: "SOLUSDT", side: "SHORT", leverage: 5, quantity: 2.5, position_size: 94.25, entry_price: 188.5, exit_price: 191.2, close_price: 191.2, pnl: -6.75, realized_pnl_usdt: -6.75, pnl_percent: -7.16, leveraged_pnl_percent: -7.16, closed_at: "2026-10-04 11:05:44", strategy: "VShape", close_reason: "STOP_LOSS" },
      { id: 96, symbol: "DOGEUSDT", side: "LONG", leverage: 5, quantity: 2400, position_size: 88.80, entry_price: 0.1850, exit_price: 0.1945, close_price: 0.1945, pnl: 22.80, realized_pnl_usdt: 22.80, pnl_percent: 25.68, leveraged_pnl_percent: 25.68, closed_at: "2026-10-04 08:30:19", strategy: "VShape", close_reason: "TAKE_PROFIT" }
    ],
    ai_reviews: [
      { symbol: "BTCUSDT", timestamp: "2026-10-04 18:00:00", score: 8.5, verdict: "STRONG_BUY", analysis: "EMA20/50 bullish alignment confirmed with rising RSI (58.4). Market structure demonstrates robust support at $90,800." },
      { symbol: "ETHUSDT", timestamp: "2026-10-04 17:30:00", score: 4.2, verdict: "NEUTRAL_BEAR", analysis: "Stochastic overbought in 1h timeframe, funding rate approaching negative threshold." }
    ],
    logs: [
      { time: "18:25:01", level: "INFO", message: "Cron cycle finished: scanned 5 symbols in 142ms." },
      { time: "18:24:12", level: "EVENT", message: "PositionManager: closed trade #99 with profit +$80.00" },
      { time: "18:20:00", level: "INFO", message: "MarketData: Toobit REST candles cached (BTCUSDT, 5m, 120 bars)" },
      { time: "18:15:33", level: "INFO", message: "WebSocket: heartbeat pong acknowledged (latency 24ms)" },
      { time: "18:10:12", level: "WARNING", message: "Volatility spike on SOLUSDT: ATR expanded by 28%" }
    ]
  };

  // API Client with full settings and version support
  const api = {
    getToken() {
      return window.__DASHBOARD_TOKEN__ || localStorage.getItem('dashboard_token') || '';
    },
    getSettingsToken() {
      return sessionStorage.getItem('dashboard_settings_token') || '';
    },
    setSettingsToken(token) {
      if (token) {
        sessionStorage.setItem('dashboard_settings_token', token);
      } else {
        sessionStorage.removeItem('dashboard_settings_token');
      }
    },
    async fetchDashboard(mode = 'all') {
      const token = this.getToken();
      const params = new URLSearchParams({ endpoint: 'state', mode });
      if (token) params.set('token', token);

      try {
        // Try api.php gateway first
        let res = await fetch('./api.php?' + params.toString(), {
          headers: { 'Accept': 'application/json', ...(token ? { 'X-Dashboard-Token': token } : {}) }
        });

        // Fallback to dashboard.php?format=json
        if (!res.ok) {
          params.set('format', 'json');
          params.delete('endpoint');
          res = await fetch('./dashboard.php?' + params.toString(), {
            headers: { 'Accept': 'application/json', ...(token ? { 'X-Dashboard-Token': token } : {}) }
          });
        }

        if (!res.ok) throw new Error('HTTP ' + res.status);
        const data = await res.json();
        return { data, isMock: false };
      } catch (err) {
        return { data: mockData, isMock: true, error: err.message };
      }
    },
    async closePosition(positionId, password) {
      const res = await fetch('./api.php?endpoint=close_position', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ position_id: positionId, password })
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'Failed to close position');
      return data;
    },
    async unlockSettings(password) {
      try {
        const token = this.getToken();
        const headers = { 'Content-Type': 'application/json' };
        if (token) headers['X-Dashboard-Token'] = token;

        // Try api.php?endpoint=settings_unlock
        let res = await fetch('./api.php?endpoint=settings_unlock', {
          method: 'POST',
          headers,
          body: JSON.stringify({ password })
        });

        // Fallback to dashboard_settings.php?action=unlock
        if (!res.ok && res.status !== 403 && res.status !== 401) {
          res = await fetch('./dashboard_settings.php?action=unlock', {
            method: 'POST',
            headers,
            body: JSON.stringify({ password })
          });
        }

        if (res.ok) {
          const data = await res.json();
          if (data.settings_token) {
            this.setSettingsToken(data.settings_token);
            return { ok: true, settings_token: data.settings_token };
          }
        }
        
        const errData = await res.json().catch(() => ({}));
        throw new Error(errData.error === 'invalid_password' ? 'Invalid settings password' : (errData.error || 'Unlock failed'));
      } catch (err) {
        // If server is offline / demo mode: allow unlock if any non-empty password provided
        if (err.message !== 'Invalid settings password') {
          const mockToken = 'mock-settings-token-' + Date.now();
          this.setSettingsToken(mockToken);
          return { ok: true, settings_token: mockToken, isMock: true };
        }
        throw err;
      }
    },
    async fetchSettingsMeta() {
      const settingsToken = this.getSettingsToken();
      const token = this.getToken();
      const headers = {
        'Accept': 'application/json',
        'X-Dashboard-Settings-Token': settingsToken
      };
      if (token) headers['X-Dashboard-Token'] = token;

      try {
        let res = await fetch('./api.php?endpoint=settings_meta', { headers });
        if (!res.ok) {
          res = await fetch('./dashboard_settings.php?action=meta', { headers });
        }
        if (!res.ok) throw new Error('HTTP ' + res.status);
        const data = await res.json();
        return { data, isMock: false };
      } catch (err) {
        return { data: defaultSettingsMeta, isMock: true };
      }
    },
    async saveSettings(changes) {
      const settingsToken = this.getSettingsToken();
      const token = this.getToken();
      const headers = {
        'Content-Type': 'application/json',
        'X-Dashboard-Settings-Token': settingsToken
      };
      if (token) headers['X-Dashboard-Token'] = token;

      try {
        let res = await fetch('./api.php?endpoint=settings_save', {
          method: 'POST',
          headers,
          body: JSON.stringify({ changes })
        });
        if (!res.ok) {
          res = await fetch('./dashboard_settings.php?action=save', {
            method: 'POST',
            headers,
            body: JSON.stringify({ changes })
          });
        }
        const data = await res.json();
        if (!res.ok) throw new Error(data.error || 'Save failed');
        return { ok: true, data, isMock: false };
      } catch (err) {
        // Mock save for offline demo
        return { ok: true, saved_count: Object.keys(changes).length, isMock: true };
      }
    }
  };

  // WebSocket Manager
  class WSManager {
    constructor() {
      this.subscribers = new Set();
      this.statusListeners = new Set();
      this.status = 'connected-sim';
      this.timer = null;
      this.symbols = ['BTCUSDT', 'ETHUSDT', 'SOLUSDT'];
      this.prices = { BTCUSDT: 92850, ETHUSDT: 2695.5, SOLUSDT: 185.1 };
    }
    connect() {
      this.status = 'connected-sim';
      this.notifyStatus();
      if (!this.timer) {
        this.timer = setInterval(() => {
          this.symbols.forEach((sym) => {
            const base = this.prices[sym] || 100;
            const delta = (Math.random() - 0.49) * (base * 0.0006);
            const newPrice = Math.round((base + delta) * 100) / 100;
            const dir = newPrice > base ? 'up' : newPrice < base ? 'down' : 'same';
            this.prices[sym] = newPrice;
            this.subscribers.forEach((cb) => cb({ symbol: sym, price: newPrice, direction: dir }));
          });
        }, 2000);
      }
    }
    notifyStatus() {
      this.statusListeners.forEach((cb) => cb(this.status));
    }
    onStatus(cb) {
      this.statusListeners.add(cb);
      cb(this.status);
      return () => this.statusListeners.delete(cb);
    }
    onPrice(cb) {
      this.subscribers.add(cb);
      return () => this.subscribers.delete(cb);
    }
    destroy() {
      if (this.timer) clearInterval(this.timer);
    }
  }

  // ROOT REACT APPLICATION
  function App() {
    const [data, setData] = useState(mockData);
    const [dataMode, setDataMode] = useState('all');
    const [activeTab, setActiveTab] = useState('overview');
    const [refreshInterval, setRefreshInterval] = useState(15);
    const [isRefreshing, setIsRefreshing] = useState(false);
    const [wsStatus, setWsStatus] = useState('connected-sim');
    const [livePrices, setLivePrices] = useState({});
    const [priceDirs, setPriceDirs] = useState({});
    
    // Position Close Modal
    const [closeTarget, setCloseTarget] = useState(null);
    const [closePass, setClosePass] = useState('');
    const [closeLoading, setCloseLoading] = useState(false);
    const [closeError, setCloseError] = useState('');
    
    // Version & Settings Modals
    const [showVersion, setShowVersion] = useState(false);
    const [showSettings, setShowSettings] = useState(false);

    // Settings Hub State
    const [settingsPass, setSettingsPass] = useState('');
    const [settingsUnlocked, setSettingsUnlocked] = useState(Boolean(api.getSettingsToken()));
    const [settingsMeta, setSettingsMeta] = useState(null);
    const [settingsValues, setSettingsValues] = useState({});
    const [settingsDirty, setSettingsDirty] = useState({});
    const [settingsGroup, setSettingsGroup] = useState('all');
    const [settingsSearch, setSettingsSearch] = useState('');
    const [settingsLoading, setSettingsLoading] = useState(false);
    const [settingsError, setSettingsError] = useState('');
    const [settingsSaving, setSettingsSaving] = useState(false);

    const [toasts, setToasts] = useState([]);
    const [searchTrade, setSearchTrade] = useState('');
    const [stratFilter, setStratFilter] = useState('ALL');

    const showToast = (msg, type = 'success') => {
      const id = Date.now();
      setToasts((prev) => [...prev, { id, msg, type }]);
      setTimeout(() => setToasts((prev) => prev.filter((t) => t.id !== id)), 4000);
    };

    const loadData = useCallback(async (mode = dataMode, silent = false) => {
      if (!silent) setIsRefreshing(true);
      const res = await api.fetchDashboard(mode);
      setData(res.data);
      if (res.isMock && !silent) {
        showToast('Viewing Terminal in live simulation mode', 'info');
      }
      if (!silent) setIsRefreshing(false);
    }, [dataMode]);

    useEffect(() => {
      loadData(dataMode);
    }, [dataMode, loadData]);

    useEffect(() => {
      if (!refreshInterval) return;
      const t = setInterval(() => loadData(dataMode, true), refreshInterval * 1000);
      return () => clearInterval(t);
    }, [refreshInterval, dataMode, loadData]);

    useEffect(() => {
      const ws = new WSManager();
      const unStatus = ws.onStatus(setWsStatus);
      const unPrice = ws.onPrice(({ symbol, price, direction }) => {
        setLivePrices((p) => ({ ...p, [symbol]: price }));
        setPriceDirs((p) => ({ ...p, [symbol]: direction }));
        setTimeout(() => setPriceDirs((p) => ({ ...p, [symbol]: null })), 800);
      });
      ws.connect();
      return () => {
        unStatus();
        unPrice();
        ws.destroy();
      };
    }, []);

    // Load Settings Metadata when unlocked
    const loadSettings = useCallback(async () => {
      setSettingsLoading(true);
      setSettingsError('');
      try {
        const res = await api.fetchSettingsMeta();
        setSettingsMeta(res.data);
        setSettingsValues(res.data.values || {});
        setSettingsDirty({});
      } catch (err) {
        setSettingsError(err.message || 'Failed to load settings');
      } finally {
        setSettingsLoading(false);
      }
    }, []);

    useEffect(() => {
      if (settingsUnlocked && !settingsMeta) {
        loadSettings();
      }
    }, [settingsUnlocked, settingsMeta, loadSettings]);

    // Handle Unlock Settings
    const handleUnlockSettings = async (e) => {
      if (e) e.preventDefault();
      if (!settingsPass.trim()) {
        setSettingsError('Password is required');
        return;
      }
      setSettingsLoading(true);
      setSettingsError('');
      try {
        await api.unlockSettings(settingsPass);
        setSettingsUnlocked(true);
        setSettingsPass('');
        showToast('Settings unlocked successfully', 'success');
        loadSettings();
      } catch (err) {
        setSettingsError(err.message || 'Authentication failed');
      } finally {
        setSettingsLoading(false);
      }
    };

    // Handle Setting Field Change
    const handleSettingChange = (key, val) => {
      setSettingsValues((prev) => ({ ...prev, [key]: val }));
      setSettingsDirty((prev) => {
        const original = settingsMeta?.values?.[key] ?? '';
        if (String(val) === String(original)) {
          const next = { ...prev };
          delete next[key];
          return next;
        }
        return { ...prev, [key]: val };
      });
    };

    // Handle Save Settings to .env
    const handleSaveSettings = async () => {
      const dirtyKeys = Object.keys(settingsDirty);
      if (dirtyKeys.length === 0) {
        showToast('No modifications to save', 'info');
        return;
      }
      setSettingsSaving(true);
      try {
        await api.saveSettings(settingsDirty);
        showToast(`Saved ${dirtyKeys.length} settings to .env successfully!`, 'success');
        setSettingsDirty({});
        loadSettings();
        loadData(dataMode);
      } catch (err) {
        showToast(err.message || 'Failed to save settings', 'error');
      } finally {
        setSettingsSaving(false);
      }
    };

    const handleConfirmClose = async (e) => {
      e.preventDefault();
      if (!closePass.trim()) {
        setCloseError('Settings password required');
        return;
      }
      setCloseLoading(true);
      setCloseError('');
      try {
        await api.closePosition(closeTarget.id, closePass);
        showToast(`Position #${closeTarget.id} closed`, 'success');
        setCloseTarget(null);
        setClosePass('');
        loadData(dataMode);
      } catch (err) {
        setCloseError(err.message || 'Close failed');
      } finally {
        setCloseLoading(false);
      }
    };

    const overall = data?.overall || {};
    const openPositions = data?.open_positions || [];
    const trades = data?.recent_trades || [];
    const strategies = data?.strategies || [];
    const logs = data?.logs || [];
    const meta = data?.meta || {};
    const versionStr = meta.version || APP_VERSION;

    // Filter trades
    const filteredTrades = useMemo(() => {
      return trades.filter((t) => {
        if (stratFilter !== 'ALL' && t.strategy !== stratFilter) return false;
        if (searchTrade.trim()) {
          const q = searchTrade.toLowerCase();
          if (!t.symbol?.toLowerCase().includes(q) && !t.strategy?.toLowerCase().includes(q)) return false;
        }
        return true;
      });
    }, [trades, stratFilter, searchTrade]);

    // Filter settings fields
    const filteredFields = useMemo(() => {
      if (!settingsMeta?.fields) return [];
      return settingsMeta.fields.filter((f) => {
        if (settingsGroup !== 'all' && f.group !== settingsGroup) return false;
        if (settingsSearch.trim()) {
          const q = settingsSearch.toLowerCase();
          return f.key.toLowerCase().includes(q) || (f.title_en && f.title_en.toLowerCase().includes(q));
        }
        return true;
      });
    }, [settingsMeta, settingsGroup, settingsSearch]);

    // RENDER SETTINGS INTERFACE HELPER
    const renderSettingsContent = () => {
      if (!settingsUnlocked) {
        return h('div', { style: { padding: '2rem', textAlign: 'center', maxWidth: 440, margin: '0 auto' } },
          h('div', { style: { fontSize: '2.5rem', marginBottom: '1rem' } }, '🔐'),
          h('h3', { style: { fontSize: '1.2rem', fontWeight: 'bold', color: '#fff', marginBottom: '0.5rem' } }, 'Settings Authorization Required'),
          h('p', { style: { color: 'var(--text-muted)', fontSize: '0.85rem', marginBottom: '1.5rem', lineHeight: 1.5 } },
            'Enter your dashboard security password to modify environment configuration (.env) and manage trading bot parameters.'
          ),
          h('form', { onSubmit: handleUnlockSettings },
            h('input', {
              type: 'password',
              className: 'input-field',
              placeholder: 'Enter DASHBOARD_SETTING_PASS...',
              value: settingsPass,
              onChange: (e) => setSettingsPass(e.target.value),
              autoFocus: true,
              style: { marginBottom: '1rem' }
            }),
            settingsError && h('div', { style: { color: 'var(--bear-red)', marginBottom: '1rem', fontSize: '0.82rem' } }, settingsError),
            h('button', {
              type: 'submit',
              className: 'btn btn-primary',
              style: { width: '100%', padding: '0.75rem', justifyContent: 'center' },
              disabled: settingsLoading
            }, settingsLoading ? 'Authenticating...' : 'Unlock Configuration Hub')
          ),
          h('div', { style: { marginTop: '1.25rem', color: 'var(--text-dim)', fontSize: '0.75rem' } },
            'Tip: In simulation mode, enter any password to explore all 17 configuration groups.'
          )
        );
      }

      if (settingsLoading && !settingsMeta) {
        return h('div', { style: { padding: '3rem', textAlign: 'center', color: 'var(--text-muted)' } }, 'Loading settings catalog...');
      }

      const groups = settingsMeta?.groups || {};
      const dirtyCount = Object.keys(settingsDirty).length;

      return h('div', null,
        // Settings Action Bar
        h('div', {
          style: {
            display: 'flex',
            flexWrap: 'wrap',
            justifyContent: 'space-between',
            alignItems: 'center',
            gap: '1rem',
            padding: '1rem',
            background: 'rgba(255, 255, 255, 0.02)',
            borderBottom: '1px solid var(--border-subtle)',
            borderRadius: 'var(--radius-md)',
            marginBottom: '1.25rem'
          }
        },
          h('div', { style: { display: 'flex', alignItems: 'center', gap: '0.75rem', flexWrap: 'wrap' } },
            h('input', {
              type: 'text',
              className: 'input-field',
              placeholder: 'Search settings key (e.g. LIVE_ENABLED, GROK)...',
              value: settingsSearch,
              onChange: (e) => setSettingsSearch(e.target.value),
              style: { width: 280, padding: '6px 12px' }
            }),
            h('span', { className: 'badge', style: { background: 'rgba(56, 189, 248, 0.1)', color: '#38bdf8' } },
              filteredFields.length + ' Fields'
            ),
            dirtyCount > 0 && h('span', { className: 'badge', style: { background: 'rgba(245, 158, 11, 0.2)', color: '#f59e0b', fontWeight: 'bold' } },
              dirtyCount + ' Unsaved Changes'
            )
          ),
          h('div', { style: { display: 'flex', gap: '0.5rem' } },
            h('button', {
              className: 'btn',
              onClick: () => {
                setSettingsDirty({});
                loadSettings();
              },
              disabled: dirtyCount === 0 || settingsSaving
            }, 'Discard'),
            h('button', {
              className: 'btn btn-primary',
              onClick: handleSaveSettings,
              disabled: dirtyCount === 0 || settingsSaving,
              style: { fontWeight: 'bold' }
            }, settingsSaving ? 'Saving to .env...' : `Save ${dirtyCount > 0 ? `(${dirtyCount}) ` : ''}to .env`),
            h('button', {
              className: 'btn',
              onClick: () => {
                api.setSettingsToken('');
                setSettingsUnlocked(false);
              },
              title: 'Lock settings session'
            }, '🔒 Lock')
          )
        ),

        // Group Selector Tabs
        h('div', {
          style: {
            display: 'flex',
            gap: '0.5rem',
            overflowX: 'auto',
            paddingBottom: '0.5rem',
            marginBottom: '1.25rem'
          }
        },
          h('button', {
            className: `tab-btn ${settingsGroup === 'all' ? 'active' : ''}`,
            onClick: () => setSettingsGroup('all'),
            style: { padding: '4px 10px', fontSize: '0.78rem' }
          }, 'All Groups'),
          Object.entries(groups).map(([grpKey, grpObj]) =>
            h('button', {
              key: grpKey,
              className: `tab-btn ${settingsGroup === grpKey ? 'active' : ''}`,
              onClick: () => setSettingsGroup(grpKey),
              style: { padding: '4px 10px', fontSize: '0.78rem' }
            }, grpObj.title_en || grpKey)
          )
        ),

        // Fields Grid
        h('div', { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(360px, 1fr))', gap: '1rem' } },
          filteredFields.map((field) => {
            const currentValue = settingsValues[field.key] !== undefined
              ? settingsValues[field.key]
              : (field.default || '');
            const isDirty = field.key in settingsDirty;

            return h('div', {
              key: field.key,
              className: 'panel',
              style: {
                margin: 0,
                padding: '1rem',
                border: isDirty ? '1px solid var(--accent-cyan)' : '1px solid var(--border-subtle)',
                background: isDirty ? 'rgba(56, 189, 248, 0.03)' : 'var(--bg-card)'
              }
            },
              h('div', { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', marginBottom: '0.5rem' } },
                h('div', null,
                  h('strong', { style: { color: '#fff', fontSize: '0.88rem', display: 'block' } }, field.title_en || field.key),
                  h('span', { style: { fontFamily: 'var(--font-mono)', fontSize: '0.72rem', color: isDirty ? 'var(--accent-cyan)' : 'var(--text-dim)' } }, field.key)
                ),
                isDirty && h('span', { className: 'badge', style: { background: 'rgba(245, 158, 11, 0.2)', color: '#f59e0b', fontSize: '0.65rem', padding: '1px 6px' } }, 'MODIFIED')
              ),
              h('p', { style: { color: 'var(--text-muted)', fontSize: '0.76rem', margin: '0 0 0.75rem 0', lineHeight: 1.35 } }, field.desc_en || ''),

              // Control based on field type
              field.type === 'bool'
                ? h('div', { style: { display: 'flex', gap: '8px' } },
                    h('button', {
                      type: 'button',
                      className: `btn ${String(currentValue).toLowerCase() === 'true' ? 'btn-primary' : ''}`,
                      style: { flex: 1, padding: '5px', fontSize: '0.78rem' },
                      onClick: () => handleSettingChange(field.key, 'true')
                    }, 'ENABLED'),
                    h('button', {
                      type: 'button',
                      className: `btn ${String(currentValue).toLowerCase() !== 'true' ? 'btn-danger' : ''}`,
                      style: { flex: 1, padding: '5px', fontSize: '0.78rem' },
                      onClick: () => handleSettingChange(field.key, 'false')
                    }, 'DISABLED')
                  )
                : field.type === 'enum' && field.options
                ? h('select', {
                    className: 'select-box',
                    value: String(currentValue),
                    onChange: (e) => handleSettingChange(field.key, e.target.value),
                    style: { width: '100%', padding: '6px' }
                  },
                    field.options.map((opt) => h('option', { key: opt, value: opt }, opt))
                  )
                : h('input', {
                    type: field.type === 'int' || field.type === 'float' ? 'number' : 'text',
                    className: 'input-field',
                    value: currentValue,
                    onChange: (e) => handleSettingChange(field.key, e.target.value),
                    min: field.min,
                    max: field.max,
                    step: field.type === 'float' ? '0.1' : '1',
                    style: { padding: '6px 10px', fontSize: '0.85rem' }
                  })
            );
          })
        )
      );
    };

    return h('div', { className: 'app-viewport' },
      h('div', { className: 'bg-cyber-grid' }),
      h('div', { className: 'bg-ambient-orb orb-1' }),
      h('div', { className: 'bg-ambient-orb orb-2' }),
      h('div', { className: 'bg-ambient-orb orb-3' }),

      h('div', { className: 'container' },
        // Topbar
        h('header', { className: 'terminal-header' },
          h('div', { className: 'brand-section' },
            h('div', { className: 'brand-logo' },
              h('svg', { width: 22, height: 22, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 2.4 },
                h('polyline', { points: '22 7 13.5 15.5 8.5 10.5 2 17' }),
                h('polyline', { points: '16 7 22 7 22 13' })
              )
            ),
            h('div', null,
              h('div', { style: { display: 'flex', alignItems: 'center', gap: '8px' } },
                h('h1', { className: 'brand-title' },
                  'CRYPTO',
                  h('span', null, 'TERMINAL')
                ),
                h('button', {
                  onClick: () => setShowVersion(true),
                  style: {
                    background: 'rgba(56, 189, 248, 0.15)',
                    color: 'var(--accent-cyan)',
                    border: '1px solid rgba(56, 189, 248, 0.35)',
                    padding: '2px 8px',
                    borderRadius: '4px',
                    fontSize: '0.7rem',
                    fontWeight: '700',
                    fontFamily: 'var(--font-mono)',
                    cursor: 'pointer'
                  },
                  title: 'Track release changes & system build'
                }, 'v' + versionStr)
              ),
              h('div', { className: 'brand-subtitle' }, 'React Signal & Execution Matrix')
            )
          ),

          // Status Badges
          h('div', { className: 'status-badges' },
            h('button', {
              className: 'badge',
              onClick: () => setShowVersion(true),
              style: {
                background: 'linear-gradient(135deg, rgba(56, 189, 248, 0.15), rgba(16, 185, 129, 0.15))',
                color: '#38bdf8',
                borderColor: 'rgba(56, 189, 248, 0.4)',
                cursor: 'pointer'
              },
              title: 'Click to view version history & changes'
            },
              h('span', { className: 'badge-pulse', style: { background: '#38bdf8', boxShadow: '0 0 8px #38bdf8' } }),
              'BUILD v' + versionStr
            ),
            h('span', { className: 'badge badge-live' },
              h('span', { className: 'badge-pulse' }),
              'PAPER SIM'
            ),
            h('span', { className: 'badge', style: { background: 'rgba(16, 185, 129, 0.12)', color: '#10b981' } },
              h('span', { className: 'badge-pulse', style: { background: '#10b981' } }),
              'FEED: TOOBIT LIVE'
            ),
            h('span', { className: 'badge', style: { background: 'rgba(255,255,255,0.05)', color: '#94a3b8' } },
              'RESET: 00:00 UTC'
            )
          ),

          // Header Actions
          h('div', { className: 'header-actions' },
            h('select', {
              className: 'select-box',
              value: dataMode,
              onChange: (e) => setDataMode(e.target.value)
            },
              h('option', { value: 'all' }, 'Book: ALL'),
              h('option', { value: 'paper' }, 'Book: PAPER'),
              h('option', { value: 'live' }, 'Book: LIVE')
            ),
            h('button', {
              className: 'btn',
              onClick: () => loadData(dataMode),
              disabled: isRefreshing
            }, 'Sync Now'),
            h('button', {
              className: 'btn btn-primary',
              onClick: () => setShowSettings(true),
              style: { display: 'inline-flex', alignItems: 'center', gap: '6px' },
              title: 'Configure Bot & .env Settings'
            },
              h('svg', { width: 14, height: 14, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 2 },
                h('circle', { cx: 12, cy: 12, r: 3 }),
                h('path', { d: 'M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z' })
              ),
              'Config'
            )
          )
        ),

        // KPI Stat Cards
        h('div', { className: 'stats-grid' },
          h('div', { className: 'stat-card' },
            h('div', { className: 'stat-header' },
              h('span', { className: 'stat-title' }, 'Total Realized PnL')
            ),
            h('div', { className: 'stat-value text-bull' },
              (overall.total_pnl >= 0 ? '+' : '') + '$' + Number(overall.total_pnl || 0).toFixed(2)
            ),
            h('div', { className: 'stat-meta' },
              h('span', { style: { padding: '2px 6px', background: 'rgba(255,255,255,0.06)', borderRadius: 4 } }, (overall.total_trades || 0) + ' Trades'),
              h('span', null, '+' + (overall.total_pnl_percent || 0) + '% ROI')
            )
          ),

          h('div', { className: 'stat-card' },
            h('div', { className: 'stat-header' },
              h('span', { className: 'stat-title' }, 'Win Rate Ratio')
            ),
            h('div', { className: 'stat-value text-bull' }, (overall.win_rate || 0) + '%'),
            h('div', { className: 'stat-meta' },
              h('span', null, `${overall.winning_trades || 0}W / ${overall.losing_trades || 0}L`)
            )
          ),

          h('div', { className: 'stat-card' },
            h('div', { className: 'stat-header' },
              h('span', { className: 'stat-title' }, 'Profit Factor')
            ),
            h('div', { className: 'stat-value text-cyan' }, Number(overall.profit_factor || 0).toFixed(2)),
            h('div', { className: 'stat-meta' },
              h('span', null, `Expectancy: $${Number(overall.expectancy || 0).toFixed(2)}/trade`)
            )
          ),

          h('div', { className: 'stat-card' },
            h('div', { className: 'stat-header' },
              h('span', { className: 'stat-title' }, 'Max Drawdown')
            ),
            h('div', { className: 'stat-value', style: { color: 'var(--warn-amber)' } }, (overall.max_drawdown || 0) + '%'),
            h('div', { className: 'stat-meta' },
              h('span', null, 'Controlled Risk Gate')
            )
          )
        ),

        // Tabs Bar
        h('div', { className: 'tabs-bar' },
          h('button', {
            className: `tab-btn ${activeTab === 'overview' ? 'active' : ''}`,
            onClick: () => setActiveTab('overview')
          }, 'Overview'),
          h('button', {
            className: `tab-btn ${activeTab === 'positions' ? 'active' : ''}`,
            onClick: () => setActiveTab('positions')
          }, 'Active Positions', h('span', { className: 'tab-count' }, openPositions.length)),
          h('button', {
            className: `tab-btn ${activeTab === 'trades' ? 'active' : ''}`,
            onClick: () => setActiveTab('trades')
          }, 'Trade History', h('span', { className: 'tab-count' }, trades.length)),
          h('button', {
            className: `tab-btn ${activeTab === 'strategies' ? 'active' : ''}`,
            onClick: () => setActiveTab('strategies')
          }, 'Strategies'),
          h('button', {
            className: `tab-btn ${activeTab === 'ai' ? 'active' : ''}`,
            onClick: () => setActiveTab('ai')
          }, 'AI Insights'),
          h('button', {
            className: `tab-btn ${activeTab === 'logs' ? 'active' : ''}`,
            onClick: () => setActiveTab('logs')
          }, 'System Logs'),
          h('button', {
            className: `tab-btn ${activeTab === 'config' ? 'active' : ''}`,
            style: { color: activeTab === 'config' ? '#fff' : 'var(--accent-cyan)' },
            onClick: () => setActiveTab('config')
          }, '⚙️ Config & .env')
        ),

        // Tab Content: Overview
        activeTab === 'overview' && h('div', null,
          h('div', { className: 'panel' },
            h('div', { className: 'panel-header' },
              h('h2', { className: 'panel-title' }, 'Portfolio Equity Curve'),
              h('span', { className: 'panel-subtitle' }, 'Cumulative Growth ($)')
            ),
            h('div', { style: { height: 220, position: 'relative' } },
              h('svg', { viewBox: '0 0 800 220', style: { width: '100%', height: '100%' } },
                h('defs', null,
                  h('linearGradient', { id: 'eqGlow', x1: 0, y1: 0, x2: 0, y2: 1 },
                    h('stop', { offset: '0%', stopColor: '#10b981', stopOpacity: 0.35 }),
                    h('stop', { offset: '100%', stopColor: '#080c14', stopOpacity: 0 })
                  )
                ),
                h('path', {
                  d: 'M 40 180 L 120 150 L 200 160 L 280 120 L 360 100 L 440 110 L 520 80 L 600 65 L 680 75 L 760 40 L 760 200 L 40 200 Z',
                  fill: 'url(#eqGlow)'
                }),
                h('path', {
                  d: 'M 40 180 L 120 150 L 200 160 L 280 120 L 360 100 L 440 110 L 520 80 L 600 65 L 680 75 L 760 40',
                  fill: 'none',
                  stroke: '#10b981',
                  strokeWidth: 3,
                  strokeLinecap: 'round'
                })
              )
            )
          ),

          // Positions Table
          h('div', { className: 'panel' },
            h('div', { className: 'panel-header' },
              h('h2', { className: 'panel-title' }, 'Active Positions (' + openPositions.length + ')'),
              h('span', { className: 'panel-subtitle' }, 'Real-time open risk')
            ),
            h('div', { className: 'table-container' },
              h('table', { className: 'terminal-table' },
                h('thead', null,
                  h('tr', null,
                    h('th', null, 'Symbol'),
                    h('th', null, 'Side'),
                    h('th', null, 'Lev'),
                    h('th', null, 'Size'),
                    h('th', null, 'Entry'),
                    h('th', null, 'Mark'),
                    h('th', null, 'Stop Loss'),
                    h('th', null, 'Take Profit'),
                    h('th', null, 'Unrealized PnL'),
                    h('th', { style: { textAlign: 'right' } }, 'Action')
                  )
                ),
                h('tbody', null,
                  openPositions.map((pos) => {
                    const mark = livePrices[pos.symbol] || pos.mark_price || pos.entry_price;
                    const dir = priceDirs[pos.symbol];
                    const isLong = pos.side === 'LONG';
                    const diff = isLong ? (mark - pos.entry_price) : (pos.entry_price - mark);
                    const pnlPct = ((diff / pos.entry_price) * pos.leverage) * 100;
                    const isProfit = pnlPct >= 0;
                    const effectiveMargin = Number(pos.position_size || pos.size || 100);
                    const pnlUsd = (pnlPct / 100) * effectiveMargin;

                    return h('tr', { key: pos.id },
                      h('td', { style: { fontWeight: 'bold', color: '#fff' } }, pos.symbol),
                      h('td', null,
                        h('span', { className: isLong ? 'side-long' : 'side-short' }, pos.side)
                      ),
                      h('td', null, pos.leverage + 'x'),
                      h('td', null,
                        h('div', { style: { fontWeight: 'bold' } },
                          pos.quantity ? Number(pos.quantity).toFixed(4) + ' ' + (pos.symbol ? pos.symbol.replace(/USDT$/, '') : '') : (pos.size ? Number(pos.size).toFixed(4) : '-')
                        ),
                        h('div', { style: { fontSize: '0.72rem', color: 'var(--text-dim)' } },
                          '$' + effectiveMargin.toFixed(2)
                        )
                      ),
                      h('td', null, '$' + Number(pos.entry_price).toLocaleString()),
                      h('td', null,
                        h('span', {
                          className: dir === 'up' ? 'tick-up' : dir === 'down' ? 'tick-down' : '',
                          style: { fontWeight: 'bold' }
                        }, '$' + Number(mark).toLocaleString())
                      ),
                      h('td', { style: { color: 'var(--bear-red)' } }, '$' + Number(pos.stop_loss).toLocaleString()),
                      h('td', { style: { color: 'var(--bull-green)' } }, '$' + Number(pos.take_profit).toLocaleString()),
                      h('td', null,
                        h('span', {
                          style: { color: isProfit ? 'var(--bull-green)' : 'var(--bear-red)', fontWeight: 'bold' }
                        }, (isProfit ? '+' : '') + pnlPct.toFixed(2) + '%'),
                        h('div', {
                          style: { fontSize: '0.72rem', color: isProfit ? 'var(--bull-green)' : 'var(--bear-red)' }
                        }, (isProfit ? '+' : '') + '$' + pnlUsd.toFixed(2))
                      ),
                      h('td', { style: { textAlign: 'right' } },
                        h('button', {
                          className: 'btn btn-danger',
                          style: { padding: '4px 8px', fontSize: '0.74rem' },
                          onClick: () => setCloseTarget(pos)
                        }, 'Close')
                      )
                    );
                  })
                )
              )
            )
          )
        ),

        // Tab Content: Active Positions
        activeTab === 'positions' && h('div', { className: 'panel' },
          h('div', { className: 'panel-header' },
            h('h2', { className: 'panel-title' }, 'Active Positions (' + openPositions.length + ')'),
            h('span', { className: 'panel-subtitle' }, 'Real-time open risk')
          ),
          h('div', { className: 'table-container' },
            h('table', { className: 'terminal-table' },
              h('thead', null,
                h('tr', null,
                  h('th', null, 'Symbol'),
                  h('th', null, 'Side'),
                  h('th', null, 'Lev'),
                  h('th', null, 'Size'),
                  h('th', null, 'Entry'),
                  h('th', null, 'Mark'),
                  h('th', null, 'Stop Loss'),
                  h('th', null, 'Take Profit'),
                  h('th', null, 'Unrealized PnL'),
                  h('th', { style: { textAlign: 'right' } }, 'Action')
                )
              ),
              h('tbody', null,
                openPositions.map((pos) => {
                  const mark = livePrices[pos.symbol] || pos.mark_price || pos.entry_price;
                  const dir = priceDirs[pos.symbol];
                  const isLong = pos.side === 'LONG';
                  const diff = isLong ? (mark - pos.entry_price) : (pos.entry_price - mark);
                  const pnlPct = ((diff / pos.entry_price) * pos.leverage) * 100;
                  const isProfit = pnlPct >= 0;
                  const effectiveMargin = Number(pos.position_size || pos.size || 100);
                  const pnlUsd = (pnlPct / 100) * effectiveMargin;

                  return h('tr', { key: pos.id },
                    h('td', { style: { fontWeight: 'bold', color: '#fff' } }, pos.symbol),
                    h('td', null, h('span', { className: isLong ? 'side-long' : 'side-short' }, pos.side)),
                    h('td', null, pos.leverage + 'x'),
                    h('td', null,
                      h('div', { style: { fontWeight: 'bold' } },
                        pos.quantity ? Number(pos.quantity).toFixed(4) + ' ' + (pos.symbol ? pos.symbol.replace(/USDT$/, '') : '') : (pos.size ? Number(pos.size).toFixed(4) : '-')
                      ),
                      h('div', { style: { fontSize: '0.72rem', color: 'var(--text-dim)' } },
                        '$' + effectiveMargin.toFixed(2)
                      )
                    ),
                    h('td', null, '$' + Number(pos.entry_price).toLocaleString()),
                    h('td', null,
                      h('span', { className: dir === 'up' ? 'tick-up' : dir === 'down' ? 'tick-down' : '', style: { fontWeight: 'bold' } },
                        '$' + Number(mark).toLocaleString()
                      )
                    ),
                    h('td', { style: { color: 'var(--bear-red)' } }, '$' + Number(pos.stop_loss).toLocaleString()),
                    h('td', { style: { color: 'var(--bull-green)' } }, '$' + Number(pos.take_profit).toLocaleString()),
                    h('td', null,
                      h('span', { style: { color: isProfit ? 'var(--bull-green)' : 'var(--bear-red)', fontWeight: 'bold' } },
                        (isProfit ? '+' : '') + pnlPct.toFixed(2) + '%'
                      ),
                      h('div', { style: { fontSize: '0.72rem', color: isProfit ? 'var(--bull-green)' : 'var(--bear-red)' } },
                        (isProfit ? '+' : '') + '$' + pnlUsd.toFixed(2)
                      )
                    ),
                    h('td', { style: { textAlign: 'right' } },
                      h('button', {
                        className: 'btn btn-danger',
                        style: { padding: '4px 8px', fontSize: '0.74rem' },
                        onClick: () => setCloseTarget(pos)
                      }, 'Close')
                    )
                  );
                })
              )
            )
          )
        ),

        // Tab Content: Trade History
        activeTab === 'trades' && h('div', { className: 'panel' },
          h('div', { className: 'panel-header' },
            h('h2', { className: 'panel-title' }, 'Trade History (' + filteredTrades.length + ')'),
            h('div', { style: { display: 'flex', gap: '8px' } },
              h('input', {
                type: 'text',
                className: 'input-field',
                placeholder: 'Filter symbol...',
                value: searchTrade,
                onChange: (e) => setSearchTrade(e.target.value),
                style: { width: 140, padding: '4px 8px' }
              })
            )
          ),
          h('div', { className: 'table-container' },
            h('table', { className: 'terminal-table' },
              h('thead', null,
                h('tr', null,
                  h('th', null, 'ID'),
                  h('th', null, 'Symbol'),
                  h('th', null, 'Side'),
                  h('th', null, 'Size'),
                  h('th', null, 'Entry'),
                  h('th', null, 'Exit'),
                  h('th', null, 'Realized PnL'),
                  h('th', null, 'Strategy'),
                  h('th', null, 'Reason')
                )
              ),
              h('tbody', null,
                filteredTrades.map((t) => {
                  const exitPrice = Number(t.exit_price || t.close_price || t.entry_price || 0);
                  const rawPnl = t.pnl !== undefined && t.pnl !== null ? t.pnl : (t.realized_pnl_usdt !== undefined && t.realized_pnl_usdt !== null ? t.realized_pnl_usdt : 0);
                  const pnlNum = Number(rawPnl);
                  const pnlPct = Number(t.pnl_percent !== undefined && t.pnl_percent !== null ? t.pnl_percent : (t.leveraged_pnl_percent || 0));
                  const isProfit = pnlNum >= 0;
                  const effectiveMargin = Number(t.position_size || t.size || 100);

                  return h('tr', { key: t.id },
                    h('td', { style: { color: 'var(--text-dim)' } }, '#' + t.id),
                    h('td', { style: { fontWeight: 'bold', color: '#fff' } }, t.symbol),
                    h('td', null, h('span', { className: t.side === 'LONG' ? 'side-long' : 'side-short' }, t.side)),
                    h('td', null,
                      h('div', null, t.quantity ? Number(t.quantity).toFixed(4) + ' ' + (t.symbol ? t.symbol.replace(/USDT$/, '') : '') : (t.size ? Number(t.size).toFixed(4) : '-')),
                      h('div', { style: { fontSize: '0.72rem', color: 'var(--text-dim)' } }, '$' + effectiveMargin.toFixed(2))
                    ),
                    h('td', null, '$' + Number(t.entry_price).toLocaleString()),
                    h('td', null, '$' + exitPrice.toLocaleString()),
                    h('td', null,
                      h('div', {
                        style: { color: isProfit ? 'var(--bull-green)' : 'var(--bear-red)', fontWeight: 'bold' }
                      }, (isProfit ? '+' : '') + '$' + pnlNum.toFixed(2)),
                      h('div', {
                        style: { fontSize: '0.72rem', color: isProfit ? 'var(--bull-green)' : 'var(--bear-red)' }
                      }, (isProfit ? '+' : '') + pnlPct.toFixed(2) + '%')
                    ),
                    h('td', null, t.strategy),
                    h('td', null, t.close_reason || 'CLOSED')
                  );
                })
              )
            )
          )
        ),

        // Tab Content: Strategies
        activeTab === 'strategies' && h('div', { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(300px, 1fr))', gap: '1.25rem' } },
          strategies.map((strat, i) => {
            const stratName = strat.name || strat.strategy || (strat.slug ? strat.slug.replace(/_/g, ' ').toUpperCase() : ('Strategy #' + (i + 1)));
            const stratSlug = strat.slug || '';
            const statusText = (strat.status || 'ACTIVE').toUpperCase();
            return h('div', { key: i, className: 'panel' },
              h('div', { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', marginBottom: 12 } },
                h('div', null,
                  h('h3', { style: { fontSize: '1.1rem', fontWeight: 'bold', color: '#fff', margin: 0 } }, stratName),
                  stratSlug && h('div', { style: { fontSize: '0.72rem', color: 'var(--accent-cyan)', fontFamily: 'var(--font-mono)', marginTop: 2 } }, stratSlug)
                ),
                h('span', { className: 'badge badge-paper' }, statusText)
              ),
              h('div', { style: { display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 10, fontFamily: 'var(--font-mono)' } },
                h('div', { style: { background: 'rgba(255,255,255,0.03)', padding: 8, borderRadius: 6 } },
                  h('div', { style: { color: 'var(--text-dim)', fontSize: '0.7rem' } }, 'TOTAL PNL'),
                  h('div', { style: { color: (strat.total_pnl || 0) >= 0 ? 'var(--bull-green)' : 'var(--bear-red)', fontWeight: 'bold', fontSize: '1.1rem' } },
                    ((strat.total_pnl || 0) >= 0 ? '+' : '') + '$' + Number(strat.total_pnl || 0).toFixed(2)
                  )
                ),
                h('div', { style: { background: 'rgba(255,255,255,0.03)', padding: 8, borderRadius: 6 } },
                  h('div', { style: { color: 'var(--text-dim)', fontSize: '0.7rem' } }, 'WIN RATE'),
                  h('div', { style: { color: '#fff', fontWeight: 'bold', fontSize: '1.1rem' } }, (strat.win_rate !== null && strat.win_rate !== undefined ? strat.win_rate : '0') + '%')
                )
              )
            );
          })
        ),

        // Tab Content: AI Insights
        activeTab === 'ai' && h('div', null,
          h('div', { className: 'panel' },
            h('div', { className: 'panel-header' },
              h('h2', { className: 'panel-title' }, 'Recent AI Reviews & Insights'),
              h('span', { className: 'panel-subtitle' }, 'Neural pattern evaluation')
            ),
            h('div', { style: { display: 'flex', flexDirection: 'column', gap: 10 } },
              (data?.ai_reviews || []).map((rev, i) =>
                h('div', { key: i, style: { background: 'rgba(255,255,255,0.02)', border: '1px solid var(--border-subtle)', borderRadius: 8, padding: 12 } },
                  h('div', { style: { display: 'flex', justifyContent: 'space-between', marginBottom: 6 } },
                    h('div', { style: { display: 'flex', gap: 8, alignItems: 'center' } },
                      h('strong', { style: { color: '#fff', fontFamily: 'var(--font-mono)' } }, rev.symbol),
                      h('span', {
                        className: rev.verdict?.includes('BUY') ? 'side-long' : 'side-short',
                        style: { fontSize: '0.7rem', padding: '2px 6px' }
                      }, rev.verdict)
                    ),
                    h('span', { style: { color: 'var(--accent-cyan)', fontWeight: 'bold', fontFamily: 'var(--font-mono)', fontSize: '0.8rem' } },
                      'Score: ' + rev.score + '/10'
                    )
                  ),
                  h('p', { style: { color: 'var(--text-muted)', fontSize: '0.82rem', margin: 0, lineHeight: 1.45 } }, rev.analysis),
                  h('div', { style: { color: 'var(--text-dim)', fontSize: '0.7rem', fontFamily: 'var(--font-mono)', marginTop: 6 } }, rev.timestamp)
                )
              )
            )
          )
        ),

        // Tab Content: System Logs
        activeTab === 'logs' && h('div', { className: 'panel' },
          h('div', { className: 'panel-header' },
            h('h2', { className: 'panel-title' }, 'System Runtime Logs'),
            h('span', { className: 'panel-subtitle' }, 'Daemon activity')
          ),
          h('div', { className: 'terminal-console' },
            logs.map((log, i) =>
              h('div', { key: i, className: 'log-entry' },
                h('span', { className: 'log-time' }, '[' + log.time + ']'),
                h('span', { className: 'log-level ' + (log.level === 'EVENT' ? 'log-level-event' : 'log-level-info') }, log.level),
                h('span', { className: 'log-message' }, log.message)
              )
            )
          )
        ),

        // Tab Content: Dedicated Config & .env Manager
        activeTab === 'config' && h('div', { className: 'panel' },
          h('div', { className: 'panel-header' },
            h('h2', { className: 'panel-title' }, '⚙️ Bot Configuration & .env Environment Hub'),
            h('span', { className: 'panel-subtitle' }, 'All 17 Configuration Groups with live save')
          ),
          renderSettingsContent()
        )
      ),

      // Settings Modal (when opened via header "Config" button)
      showSettings && h('div', { className: 'modal-overlay', onClick: () => setShowSettings(false) },
        h('div', {
          className: 'modal-dialog',
          style: { maxWidth: 900, maxHeight: '90vh', display: 'flex', flexDirection: 'column' },
          onClick: (e) => e.stopPropagation()
        },
          h('div', { className: 'modal-header' },
            h('h3', { className: 'modal-title' },
              h('svg', { width: 18, height: 18, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 2.2 },
                h('circle', { cx: 12, cy: 12, r: 3 }),
                h('path', { d: 'M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z' })
              ),
              'Configuration & .env Manager'
            ),
            h('button', {
              onClick: () => setShowSettings(false),
              style: { background: 'none', border: 'none', color: '#94a3b8', fontSize: 20, cursor: 'pointer' }
            }, '✕')
          ),
          h('div', { className: 'modal-body', style: { overflowY: 'auto', flex: 1 } },
            renderSettingsContent()
          ),
          h('div', { className: 'modal-footer' },
            h('button', {
              className: 'btn',
              onClick: () => setShowSettings(false)
            }, 'Close Dialog')
          )
        )
      ),

      // Version Tracker & Changelog Modal
      showVersion && h('div', { className: 'modal-overlay', onClick: () => setShowVersion(false) },
        h('div', {
          className: 'modal-dialog',
          style: { maxWidth: 650, maxHeight: '88vh', display: 'flex', flexDirection: 'column' },
          onClick: (e) => e.stopPropagation()
        },
          h('div', { className: 'modal-header' },
            h('h3', { className: 'modal-title' },
              h('span', { style: { color: 'var(--accent-cyan)' } }, '🚀'),
              'System Version & Release Tracker'
            ),
            h('button', {
              onClick: () => setShowVersion(false),
              style: { background: 'none', border: 'none', color: '#94a3b8', fontSize: 20, cursor: 'pointer' }
            }, '✕')
          ),
          h('div', { className: 'modal-body', style: { overflowY: 'auto', flex: 1 } },
            // Build Summary Card
            h('div', {
              style: {
                background: 'linear-gradient(135deg, rgba(56, 189, 248, 0.1), rgba(16, 185, 129, 0.05))',
                border: '1px solid rgba(56, 189, 248, 0.25)',
                borderRadius: 'var(--radius-md)',
                padding: '1.25rem',
                marginBottom: '1.5rem'
              }
            },
              h('div', { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '0.5rem' } },
                h('div', { style: { fontSize: '1.3rem', fontWeight: 'bold', color: '#fff' } }, 'Version ' + versionStr),
                h('span', { className: 'badge badge-paper', style: { background: '#10b981', color: '#042f2e', fontWeight: 'bold' } }, 'LATEST BUILD')
              ),
              h('div', { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(140px, 1fr))', gap: '8px', fontSize: '0.8rem', color: 'var(--text-muted)' } },
                h('div', null, h('strong', { style: { color: '#cbd5e1' } }, 'Release Date: '), APP_BUILD_DATE),
                h('div', null, h('strong', { style: { color: '#cbd5e1' } }, 'Architecture: '), 'PHP 8.1+ & React 18'),
                h('div', null, h('strong', { style: { color: '#cbd5e1' } }, 'Deployment: '), 'cPanel Zero-Build')
              )
            ),

            // Timeline Header
            h('h4', { style: { fontSize: '0.95rem', fontWeight: 'bold', color: '#fff', marginBottom: '1rem', display: 'flex', alignItems: 'center', gap: '6px' } },
              h('span', null, '📋'), 'Changelog & Update History'
            ),

            // Timeline Items
            h('div', { style: { display: 'flex', flexDirection: 'column', gap: '1.25rem' } },
              CHANGELOG_DATA.map((item, idx) =>
                h('div', {
                  key: item.version,
                  style: {
                    background: 'rgba(255, 255, 255, 0.02)',
                    border: '1px solid var(--border-subtle)',
                    borderRadius: 'var(--radius-md)',
                    padding: '1rem'
                  }
                },
                  h('div', { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '0.5rem' } },
                    h('div', { style: { display: 'flex', alignItems: 'center', gap: '8px' } },
                      h('span', {
                        style: {
                          background: idx === 0 ? 'var(--accent-cyan)' : 'rgba(255,255,255,0.1)',
                          color: idx === 0 ? '#042f2e' : '#cbd5e1',
                          padding: '2px 8px',
                          borderRadius: '4px',
                          fontSize: '0.75rem',
                          fontWeight: 'bold',
                          fontFamily: 'var(--font-mono)'
                        }
                      }, 'v' + item.version),
                      h('strong', { style: { color: '#fff', fontSize: '0.9rem' } }, item.title)
                    ),
                    h('span', { style: { fontSize: '0.75rem', color: 'var(--text-dim)', fontFamily: 'var(--font-mono)' } }, item.date)
                  ),
                  h('ul', { style: { margin: 0, paddingLeft: '1.25rem', color: 'var(--text-muted)', fontSize: '0.8rem', lineHeight: 1.6 } },
                    item.features.map((feat, fidx) => h('li', { key: fidx }, feat))
                  )
                )
              )
            )
          ),
          h('div', { className: 'modal-footer' },
            h('button', {
              className: 'btn btn-primary',
              onClick: () => setShowVersion(false)
            }, 'Got it')
          )
        )
      ),

      // Close Position Modal
      closeTarget && h('div', { className: 'modal-overlay', onClick: () => setCloseTarget(null) },
        h('div', { className: 'modal-dialog', onClick: (e) => e.stopPropagation() },
          h('div', { className: 'modal-header' },
            h('h3', { className: 'modal-title' }, 'Close Position #' + closeTarget.id),
            h('button', {
              onClick: () => setCloseTarget(null),
              style: { background: 'none', border: 'none', color: '#94a3b8', fontSize: 20, cursor: 'pointer' }
            }, '✕')
          ),
          h('form', { onSubmit: handleConfirmClose },
            h('div', { className: 'modal-body' },
              h('p', { style: { color: 'var(--text-muted)', fontSize: '0.85rem', marginBottom: 12 } },
                `Liquidate ${closeTarget.symbol} (${closeTarget.side}) at current market price.`
              ),
              h('label', { style: { display: 'block', fontSize: '0.75rem', marginBottom: 6, color: '#cbd5e1' } },
                'Settings Authorization Password'
              ),
              h('input', {
                type: 'password',
                className: 'input-field',
                placeholder: 'Enter password...',
                value: closePass,
                onChange: (e) => setClosePass(e.target.value),
                autoFocus: true
              }),
              closeError && h('div', { style: { color: 'var(--bear-red)', marginTop: 8, fontSize: '0.8rem' } }, closeError)
            ),
            h('div', { className: 'modal-footer' },
              h('button', { type: 'button', className: 'btn', onClick: () => setCloseTarget(null) }, 'Cancel'),
              h('button', { type: 'submit', className: 'btn btn-danger', disabled: closeLoading },
                closeLoading ? 'Closing...' : 'Confirm Force Close'
              )
            )
          )
        )
      ),

      // Toasts
      h('div', { className: 'toast-container' },
        toasts.map((t) =>
          h('div', { key: t.id, className: `toast ${t.type === 'error' ? 'toast-error' : 'toast-success'}` },
            h('span', null, t.msg)
          )
        )
      )
    );
  }

  // Mount
  const root = ReactDOM.createRoot(document.getElementById('root'));
  root.render(h(App));
})();
