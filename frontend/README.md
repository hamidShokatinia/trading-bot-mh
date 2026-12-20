# Trading Bot React Dashboard

High-tech, real-time cryptocurrency paper and live trading control terminal built with React 18 and Vite.

## Architecture

- **Frontend Core**: React 18, Vite, JetBrains Mono & Inter typography.
- **Styling**: Vanilla CSS Design Tokens, Cybernetic dark glassmorphism, responsive grid.
- **Data & Real-Time Sync**:
  - Connects to the PHP backend API via `/dashboard.php?format=json`.
  - Connects to Toobit WebSocket market data (`wss://stream.toobit.com/quote/ws/v1`) for sub-second mark price tick flashing.
  - Automatically falls back to high-fidelity simulated demo mode if the PHP backend is offline.
- **Deployment**:
  - Standalone cPanel / PHP access via `/terminal.php` or `/dashboard.php?view=react`.
  - Development via Vite dev server.

## Features

1. **Terminal Topbar**: Real-time status badges (Live vs Paper mode, Toobit feed status, countdown to day reset, auto-refresh rate selector, force sync button).
2. **KPI Stat Cards**: Total realized PnL, Win rate accuracy, Profit factor, Maximum drawdown, and Paper/Live margin balances.
3. **Interactive Charts**:
   - SVG Equity Curve with gradient area glows and interactive date/equity crosshairs.
   - 14-session Daily PnL Distribution with green/red profit-and-loss bars and tooltips.
4. **Active Positions (Live Blotter)**:
   - Live tick animations (`tick-up` green flash, `tick-down` red flash) on incoming price quotes.
   - Long and Short neon badges, entry price, liquidation / stop loss, and take profit targets.
   - Password-gated Force Close modal to execute manual liquidations directly through the risk engine.
5. **Trade History Blotter**:
   - Filter by Strategy, Symbol, and Outcome (Win / Loss / Breakeven).
   - Real-time search query filter.
   - One-click CSV export for offline analysis and backtesting.
6. **Strategy Performance & Directional Bias**:
   - Comparative Long vs Short performance bars and metrics.
   - Individual strategy cards (Funding Arbitrage, Futures Grid, Breakout ATR, AI Sentiment Probe).
7. **AI & Model Probes**:
   - Recent neural sentiment reviews and score breakdown.
   - Interactive Cursor LLM model probe execution with polling status.
8. **Runtime System Logs**:
   - Cyber console viewer with log level filtering (INFO, EVENT, WARNING, ERROR).
   - Auto-scroll lock toggle and instant grep search.

## Development

```bash
cd frontend
npm install
npm run dev
```

The Vite dev server will run on `http://localhost:3000` and proxy API calls to your local PHP server on port `8000`.

## Production Build

```bash
npm run build
```

This compiles the assets into `../public/app/`.
