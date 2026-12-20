import React, { useState, useMemo } from 'react';

export const DailyPnlChart = React.memo(({ dailyData = [] }) => {
  const [hoveredDay, setHoveredDay] = useState(null);

  const { days, maxAbsPnl, totalUsd, totalPct } = useMemo(() => {
    if (!dailyData || dailyData.length === 0) {
      return { days: [], maxAbsPnl: 10, totalUsd: 0, totalPct: 0 };
    }
    const slice = dailyData.slice(-14);
    const maxAbs = Math.max(...slice.map((d) => Math.abs(parseFloat(d.pnl_usdt ?? d.pnl ?? 0))), 10);
    const sumUsd = slice.reduce((acc, d) => acc + parseFloat(d.pnl_usdt ?? d.pnl ?? 0), 0);
    const sumPct = slice.reduce((acc, d) => acc + parseFloat(d.pnl_percent ?? d.pnl ?? 0), 0);
    return { days: slice, maxAbsPnl: maxAbs, totalUsd: sumUsd, totalPct: sumPct };
  }, [dailyData]);

  if (days.length === 0) {
    return (
      <div className="panel" style={{ height: '340px', display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
        <span style={{ color: 'var(--text-dim)' }}>No daily PnL recorded</span>
      </div>
    );
  }

  const width = 450;
  const height = 240;
  const paddingX = 25;
  const paddingY = 25;
  const zeroY = height / 2;

  const barWidth = Math.max(8, (width - paddingX * 2) / days.length - 8);

  return (
    <div className="panel">
      <div className="panel-header">
        <div>
          <h2 className="panel-title">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--bull-green)" strokeWidth="2.2">
              <rect width="18" height="18" x="3" y="3" rx="2" />
              <path d="M7 17v-4" />
              <path d="M12 17v-8" />
              <path d="M17 17v-6" />
            </svg>
            Daily PnL Distribution
          </h2>
          <span className="panel-subtitle">
            Last 14 sessions • {totalUsd >= 0 ? '+' : '-'}${Math.abs(totalUsd).toFixed(2)} ({totalPct >= 0 ? '+' : ''}{totalPct.toFixed(2)}%)
          </span>
        </div>
      </div>

      <div style={{ position: 'relative', width: '100%', overflow: 'hidden' }}>
        <svg
          viewBox={`0 0 ${width} ${height}`}
          style={{ width: '100%', height: 'auto', display: 'block', overflow: 'visible' }}
          onMouseLeave={() => setHoveredDay(null)}
        >
          {/* Zero baseline */}
          <line
            x1={paddingX}
            y1={zeroY}
            x2={width - paddingX}
            y2={zeroY}
            stroke="rgba(255, 255, 255, 0.15)"
            strokeWidth="1.5"
          />

          {/* Reference lines */}
          <line
            x1={paddingX}
            y1={paddingY}
            x2={width - paddingX}
            y2={paddingY}
            stroke="rgba(255, 255, 255, 0.04)"
            strokeDasharray="3 3"
          />
          <line
            x1={paddingX}
            y1={height - paddingY}
            x2={width - paddingX}
            y2={height - paddingY}
            stroke="rgba(255, 255, 255, 0.04)"
            strokeDasharray="3 3"
          />

          {days.map((d, i) => {
            const pnlUsd = parseFloat(d.pnl_usdt ?? d.pnl ?? 0);
            const isProfit = pnlUsd >= 0;
            const barHeight = (Math.abs(pnlUsd) / maxAbsPnl) * (zeroY - paddingY);
            const x = paddingX + i * ((width - paddingX * 2) / days.length) + 4;
            const y = isProfit ? zeroY - barHeight : zeroY;

            return (
              <g key={i} onMouseEnter={() => setHoveredDay(d)}>
                <rect
                  x={x}
                  y={y}
                  width={barWidth}
                  height={Math.max(2, barHeight)}
                  rx="3"
                  fill={isProfit ? '#10b981' : '#f43f5e'}
                  opacity={hoveredDay === d ? 1 : 0.85}
                  style={{
                    cursor: 'pointer',
                    transition: 'opacity 0.15s ease'
                  }}
                />
              </g>
            );
          })}
        </svg>

        {hoveredDay && (
          <div
            style={{
              position: 'absolute',
              top: '8px',
              right: '12px',
              background: 'rgba(15, 23, 42, 0.95)',
              border: '1px solid var(--border-subtle)',
              borderRadius: '6px',
              padding: '0.4rem 0.75rem',
              fontFamily: 'var(--font-mono)',
              fontSize: '0.74rem',
              pointerEvents: 'none'
            }}
          >
            <div style={{ color: '#94a3b8' }}>{hoveredDay.date || hoveredDay.day}</div>
            <div style={{ color: parseFloat(hoveredDay.pnl_usdt ?? hoveredDay.pnl ?? 0) >= 0 ? '#10b981' : '#f43f5e', fontWeight: 'bold' }}>
              PnL: {parseFloat(hoveredDay.pnl_usdt ?? hoveredDay.pnl ?? 0) >= 0 ? '+' : '-'}${Math.abs(parseFloat(hoveredDay.pnl_usdt ?? hoveredDay.pnl ?? 0)).toFixed(2)} ({parseFloat(hoveredDay.pnl_percent ?? hoveredDay.pnl ?? 0) >= 0 ? '+' : ''}{parseFloat(hoveredDay.pnl_percent ?? hoveredDay.pnl ?? 0).toFixed(2)}%)
            </div>
            {hoveredDay.trades && (
              <div style={{ color: 'var(--text-muted)' }}>
                Trades: {hoveredDay.trades} | Win: {hoveredDay.win_rate}%
              </div>
            )}
          </div>
        )}
      </div>
    </div>
  );
});
