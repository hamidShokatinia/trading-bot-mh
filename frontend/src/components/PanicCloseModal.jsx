import React, { useState } from 'react';

export const PanicCloseModal = ({
  isOpen,
  onClose,
  onConfirmPanicClose,
  positions = []
}) => {
  const [password, setPassword] = useState('');
  const [isLoading, setIsLoading] = useState(false);
  const [error, setError] = useState('');

  if (!isOpen) return null;

  const positionsCount = positions.length;

  const handleSubmit = async (e) => {
    e.preventDefault();
    if (!password.trim()) {
      setError('Settings authorization password is required to execute panic close');
      return;
    }

    setIsLoading(true);
    setError('');

    try {
      await onConfirmPanicClose(password);
      setPassword('');
      onClose();
    } catch (err) {
      setError(err.message || 'Failed to execute emergency panic close');
    } finally {
      setIsLoading(false);
    }
  };

  return (
    <div className="modal-overlay" onClick={onClose} style={{ zIndex: 1200 }}>
      <div
        className="modal-dialog"
        onClick={(e) => e.stopPropagation()}
        style={{
          border: '1px solid rgba(239, 68, 68, 0.45)',
          boxShadow: '0 0 35px rgba(239, 68, 68, 0.25), 0 20px 45px rgba(0, 0, 0, 0.85)',
          maxWidth: '540px'
        }}
      >
        <div
          className="modal-header"
          style={{
            borderBottom: '1px solid rgba(239, 68, 68, 0.25)',
            background: 'linear-gradient(90deg, rgba(239, 68, 68, 0.12) 0%, rgba(20, 24, 33, 0.6) 100%)'
          }}
        >
          <h3 className="modal-title" style={{ color: '#ef4444', display: 'flex', alignItems: 'center', gap: '8px' }}>
            <span style={{ fontSize: '1.25rem' }}>🚨</span>
            Emergency Panic Close All Positions
          </h3>
          <button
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
            <div
              style={{
                background: 'rgba(239, 68, 68, 0.1)',
                border: '1px solid rgba(239, 68, 68, 0.3)',
                borderRadius: '8px',
                padding: '0.85rem 1rem',
                marginBottom: '1rem',
                fontSize: '0.82rem',
                color: '#fca5a5',
                lineHeight: 1.5
              }}
            >
              <strong>CRITICAL WARNING:</strong> This will instantly transmit market close orders to liquidate <strong>all {positionsCount} active position{positionsCount === 1 ? '' : 's'}</strong> immediately, cancel their protective bracket orders, and dispatch an emergency alert to Telegram.
            </div>

            {positions.length > 0 && (
              <div
                style={{
                  background: 'rgba(255, 255, 255, 0.02)',
                  border: '1px solid rgba(255, 255, 255, 0.08)',
                  borderRadius: '8px',
                  padding: '0.75rem',
                  marginBottom: '1rem',
                  maxHeight: '160px',
                  overflowY: 'auto'
                }}
              >
                <div style={{ fontSize: '0.72rem', color: 'var(--text-muted)', textTransform: 'uppercase', marginBottom: '0.5rem', fontWeight: 600 }}>
                  Positions to be terminated ({positions.length})
                </div>
                {positions.map((pos) => {
                  const isLong = (pos.side || '').toUpperCase() === 'LONG';
                  return (
                    <div
                      key={pos.id}
                      style={{
                        display: 'flex',
                        justifyContent: 'space-between',
                        alignItems: 'center',
                        padding: '0.35rem 0.5rem',
                        borderBottom: '1px solid rgba(255, 255, 255, 0.04)',
                        fontSize: '0.78rem',
                        fontFamily: 'var(--font-mono)'
                      }}
                    >
                      <div style={{ display: 'flex', gap: '6px', alignItems: 'center' }}>
                        <span
                          style={{
                            fontWeight: 700,
                            color: isLong ? 'var(--bull-green, #10b981)' : 'var(--bear-red, #ef4444)'
                          }}
                        >
                          {pos.side}
                        </span>
                        <span style={{ color: 'var(--text-strong)', fontWeight: 600 }}>{pos.symbol}</span>
                        <span style={{ color: 'var(--text-muted)', fontSize: '0.7rem' }}>
                          ({pos.strategy || 'Core'})
                        </span>
                      </div>
                      <div style={{ color: 'var(--text-muted)', fontSize: '0.74rem' }}>
                        Entry: ${parseFloat(pos.entry_price || 0).toLocaleString()}
                      </div>
                    </div>
                  );
                })}
              </div>
            )}

            <label
              style={{
                display: 'block',
                fontSize: '0.78rem',
                color: 'var(--text-muted)',
                marginBottom: '0.4rem',
                fontWeight: 600
              }}
            >
              Settings Authorization Password
            </label>
            <input
              type="password"
              className="input-field"
              placeholder="Enter DASHBOARD_SETTING_PASS..."
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              disabled={isLoading}
              autoFocus
              style={{
                borderColor: 'rgba(239, 68, 68, 0.4)',
                width: '100%'
              }}
            />

            {error && (
              <div
                style={{
                  marginTop: '0.75rem',
                  color: 'var(--bear-red, #ef4444)',
                  fontSize: '0.78rem',
                  fontFamily: 'var(--font-mono)'
                }}
              >
                {error}
              </div>
            )}
          </div>

          <div
            className="modal-footer"
            style={{
              borderTop: '1px solid rgba(255, 255, 255, 0.08)',
              display: 'flex',
              justifyContent: 'flex-end',
              gap: '10px'
            }}
          >
            <button
              type="button"
              className="btn"
              onClick={onClose}
              disabled={isLoading}
            >
              Cancel
            </button>
            <button
              type="submit"
              className="btn btn-danger"
              disabled={isLoading}
              style={{
                background: 'linear-gradient(135deg, #ef4444 0%, #b91c1c 100%)',
                borderColor: '#ef4444',
                fontWeight: 700,
                boxShadow: '0 0 15px rgba(239, 68, 68, 0.4)'
              }}
            >
              {isLoading ? 'Liquidating All Positions...' : `🚨 Close All (${positionsCount})`}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
};

export default PanicCloseModal;
