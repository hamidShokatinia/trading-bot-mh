import React, { useState } from 'react';
import { api } from '../services/api';

export const AppLockScreen = React.memo(({ onUnlocked, version = '3.8.2' }) => {
  const [password, setPassword] = useState('');
  const [error, setError] = useState('');
  const [isUnlocking, setIsUnlocking] = useState(false);

  const handleSubmit = async (e) => {
    e.preventDefault();
    if (!password.trim()) {
      setError('Password is required to access the terminal');
      return;
    }

    setIsUnlocking(true);
    setError('');

    try {
      const res = await api.unlockSettings(password);
      if (res?.settings_token) {
        sessionStorage.setItem('settings_token', res.settings_token);
        onUnlocked(res.settings_token);
      } else {
        setError('Invalid authentication response from server');
      }
    } catch (err) {
      setError(err?.message || 'Invalid password');
    } finally {
      setIsUnlocking(false);
    }
  };

  return (
    <div className="app-viewport app-lock-viewport">
      <div className="bg-cyber-grid" />
      <div className="bg-ambient-orb orb-1" />
      <div className="bg-ambient-orb orb-2" />

      <div className="app-lock-card">
        <div className="app-lock-brand">
          <div className="brand-logo">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round">
              <polyline points="22 7 13.5 15.5 8.5 10.5 2 17" />
              <polyline points="16 7 22 7 22 13" />
            </svg>
          </div>
          <div>
            <h1 className="brand-title">
              CRYPTO<span>TERMINAL</span>
              <span className="app-lock-version">v{version}</span>
            </h1>
            <div className="brand-subtitle">Automated Signal &amp; Execution Matrix</div>
          </div>
        </div>

        <div className="app-lock-divider" />

        <form onSubmit={handleSubmit}>
          <div className="app-lock-heading">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--accent-cyan)" strokeWidth="2.2">
              <rect x="3" y="11" width="18" height="11" rx="2" ry="2" />
              <path d="M7 11V7a5 5 0 0 1 10 0v4" />
            </svg>
            <span>Terminal &amp; Config Access</span>
          </div>

          <p className="app-lock-desc">
            Enter your dashboard password to unlock live metrics, strategy controls, and environment configuration.
          </p>

          <label className="app-lock-label" htmlFor="terminal-unlock-password">
            ACCESS PASSWORD
          </label>
          <input
            id="terminal-unlock-password"
            type="password"
            className="input-field"
            placeholder="Enter password..."
            value={password}
            onChange={(e) => setPassword(e.target.value)}
            disabled={isUnlocking}
            autoFocus
          />

          {error && (
            <div className="app-lock-error" role="alert">
              {error}
            </div>
          )}

          <button
            type="submit"
            className="btn btn-primary app-lock-submit"
            disabled={isUnlocking}
          >
            {isUnlocking ? 'Unlocking Terminal...' : 'Unlock Terminal'}
          </button>
        </form>
      </div>
    </div>
  );
});
