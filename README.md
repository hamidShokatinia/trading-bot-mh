# Trading Signal & Paper Trading Bot

PHP 8 + MySQL research system for cryptocurrency signals and paper trading on shared cPanel hosting. It does not place real orders and does not claim any strategy is profitable.

## Current status

Paper-trading architecture v1:

- Shared pipeline: MarketData → Strategies → SignalEngine → RiskManager → OrderManager → Paper/Live executor
- Modes: `disabled` | `paper` | `live` (`TRADING_ENABLED=false` by default; live orders need both `TRADING_MODE=live` and `TRADING_ENABLED=true`)
- v1 strategies enabled: Funding Arbitrage, Futures Grid (others stubbed/disabled)
- CLI: `php artisan trading:status` (custom dispatcher, not Laravel)

Steps 1-12 remain for the legacy trend/breakout/AI paper MVP (still supported).

- Market data: Toobit public REST
- Indicators: EMA, RSI, MACD, ATR, ADX, Bollinger Bands
- Strategies: trend, breakout, AI, funding arbitrage, futures grid (+ stubs)
- ATR-based SL/TP, paper fees/slippage/funding simulation
- Telegram signal + reply updates + TP/SL close notices
- Cron-safe scanner and position monitor
- Performance reporting via dashboard and Telegram
- Real Toobit orders hard-gated (never default-on)

## Requirements

- PHP 8.1+ with cURL, JSON, PDO, and pdo_mysql
- PHP 8.2+ 64-bit plus Composer when using the Telegram user-account signal watcher (`danog/madelineproto` 8)
- MySQL 8.x
- Composer optional for the core bot (PSR-4 fallback autoload is included)
- Cron (cPanel)

## Setup

1. Copy `.env.example` to `.env` and fill MySQL + Telegram values.
2. Point the web document root to `public/`.
3. Import `database/schema.sql` in phpMyAdmin, or run `php database/install.php`.
4. Make `storage/logs`, `storage/cache`, and `storage/locks` writable.

```bash
php public/index.php
php tests/run.php
php artisan trading:status
php artisan trading:start
php cron/market_scan.php
php cron/position_monitor.php
```

After pulling v1 schema changes, run `php database/install.php` (or deploy migrate) so ledger tables exist.

cPanel cron examples:

```text
* * * * * php /home/USER/trading-bot/cron/position_monitor.php
* * * * * php /home/USER/trading-bot/cron/market_scan.php
* * * * * php /home/USER/trading-bot/cron/telegram_signal_watch.php
0 0 * * * php /home/USER/trading-bot/cron/daily_status.php
```

## OHLC resolution

`OHLC_MODE` controls candles that pierce both SL and TP:

- `CONSERVATIVE` (default, paper trading): assume SL first
- `OPTIMISTIC`: assume TP first
- `AMBIGUOUS`: do not close; no silent guess

## Architecture

Strategy → Signal → Risk Manager → Paper Trader → Position Manager → Performance Analyzer

Future real trading uses `ExchangeInterface` only. Do not add live orders until explicitly requested.

## Notes

This is a measurement and paper-trading system. Profit factor, expectancy, drawdown, and out-of-sample tests matter more than win rate. No strategy here is guaranteed profitable.
