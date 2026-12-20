const toFuturesSymbol = (symbol) => {
  const s = String(symbol || '').toUpperCase().trim();
  if (!s) return '';
  if (s.includes('-SWAP-')) return s;
  if (s.endsWith('USDT')) return `${s.slice(0, -4)}-SWAP-USDT`;
  if (s.endsWith('USDC')) return `${s.slice(0, -4)}-SWAP-USDC`;
  return s;
};

const toSpotSymbol = (futuresSymbol) => {
  const s = String(futuresSymbol || '').toUpperCase().trim();
  const match = s.match(/^([A-Z0-9]+)-SWAP-(USDT|USDC)$/);
  return match ? `${match[1]}${match[2]}` : s;
};

export class ToobitWebSocketManager {
  constructor(url = 'wss://stream.toobit.com/quote/ws/v1') {
    this.url = url;
    this.ws = null;
    this.subscribers = new Set();
    this.statusListeners = new Set();
    this.status = 'disconnected'; // 'connecting', 'connected', 'disconnected'
    this.subscribedSymbols = new Set();
    this.reconnectTimer = null;
    this.prices = {};
  }

  connect() {
    if (this.ws && (this.ws.readyState === WebSocket.OPEN || this.ws.readyState === WebSocket.CONNECTING)) {
      return;
    }

    this.setStatus('connecting');

    try {
      this.ws = new WebSocket(this.url);

      this.ws.onopen = () => {
        this.setStatus('connected');
        this.resubscribe();
      };

      this.ws.onmessage = (event) => {
        try {
          const decoded = JSON.parse(event.data);
          if (!decoded || typeof decoded !== 'object') return;

          const rows = [];
          if (Array.isArray(decoded.data)) {
            rows.push(...decoded.data);
          } else if (decoded.data && typeof decoded.data === 'object') {
            rows.push(decoded.data);
          }
          rows.push(decoded);

          for (const row of rows) {
            if (!row || typeof row !== 'object') continue;
            const rawPrice = row.c ?? row.p ?? row.price ?? row.lastPrice ?? row.markPrice;
            const price = parseFloat(rawPrice);
            if (!Number.isFinite(price) || price <= 0) continue;

            const rawSym = row.s || row.symbol || row.S || decoded.symbol || '';
            const spotSym = toSpotSymbol(rawSym);
            if (!spotSym || !this.subscribedSymbols.has(spotSym)) continue;

            this.dispatchPrice(spotSym, price);
          }
        } catch (_e) {}
      };

      this.ws.onerror = () => {
        this.setStatus('disconnected');
      };

      this.ws.onclose = () => {
        this.setStatus('disconnected');
        this.scheduleReconnect();
      };
    } catch (_err) {
      this.setStatus('disconnected');
      this.scheduleReconnect();
    }
  }

  scheduleReconnect() {
    if (this.reconnectTimer) return;
    this.reconnectTimer = setTimeout(() => {
      this.reconnectTimer = null;
      this.connect();
    }, 5000);
  }

  setStatus(newStatus) {
    this.status = newStatus;
    this.statusListeners.forEach((listener) => listener(newStatus));
  }

  onStatusChange(callback) {
    this.statusListeners.add(callback);
    callback(this.status);
    return () => this.statusListeners.delete(callback);
  }

  onPrice(callback) {
    this.subscribers.add(callback);
    return () => this.subscribers.delete(callback);
  }

  dispatchPrice(symbol, price) {
    const oldPrice = this.prices[symbol] || price;
    const direction = price > oldPrice ? 'up' : price < oldPrice ? 'down' : 'same';
    this.prices[symbol] = price;
    this.subscribers.forEach((cb) => cb({ symbol, price, direction, timestamp: Date.now() }));
  }

  setSymbols(symbols) {
    if (!Array.isArray(symbols)) return;
    symbols.forEach((s) => {
      const clean = String(s || '').toUpperCase().trim();
      if (clean) this.subscribedSymbols.add(toSpotSymbol(clean));
    });
    if (this.ws && this.ws.readyState === WebSocket.OPEN) {
      this.resubscribe();
    }
  }

  resubscribe() {
    if (!this.ws || this.ws.readyState !== WebSocket.OPEN) return;
    // Toobit quote WebSocket requires futures symbol + topic 'realtimes'
    Array.from(this.subscribedSymbols).forEach((sym) => {
      try {
        const futuresSymbol = toFuturesSymbol(sym);
        if (!futuresSymbol) return;
        this.ws.send(JSON.stringify({
          symbol: futuresSymbol,
          topic: 'realtimes',
          event: 'sub',
          params: {
            binary: false
          }
        }));
      } catch (_e) {}
    });
  }

  destroy() {
    if (this.reconnectTimer) clearTimeout(this.reconnectTimer);
    if (this.ws) {
      this.ws.close();
      this.ws = null;
    }
    this.subscribers.clear();
    this.statusListeners.clear();
  }
}
