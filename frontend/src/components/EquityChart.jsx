import React, { useState, useMemo } from 'react';

export const EquityChart = React.memo(({ dailyData = [] }) => {
  const [hoverIndex, setHoverIndex] = useState(null);
  const [timeframe, setTimeframe] = useState('30D');

  const chartCalc = useMemo(() => {
    if (!dailyData || dailyData.length === 0) return null;

    const baseline = 1000;
    let running = baseline;
    const points = dailyData.map((d) => {
      const usd = parseFloat(d.pnl_usdt ?? d.pnl ?? 0);
      const pct = parseFloat(d.pnl_percent ?? d.pnl ?? 0);
      running += usd;
      return {
        date: d.date || d.day,
        pnlUsd: usd,
        pnlPct: pct,
        equity: Math.round(running * 100) / 100
      };
    });

    const filteredPoints = timeframe === '7D'
      ? points.slice(-7)
      : timeframe === '14D'
      ? points.slice(-14)
      : points;

    const equities = filteredPoints.map((p) => p.equity);
    const minEquity = Math.min(...equities) * 0.998;
    const maxEquity = Math.max(...equities) * 1.002;
    const range = maxEquity - minEquity || 1;
    const width = 800;
    const height = 240;
    const paddingX = 40;
    const paddingY = 25;

    const getX = (i) => paddingX + (i / (filteredPoints.length - 1 || 1)) * (width - paddingX * 2);
    const getY = (val) => height - paddingY - ((val - minEquity) / range) * (height - paddingY * 2);

    const pathD = filteredPoints.reduce((acc, pt, i) => {
      const x = getX(i);
      const y = getY(pt.equity);
      return i === 0 ? `M ${x} ${y}` : `${acc} L ${x} ${y}`;
    }, '');

    const areaD = pathD
      ? `${pathD} L ${getX(filteredPoints.length - 1)} ${height - paddingY} L ${getX(0)} ${height - paddingY} Z`
      : '';

    return { filteredPoints, minEquity, maxEquity, range, width, height, paddingX, paddingY, pathD, areaD, getX, getY };
  }, [dailyData, timeframe]);

  if (!chartCalc) {
    return (
      <div className="panel" style={{ height: '340px', display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
        <span style={{ color: 'var(--text-dim)' }}>No equity history available</span>
      </div>
    );
  }

  const { filteredPoints, minEquity, range, width, height, paddingX, paddingY, pathD, areaD, getX, getY } = chartCalc;
  const hoveredPoint = hoverIndex !== null ? filteredPoints[hoverIndex] : null;

  return (
    <div className="panel">
      <div className="panel-header">
        <div>
          <h2 className="panel-title">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--accent-cyan)" strokeWidth="2.2">
              <path d="M3 3v18h18" />
              <path d="m19 9-5 5-4-4-3 3" />
            </svg>
            Account Equity Curve
          </h2>
          <span className="panel-subtitle">Cumulative portfolio growth</span>
        </div>

        <div style={{ display: 'flex', gap: '0.4rem' }}>
          {['7D', '14D', '30D'].map((tf) => (
            <button
              key={tf}
              className={`btn ${timeframe === tf ? 'btn-primary' : ''}`}
              style={{ padding: '0.25rem 0.6rem', fontSize: '0.72rem' }}
              onClick={() => {
                setTimeframe(tf);
                setHoverIndex(null);
              }}
            >
              {tf}
            </button>
          ))}
        </div>
      </div>

      <div style={{ position: 'relative', width: '100%', overflow: 'hidden' }}>
        <svg
          viewBox={`0 0 ${width} ${height}`}
          style={{ width: '100%', height: 'auto', display: 'block', overflow: 'visible' }}
          onMouseLeave={() => setHoverIndex(null)}
        >
          <defs>
            <linearGradient id="equityGlow" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stopColor="#10b981" stopOpacity="0.35" />
              <stop offset="60%" stopColor="#0284c7" stopOpacity="0.10" />
              <stop offset="100%" stopColor="var(--chart-fill-end)" stopOpacity="0" />
            </linearGradient>
            <linearGradient id="lineGrad" x1="0" y1="0" x2="1" y2="0">
              <stop offset="0%" stopColor="#38bdf8" />
              <stop offset="100%" stopColor="#10b981" />
            </linearGradient>
          </defs>

          {/* Grid lines */}
          {[0, 0.33, 0.66, 1].map((pct, i) => {
            const y = height - paddingY - pct * (height - paddingY * 2);
            const val = minEquity + pct * range;
            return (
              <g key={i}>
                <line
                  x1={paddingX}
                  y1={y}
                  x2={width - paddingX}
                  y2={y}
                  stroke="var(--chart-grid)"
                  strokeDasharray="4 4"
                />
                <text
                  x={paddingX - 6}
                  y={y + 4}
                  fill="var(--text-dim)"
                  fontSize="10"
                  fontFamily="JetBrains Mono"
                  textAnchor="end"
                >
                  ${Math.round(val).toLocaleString()}
                </text>
              </g>
            );
          })}

          {/* Area under curve */}
          <path d={areaD} fill="url(#equityGlow)" />

          {/* Curve Line */}
          <path
            d={pathD}
            fill="none"
            stroke="url(#lineGrad)"
            strokeWidth="2.6"
            strokeLinecap="round"
            strokeLinejoin="round"
          />

          {/* Interaction Overlay Dots & Vertical Bar */}
          {filteredPoints.map((pt, i) => {
            const cx = getX(i);
            const cy = getY(pt.equity);
            const isHovered = hoverIndex === i;

            return (
              <g key={i}>
                <circle
                  cx={cx}
                  cy={cy}
                  r={isHovered ? 6 : 3.5}
                  fill={isHovered ? 'var(--text-strong)' : '#10b981'}
                  stroke="var(--bg-app)"
                  strokeWidth="2"
                  style={{ cursor: 'pointer', transition: 'all 0.15s ease' }}
                  onMouseEnter={() => setHoverIndex(i)}
                />
                {/* Hit area */}
                <rect
                  x={cx - (width / filteredPoints.length) / 2}
                  y={0}
                  width={width / filteredPoints.length}
                  height={height}
                  fill="transparent"
                  style={{ cursor: 'pointer' }}
                  onMouseEnter={() => setHoverIndex(i)}
                />
              </g>
            );
          })}

          {/* Active Crosshair line */}
          {hoveredPoint && (
            <line
              x1={getX(hoverIndex)}
              y1={paddingY}
              x2={getX(hoverIndex)}
              y2={height - paddingY}
              stroke="rgba(56, 189, 248, 0.5)"
              strokeDasharray="3 3"
            />
          )}
        </svg>

        {/* Hover Tooltip floating box */}
        {hoveredPoint && (
          <div
            style={{
              position: 'absolute',
              top: '12px',
              left: `${(hoverIndex / (filteredPoints.length - 1)) * 80 + 10}%`,
              transform: 'translateX(-50%)',
              background: 'var(--bg-elevated)',
              border: '1px solid var(--accent-cyan)',
              borderRadius: '8px',
              padding: '0.45rem 0.8rem',
              boxShadow: 'var(--shadow-toast)',
              pointerEvents: 'none',
              fontFamily: 'var(--font-mono)',
              fontSize: '0.78rem',
              zIndex: 10
            }}
          >
            <div style={{ color: 'var(--text-muted)', fontSize: '0.7rem' }}>{hoveredPoint.date}</div>
            <div style={{ color: 'var(--text-strong)', fontWeight: 'bold' }}>Equity: ${hoveredPoint.equity.toLocaleString()}</div>
            <div style={{ color: hoveredPoint.pnlUsd >= 0 ? '#10b981' : '#f43f5e' }}>
              Day PnL: {hoveredPoint.pnlUsd >= 0 ? '+' : '-'}${Math.abs(hoveredPoint.pnlUsd).toFixed(2)} ({hoveredPoint.pnlPct >= 0 ? '+' : ''}{hoveredPoint.pnlPct.toFixed(2)}%)
            </div>
          </div>
        )}
      </div>
    </div>
  );
});
