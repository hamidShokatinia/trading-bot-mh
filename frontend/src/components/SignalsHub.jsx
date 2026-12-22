import React, { useCallback, useEffect, useState } from 'react';
import { api } from '../services/api';

export const SignalsHub = React.memo(({ settingsToken, addToast }) => {
  const [state, setState] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [apiId, setApiId] = useState('');
  const [apiHash, setApiHash] = useState('');
  const [phone, setPhone] = useState('');
  const [code, setCode] = useState('');
  const [password, setPassword] = useState('');
  const [channel, setChannel] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const res = await api.fetchSignalsState(settingsToken);
      setState(res);
    } catch (err) {
      setError(err?.message || 'Unable to load signal watch');
    } finally {
      setLoading(false);
    }
  }, [settingsToken]);

  useEffect(() => {
    load();
  }, [load]);

  const run = async (fn, okMessage) => {
    setError('');
    try {
      await fn();
      await load();
      if (okMessage) addToast?.(okMessage, 'success');
    } catch (err) {
      setError(err?.message || 'Signal watch action failed');
      addToast?.(err?.message || 'Signal watch action failed', 'error');
    }
  };

  const session = state?.session || {};
  const channels = state?.channels || [];
  const parsed = state?.parsed || [];
  const messages = state?.messages || [];

  return (
    <div className="signals-hub">
      <div className="signals-hero">
        <div>
          <h2>Telegram Signal Watch</h2>
          <p>Paper-only channel watcher. Live orders are never sent from this view.</p>
        </div>
        <button type="button" className="btn btn-secondary" onClick={() => run(() => api.refreshSignals(settingsToken), 'Signal watch refreshed')}>
          Refresh now
        </button>
      </div>

      {loading && <div className="signals-muted">Loading watchlist…</div>}
      {error && <div className="signals-error">{error}</div>}

      <div className="signals-grid">
        <section className="signals-card">
          <h3>User session</h3>
          <p className="signals-muted">
            Library: {session.library_available ? 'ready' : 'MadelineProto missing'} ·
            API: {session.api_configured ? 'configured' : 'needed'} ·
            Login: {session.authorized ? 'authorized' : (session.login_step || 'idle')}
          </p>
          <div className="signals-form">
            <input value={apiId} onChange={(e) => setApiId(e.target.value)} placeholder="api_id from my.telegram.org" />
            <input value={apiHash} onChange={(e) => setApiHash(e.target.value)} placeholder="api_hash" />
            <button type="button" className="btn btn-secondary" onClick={() => run(() => api.saveSignalCredentials(settingsToken, apiId, apiHash), 'Telegram API credentials saved')}>
              Save API credentials
            </button>
            <input value={phone} onChange={(e) => setPhone(e.target.value)} placeholder="Phone number with country code" />
            <button type="button" className="btn btn-secondary" onClick={() => run(() => api.startSignalLogin(settingsToken, phone), 'Login code requested')}>
              Send login code
            </button>
            <input value={code} onChange={(e) => setCode(e.target.value)} placeholder="Telegram login code" />
            <button type="button" className="btn btn-secondary" onClick={() => run(() => api.completeSignalLogin(settingsToken, code), 'Login code submitted')}>
              Confirm code
            </button>
            <input type="password" value={password} onChange={(e) => setPassword(e.target.value)} placeholder="Optional 2FA password" />
            <button type="button" className="btn btn-secondary" onClick={() => run(() => api.completeSignal2fa(settingsToken, password), 'Two-factor login submitted')}>
              Confirm 2FA
            </button>
            <button type="button" className="btn btn-secondary" onClick={() => run(() => api.logoutSignals(settingsToken), 'Telegram session cleared')}>
              Log out session
            </button>
          </div>
        </section>

        <section className="signals-card">
          <h3>Channels</h3>
          <p className="signals-muted">
            Watch: {state?.enabled ? 'on' : 'off'} · Paper auto-trade: {state?.paper_auto_trade ? 'on' : 'off'} · Watchlist: {state?.watchlist_count ?? 0}
          </p>
          <div className="signals-form signals-form-inline">
            <input value={channel} onChange={(e) => setChannel(e.target.value)} placeholder="@channel or t.me link" />
            <button type="button" className="btn btn-secondary" onClick={() => run(() => api.addSignalChannel(settingsToken, channel).then(() => setChannel('')), 'Channel added as candidate')}>
              Add candidate
            </button>
          </div>
          <div className="signals-table">
            {channels.length === 0 && <div className="signals-muted">Watchlist is empty. Add a public channel username to start analysis.</div>}
            {channels.map((row) => (
              <div key={row.id} className="signals-row">
                <div>
                  <strong>@{row.username}</strong>
                  <div className="signals-muted">
                    {row.status} · {row.parse_hits || 0}/{row.message_count || 0} parsed · L{row.long_count || 0}/S{row.short_count || 0}
                  </div>
                </div>
                <div className="signals-row-actions">
                  <button type="button" className="btn btn-secondary" onClick={() => run(() => api.setSignalChannelStatus(settingsToken, row.id, 'watchlist'), 'Channel promoted to watchlist')}>Watch</button>
                  <button type="button" className="btn btn-secondary" onClick={() => run(() => api.setSignalChannelStatus(settingsToken, row.id, 'candidate'), 'Channel moved to candidates')}>Candidate</button>
                  <button type="button" className="btn btn-secondary" onClick={() => run(() => api.setSignalChannelStatus(settingsToken, row.id, 'ignored'), 'Channel ignored')}>Ignore</button>
                </div>
              </div>
            ))}
          </div>
        </section>
      </div>

      <div className="signals-grid">
        <section className="signals-card">
          <h3>Parsed signals</h3>
          {parsed.length === 0 && <div className="signals-muted">No parsed signals yet.</div>}
          {parsed.map((row) => (
            <div key={row.id} className="signals-row">
              <div>
                <strong>{row.symbol} {row.side}</strong>
                <div className="signals-muted">@{row.username} · {row.status} · conf {row.confidence}%</div>
              </div>
              <div className="signals-muted">E {row.entry_price || '—'} · TP {row.take_profit || '—'} · SL {row.stop_loss || '—'}</div>
            </div>
          ))}
        </section>
        <section className="signals-card">
          <h3>Recent messages</h3>
          {messages.length === 0 && <div className="signals-muted">No ingested messages yet.</div>}
          {messages.map((row) => (
            <div key={row.id} className="signals-message">
              <div className="signals-muted">@{row.username} · #{row.telegram_message_id}</div>
              <div>{row.raw_text}</div>
            </div>
          ))}
        </section>
      </div>
    </div>
  );
});
