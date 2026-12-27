import React, { useState, useMemo, useRef, useEffect } from 'react';
import { exportLogsToCsv, exportTradesToCsv } from '../services/csvExport';

export const LogViewer = React.memo(({ logs = [], activeBook = 'all', trades = [] }) => {
  const [levelFilter, setLevelFilter] = useState('ALL');
  const [bookFilter, setBookFilter] = useState(activeBook || 'all');
  const [searchQuery, setSearchQuery] = useState('');
  const [autoScroll, setAutoScroll] = useState(true);
  const [expandedRow, setExpandedRow] = useState(null);
  const consoleRef = useRef(null);

  // Sync bookFilter if activeBook prop changes
  useEffect(() => {
    if (activeBook && activeBook !== 'all') {
      setBookFilter(activeBook);
    }
  }, [activeBook]);

  // Safely normalize raw logs input from backend or mock
  const normalizedEntries = useMemo(() => {
    if (!logs) return [];

    // Case 1: logs is directly an array
    if (Array.isArray(logs)) {
      return logs.map((entry, idx) => ({
        id: idx,
        ts: entry.time || entry.ts || 'NOW',
        level: String(entry.level || 'INFO').toUpperCase(),
        message: typeof entry.message === 'string' ? entry.message : JSON.stringify(entry.message || ''),
        context: entry.context || null,
        book: entry.book || null,
        file: entry.file || entry.source || null,
      }));
    }

    // Case 2: logs is an object with live / paper split (from backend recentSplit)
    if (typeof logs === 'object') {
      const liveEntries = Array.isArray(logs.live?.entries)
        ? logs.live.entries.map((e, idx) => ({
            id: `live-${idx}`,
            ts: e.time || e.ts || 'NOW',
            level: String(e.level || 'INFO').toUpperCase(),
            message: typeof e.message === 'string' ? e.message : JSON.stringify(e.message || ''),
            context: e.context || null,
            book: e.book || 'live',
            file: e.file || e.source || null,
          }))
        : [];

      const paperEntries = Array.isArray(logs.paper?.entries)
        ? logs.paper.entries.map((e, idx) => ({
            id: `paper-${idx}`,
            ts: e.time || e.ts || 'NOW',
            level: String(e.level || 'INFO').toUpperCase(),
            message: typeof e.message === 'string' ? e.message : JSON.stringify(e.message || ''),
            context: e.context || null,
            book: e.book || 'paper',
            file: e.file || e.source || null,
          }))
        : [];

      let merged;
      if (bookFilter === 'live') {
        merged = liveEntries;
      } else if (bookFilter === 'paper') {
        merged = paperEntries;
      } else {
        // 'all': combine and sort newest first
        merged = [...liveEntries, ...paperEntries];
        merged.sort((a, b) => String(b.ts).localeCompare(String(a.ts)));
      }

      if (merged.length > 0) {
        return merged;
      }

      // Case 3: logs has a general .entries array
      if (Array.isArray(logs.entries)) {
        return logs.entries.map((e, idx) => ({
          id: idx,
          ts: e.time || e.ts || 'NOW',
          level: String(e.level || 'INFO').toUpperCase(),
          message: typeof e.message === 'string' ? e.message : JSON.stringify(e.message || ''),
          context: e.context || null,
          book: e.book || null,
          file: e.file || e.source || null,
        }));
      }

      // Case 4: Any first array property inside logs
      for (const k of Object.keys(logs)) {
        if (Array.isArray(logs[k])) {
          return logs[k].map((e, idx) => ({
            id: idx,
            ts: e.time || e.ts || 'NOW',
            level: String(e.level || 'INFO').toUpperCase(),
            message: typeof e.message === 'string' ? e.message : JSON.stringify(e.message || ''),
            context: e.context || null,
            book: e.book || null,
            file: e.file || e.source || null,
          }));
        }
      }
    }

    return [];
  }, [logs, bookFilter]);

  // Apply search query and log-level filter
  const filteredLogs = useMemo(() => {
    return normalizedEntries.filter((log) => {
      if (levelFilter !== 'ALL' && log.level !== levelFilter) {
        return false;
      }

      if (searchQuery.trim()) {
        const query = searchQuery.toLowerCase();
        const msgStr = (log.message || '').toLowerCase();
        const lvlStr = (log.level || '').toLowerCase();
        const fileStr = (log.file || '').toLowerCase();
        const ctxStr = log.context ? JSON.stringify(log.context).toLowerCase() : '';
        if (!msgStr.includes(query) && !lvlStr.includes(query) && !fileStr.includes(query) && !ctxStr.includes(query)) {
          return false;
        }
      }

      return true;
    });
  }, [normalizedEntries, levelFilter, searchQuery]);

  useEffect(() => {
    if (autoScroll && consoleRef.current) {
      consoleRef.current.scrollTop = consoleRef.current.scrollHeight;
    }
  }, [filteredLogs, autoScroll]);

  const copyAllVisible = () => {
    const text = filteredLogs
      .map((e) => `[${e.ts}] [${e.level}] ${e.book ? `[${e.book.toUpperCase()}] ` : ''}${e.message}`)
      .join('\n');
    navigator.clipboard?.writeText(text);
  };

  return (
    <div className="panel">
      <div className="panel-header" style={{ flexWrap: 'wrap', gap: '0.8rem' }}>
        <div>
          <h2 className="panel-title">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--accent-cyan)" strokeWidth="2.2">
              <polyline points="4 17 10 11 4 5" />
              <line x1="12" y1="19" x2="20" y2="19" />
            </svg>
            System Runtime Logs ({filteredLogs.length})
          </h2>
          <span className="panel-subtitle">Real-time daemon events, AI probes & network telemetry</span>
        </div>

        <div style={{ display: 'flex', gap: '0.5rem', alignItems: 'center', flexWrap: 'wrap' }}>
          {/* Book Filter */}
          <select
            className="select-box"
            value={bookFilter}
            onChange={(e) => setBookFilter(e.target.value)}
            style={{ fontSize: '0.78rem', padding: '0.35rem 0.5rem' }}
          >
            <option value="all">Book: Unified (All)</option>
            <option value="paper">Book: Paper Only</option>
            <option value="live">Book: Live Only</option>
          </select>

          {/* Level Filter */}
          <select
            className="select-box"
            value={levelFilter}
            onChange={(e) => setLevelFilter(e.target.value)}
            style={{ fontSize: '0.78rem', padding: '0.35rem 0.5rem' }}
          >
            <option value="ALL">Level: ALL</option>
            <option value="INFO">INFO</option>
            <option value="EVENT">EVENT</option>
            <option value="WARNING">WARNING</option>
            <option value="ERROR">ERROR</option>
          </select>

          {/* Search / Grep */}
          <input
            type="text"
            className="input-field"
            placeholder="Grep logs (regex / text)..."
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            style={{ width: '170px', padding: '0.35rem 0.65rem', fontSize: '0.78rem' }}
          />

          {/* Copy visible logs */}
          <button
            className="btn"
            onClick={copyAllVisible}
            style={{ padding: '0.35rem 0.65rem', fontSize: '0.78rem' }}
            title="Copy filtered logs to clipboard"
          >
            📋 Copy
          </button>

          {/* Export Logs to CSV */}
          <button
            className="btn"
            onClick={() => exportLogsToCsv(filteredLogs)}
            style={{
              padding: '0.35rem 0.75rem',
              fontSize: '0.78rem',
              fontWeight: 600,
              background: 'rgba(56, 189, 248, 0.12)',
              borderColor: 'rgba(56, 189, 248, 0.35)',
              color: 'var(--accent-cyan)',
              display: 'inline-flex',
              alignItems: 'center',
              gap: '5px'
            }}
            title="Export filtered runtime logs to CSV (RFC 4180 / Excel UTF-8)"
          >
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2">
              <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
              <polyline points="7 10 12 15 17 10" />
              <line x1="12" y1="15" x2="12" y2="3" />
            </svg>
            Export Logs (CSV)
          </button>

          {/* Export Position History to CSV */}
          {trades && trades.length > 0 && (
            <button
              className="btn"
              onClick={() => exportTradesToCsv(trades)}
              style={{
                padding: '0.35rem 0.75rem',
                fontSize: '0.78rem',
                fontWeight: 600,
                background: 'rgba(16, 185, 129, 0.12)',
                borderColor: 'rgba(16, 185, 129, 0.35)',
                color: '#34d399',
                display: 'inline-flex',
                alignItems: 'center',
                gap: '5px'
              }}
              title="Export complete closed positions history with Win/Loss, TP/SL, timing & duration to CSV"
            >
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
                <polyline points="14 2 14 8 20 8" />
                <line x1="16" y1="13" x2="8" y2="13" />
                <line x1="16" y1="17" x2="8" y2="17" />
              </svg>
              Export Positions ({trades.length} CSV)
            </button>
          )}

          {/* Auto Scroll Toggle */}
          <button
            className={`btn ${autoScroll ? 'btn-primary' : ''}`}
            onClick={() => setAutoScroll(!autoScroll)}
            style={{ padding: '0.35rem 0.65rem', fontSize: '0.78rem' }}
            title="Toggle Auto-scroll to bottom"
          >
            Auto-Scroll: {autoScroll ? 'ON' : 'OFF'}
          </button>
        </div>
      </div>

      <div className="terminal-console" ref={consoleRef} style={{ maxHeight: '580px', overflowY: 'auto' }}>
        {filteredLogs.length === 0 ? (
          <div style={{ color: 'var(--text-dim)', textAlign: 'center', padding: '3.5rem 0' }}>
            <div style={{ fontSize: '1.4rem', marginBottom: '0.5rem' }}>📄</div>
            No log entries match the current filter criteria ({bookFilter !== 'all' ? `Book: ${bookFilter}, ` : ''}Level: {levelFilter})
          </div>
        ) : (
          filteredLogs.map((entry, idx) => {
            const lvlClass =
              entry.level === 'ERROR'
                ? 'log-level-error'
                : entry.level === 'WARNING'
                ? 'log-level-warning'
                : entry.level === 'EVENT'
                ? 'log-level-event'
                : 'log-level-info';

            const isExpanded = expandedRow === idx;
            const hasContext = Boolean(entry.context && Object.keys(entry.context).length > 0);

            return (
              <div
                key={entry.id || idx}
                className="log-entry"
                style={{
                  flexDirection: 'column',
                  padding: '0.3rem 0.4rem',
                  borderRadius: '4px',
                  background: isExpanded ? 'rgba(56, 189, 248, 0.05)' : 'transparent',
                  cursor: hasContext ? 'pointer' : 'default',
                }}
                onClick={() => {
                  if (hasContext) {
                    setExpandedRow(isExpanded ? null : idx);
                  }
                }}
              >
                <div style={{ display: 'flex', gap: '0.65rem', alignItems: 'flex-start', width: '100%' }}>
                  <span className="log-time" style={{ fontSize: '0.74rem' }}>
                    [{entry.ts}]
                  </span>

                  {entry.book && (
                    <span
                      style={{
                        fontSize: '0.68rem',
                        padding: '0.1rem 0.35rem',
                        borderRadius: '3px',
                        textTransform: 'uppercase',
                        fontWeight: 700,
                        background: entry.book === 'live'
                          ? 'rgba(239, 68, 68, 0.15)'
                          : 'rgba(56, 189, 248, 0.15)',
                        color: entry.book === 'live'
                          ? '#f87171'
                          : 'var(--accent-cyan)',
                        border: `1px solid ${entry.book === 'live'
                          ? 'rgba(239, 68, 68, 0.3)'
                          : 'rgba(56, 189, 248, 0.3)'}`,
                      }}
                    >
                      {entry.book}
                    </span>
                  )}

                  <span className={`log-level ${lvlClass}`} style={{ fontSize: '0.74rem', width: '60px' }}>
                    {entry.level}
                  </span>

                  <span className="log-message" style={{ fontSize: '0.78rem', color: 'var(--text-main)' }}>
                    {entry.message}
                  </span>

                  {hasContext && (
                    <span
                      style={{
                        color: 'var(--text-dim)',
                        fontSize: '0.7rem',
                        padding: '0.05rem 0.3rem',
                        background: 'rgba(255,255,255,0.05)',
                        borderRadius: '3px',
                        whiteSpace: 'nowrap',
                      }}
                    >
                      {isExpanded ? '▲ Hide Data' : '▼ Details'}
                    </span>
                  )}
                </div>

                {isExpanded && hasContext && (
                  <div
                    style={{
                      marginTop: '0.4rem',
                      marginLeft: '1rem',
                      padding: '0.5rem 0.75rem',
                      background: 'var(--bg-elevated)',
                      border: '1px solid var(--border-subtle)',
                      borderRadius: '4px',
                      fontSize: '0.72rem',
                      color: '#94a3b8',
                      whiteSpace: 'pre-wrap',
                      fontFamily: 'var(--font-mono)',
                    }}
                  >
                    <strong>Context / Telemetry:</strong>
                    <pre style={{ margin: '0.3rem 0 0 0', overflowX: 'auto' }}>
                      {JSON.stringify(entry.context, null, 2)}
                    </pre>
                  </div>
                )}
              </div>
            );
          })
        )}
      </div>
    </div>
  );
});
