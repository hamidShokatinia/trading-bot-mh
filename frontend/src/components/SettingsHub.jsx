import React, { useState, useEffect, useMemo } from 'react';
import { api } from '../services/api';
import { CONFIG_SECTIONS, findSectionByGroup } from '../config/settingsSections';

const MARTINGALE_SIZING_KEYS = new Set([
  'LIVE_MARTINGALE_ENABLED',
  'PAPER_MARTINGALE_ENABLED',
  'LIVE_MARTINGALE_BASE_ORDER_SIZE',
  'PAPER_MARTINGALE_BASE_ORDER_SIZE',
  'LIVE_MARTINGALE_SAFETY_ORDER_SIZE',
  'PAPER_MARTINGALE_SAFETY_ORDER_SIZE',
  'LIVE_MARTINGALE_MAX_CONCURRENT_CYCLES',
  'PAPER_MARTINGALE_MAX_CONCURRENT_CYCLES',
  'MARTINGALE_MAX_SAFETY_ORDERS',
  'MARTINGALE_VOLUME_SCALE',
]);

export const SettingsHub = React.memo(({
  settingsToken,
  meta,
  activeGroup = 'dashboard',
  onSelectGroup,
  onMetaUpdate,
  onModifiedKeysChange,
  onSaved,
  onSessionExpired,
}) => {
  const [currentValues, setCurrentValues] = useState({});
  const [originalValues, setOriginalValues] = useState({});
  const [searchQuery, setSearchQuery] = useState('');
  const [isSaving, setIsSaving] = useState(false);
  const [saveSuccessMsg, setSaveSuccessMsg] = useState('');
  const [saveError, setSaveError] = useState('');
  const [revealedPasswords, setRevealedPasswords] = useState({});

  useEffect(() => {
    if (meta?.values) {
      setCurrentValues(meta.values);
      setOriginalValues(meta.values);
    }
  }, [meta?.values]);

  const changedKeys = useMemo(() => {
    const changed = [];
    Object.keys(currentValues).forEach((key) => {
      if (String(currentValues[key]) !== String(originalValues[key])) {
        changed.push(key);
      }
    });
    return changed;
  }, [currentValues, originalValues]);

  useEffect(() => {
    if (onModifiedKeysChange) {
      onModifiedKeysChange(changedKeys);
    }
  }, [changedKeys, onModifiedKeysChange]);

  // Martingale Sizing & Capacity Calculator
  const martingaleCapacity = useMemo(() => {
    const num = (k, def) => {
      const v = parseFloat(currentValues[k]);
      return Number.isFinite(v) ? v : def;
    };
    const intNum = (k, def) => {
      const v = parseInt(currentValues[k], 10);
      return Number.isFinite(v) ? v : def;
    };
    const isBoolTrue = (k, def = false) => {
      if (currentValues[k] === undefined) return def;
      return String(currentValues[k]).toLowerCase() === 'true';
    };

    const maxSo = Math.max(0, intNum('MARTINGALE_MAX_SAFETY_ORDERS', 5));
    const volScale = Math.max(0.1, num('MARTINGALE_VOLUME_SCALE', 1.2));

    const calcBook = (prefix, defBase, defSafety, defConc, availableUsdt, enabledDefault) => {
      const enabled = isBoolTrue(`${prefix}_MARTINGALE_ENABLED`, enabledDefault);
      const base = Math.max(0, num(`${prefix}_MARTINGALE_BASE_ORDER_SIZE`, defBase));
      const safety = Math.max(0, num(`${prefix}_MARTINGALE_SAFETY_ORDER_SIZE`, defSafety));
      const concurrent = Math.max(1, intNum(`${prefix}_MARTINGALE_MAX_CONCURRENT_CYCLES`, defConc));
      let cycleMargin = base;
      for (let s = 1; s <= maxSo; s += 1) {
        cycleMargin += safety * (volScale ** (s - 1));
      }
      const totalMargin = cycleMargin * concurrent;
      const multiplier = base > 0 ? (cycleMargin / base) * concurrent : 0;
      const maxSafeBase = availableUsdt !== null && availableUsdt !== undefined && multiplier > 0
        ? availableUsdt / multiplier
        : null;
      const exceedsAvailable = availableUsdt !== null && availableUsdt !== undefined && totalMargin > availableUsdt + 1e-8;
      return {
        enabled,
        base,
        safety,
        concurrent,
        cycleMargin,
        totalMargin,
        availableUsdt,
        maxSafeBase,
        exceedsAvailable,
        hasBlockingError: enabled && exceedsAvailable
      };
    };

    const liveAvailable = meta?.balances?.live_available_usdt ?? null;
    const paperBalanceFallback = num('PAPER_INITIAL_BALANCE', num('PAPER_VIRTUAL_EQUITY', 1000));
    const paperAvailable = meta?.balances?.paper_available_usdt ?? paperBalanceFallback;

    const live = calcBook('LIVE', 5.0, 5.0, 3, liveAvailable, true);
    const paper = calcBook('PAPER', 5.0, 5.0, 3, paperAvailable, true);

    const errorFields = new Set();
    if (live.hasBlockingError) {
      errorFields.add('LIVE_MARTINGALE_BASE_ORDER_SIZE');
      errorFields.add('LIVE_MARTINGALE_SAFETY_ORDER_SIZE');
      errorFields.add('LIVE_MARTINGALE_MAX_CONCURRENT_CYCLES');
      errorFields.add('MARTINGALE_MAX_SAFETY_ORDERS');
      errorFields.add('MARTINGALE_VOLUME_SCALE');
    }
    if (paper.hasBlockingError) {
      errorFields.add('PAPER_MARTINGALE_BASE_ORDER_SIZE');
      errorFields.add('PAPER_MARTINGALE_SAFETY_ORDER_SIZE');
      errorFields.add('PAPER_MARTINGALE_MAX_CONCURRENT_CYCLES');
      errorFields.add('MARTINGALE_MAX_SAFETY_ORDERS');
      errorFields.add('MARTINGALE_VOLUME_SCALE');
    }

    return {
      live,
      paper,
      errorFields,
      hasBlockingError: live.hasBlockingError || paper.hasBlockingError
    };
  }, [currentValues, meta?.balances]);

  const blocksSaveOnMartingale = useMemo(
    () => martingaleCapacity.hasBlockingError && changedKeys.some((k) => MARTINGALE_SIZING_KEYS.has(k)),
    [martingaleCapacity.hasBlockingError, changedKeys]
  );

  const handleFieldChange = (key, val) => {
    setCurrentValues((prev) => ({ ...prev, [key]: val }));
  };

  const handleSave = async () => {
    if (changedKeys.length === 0) return;
    if (blocksSaveOnMartingale) {
      setSaveError('Martingale Total Margin exceeds Available USDT. Reduce order sizes, safety orders, or max concurrent cycles.');
      return;
    }

    setIsSaving(true);
    setSaveError('');
    setSaveSuccessMsg('');

    const changes = {};
    changedKeys.forEach((k) => {
      changes[k] = currentValues[k];
    });

    try {
      const res = await api.saveSettings(changes, settingsToken);
      const nextValues = { ...currentValues, ...(res?.values || {}) };
      setOriginalValues(nextValues);
      setCurrentValues(nextValues);
      if (onMetaUpdate && meta) {
        onMetaUpdate({ ...meta, values: nextValues });
      }
      setSaveSuccessMsg(`Saved ${changedKeys.length} setting${changedKeys.length > 1 ? 's' : ''} to .env successfully!`);
      setTimeout(() => setSaveSuccessMsg(''), 4000);
      if (onSaved) onSaved();
    } catch (err) {
      const msg = err?.message || 'Failed to save settings';
      if (msg.toLowerCase().includes('settings_locked') && onSessionExpired) {
        onSessionExpired();
        return;
      }
      setSaveError(msg);
    } finally {
      setIsSaving(false);
    }
  };

  const handleDiscard = () => {
    setCurrentValues({ ...originalValues });
    setSaveError('');
  };

  const togglePasswordReveal = (key) => {
    setRevealedPasswords((prev) => ({ ...prev, [key]: !prev[key] }));
  };

  const allFields = meta?.fields || [];
  const groups = meta?.groups || {};
  const activeGroupInfo = groups[activeGroup] || {};
  const activeSection = useMemo(() => findSectionByGroup(activeGroup), [activeGroup]);

  const fieldCountByGroup = useMemo(() => {
    const counts = {};
    allFields.forEach((f) => {
      counts[f.group] = (counts[f.group] || 0) + 1;
    });
    return counts;
  }, [allFields]);

  const dirtyGroups = useMemo(() => {
    const set = new Set();
    if (!changedKeys.length) return set;
    const modSet = new Set(changedKeys);
    allFields.forEach((f) => {
      if (modSet.has(f.key)) {
        set.add(f.group);
      }
    });
    return set;
  }, [allFields, changedKeys]);

  const filteredFields = useMemo(() => {
    if (searchQuery.trim()) {
      const q = searchQuery.toLowerCase();
      return allFields.filter((f) => (
        f.key.toLowerCase().includes(q) ||
        (f.title_en && f.title_en.toLowerCase().includes(q)) ||
        (f.desc_en && f.desc_en.toLowerCase().includes(q))
      ));
    }
    return allFields.filter((f) => f.group === activeGroup);
  }, [allFields, searchQuery, activeGroup]);

  return (
    <div className="panel config-inline-panel">
      {/* Inline Header */}
      <div className="panel-header" style={{ borderBottom: '1px solid var(--border-subtle)', paddingBottom: '1rem' }}>
        <div>
          <div style={{ display: 'flex', alignItems: 'center', gap: '0.65rem', flexWrap: 'wrap' }}>
            <h2 className="panel-title" style={{ margin: 0 }}>
              <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="var(--accent-cyan)" strokeWidth="2.2">
                <circle cx="12" cy="12" r="3" />
                <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" />
              </svg>
              {searchQuery.trim()
                ? `Search Results (${filteredFields.length})`
                : `${activeSection.icon} ${activeSection.title} — ${activeGroupInfo.title_en || activeGroup}`}
            </h2>
            <span style={{ fontSize: '0.72rem', padding: '2px 8px', borderRadius: 4, background: 'rgba(16, 185, 129, 0.14)', color: 'var(--bull-green)', fontFamily: 'var(--font-mono)' }}>
              {meta?.env_path || '.env'}
            </span>
          </div>
          <span className="panel-subtitle" style={{ marginLeft: 0, display: 'block', marginTop: '0.25rem' }}>
            Switch tabs below or search across all .env keys
          </span>
        </div>

        <div style={{ display: 'flex', alignItems: 'center', gap: '0.65rem', flexWrap: 'wrap' }}>
          <input
            type="text"
            className="input-field"
            placeholder="Search all .env keys..."
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            style={{ width: '220px', padding: '0.4rem 0.7rem', fontSize: '0.78rem' }}
          />
          {searchQuery && (
            <button type="button" className="btn" onClick={() => setSearchQuery('')} style={{ padding: '0.38rem 0.65rem', fontSize: '0.75rem' }}>
              Clear
            </button>
          )}
        </div>
      </div>

      {/* Quick Section Pills on small screens */}
      {!searchQuery.trim() && (
        <div className="config-mobile-pills">
          {CONFIG_SECTIONS.map((sec) => {
            const isSecActive = sec.id === activeSection.id;
            return (
              <button
                key={sec.id}
                type="button"
                className={`backtest-chip ${isSecActive ? 'active' : ''}`}
                onClick={() => onSelectGroup && onSelectGroup(sec.tabs[0].group)}
              >
                {sec.icon} {sec.label}
              </button>
            );
          })}
        </div>
      )}

      {/* Horizontal Sub-Tabs for the Active Section */}
      {!searchQuery.trim() && activeSection?.tabs?.length > 0 && (
        <div className="tabs-bar" role="tablist" aria-label={`${activeSection.title} tabs`}>
          {activeSection.tabs.map((tab) => {
            const isTabActive = activeGroup === tab.group;
            const count = fieldCountByGroup[tab.group] ?? 0;
            const isDirty = dirtyGroups.has(tab.group);

            return (
              <button
                key={tab.group}
                type="button"
                role="tab"
                aria-selected={isTabActive}
                className={`tab-btn ${isTabActive ? 'active' : ''}`}
                onClick={() => onSelectGroup && onSelectGroup(tab.group)}
              >
                <span>{tab.label}</span>
                {isDirty && <span className="sidebar-dirty-dot" title="Unsaved changes" />}
                <span className="tab-count">{count}</span>
              </button>
            );
          })}
        </div>
      )}

      {/* Martingale Sizing Calculator */}
      {(activeGroup === 'martingale' || (searchQuery && searchQuery.toLowerCase().includes('martingale'))) && (
        <div className={`martingale-capacity-card ${martingaleCapacity.hasBlockingError ? 'has-error' : ''}`}>
          <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '0.65rem', flexWrap: 'wrap', gap: '0.5rem' }}>
            <strong style={{ color: 'var(--text-strong)', fontSize: '0.9rem' }}>
              Martingale Sizing &amp; Capacity Calculator
            </strong>
            <span style={{ fontSize: '0.72rem', fontFamily: 'var(--font-mono)', color: 'var(--text-muted)' }}>
              Cycle = M₀ + Σ M_so·S_vol^(s−1)
            </span>
          </div>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(250px, 1fr))', gap: '0.75rem' }}>
            {[
              { label: 'LIVE BOOK', data: martingaleCapacity.live },
              { label: 'PAPER BOOK', data: martingaleCapacity.paper }
            ].map(({ label, data }) => (
              <div
                key={label}
                className={data.hasBlockingError ? 'has-error' : ''}
                style={{
                  padding: '0.75rem',
                  borderRadius: '8px',
                  background: 'rgba(255,255,255,0.03)',
                  border: '1px solid var(--border-subtle)',
                  fontSize: '0.78rem',
                  fontFamily: 'var(--font-mono)'
                }}
              >
                <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: '0.35rem', fontWeight: 700 }}>
                  <span>{label}</span>
                  <span style={{ color: data.enabled ? 'var(--bull-green)' : 'var(--text-muted)' }}>
                    {data.enabled ? 'ENABLED' : 'DISABLED'}
                  </span>
                </div>
                <div>Cycle Margin: <strong>{data.cycleMargin.toFixed(2)} USDT</strong></div>
                <div>
                  Total Margin ({data.concurrent}x):{' '}
                  <strong style={{ color: data.exceedsAvailable ? 'var(--bear-red)' : 'var(--accent-cyan)' }}>
                    {data.totalMargin.toFixed(2)} USDT
                  </strong>
                </div>
                <div>
                  Available USDT:{' '}
                  <strong>{data.availableUsdt !== null ? `${data.availableUsdt.toFixed(2)} USDT` : 'N/A'}</strong>
                </div>
                <div>
                  Max Safe Base Size:{' '}
                  <strong>{data.maxSafeBase !== null ? `${data.maxSafeBase.toFixed(2)} USDT` : 'N/A'}</strong>
                </div>
                {data.hasBlockingError && (
                  <div style={{ marginTop: '0.4rem', color: 'var(--bear-red)', fontWeight: 700 }}>
                    ⚠ Total Margin ({data.totalMargin.toFixed(2)}) &gt; Available ({data.availableUsdt.toFixed(2)}). Reduce sizing or cycles.
                  </div>
                )}
              </div>
            ))}
          </div>
        </div>
      )}

      {/* Fields Grid */}
      {!meta ? (
        <div style={{ textAlign: 'center', padding: '3rem 0', color: 'var(--text-muted)' }}>
          Loading configuration catalog...
        </div>
      ) : filteredFields.length === 0 ? (
        <div style={{ textAlign: 'center', padding: '3rem 0', color: 'var(--text-muted)' }}>
          No settings found matching "{searchQuery}"
        </div>
      ) : (
        <div className="config-fields-grid">
          {filteredFields.map((field) => {
            const key = field.key;
            const val = currentValues[key] !== undefined ? currentValues[key] : '';
            const isModified = String(val) !== String(originalValues[key]);
            const hasError = martingaleCapacity.errorFields.has(key);
            const isPassword = field.type === 'password';
            const showPass = revealedPasswords[key];

            return (
              <div
                key={key}
                className={`config-field-card ${isModified ? 'is-modified' : ''} ${hasError ? 'has-error' : ''}`}
              >
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', marginBottom: '0.35rem' }}>
                  <div>
                    <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', flexWrap: 'wrap' }}>
                      <strong style={{ color: 'var(--text-strong)', fontSize: '0.88rem' }}>{field.title_en || key}</strong>
                      <span style={{ fontFamily: 'var(--font-mono)', fontSize: '0.71rem', color: 'var(--accent-cyan)' }}>
                        {key}
                      </span>
                      {isModified && (
                        <span style={{ fontSize: '0.64rem', background: 'var(--accent-cyan)', color: '#000', padding: '1px 5px', borderRadius: 3, fontWeight: 700 }}>
                          MODIFIED
                        </span>
                      )}
                    </div>
                    {field.desc_en && (
                      <div style={{ color: 'var(--text-muted)', fontSize: '0.77rem', marginTop: '0.2rem', lineHeight: 1.4 }}>
                        {field.desc_en}
                      </div>
                    )}
                  </div>
                </div>

                <div style={{ marginTop: '0.65rem' }}>
                  {field.type === 'bool' ? (
                    <div style={{ display: 'flex', gap: '0.5rem' }}>
                      <button
                        type="button"
                        className={`btn ${String(val).toLowerCase() === 'true' ? 'btn-primary' : ''}`}
                        style={{ padding: '0.35rem 0.85rem', fontSize: '0.78rem' }}
                        onClick={() => handleFieldChange(key, 'true')}
                      >
                        TRUE (Enabled)
                      </button>
                      <button
                        type="button"
                        className={`btn ${String(val).toLowerCase() === 'false' ? 'btn-primary' : ''}`}
                        style={{ padding: '0.35rem 0.85rem', fontSize: '0.78rem' }}
                        onClick={() => handleFieldChange(key, 'false')}
                      >
                        FALSE (Disabled)
                      </button>
                    </div>
                  ) : field.type === 'enum' && Array.isArray(field.options) ? (
                    <select
                      className="select-box"
                      style={{ width: '100%', maxWidth: '320px' }}
                      value={String(val)}
                      onChange={(e) => handleFieldChange(key, e.target.value)}
                    >
                      {field.options.map((opt) => (
                        <option key={opt} value={opt}>
                          {opt}
                        </option>
                      ))}
                    </select>
                  ) : field.type === 'text' ? (
                    <textarea
                      className="input-field"
                      rows={4}
                      value={String(val)}
                      onChange={(e) => handleFieldChange(key, e.target.value)}
                      style={{ resize: 'vertical' }}
                    />
                  ) : isPassword ? (
                    <div style={{ display: 'flex', gap: '0.5rem' }}>
                      <input
                        type={showPass ? 'text' : 'password'}
                        className="input-field"
                        value={String(val)}
                        onChange={(e) => handleFieldChange(key, e.target.value)}
                        placeholder="Configured API token..."
                      />
                      <button
                        type="button"
                        className="btn"
                        onClick={() => togglePasswordReveal(key)}
                        style={{ fontSize: '0.75rem', padding: '0.4rem 0.75rem' }}
                      >
                        {showPass ? 'Hide' : 'Show'}
                      </button>
                    </div>
                  ) : (
                    <input
                      type={field.type === 'int' || field.type === 'float' ? 'number' : 'text'}
                      step={field.type === 'float' ? 'any' : '1'}
                      min={field.min}
                      max={field.max}
                      className={`input-field ${hasError ? 'has-error' : ''}`}
                      value={String(val)}
                      onChange={(e) => handleFieldChange(key, e.target.value)}
                    />
                  )}
                </div>
              </div>
            );
          })}
        </div>
      )}

      {/* Sticky Save / Discard Footer */}
      <div className="config-inline-footer">
        <div>
          {saveSuccessMsg && (
            <span style={{ color: 'var(--bull-green)', fontSize: '0.82rem', fontFamily: 'var(--font-mono)' }}>
              ✓ {saveSuccessMsg}
            </span>
          )}
          {saveError && (
            <span style={{ color: 'var(--bear-red)', fontSize: '0.82rem', fontFamily: 'var(--font-mono)' }}>
              ⚠ {saveError}
            </span>
          )}
          {!saveSuccessMsg && !saveError && blocksSaveOnMartingale && (
            <span style={{ color: 'var(--bear-red)', fontSize: '0.82rem', fontFamily: 'var(--font-mono)' }}>
              ⚠ Martingale Total Margin exceeds Available USDT — reduce order size or cycles to save Martingale changes.
            </span>
          )}
          {!saveSuccessMsg && !saveError && !blocksSaveOnMartingale && changedKeys.length > 0 && (
            <span style={{ color: 'var(--accent-cyan)', fontSize: '0.82rem', fontFamily: 'var(--font-mono)' }}>
              {changedKeys.length} pending modification{changedKeys.length > 1 ? 's' : ''} ready to write to .env
            </span>
          )}
          {!saveSuccessMsg && !saveError && changedKeys.length === 0 && (
            <span style={{ color: 'var(--text-dim)', fontSize: '0.78rem', fontFamily: 'var(--font-mono)' }}>
              All values synced with .env
            </span>
          )}
        </div>

        <div style={{ display: 'flex', gap: '0.75rem' }}>
          <button
            type="button"
            className="btn"
            onClick={handleDiscard}
            disabled={changedKeys.length === 0 || isSaving}
          >
            Discard Changes
          </button>
          <button
            type="button"
            className="btn btn-primary"
            onClick={handleSave}
            disabled={changedKeys.length === 0 || isSaving || blocksSaveOnMartingale}
          >
            {isSaving ? 'Saving to .env...' : `Save ${changedKeys.length > 0 ? `(${changedKeys.length})` : ''} Changes`}
          </button>
        </div>
      </div>
    </div>
  );
});
