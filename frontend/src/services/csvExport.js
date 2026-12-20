/**
 * Advanced CSV Export Utility for Trading Bot MH
 * Supports RFC 4180 compliance, UTF-8 BOM for Microsoft Excel compatibility,
 * and comprehensive trade ledger / system telemetry formatting.
 */

/**
 * Escapes a single cell value for CSV following RFC 4180
 * @param {any} val
 * @returns {string}
 */
export function escapeCsvCell(val) {
  if (val === null || val === undefined) {
    return '""';
  }

  let str = '';
  if (typeof val === 'object') {
    str = JSON.stringify(val);
  } else {
    str = String(val);
  }

  // If cell contains commas, quotes, or newlines, enclose in double quotes and escape existing quotes
  if (/[",\r\n]/.test(str)) {
    return `"${str.replace(/"/g, '""')}"`;
  }

  return `"${str}"`;
}

/**
 * Calculates human-readable holding duration between open and close timestamps
 * @param {string|number} openedAt
 * @param {string|number} closedAt
 * @returns {{ text: string, seconds: number|null }}
 */
export function calculateDuration(openedAt, closedAt) {
  if (!openedAt || !closedAt) {
    return { text: '—', seconds: null };
  }

  const parseTs = (val) => {
    if (!val) return NaN;
    if (typeof val === 'number') return val > 9999999999 ? val : val * 1000;
    const str = String(val).trim();
    if (!str) return NaN;
    if (/^\d+$/.test(str)) {
      const num = Number(str);
      return num > 9999999999 ? num : num * 1000;
    }
    const normalized = str.includes(' ') && !str.includes('T') ? str.replace(' ', 'T') : str;
    return new Date(normalized).getTime();
  };

  const start = parseTs(openedAt);
  const end = parseTs(closedAt);

  if (isNaN(start) || isNaN(end) || end < start) {
    return { text: '—', seconds: null };
  }

  const totalSec = Math.floor((end - start) / 1000);
  const days = Math.floor(totalSec / 86400);
  const hours = Math.floor((totalSec % 86400) / 3600);
  const mins = Math.floor((totalSec % 3600) / 60);
  const secs = totalSec % 60;

  let text = '';
  if (days > 0) {
    text = `${days}d ${hours}h ${mins}m`;
  } else if (hours > 0) {
    text = `${hours}h ${mins}m`;
  } else if (mins > 0) {
    text = `${mins}m ${secs}s`;
  } else {
    text = `${secs}s`;
  }

  return { text, seconds: totalSec };
}

/**
 * Calculates Risk to Reward ratio
 * @param {number|string} entry
 * @param {number|string} sl
 * @param {number|string} tp
 * @param {string} side
 * @returns {string}
 */
export function calculateRiskReward(entry, sl, tp, side = 'LONG') {
  const e = parseFloat(entry);
  const s = parseFloat(sl);
  const t = parseFloat(tp);

  if (!e || !s || !t) return '—';

  const isLong = String(side).toUpperCase() === 'LONG';
  const risk = isLong ? (e - s) : (s - e);
  const reward = isLong ? (t - e) : (e - t);

  if (risk <= 0 || reward <= 0) return '—';

  const ratio = (reward / risk).toFixed(2);
  return `1:${ratio}`;
}

/**
 * Determines outcome status (WIN / LOSS / BREAKEVEN) from PnL
 * @param {number|string} pnl
 * @param {string} rawResult
 * @returns {'WIN'|'LOSS'|'BREAKEVEN'}
 */
export function getOutcome(pnl, rawResult = '') {
  if (rawResult) {
    const norm = String(rawResult).toUpperCase().trim();
    if (norm === 'WIN' || norm === 'TP_HIT' || norm === 'TAKE_PROFIT') return 'WIN';
    if (norm === 'LOSS' || norm === 'SL_HIT' || norm === 'STOP_LOSS') return 'LOSS';
    if (norm === 'BREAKEVEN') return 'BREAKEVEN';
  }

  const val = parseFloat(pnl || 0);
  if (val > 0.05) return 'WIN';
  if (val < -0.05) return 'LOSS';
  return 'BREAKEVEN';
}

/**
 * Core download helper that triggers client-side file save with UTF-8 BOM
 * @param {string} filename
 * @param {string[]} headers
 * @param {Array<Array<any>>} rows
 */
export function downloadCsv(filename, headers, rows) {
  // UTF-8 Byte Order Mark (BOM) prevents character corruption in MS Excel
  const BOM = '\uFEFF';
  const headerLine = headers.map(escapeCsvCell).join(',');
  const rowLines = rows.map((r) => r.map(escapeCsvCell).join(','));
  const csvContent = BOM + [headerLine, ...rowLines].join('\r\n');

  const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');

  link.setAttribute('href', url);
  link.setAttribute('download', filename);
  link.style.visibility = 'hidden';
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);

  setTimeout(() => {
    URL.revokeObjectURL(url);
  }, 1500);
}

/**
 * Exports complete closed trades / positions history to CSV
 * Includes Assets, Entry/Exit, Win/Loss, SL, TP, Timing, Duration, PnL, Leverage & Decision factors
 * @param {Array<object>} trades
 * @param {string} [filenamePrefix='trade_positions_history']
 */
export function exportTradesToCsv(trades = [], filenamePrefix = 'trade_positions_history') {
  if (!trades || trades.length === 0) {
    alert('No trade history data available to export.');
    return;
  }

  const headers = [
    'Position ID',
    'Asset / Symbol',
    'Side',
    'Status',
    'Outcome (Win/Loss)',
    'Leverage',
    'Entry Price ($)',
    'Break-Even Price ($)',
    'Exit Price ($)',
    'Stop Loss ($)',
    'Take Profit ($)',
    'Risk:Reward (R:R)',
    'Gross PnL ($)',
    'Open Fee ($)',
    'Close Fee ($)',
    'Funding Fee ($)',
    'Total Fees ($)',
    'Net Realized PnL ($)',
    'Leveraged PnL (%)',
    'Position Margin ($)',
    'Coin Quantity',
    'Opened At (Time)',
    'Closed At (Time)',
    'Holding Duration',
    'Duration (Seconds)',
    'Strategy',
    'Close Reason',
    'Execution Book',
    'AI Decision',
    'AI Rationale'
  ];

  const rows = trades.map((t) => {
    const entryPrice = parseFloat(t.entry_price || 0);
    const breakEven = parseFloat(t.break_even_price || 0);
    const exitPrice = parseFloat(t.exit_price ?? t.close_price ?? t.current_price ?? entryPrice);
    const stopLoss = t.stop_loss ? parseFloat(t.stop_loss) : null;
    const takeProfit = t.take_profit ? parseFloat(t.take_profit) : null;
    const grossUsd = parseFloat(t.gross_pnl_usdt ?? t.realized_pnl_usdt ?? t.pnl ?? 0);
    const openFeeUsd = parseFloat(t.open_fee ?? 0);
    const closeFeeUsd = parseFloat(t.close_fee ?? 0);
    const fundingFeeUsd = parseFloat(t.funding_fee ?? 0);
    const totalFeesUsd = parseFloat(t.total_fees ?? (openFeeUsd + closeFeeUsd + fundingFeeUsd));
    const pnlUsd = parseFloat(t.net_pnl_usdt ?? t.pnl ?? t.realized_pnl_usdt ?? t.position_pnl_usdt ?? 0);
    const pnlPct = parseFloat(t.pnl_percent ?? t.leveraged_pnl_percent ?? 0);
    const outcome = getOutcome(pnlUsd, t.result || t.close_reason || t.status);

    const openedAt = t.opened_at || t.created_at || '';
    const closedAt = t.closed_at || '';
    const durationInfo = calculateDuration(openedAt, closedAt);
    const rrRatio = calculateRiskReward(entryPrice, stopLoss, takeProfit, t.side);

    const posMargin = parseFloat(t.position_size || 0);
    const posQty = parseFloat(t.quantity || t.size || 0);
    const effectiveMargin = posMargin > 0 ? posMargin : (posQty > 0 && entryPrice > 0 ? (posQty * entryPrice / (t.leverage || 1)) : 100);

    const modeRaw = String(t.mode || '').toLowerCase();
    const expKey = String(t.experiment_key || '').toLowerCase();
    const mode = t.is_live
      ? 'Live'
      : (t.mode || t.experiment_key || 'Paper');
    const closeReason = t.close_reason || t.result || t.status || 'MANUAL';

    return [
      `#${t.id}`,
      t.symbol || '—',
      String(t.side || 'LONG').toUpperCase(),
      t.status || 'CLOSED',
      outcome,
      `${t.leverage || 1}x`,
      entryPrice > 0 ? entryPrice.toFixed(4) : '0.0000',
      breakEven > 0 ? breakEven.toFixed(6) : '—',
      exitPrice > 0 ? exitPrice.toFixed(4) : '0.0000',
      stopLoss ? stopLoss.toFixed(4) : '—',
      takeProfit ? takeProfit.toFixed(4) : '—',
      rrRatio,
      `${grossUsd >= 0 ? '+' : ''}${grossUsd.toFixed(4)}`,
      openFeeUsd.toFixed(4),
      closeFeeUsd.toFixed(4),
      fundingFeeUsd.toFixed(4),
      totalFeesUsd.toFixed(4),
      `${pnlUsd >= 0 ? '+' : ''}${pnlUsd.toFixed(4)}`,
      `${pnlPct >= 0 ? '+' : ''}${pnlPct.toFixed(2)}%`,
      effectiveMargin.toFixed(2),
      posQty > 0 ? posQty.toString() : '—',
      openedAt || '—',
      closedAt || '—',
      durationInfo.text,
      durationInfo.seconds !== null ? durationInfo.seconds : '—',
      t.strategy || t.strategy_slug || 'Default',
      closeReason,
      mode,
      t.ai_decision || '—',
      t.ai_rationale || '—'
    ];
  });

  const timestamp = new Date().toISOString().replace(/[:.]/g, '-').slice(0, 19);
  downloadCsv(`${filenamePrefix}_${timestamp}.csv`, headers, rows);
}

/**
 * Exports system runtime logs to CSV
 * @param {Array<object>} logs
 * @param {string} [filenamePrefix='system_runtime_logs']
 */
export function exportLogsToCsv(logs = [], filenamePrefix = 'system_runtime_logs') {
  if (!logs || logs.length === 0) {
    alert('No log entries match the current filter to export.');
    return;
  }

  const headers = [
    'Timestamp',
    'Execution Book',
    'Log Level',
    'Event Message',
    'Source / Component',
    'Context Telemetry (JSON)'
  ];

  const rows = logs.map((e) => {
    const book = (e.book || 'shared').toUpperCase();
    const level = (e.level || 'INFO').toUpperCase();
    const message = typeof e.message === 'string' ? e.message : JSON.stringify(e.message || '');
    const source = e.file || e.source || '—';
    const context = e.context ? JSON.stringify(e.context) : '';

    return [
      e.ts || 'NOW',
      book,
      level,
      message,
      source,
      context
    ];
  });

  const timestamp = new Date().toISOString().replace(/[:.]/g, '-').slice(0, 19);
  downloadCsv(`${filenamePrefix}_${timestamp}.csv`, headers, rows);
}

/**
 * Exports active open positions to CSV
 * @param {Array<object>} positions
 * @param {object} [livePrices={}]
 * @param {string} [filenamePrefix='active_open_positions']
 */
export function exportPositionsToCsv(positions = [], livePrices = {}, filenamePrefix = 'active_open_positions') {
  if (!positions || positions.length === 0) {
    alert('No active open positions to export.');
    return;
  }

  const headers = [
    'Position ID',
    'Asset / Symbol',
    'Side',
    'Leverage',
    'Position Margin ($)',
    'Coin Quantity',
    'Entry Price ($)',
    'Break-Even Price ($)',
    'Current / Mark Price ($)',
    'Stop Loss ($)',
    'Take Profit ($)',
    'Take Profit 2 ($)',
    'Take Profit 3 ($)',
    'Est. Fees ($)',
    'Unrealized PnL ($)',
    'Net Unrealized PnL ($)',
    'Unrealized PnL (%)',
    'Strategy',
    'Opened At (Time)',
    'Time in Trade',
    'Trading Book'
  ];

  const rows = positions.map((pos) => {
    const wsMark = parseFloat(livePrices[pos.symbol] || 0);
    const hasWsMark = Number.isFinite(wsMark) && wsMark > 0;
    const liveMark = hasWsMark ? wsMark : (pos.mark_price || pos.current_price || pos.entry_price || 0);
    const entry = parseFloat(pos.entry_price || 1);
    const lev = parseFloat(pos.leverage || 1);
    const isLong = String(pos.side || 'LONG').toUpperCase() === 'LONG';
    const takerRate = 0.0006;

    const posMargin = parseFloat(pos.position_size || 0);
    let posQty = parseFloat(pos.quantity || pos.size || 0);
    if (posQty <= 0 && posMargin > 0 && entry > 0) {
      posQty = (posMargin * lev) / entry;
    }
    const effectiveMargin = posMargin > 0 ? posMargin : (posQty > 0 ? (posQty * entry / lev) : 100);
    const markNum = parseFloat(liveMark || 0);
    const grossCalc = posQty > 0
      ? (isLong ? (markNum - entry) : (entry - markNum)) * posQty
      : ((isLong ? (markNum - entry) : (entry - markNum)) / entry) * lev * effectiveMargin;
    const hasExchangeUpnl = Boolean(pos.is_live)
      && pos.exchange_unrealized_pnl !== null
      && pos.exchange_unrealized_pnl !== undefined
      && Number.isFinite(Number(pos.exchange_unrealized_pnl));
    const grossUsd = (!hasWsMark && hasExchangeUpnl) ? parseFloat(pos.exchange_unrealized_pnl) : grossCalc;
    const openFeeAbs = pos.open_fee !== undefined && pos.open_fee !== null ? Math.abs(parseFloat(pos.open_fee)) : (entry * posQty * takerRate);
    const estCloseFeeAbs = markNum > 0 && posQty > 0 ? (markNum * posQty * takerRate) : (entry * posQty * takerRate);
    const fundingFee = parseFloat(pos.funding_fee || 0);
    const totalFeeAbs = openFeeAbs + estCloseFeeAbs + Math.abs(fundingFee < 0 ? fundingFee : 0);
    const pnlUsd = grossUsd - openFeeAbs - estCloseFeeAbs + fundingFee;
    const pnlPct = effectiveMargin > 0 ? (grossUsd / effectiveMargin) * 100 : 0;

    let breakEven = parseFloat(pos.break_even_price || 0);
    if (!(breakEven > 0) && entry > 0) {
      breakEven = posQty > 0
        ? (isLong ? ((entry * posQty) + openFeeAbs + Math.abs(fundingFee)) / (posQty * (1 - takerRate)) : Math.max(0, ((entry * posQty) - openFeeAbs - Math.abs(fundingFee)) / (posQty * (1 + takerRate))))
        : (isLong ? (entry * (1 + takerRate)) / (1 - takerRate) : (entry * (1 - takerRate)) / (1 + takerRate));
    }

    const openedAt = pos.opened_at || pos.created_at || '';
    const nowIso = new Date().toISOString();
    const durationInfo = calculateDuration(openedAt, nowIso);

    const mode = pos.is_live ? 'Live' : (pos.mode || 'Paper');

    return [
      `#${pos.id}`,
      pos.symbol,
      pos.side?.toUpperCase() || 'LONG',
      `${lev}x`,
      effectiveMargin.toFixed(2),
      posQty > 0 ? posQty.toString() : '—',
      entry.toFixed(4),
      breakEven > 0 ? breakEven.toFixed(6) : '—',
      markNum.toFixed(4),
      pos.stop_loss ? parseFloat(pos.stop_loss).toFixed(4) : '—',
      pos.take_profit ? parseFloat(pos.take_profit).toFixed(4) : '—',
      pos.take_profit_2 ? parseFloat(pos.take_profit_2).toFixed(4) : '—',
      pos.take_profit_3 ? parseFloat(pos.take_profit_3).toFixed(4) : '—',
      `-${totalFeeAbs.toFixed(4)}`,
      `${grossUsd >= 0 ? '+' : ''}${grossUsd.toFixed(4)}`,
      `${pnlUsd >= 0 ? '+' : ''}${pnlUsd.toFixed(4)}`,
      `${pnlPct >= 0 ? '+' : ''}${pnlPct.toFixed(2)}%`,
      pos.strategy || pos.strategy_slug || 'Default',
      openedAt || '—',
      durationInfo.text,
      mode
    ];
  });

  const timestamp = new Date().toISOString().replace(/[:.]/g, '-').slice(0, 19);
  downloadCsv(`${filenamePrefix}_${timestamp}.csv`, headers, rows);
}
