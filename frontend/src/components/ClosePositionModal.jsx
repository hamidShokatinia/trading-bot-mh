import React, { useState, useEffect } from 'react';

export const ClosePositionModal = ({
  position,
  isOpen,
  onClose,
  onConfirmClose,
  livePrice = null,
  hasSettingsToken = false
}) => {
  const [password, setPassword] = useState('');
  const [requirePasswordInput, setRequirePasswordInput] = useState(false);
  const [isLoading, setIsLoading] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (isOpen) {
      setPassword('');
      setError('');
      setRequirePasswordInput(!hasSettingsToken);
    }
  }, [isOpen, position?.id, hasSettingsToken]);

  if (!isOpen || !position) return null;

  const entryPrice = parseFloat(position.entry_price || 0);
  const markPrice = parseFloat(livePrice || position.mark_price || position.current_price || entryPrice || 0);
  const lev = Math.max(1, parseFloat(position.leverage || 1));
  const posMargin = parseFloat(position.position_size || 0);
  let posQty = parseFloat(position.quantity || position.size || 0);
  if (posQty <= 0 && posMargin > 0 && entryPrice > 0) {
    posQty = (posMargin * lev) / entryPrice;
  }
  const effectiveMargin = posMargin > 0 ? posMargin : (posQty > 0 && entryPrice > 0 ? (posQty * entryPrice / lev) : 100);
  const takerRate = 0.0006;
  const isLong = String(position.side || 'LONG').toUpperCase() === 'LONG';
  const grossUsd = posQty > 0
    ? (isLong ? (markPrice - entryPrice) : (entryPrice - markPrice)) * posQty
    : (entryPrice > 0 ? ((isLong ? (markPrice - entryPrice) : (entryPrice - markPrice)) / entryPrice) * lev * effectiveMargin : 0);
  const openFeeAbs = position.open_fee !== undefined && position.open_fee !== null
    ? Math.abs(parseFloat(position.open_fee))
    : (entryPrice * posQty * takerRate);
  const estCloseFeeAbs = markPrice > 0 && posQty > 0 ? (markPrice * posQty * takerRate) : (entryPrice * posQty * takerRate);
  const fundingFee = parseFloat(position.funding_fee || 0);
  const totalFeeAbs = openFeeAbs + estCloseFeeAbs + Math.abs(fundingFee < 0 ? fundingFee : 0);
  const estNetUsd = grossUsd - openFeeAbs - estCloseFeeAbs + fundingFee;
  const estNetPct = effectiveMargin > 0 ? (estNetUsd / effectiveMargin) * 100 : 0;

  let breakEvenPrice = parseFloat(position.break_even_price || 0);
  if (!(breakEvenPrice > 0) && entryPrice > 0) {
    if (posQty > 0) {
      breakEvenPrice = isLong
        ? ((entryPrice * posQty) + openFeeAbs + Math.abs(fundingFee)) / (posQty * (1 - takerRate))
        : Math.max(0, ((entryPrice * posQty) - openFeeAbs - Math.abs(fundingFee)) / (posQty * (1 + takerRate)));
    } else {
      breakEvenPrice = isLong
        ? (entryPrice * (1 + takerRate)) / (1 - takerRate)
        : (entryPrice * (1 - takerRate)) / (1 + takerRate);
    }
  }

  const rawMode = String(position.mode || '').toLowerCase();
  const posMode = (rawMode === 'live' || position.is_live) ? 'LIVE' : 'PAPER';

  const handleSubmit = async (e) => {
    e.preventDefault();
    if (requirePasswordInput && !password.trim()) {
      setError('Settings password is required to close this position');
      return;
    }

    setIsLoading(true);
    setError('');

    try {
      await onConfirmClose(position.id, password);
      setPassword('');
      onClose();
    } catch (err) {
      const msg = err?.message || 'Failed to close position';
      if (msg.toLowerCase().includes('settings_locked') || msg.toLowerCase().includes('expired') || msg.toLowerCase().includes('password')) {
        setRequirePasswordInput(true);
      }
      setError(msg);
    } finally {
      setIsLoading(false);
    }
  };

  return (
    <div className="modal-overlay" onClick={onClose}>
      <div className="modal-dialog" onClick={(e) => e.stopPropagation()}>
        <div className="modal-header">
          <h3 className="modal-title">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--bear-red)" strokeWidth="2.2">
              <polygon points="7.86 2 16.14 2 22 7.86 22 16.14 16.14 22 7.86 22 2 16.14 2 7.86 7.86 2" />
              <line x1="12" y1="8" x2="12" y2="12" />
              <line x1="12" y1="16" x2="12.01" y2="16" />
            </svg>
            Close Active Position #{position.id}
          </h3>
          <button
            type="button"
            onClick={onClose}
            disabled={isLoading}
            style={{
              background: 'transparent',
              border: 'none',
              color: 'var(--text-muted)',
              fontSize: '1.2rem',
              cursor: 'pointer'
            }}
          >
            ✕
          </button>
        </div>

        <form onSubmit={handleSubmit}>
          <div className="modal-body">
            <div style={{
              background: 'rgba(255,255,255,0.03)',
              border: '1px solid rgba(255,255,255,0.07)',
              borderRadius: '8px',
              padding: '0.85rem 1rem',
              marginBottom: '1.1rem',
              fontSize: '0.82rem',
              fontFamily: 'var(--font-mono)'
            }}>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: '0.35rem' }}>
                <span style={{ color: 'var(--text-muted)' }}>Market / Book:</span>
                <span style={{ fontWeight: 'bold', color: 'var(--text-strong)' }}>
                  {position.symbol} ({position.side}) · {posMode}
                </span>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: '0.35rem' }}>
                <span style={{ color: 'var(--text-muted)' }}>Entry / Mark Price:</span>
                <span>
                  ${entryPrice.toLocaleString()} → ${markPrice.toLocaleString()}
                </span>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: '0.35rem' }}>
                <span style={{ color: 'var(--text-muted)' }}>Break-Even Price:</span>
                <span style={{ color: 'var(--accent-cyan)' }}>
                  {breakEvenPrice > 0 ? `$${breakEvenPrice.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 6 })}` : '—'}
                </span>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: '0.35rem' }}>
                <span style={{ color: 'var(--text-muted)' }}>Size / Margin:</span>
                <span>
                  {posQty > 0 ? (posQty >= 1 ? posQty.toFixed(2) : posQty.toFixed(4)) : position.size} · ${effectiveMargin.toFixed(2)} ({lev}x)
                </span>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between' }}>
                <span style={{ color: 'var(--text-muted)' }}>Est. Net PnL (after fees):</span>
                <span style={{ fontWeight: 'bold', color: estNetUsd >= 0 ? 'var(--bull-green)' : 'var(--bear-red)' }}>
                  {estNetUsd >= 0 ? '+' : ''}${estNetUsd.toFixed(2)} ({estNetUsd >= 0 ? '+' : ''}{estNetPct.toFixed(2)}%) · Fees: -${totalFeeAbs.toFixed(3)}
                </span>
              </div>
            </div>

            <p style={{ fontSize: '0.82rem', color: 'var(--text-muted)', marginBottom: requirePasswordInput ? '1rem' : '0.25rem' }}>
              Closing this position settles it immediately at current market price with trading fees deducted and updates the ledger &amp; Telegram.
            </p>

            {requirePasswordInput && (
              <>
                <label style={{ display: 'block', fontSize: '0.78rem', color: 'var(--text-muted)', marginBottom: '0.4rem', fontWeight: 600 }}>
                  Settings Authorization Password
                </label>
                <input
                  type="password"
                  className="input-field"
                  placeholder="Enter dashboard settings password..."
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  disabled={isLoading}
                  autoFocus
                />
              </>
            )}

            {error && (
              <div style={{
                marginTop: '0.75rem',
                color: 'var(--bear-red)',
                fontSize: '0.78rem',
                fontFamily: 'var(--font-mono)'
              }}>
                {error}
              </div>
            )}
          </div>

          <div className="modal-footer">
            <button type="button" className="btn" onClick={onClose} disabled={isLoading}>
              Cancel
            </button>
            <button type="submit" className="btn btn-danger" disabled={isLoading}>
              {isLoading ? 'Closing Position...' : `Confirm Close #${position.id}`}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
};
