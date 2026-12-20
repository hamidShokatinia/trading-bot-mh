import React from 'react';

export class ErrorBoundary extends React.Component {
  constructor(props) {
    super(props);
    this.state = { hasError: false, error: null, errorInfo: null };
  }

  static getDerivedStateFromError(error) {
    return { hasError: true, error };
  }

  componentDidCatch(error, errorInfo) {
    console.error('ErrorBoundary caught an unhandled error:', error, errorInfo);
    this.setState({ errorInfo });
  }

  handleReset = () => {
    this.setState({ hasError: false, error: null, errorInfo: null });
  };

  render() {
    if (this.state.hasError) {
      return (
        <div className="panel" style={{ border: '1px solid var(--bear-red)', background: 'rgba(244, 63, 94, 0.05)', padding: '2rem', margin: '1rem 0' }}>
          <div style={{ display: 'flex', alignItems: 'center', gap: '0.75rem', marginBottom: '1rem' }}>
            <span style={{ fontSize: '1.5rem' }}>⚠️</span>
            <div>
              <h3 style={{ color: 'var(--bear-red)', margin: 0, fontSize: '1.1rem' }}>
                Component Render Anomaly Intercepted
              </h3>
              <p style={{ color: 'var(--text-muted)', fontSize: '0.82rem', margin: '0.2rem 0 0 0' }}>
                {this.props.fallbackTitle || 'The active view encountered a runtime exception. The rest of the terminal remains operational.'}
              </p>
            </div>
          </div>

          <div style={{
            background: 'var(--bg-console)',
            border: '1px solid rgba(255, 255, 255, 0.08)',
            padding: '1rem',
            borderRadius: 'var(--radius-md)',
            fontFamily: 'var(--font-mono)',
            fontSize: '0.78rem',
            color: '#fca5a5',
            overflowX: 'auto',
            marginBottom: '1.25rem'
          }}>
            <strong>Error:</strong> {this.state.error?.message || String(this.state.error)}
            {this.state.error?.stack && (
              <pre style={{ marginTop: '0.5rem', color: '#94a3b8', fontSize: '0.72rem', whiteSpace: 'pre-wrap' }}>
                {this.state.error.stack.slice(0, 500)}...
              </pre>
            )}
          </div>

          <div style={{ display: 'flex', gap: '0.75rem' }}>
            <button
              className="btn btn-primary"
              onClick={this.handleReset}
              style={{ fontSize: '0.8rem', padding: '0.4rem 0.9rem' }}
            >
              🔄 Retry Render
            </button>
            <button
              className="btn"
              onClick={() => window.location.reload()}
              style={{ fontSize: '0.8rem', padding: '0.4rem 0.9rem' }}
            >
              Reload Page
            </button>
          </div>
        </div>
      );
    }

    return this.props.children;
  }
}
