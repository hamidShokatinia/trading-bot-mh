(function () {
  const bootstrap = document.getElementById("dashboard-bootstrap");
  let state = bootstrap ? JSON.parse(bootstrap.textContent || "{}") : {};
  let equityChart = null;
  let strategyChart = null;
  let refreshTimer = null;

  const token = window.__DASHBOARD_TOKEN__ || localStorage.getItem("dashboard_token") || "";
  const MODE_KEY = "dashboard_data_mode";
  const STRAT_KEY = "dashboard_strategies";
  const SYMBOL_KEY = "dashboard_symbols";
  const DAYS_KEY = "dashboard_days";
  const RESULT_KEY = "dashboard_results";
  const RESULT_OPTIONS = ["WIN", "LOSS", "BREAKEVEN"];
  const SETTINGS_TOKEN_KEY = "dashboard_settings_token";

  if (token) {
    localStorage.setItem("dashboard_token", token);
  }

  function currentMode() {
    const params = new URLSearchParams(window.location.search);
    const fromQuery = String(params.get("mode") || "").toLowerCase();
    if (fromQuery === "all" || fromQuery === "live" || fromQuery === "sim") {
      return fromQuery;
    }
    const fromStore = String(localStorage.getItem(MODE_KEY) || "").toLowerCase();
    if (fromStore === "live" || fromStore === "sim" || fromStore === "all") {
      return fromStore;
    }
    const fromState = state && state.meta ? String(state.meta.data_mode || "") : "";
    if (fromState === "all" || fromState === "live" || fromState === "sim") {
      return fromState;
    }
    return "all";
  }

  function currentStrategies() {
    const params = new URLSearchParams(window.location.search);
    if (params.has("strategy")) {
      const fromQuery = String(params.get("strategy") || "").trim();
      if (!fromQuery || fromQuery.toLowerCase() === "all") {
        return [];
      }
      return [fromQuery];
    }
    if (params.has("strategies")) {
      const fromQuery = String(params.get("strategies") || "").trim();
      if (!fromQuery || fromQuery.toLowerCase() === "all") {
        return [];
      }
      return fromQuery.split(",").map(function (s) { return s.trim(); }).filter(Boolean).slice(0, 1);
    }
    try {
      const stored = JSON.parse(localStorage.getItem(STRAT_KEY) || "[]");
      if (Array.isArray(stored)) {
        return stored.map(String).filter(Boolean).slice(0, 1);
      }
    } catch (_e) {}
    if (state && state.meta && Array.isArray(state.meta.selected_strategies)) {
      return state.meta.selected_strategies.map(String).filter(Boolean).slice(0, 1);
    }
    if (state && state.meta) {
      const filter = String(state.meta.strategy_filter || "").trim();
      if (filter && filter.toLowerCase() !== "all") {
        return [filter];
      }
    }
    return [];
  }

  function currentSymbols() {
    const params = new URLSearchParams(window.location.search);
    if (params.has("symbols")) {
      const fromQuery = String(params.get("symbols") || "").trim();
      if (!fromQuery || fromQuery.toLowerCase() === "all") {
        return [];
      }
      return fromQuery.split(",").map(function (s) { return s.trim().toUpperCase(); }).filter(Boolean);
    }
    try {
      const stored = JSON.parse(localStorage.getItem(SYMBOL_KEY) || "[]");
      if (Array.isArray(stored)) {
        return stored.map(function (s) { return String(s).toUpperCase(); }).filter(Boolean);
      }
    } catch (_e) {}
    if (state && state.meta && Array.isArray(state.meta.selected_symbols)) {
      return state.meta.selected_symbols.map(function (s) { return String(s).toUpperCase(); }).filter(Boolean);
    }
    return [];
  }

  function currentDays() {
    const params = new URLSearchParams(window.location.search);
    if (params.has("days")) {
      const raw = String(params.get("days") || "").toLowerCase();
      if (raw === "" || raw === "all") {
        return null;
      }
      const n = Number(raw);
      return n === 1 || n === 7 || n === 14 || n === 30 || n === 90 ? n : 30;
    }
    const stored = String(localStorage.getItem(DAYS_KEY) || "");
    if (stored === "all") {
      return null;
    }
    if (stored === "1" || stored === "7" || stored === "14" || stored === "30" || stored === "90") {
      return Number(stored);
    }
    if (state && state.meta && Object.prototype.hasOwnProperty.call(state.meta, "days")) {
      const d = state.meta.days;
      if (d === null || d === undefined) {
        return null;
      }
      const n = Number(d);
      return n === 1 || n === 7 || n === 14 || n === 30 || n === 90 ? n : 30;
    }
    return 30;
  }

  function currentResults() {
    const params = new URLSearchParams(window.location.search);
    if (params.has("result")) {
      const fromQuery = String(params.get("result") || "").trim();
      if (!fromQuery || fromQuery.toLowerCase() === "all") {
        return [];
      }
      return fromQuery
        .split(",")
        .map(function (s) { return s.trim().toUpperCase(); })
        .filter(function (s) { return RESULT_OPTIONS.indexOf(s) >= 0; });
    }
    try {
      const stored = JSON.parse(localStorage.getItem(RESULT_KEY) || "[]");
      if (Array.isArray(stored)) {
        return stored
          .map(function (s) { return String(s).toUpperCase(); })
          .filter(function (s) { return RESULT_OPTIONS.indexOf(s) >= 0; });
      }
    } catch (_e) {}
    if (state && state.meta && Array.isArray(state.meta.selected_results)) {
      return state.meta.selected_results
        .map(function (s) { return String(s).toUpperCase(); })
        .filter(function (s) { return RESULT_OPTIONS.indexOf(s) >= 0; });
    }
    return [];
  }

  function setMode(mode) {
    const next = mode === "live" || mode === "sim" ? mode : "all";
    localStorage.setItem(MODE_KEY, next);
    const url = new URL(window.location.href);
    url.searchParams.set("mode", next);
    window.history.replaceState({}, "", url.toString());
    if (state.meta) {
      state.meta.data_mode = next;
    }
    syncModeButtons();
  }

  function setStrategies(slugs) {
    const next = Array.isArray(slugs) ? slugs.filter(Boolean).slice(0, 1) : [];
    localStorage.setItem(STRAT_KEY, JSON.stringify(next));
    const url = new URL(window.location.href);
    url.searchParams.delete("strategies");
    if (next.length) {
      url.searchParams.set("strategy", next[0]);
    } else {
      url.searchParams.delete("strategy");
    }
    window.history.replaceState({}, "", url.toString());
    if (state.meta) {
      state.meta.selected_strategies = next;
      state.meta.strategy_filter = next.length ? next[0] : "all";
    }
    syncStrategyChips();
    syncFilterSubtitle();
  }

  function setSymbols(symbols) {
    const next = Array.isArray(symbols)
      ? symbols.map(function (s) { return String(s).toUpperCase(); }).filter(Boolean)
      : [];
    localStorage.setItem(SYMBOL_KEY, JSON.stringify(next));
    const url = new URL(window.location.href);
    if (next.length) {
      url.searchParams.set("symbols", next.join(","));
    } else {
      url.searchParams.delete("symbols");
    }
    window.history.replaceState({}, "", url.toString());
    if (state.meta) {
      state.meta.selected_symbols = next;
    }
    syncSymbolChips();
    syncFilterSubtitle();
  }

  function setDays(days) {
    const next = days === null || days === "all" ? null : Number(days);
    const valid = next === 1 || next === 7 || next === 14 || next === 30 || next === 90 ? next : null;
    localStorage.setItem(DAYS_KEY, valid === null ? "all" : String(valid));
    const url = new URL(window.location.href);
    if (valid === null) {
      url.searchParams.set("days", "all");
    } else {
      url.searchParams.set("days", String(valid));
    }
    window.history.replaceState({}, "", url.toString());
    if (state.meta) {
      state.meta.days = valid;
    }
    syncDaysButtons();
    syncFilterSubtitle();
  }

  function setResults(results) {
    const next = Array.isArray(results)
      ? results
          .map(function (s) { return String(s).toUpperCase(); })
          .filter(function (s) { return RESULT_OPTIONS.indexOf(s) >= 0; })
      : [];
    localStorage.setItem(RESULT_KEY, JSON.stringify(next));
    const url = new URL(window.location.href);
    if (next.length) {
      url.searchParams.set("result", next.join(","));
    } else {
      url.searchParams.delete("result");
    }
    window.history.replaceState({}, "", url.toString());
    if (state.meta) {
      state.meta.selected_results = next;
    }
    syncResultButtons();
    syncFilterSubtitle();
  }

  function toggleResult(result) {
    const slug = String(result || "").toUpperCase();
    if (RESULT_OPTIONS.indexOf(slug) < 0) {
      return;
    }
    const current = currentResults().slice();
    const idx = current.indexOf(slug);
    if (idx >= 0) {
      current.splice(idx, 1);
    } else {
      current.push(slug);
    }
    setResults(current);
    refresh();
  }

  function toggleStrategy(slug) {
    const current = currentStrategies().slice();
    const idx = current.indexOf(slug);
    if (idx >= 0) {
      current.splice(idx, 1);
    } else {
      current.push(slug);
    }
    setStrategies(current);
    refresh();
  }

  function toggleSymbol(symbol) {
    const slug = String(symbol || "").toUpperCase();
    if (!slug || slug === "…") {
      return;
    }
    const current = currentSymbols().slice();
    const idx = current.indexOf(slug);
    if (idx >= 0) {
      current.splice(idx, 1);
    } else {
      current.push(slug);
    }
    setSymbols(current);
    refresh();
  }

  function syncModeButtons() {
    const mode = currentMode();
    document.querySelectorAll("#data-mode-filter .mode-btn").forEach(function (btn) {
      btn.classList.toggle("active", btn.getAttribute("data-mode") === mode);
    });
  }

  function syncStrategyChips() {
    const select = document.getElementById("strategy-filter");
    if (!select || select.tagName !== "SELECT") {
      return;
    }
    const selected = currentStrategies();
    const value = selected.length === 1 ? selected[0] : "all";
    select.value = value;
    if (select.value !== value) {
      select.value = "all";
    }
  }

  function syncSymbolChips() {
    const selected = currentSymbols();
    const allActive = selected.length === 0;
    document.querySelectorAll("#symbol-filter .strategy-chip").forEach(function (btn) {
      const slug = btn.getAttribute("data-symbol") || "";
      if (slug === "all") {
        btn.classList.toggle("active", allActive);
      } else {
        btn.classList.toggle("active", selected.indexOf(slug) >= 0);
      }
    });
  }

  function syncDaysButtons() {
    const days = currentDays();
    document.querySelectorAll("#days-filter .mode-btn").forEach(function (btn) {
      const raw = btn.getAttribute("data-days") || "";
      const active = raw === "all" ? days === null : Number(raw) === days;
      btn.classList.toggle("active", active);
    });
    const label = document.getElementById("equity-window-label");
    if (label) {
      if (days === null) {
        label.textContent = "All-time cumulative leveraged PnL %";
      } else if (days === 1) {
        label.textContent = "Today cumulative leveraged PnL %";
      } else {
        label.textContent = days + "-day cumulative leveraged PnL %";
      }
    }
  }

  function syncResultButtons() {
    const selected = currentResults();
    const allActive = selected.length === 0;
    document.querySelectorAll("#result-filter .mode-btn").forEach(function (btn) {
      const raw = String(btn.getAttribute("data-result") || "").toUpperCase();
      if (raw === "ALL") {
        btn.classList.toggle("active", allActive);
      } else {
        btn.classList.toggle("active", selected.indexOf(raw) >= 0);
      }
    });
  }

  function syncFilterSubtitle() {
    const subtitle = document.getElementById("filter-subtitle");
    if (!subtitle) return;
    const parts = [];
    const strategies = currentStrategies();
    const symbols = currentSymbols();
    const days = currentDays();
    const results = currentResults();
    if (strategies.length) {
      parts.push("Showing " + strategies.length + " strateg" + (strategies.length === 1 ? "y" : "ies"));
    }
    if (symbols.length) {
      parts.push(symbols.length <= 2 ? symbols.join(", ") : symbols.length + " symbols");
    }
    if (results.length) {
      parts.push(results.join(", "));
    }
    if (days === null) {
      parts.push("All time");
    } else if (days === 1) {
      parts.push("Today");
    } else if (days !== 30 || strategies.length || symbols.length || results.length) {
      parts.push(days + "d");
    }
    subtitle.textContent = parts.length
      ? parts.join(" · ")
      : "Live performance from your database";
  }

  function renderStrategyFilter(data) {
    const select = document.getElementById("strategy-filter");
    if (!select || select.tagName !== "SELECT") {
      return;
    }
    const meta = data.strategies_meta || [];
    const selected = currentStrategies();
    const current = selected.length === 1 ? selected[0] : "all";
    let html = '<option value="all">All strategies</option>';
    meta.forEach(function (row) {
      const slug = String(row.slug || "");
      if (!slug) {
        return;
      }
      const kind = String(row.kind || "");
      const suffix = row.enabled ? "" : " (off)";
      const prefix = kind === "cursor_model" ? "◎ " : "";
      html +=
        '<option value="' +
        escapeHtml(slug) +
        '"' +
        (current === slug ? " selected" : "") +
        ">" +
        prefix +
        escapeHtml(row.name || slug) +
        suffix +
        "</option>";
    });
    select.innerHTML = html;
    syncStrategyChips();
  }

  function collectSymbolOptions(data) {
    const seen = {};
    const out = [];
    function push(symbol) {
      const slug = String(symbol || "").toUpperCase();
      if (!slug || slug === "…" || seen[slug]) {
        return;
      }
      seen[slug] = true;
      out.push(slug);
    }
    ((data.meta && data.meta.symbols) || []).forEach(push);
    (data.symbols || []).forEach(function (row) { push(row.symbol); });
    (data.open_positions || []).forEach(function (row) { push(row.symbol); });
    (data.recent_trades || []).forEach(function (row) { push(row.symbol); });
    return out;
  }

  function renderSymbolFilter(data) {
    const wrap = document.getElementById("symbol-filter");
    if (!wrap) return;
    const meta = collectSymbolOptions(data);
    let html = '<button type="button" class="strategy-chip" data-symbol="all">All</button>';
    meta.forEach(function (slug) {
      html +=
        '<button type="button" class="strategy-chip" data-symbol="' +
        escapeHtml(slug) +
        '">' +
        escapeHtml(slug) +
        "</button>";
    });
    wrap.innerHTML = html;
    syncSymbolChips();
  }

  function syncPanic(data) {
    const meta = data.meta || {};
    const halted = !!meta.panic_halt;
    const profitCap = !!meta.profit_cap_reached;
    const lossCap = !!meta.loss_cap_reached || !!meta.loss_halt;
    const badge = document.getElementById("panic-badge");
    const profitBadge = document.getElementById("profit-cap-badge");
    const lossBadge = document.getElementById("loss-cap-badge");
    const resume = document.getElementById("resume-btn");
    if (badge) badge.classList.toggle("hidden", !halted);
    if (profitBadge) profitBadge.classList.toggle("hidden", !profitCap);
    if (lossBadge) lossBadge.classList.toggle("hidden", !lossCap);
    if (resume) resume.classList.toggle("hidden", !halted);
    renderRiskAlerts(meta);
  }

  function renderRiskAlerts(meta) {
    const wrap = document.getElementById("risk-alerts");
    if (!wrap) {
      return;
    }
    const alerts = [];
    const dayClosed = meta.day_closed_leveraged_percent;
    const dayNet = meta.day_net_leveraged_percent;
    const maxProfit = Number(meta.max_profit_percent || 0);
    const maxLoss = Number(meta.max_loss_percent || 0);

    if (meta.profit_cap_reached) {
      alerts.push({
        cls: "warn",
        title: "Daily profit cap reached",
        body:
          "New entries are paused until midnight. Today closed PnL " +
          (dayClosed == null ? "—" : Number(dayClosed).toFixed(2) + "%") +
          " / " +
          maxProfit.toFixed(2) +
          "% cap.",
      });
    }
    if (meta.loss_cap_reached || meta.loss_halt) {
      alerts.push({
        cls: "danger",
        title: meta.loss_halt ? "Daily max loss halt active" : "Daily max loss reached",
        body:
          "New entries are blocked" +
          (meta.loss_halt ? " until midnight" : "") +
          ". Day net " +
          (dayNet == null ? "—" : Number(dayNet).toFixed(2) + "%") +
          " / -" +
          maxLoss.toFixed(2) +
          "% limit.",
      });
    }
    if (meta.panic_halt) {
      alerts.push({
        cls: "danger",
        title: "Panic halt active",
        body: "New entries are halted until you press Resume.",
      });
    }

    wrap.classList.toggle("hidden", alerts.length === 0);
    wrap.innerHTML = alerts
      .map(function (alert) {
        return (
          '<div class="risk-alert ' +
          alert.cls +
          '"><strong>' +
          escapeHtml(alert.title) +
          "</strong><span>" +
          escapeHtml(alert.body) +
          "</span></div>"
        );
      })
      .join("");
  }

  function siblingPageUrl(fileName, extraParams) {
    const url = new URL(window.location.href);
    const path = url.pathname.replace(/[^/]+$/, fileName);
    const target = new URL(path, url.origin);
    if (token) {
      target.searchParams.set("token", token);
    }
    if (extraParams) {
      Object.keys(extraParams).forEach(function (key) {
        target.searchParams.set(key, extraParams[key]);
      });
    }
    return target.toString();
  }

  function closeSettingsUnlock() {
    const root = document.getElementById("settings-modal-root");
    if (root) {
      root.innerHTML = "";
    }
    document.removeEventListener("keydown", onSettingsUnlockKeydown);
  }

  function onSettingsUnlockKeydown(event) {
    if (event.key === "Escape") {
      closeSettingsUnlock();
    }
  }

  function openSettingsUnlock() {
    const root = document.getElementById("settings-modal-root");
    if (!root) {
      return;
    }
    closeSettingsUnlock();
    root.innerHTML =
      '<div class="settings-modal-backdrop" data-close="backdrop">' +
      '<div class="unlock-modal" role="dialog" aria-modal="true" aria-labelledby="settings-unlock-title">' +
      '<div class="unlock-icon" aria-hidden="true">' +
      '<svg width="26" height="26" viewBox="0 0 24 24" fill="none"><rect x="5" y="11" width="14" height="10" rx="2" stroke="currentColor" stroke-width="1.7"/><path d="M8 11V8a4 4 0 0 1 8 0v3" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>' +
      "</div>" +
      '<h3 id="settings-unlock-title">Unlock settings</h3>' +
      '<p class="fa-line">برای ورود به تنظیمات رمز را وارد کنید</p>' +
      "<p>Enter the dashboard settings password to continue.</p>" +
      '<input id="settings-unlock-pass" type="password" autocomplete="current-password">' +
      '<div id="settings-unlock-error" class="unlock-error"></div>' +
      '<div class="unlock-actions">' +
      '<button type="button" class="cancel" data-close="cancel">Cancel</button>' +
      '<button type="button" class="confirm" id="settings-unlock-submit">Unlock</button>' +
      "</div></div></div>";

    const input = document.getElementById("settings-unlock-pass");
    const submit = document.getElementById("settings-unlock-submit");
    const errorEl = document.getElementById("settings-unlock-error");

    root.querySelectorAll("[data-close]").forEach(function (el) {
      el.addEventListener("click", function (event) {
        if (event.target === el) {
          closeSettingsUnlock();
        }
      });
    });

    async function submitUnlock() {
      const password = String(input.value || "").trim();
      errorEl.textContent = "";
      if (!password) {
        errorEl.textContent = "Password required / رمز عبور لازم است.";
        input.focus();
        return;
      }
      submit.disabled = true;
      try {
        const response = await fetch(siblingPageUrl("dashboard_settings.php", { action: "unlock" }), {
          method: "POST",
          headers: { Accept: "application/json", "Content-Type": "application/json" },
          body: JSON.stringify({ password: password }),
        });
        const data = await response.json().catch(function () {
          return {};
        });
        if (!response.ok || !data.settings_token) {
          throw new Error(data.error || "unlock_failed");
        }
        sessionStorage.setItem(SETTINGS_TOKEN_KEY, data.settings_token);
        window.location.href = siblingPageUrl("settings.php");
      } catch (_error) {
        errorEl.textContent = "Invalid password / رمز عبور نامعتبر است.";
        submit.disabled = false;
        input.focus();
        input.select();
      }
    }

    submit.addEventListener("click", submitUnlock);
    input.addEventListener("keydown", function (event) {
      if (event.key === "Enter") {
        event.preventDefault();
        submitUnlock();
      }
    });
    document.addEventListener("keydown", onSettingsUnlockKeydown);
    input.focus();
  }

  function openSettings() {
    if (!(state && state.meta && state.meta.settings_enabled)) {
      openSettingsNotConfigured();
      return;
    }
    if (sessionStorage.getItem(SETTINGS_TOKEN_KEY)) {
      window.location.href = siblingPageUrl("settings.php");
      return;
    }
    openSettingsUnlock();
  }

  function openSettingsNotConfigured() {
    const root = document.getElementById("settings-modal-root");
    if (!root) {
      window.alert("Set DASHBOARD_SETTING_PASS in .env to unlock Settings.");
      return;
    }
    root.innerHTML =
      '<div class="unlock-overlay" data-close="overlay">' +
      '<div class="unlock-card" role="dialog" aria-modal="true" aria-labelledby="settings-missing-title">' +
      '<button type="button" class="unlock-close" data-close="x" aria-label="Close">&times;</button>' +
      '<h3 id="settings-missing-title">Settings password not set</h3>' +
      '<p class="fa-line">رمز تنظیمات در .env تنظیم نشده است</p>' +
      "<p>Set a non-empty <code>DASHBOARD_SETTING_PASS</code> in your <code>.env</code> file, then reload the dashboard.</p>" +
      '<div class="unlock-actions">' +
      '<button type="button" class="confirm" data-close="ok">OK</button>' +
      "</div></div></div>";
    root.querySelectorAll("[data-close]").forEach(function (el) {
      el.addEventListener("click", function (event) {
        if (event.target === el || el.getAttribute("data-close") === "ok" || el.getAttribute("data-close") === "x") {
          root.innerHTML = "";
        }
      });
    });
  }

  function syncSettingsButton(data) {
    const btn = document.getElementById("settings-btn");
    if (!btn) {
      return;
    }
    btn.hidden = false;
    btn.title = data && data.meta && data.meta.settings_enabled
      ? "Settings / تنظیمات"
      : "Settings (set DASHBOARD_SETTING_PASS in .env)";
  }

  async function postControl(action) {
    const url = new URL(window.location.href);
    url.searchParams.set("action", action);
    url.searchParams.delete("format");
    if (token) url.searchParams.set("token", token);
    const body = new URLSearchParams();
    body.set("action", action);
    if (token) body.set("token", token);
    const response = await fetch(url.toString(), {
      method: "POST",
      headers: { Accept: "application/json", "Content-Type": "application/x-www-form-urlencoded" },
      body: body.toString(),
    });
    if (!response.ok) throw new Error("control_failed");
    return response.json();
  }

  function fmtPct(value, digits = 2) {
    const num = Number(value || 0);
    const sign = num > 0 ? "+" : "";
    return sign + num.toFixed(digits) + "%";
  }

  function fmtMoney(value, digits = 2) {
    const num = Number(value || 0);
    const sign = num > 0 ? "+" : "";
    return sign + num.toFixed(digits) + " USDT";
  }

  function fmtCredit(value, digits = 2) {
    const num = Number(value || 0);
    if (!(num > 0)) return "—";
    return num.toFixed(digits) + " USDT";
  }

  function fmtPnlWithCredit(row) {
    const pct = fmtPct(row.leveraged_pnl_percent);
    const money = fmtMoney(row.unrealized_pnl_usdt);
    const credit = Number(row.margin_usdt || row.position_size || 0);
    return pct + " (" + money + ")" + (credit > 0 ? " · credit " + fmtCredit(credit) : "");
  }

  function fmtNum(value, digits = 2) {
    return Number(value || 0).toFixed(digits);
  }

  function pnlClass(value) {
    const num = Number(value || 0);
    if (num > 0) return "positive";
    if (num < 0) return "negative";
    return "";
  }

  function escapeHtml(text) {
    return String(text)
      .replaceAll("&", "&amp;")
      .replaceAll("<", "&lt;")
      .replaceAll(">", "&gt;")
      .replaceAll('"', "&quot;");
  }

  function fmtBalance(value, digits = 2) {
    if (value == null || value === "") return "—";
    const num = Number(value);
    if (!Number.isFinite(num)) return "—";
    return num.toFixed(digits) + " USDT";
  }

  function fmtSignedMoney(value, digits = 2) {
    const num = Number(value || 0);
    const sign = num > 0 ? "+" : "";
    return sign + num.toFixed(digits) + " USDT";
  }

  function liveBalanceFoot(live) {
    if (!live || live.available === false) {
      const err = String(live && live.error ? live.error : "Exchange unavailable");
      if (/not enabled|not configured|api key/i.test(err)) {
        return "Exchange not configured";
      }
      return err.length > 80 ? err.slice(0, 77) + "…" : err;
    }
    return "Available " + fmtBalance(live.available_usdt);
  }

  function paperBalanceFoot(paper) {
    if (!paper) return "Paper book";
    const parts = [];
    if (paper.initial_balance != null) {
      parts.push("Start " + fmtBalance(paper.initial_balance));
    }
    if (paper.closed_pnl_usdt != null) {
      parts.push("closed " + fmtSignedMoney(paper.closed_pnl_usdt));
    }
    if (paper.open_pnl_usdt != null) {
      parts.push("open " + fmtSignedMoney(paper.open_pnl_usdt));
    }
    return parts.length ? parts.join(" · ") : "Paper equity";
  }

  function renderBalances(data) {
    const root = document.getElementById("balance-stats");
    if (!root) {
      return;
    }
    const balances = data.balances || {};
    const live = balances.live || {};
    const paper = balances.paper || {};
    const liveReady = live.available !== false && live.total_usdt != null;
    const cards = [
      {
        label: "Live Balance",
        value: liveReady ? fmtBalance(live.total_usdt) : "—",
        foot: liveBalanceFoot(live),
        cls: liveReady ? "" : "muted-value",
      },
      {
        label: "Paper Balance",
        value: paper.total_usdt != null || paper.equity != null
          ? fmtBalance(paper.total_usdt != null ? paper.total_usdt : paper.equity)
          : "—",
        foot: paperBalanceFoot(paper),
        cls: pnlClass(paper.closed_pnl_usdt),
      },
    ];
    root.innerHTML = cards
      .map(function (card) {
        return (
          '<article class="stat-card">' +
          '<div class="stat-label">' + escapeHtml(card.label) + "</div>" +
          '<div class="stat-value ' + card.cls + '">' + escapeHtml(card.value) + "</div>" +
          '<div class="stat-foot">' + escapeHtml(card.foot) + "</div>" +
          "</article>"
        );
      })
      .join("");
  }

  function renderHero(data) {
    const overall = data.overall || {};
    const today = data.today_live || {};
    const meta = data.meta || {};
    const dayCapUsed = Number(
      meta.day_closed_leveraged_percent != null ? meta.day_closed_leveraged_percent : today.leveraged_pnl_sum || 0
    );
    const dayCapMax = Number(meta.max_profit_percent || 10);
    const dayNet = meta.day_net_leveraged_percent != null ? Number(meta.day_net_leveraged_percent) : null;
    const maxLoss = Number(meta.max_loss_percent || 0);
    let todayFoot = dayCapUsed.toFixed(2) + "% / " + dayCapMax + "% cap";
    if (meta.profit_cap_reached) {
      todayFoot = "Profit cap reached · " + todayFoot;
    } else if (meta.loss_cap_reached || meta.loss_halt) {
      todayFoot =
        "Max loss reached · net " +
        (dayNet == null ? "—" : dayNet.toFixed(2) + "%") +
        " / -" +
        maxLoss.toFixed(2) +
        "%";
    }

    const cards = [
      {
        label: "Total PnL",
        value: fmtPct(overall.total_pnl),
        foot: "Realized + unrealized",
        cls: pnlClass(overall.total_pnl),
      },
      {
        label: "Realized",
        value: fmtPct(overall.realized_pnl),
        foot: overall.closed_positions + " closed",
        cls: pnlClass(overall.realized_pnl),
      },
      {
        label: "Unrealized",
        value: fmtPct(overall.unrealized_pnl),
        foot: overall.open_positions + " open",
        cls: pnlClass(overall.unrealized_pnl),
      },
      {
        label: "Win Rate",
        value: overall.win_rate != null ? fmtNum(overall.win_rate, 1) + "%" : "—",
        foot: overall.wins + "W / " + overall.losses + "L",
        cls: "",
      },
      {
        label: "Profit Factor",
        value: overall.profit_factor != null ? fmtNum(overall.profit_factor, 2) : "—",
        foot: "Wins vs losses",
        cls: "",
      },
      {
        label: "Today Live",
        value: fmtPct(dayCapUsed),
        foot: todayFoot,
        cls:
          meta.profit_cap_reached || meta.loss_cap_reached || meta.loss_halt
            ? meta.profit_cap_reached
              ? "positive"
              : "negative"
            : pnlClass(dayCapUsed),
      },
    ];

    document.getElementById("hero-stats").innerHTML = cards
      .map(function (card) {
        return (
          '<article class="stat-card">' +
          '<div class="stat-label">' + escapeHtml(card.label) + "</div>" +
          '<div class="stat-value ' + card.cls + '">' + escapeHtml(card.value) + "</div>" +
          '<div class="stat-foot">' + escapeHtml(card.foot) + "</div>" +
          "</article>"
        );
      })
      .join("");
  }

  function renderOpenPositions(data) {
    const rows = data.open_positions || [];
    document.getElementById("open-count").textContent = rows.length + " active";

    if (!rows.length) {
      document.getElementById("open-positions").innerHTML = '<div class="empty">No open positions right now.</div>';
      return;
    }

    const html =
      '<table class="data"><thead><tr>' +
      "<th>Symbol</th><th>Side</th><th>Strategy</th><th>Entry</th><th>Mark</th><th>Lev</th><th>Credit</th><th>PnL</th>" +
      "</tr></thead><tbody>" +
      rows
        .map(function (row) {
          const sideClass = row.side === "LONG" ? "side-long" : "side-short";
          return (
            "<tr>" +
            "<td>" + escapeHtml(row.symbol) + "</td>" +
            '<td class="' + sideClass + '">' + escapeHtml(row.side) + "</td>" +
            "<td>" + escapeHtml(row.strategy) + "</td>" +
            '<td class="mono">' + fmtNum(row.entry_price, 4) + "</td>" +
            '<td class="mono">' + fmtNum(row.current_price, 4) + "</td>" +
            "<td>" + row.leverage + "x</td>" +
            '<td class="mono">' + escapeHtml(fmtCredit(row.margin_usdt || row.position_size)) + "</td>" +
            '<td class="mono ' + pnlClass(row.leveraged_pnl_percent) + '">' +
            escapeHtml(fmtPnlWithCredit(row)) +
            "</td></tr>"
          );
        })
        .join("") +
      "</tbody></table>";

    document.getElementById("open-positions").innerHTML = html;
  }

  function renderStrategyBoard(data) {
    const rows = data.strategies || [];
    const board = document.getElementById("strategy-board");

    if (!rows.length) {
      board.innerHTML = '<div class="empty">No strategy stats yet.</div>';
      return;
    }

    const maxAbs = Math.max.apply(
      null,
      rows.map(function (row) {
        return Math.abs(Number(row.total_pnl || 0));
      }).concat([1])
    );
    const selected = currentStrategies();

    board.innerHTML = rows
      .map(function (row) {
        const isCursor = String(row.kind || "") === "cursor_model" || String(row.slug || "").indexOf("cursor_") === 0;
        const width = isCursor
          ? Math.max(8, Math.min(100, (Number(row.total_trades || 0) / Math.max(1, Math.max.apply(null, rows.map(function (r) {
              return Number(r.total_trades || 0);
            })))) * 100))
          : Math.max(8, (Math.abs(Number(row.total_pnl || 0)) / maxAbs) * 100);
        const slug = String(row.slug || "");
        const active = selected.length > 0 && selected.indexOf(slug) >= 0;
        const meta = isCursor
          ? (row.total_trades || 0) +
            " checks · open " +
            (row.cursor_opened != null ? row.cursor_opened : "—") +
            " · fail " +
            (row.cursor_failed != null ? row.cursor_failed : "—") +
            " · APPROVE " +
            (row.wins != null ? row.wins : "—") +
            " / REJECT " +
            (row.losses != null ? row.losses : "—")
          : row.total_trades +
            " trades · WR " +
            (row.win_rate != null ? fmtNum(row.win_rate, 1) + "%" : "—") +
            " · PF " +
            (row.profit_factor != null ? fmtNum(row.profit_factor, 2) : "—");
        const valueHtml = isCursor
          ? '<div class="mono muted">' + escapeHtml(String(row.total_trades || 0)) + "</div>"
          : '<div class="mono ' + pnlClass(row.total_pnl) + '">' + fmtPct(row.total_pnl) + "</div>";
        return (
          '<div class="strategy-row' + (active ? " selected" : "") + (isCursor ? " cursor-model" : "") + '" data-slug="' + escapeHtml(slug) + '" role="button" tabindex="0">' +
          '<div class="strategy-name">' + escapeHtml(row.strategy) + (isCursor ? ' <span class="pill">Cursor</span>' : "") + "</div>" +
          valueHtml +
          '<div class="strategy-meta">' + meta + "</div>" +
          '<div class="progress"><span style="width:' + width.toFixed(1) + '%"></span></div>' +
          "</div>"
        );
      })
      .join("");

    board.querySelectorAll(".strategy-row[data-slug]").forEach(function (rowEl) {
      rowEl.addEventListener("click", function () {
        const slug = rowEl.getAttribute("data-slug") || "";
        if (slug) toggleStrategy(slug);
      });
    });
  }

  function renderCursorChecks(data) {
    const el = document.getElementById("cursor-checks");
    if (!el) {
      return;
    }
    const rows = data.cursor_checks || [];
    if (!rows.length) {
      el.innerHTML = '<div class="empty">No Cursor position checks yet.</div>';
      return;
    }

    el.innerHTML = rows
      .map(function (row) {
        const models = row.models || {};
        const labels = Object.keys(models);
        const signalSide = row.signal_side || "";
        const header =
          '<div class="probe-signal">' +
          "<strong>" +
          escapeHtml(String(row.symbol || "")) +
          "</strong> · " +
          escapeHtml(String(row.strategy_slug || "")) +
          " · " +
          escapeHtml(String(row.timeframe || "")) +
          (signalSide ? " · strategy " + escapeHtml(String(signalSide)) : "") +
          " · " +
          escapeHtml(String(row.status || "")) +
          " · " +
          escapeHtml(String(row.book || "")) +
          "<br>" +
          '<span class="muted">' +
          escapeHtml(String(row.updated_at || row.created_at || "")) +
          "</span>" +
          "</div>";

        const cards =
          '<div class="cursor-probe-results-grid">' +
          labels
            .map(function (label) {
              const m = models[label] || {};
              const decision = m.decision || null;
              const status = String(m.status || "");
              const skipped = m.open_skipped || null;
              const err = m.error || null;
              const failed =
                String(status).toUpperCase() === "CREATE_FAILED" ||
                String(status).toUpperCase() === "MISSING_IDS" ||
                !!(err && !decision);
              let badge;
              if (decision) {
                badge = String(decision);
              } else if (String(status).toUpperCase() === "PENDING_CREATE") {
                badge = m.next_create_at ? "BACKOFF" : "QUEUED";
              } else if (failed || err) {
                badge = "ERR";
              } else {
                badge = status || "…";
              }
              const levels = [];
              if (m.side) levels.push(String(m.side));
              if (m.entry != null) levels.push("entry " + fmtProbeNum(m.entry));
              if (m.stop_loss != null) levels.push("sl " + fmtProbeNum(m.stop_loss));
              if (m.take_profit != null) levels.push("tp " + fmtProbeNum(m.take_profit));
              if (m.confidence != null) levels.push("conf " + m.confidence);
              if (m.opened_position_id) levels.push("pos #" + m.opened_position_id);
              if (skipped) levels.push("skip:" + skipped);
              if (m.create_attempts) levels.push("attempts " + m.create_attempts);

              let body = "";
              if (
                String(status).toUpperCase() === "PENDING_CREATE" &&
                m.next_create_at
              ) {
                body +=
                  '<p class="probe-meta">Waiting for agent slot / backoff…</p>';
              }
              if (levels.length) {
                body += '<p class="probe-meta">' + escapeHtml(levels.join(" · ")) + "</p>";
              }
              if (err && String(status).toUpperCase() !== "PENDING_CREATE") {
                body += '<p class="probe-error">' + escapeHtml(String(err)) + "</p>";
              }
              if (m.rationale) {
                body +=
                  '<p class="probe-rationale">' + escapeHtml(String(m.rationale)) + "</p>";
              }

              return (
                '<div class="cursor-probe-card' +
                ((failed || err) &&
                String(status).toUpperCase() !== "PENDING_CREATE"
                  ? " is-error"
                  : "") +
                '">' +
                "<h3>" +
                escapeHtml(label) +
                '<span class="cursor-probe-badge ' +
                badgeClass(decision, failed || err, status) +
                '">' +
                escapeHtml(badge) +
                "</span></h3>" +
                body +
                "</div>"
              );
            })
            .join("") +
          "</div>";

        return (
          '<div class="cursor-check-group">' + header + cards + "</div>"
        );
      })
      .join("");
  }

  let probePollTimer = null;
  let probeRunning = false;

  function probeActionUrl(action) {
    const url = new URL(window.location.href);
    url.searchParams.set("action", action);
    if (token) {
      url.searchParams.set("token", token);
    }
    return url.toString();
  }

  function promptProbePassword() {
    return new Promise(function (resolve) {
      if (!(state && state.meta && state.meta.settings_enabled)) {
        openSettingsNotConfigured();
        resolve(null);
        return;
      }
      const root = document.getElementById("settings-modal-root");
      if (!root) {
        resolve(null);
        return;
      }
      root.innerHTML =
        '<div class="settings-modal-backdrop" data-close="backdrop">' +
        '<div class="unlock-modal" role="dialog" aria-modal="true" aria-labelledby="probe-pass-title">' +
        '<h3 id="probe-pass-title">Run Cursor probe</h3>' +
        "<p>Enter the dashboard settings password. No trades will be opened.</p>" +
        '<input id="probe-pass-input" type="password" autocomplete="current-password">' +
        '<div id="probe-pass-error" class="unlock-error"></div>' +
        '<div class="unlock-actions">' +
        '<button type="button" class="cancel" id="probe-pass-cancel">Cancel</button>' +
        '<button type="button" class="confirm" id="probe-pass-submit">Continue</button>' +
        "</div></div></div>";

      const input = document.getElementById("probe-pass-input");
      const submit = document.getElementById("probe-pass-submit");
      const cancel = document.getElementById("probe-pass-cancel");
      const errorEl = document.getElementById("probe-pass-error");

      function close(value) {
        root.innerHTML = "";
        resolve(value);
      }

      cancel.addEventListener("click", function () {
        close(null);
      });
      root.querySelector('[data-close="backdrop"]').addEventListener("click", function (ev) {
        if (ev.target && ev.target.getAttribute("data-close") === "backdrop") {
          close(null);
        }
      });
      submit.addEventListener("click", function () {
        const password = String(input.value || "").trim();
        if (!password) {
          errorEl.textContent = "Password required.";
          return;
        }
        close(password);
      });
      input.addEventListener("keydown", function (ev) {
        if (ev.key === "Enter") {
          submit.click();
        }
      });
      input.focus();
    });
  }

  function setProbeStatus(text) {
    const el = document.getElementById("cursor-probe-status");
    if (el) {
      el.textContent = text || "";
    }
  }

  function renderProbeControls(data) {
    const symbolEl = document.getElementById("cursor-probe-symbol");
    const tfEl = document.getElementById("cursor-probe-timeframe");
    if (!symbolEl || !tfEl) {
      return;
    }
    const meta = (data && data.meta) || {};
    const probe = (data && data.cursor_probe) || {};
    const symbols = Array.isArray(meta.symbols) ? meta.symbols : [];
    const timeframes =
      Array.isArray(probe.timeframes) && probe.timeframes.length
        ? probe.timeframes
        : ["1m", "5m", "15m", "1h"];
    const prevSymbol = symbolEl.value;
    const prevTf = tfEl.value;
    const defaultTf = String(meta.default_timeframe || "5m");

    symbolEl.innerHTML = symbols
      .map(function (sym) {
        const s = String(sym);
        return '<option value="' + escapeHtml(s) + '">' + escapeHtml(s) + "</option>";
      })
      .join("");
    if (prevSymbol && symbols.indexOf(prevSymbol) >= 0) {
      symbolEl.value = prevSymbol;
    }

    tfEl.innerHTML = timeframes
      .map(function (tf) {
        const t = String(tf);
        return '<option value="' + escapeHtml(t) + '">' + escapeHtml(t) + "</option>";
      })
      .join("");
    if (prevTf && timeframes.indexOf(prevTf) >= 0) {
      tfEl.value = prevTf;
    } else if (timeframes.indexOf(defaultTf) >= 0) {
      tfEl.value = defaultTf;
    }

    const runBtn = document.getElementById("cursor-probe-run");
    if (runBtn) {
      runBtn.disabled = probeRunning || !symbols.length;
      if (!probeRunning) {
        if (!probe.models || !probe.models.length) {
          setProbeStatus("No Cursor models enabled for paper.");
        } else {
          const results = document.getElementById("cursor-probe-results");
          if (!results || results.dataset.hasResults !== "1") {
            setProbeStatus(
              "Models: " +
                probe.models.join(", ") +
                (probe.client_enabled ? "" : " (client disabled — check CURSOR_API_*)")
            );
          }
        }
      }
    }
  }

  function badgeClass(decision, error, status) {
    const st = String(status || "").toUpperCase();
    if (st === "PENDING_CREATE") {
      return "wait";
    }
    if (error || st === "CREATE_FAILED" || st === "MISSING_IDS") {
      return "error";
    }
    const d = String(decision || "").toUpperCase();
    if (d === "APPROVE") return "approve";
    if (d === "REJECT") return "reject";
    if (d === "WAIT") return "wait";
    return "";
  }

  function fmtProbeNum(value, digits) {
    const n = Number(value);
    if (!isFinite(n)) {
      return String(value == null ? "—" : value);
    }
    const d = typeof digits === "number" ? digits : 4;
    return n.toFixed(Math.abs(n) >= 100 ? 2 : d);
  }

  function renderProbeResults(payload) {
    const root = document.getElementById("cursor-probe-results");
    if (!root) {
      return;
    }
    const models = (payload && payload.models) || {};
    const labels = Object.keys(models);
    const signal = (payload && payload.signal) || null;

    if (!labels.length && !signal) {
      root.innerHTML = '<div class="empty">No model responses yet.</div>';
      root.dataset.hasResults = "";
      return;
    }

    root.dataset.hasResults = "1";
    let html = "";
    if (signal && signal.symbol) {
      const lastPx = signal.last_price != null ? signal.last_price : signal.entry;
      html +=
        '<div class="probe-signal">' +
        "<strong>" +
        escapeHtml(String(signal.symbol)) +
        "</strong> · " +
        escapeHtml(String(signal.timeframe || "")) +
        (lastPx != null
          ? " · last " + escapeHtml(fmtProbeNum(lastPx))
          : "") +
        (signal.side
          ? " · strategy " + escapeHtml(String(signal.side))
          : " · each model picks LONG/SHORT/WAIT") +
        "</div>";
    }

    if (!labels.length) {
      html += '<div class="empty">No model responses yet.</div>';
      root.innerHTML = html;
      return;
    }

    html += '<div class="cursor-probe-results-grid">';
    html += labels
      .map(function (label) {
        const m = models[label] || {};
        const decision = m.decision || null;
        const status = String(m.status || "");
        const statusUpper = status.toUpperCase();
        const failed =
          statusUpper === "CREATE_FAILED" ||
          statusUpper === "MISSING_IDS" ||
          !!(m.error && !decision);
        const err = m.error || null;
        const parseErr = m.parse_error || null;
        let badge;
        if (decision) {
          badge = String(decision);
        } else if (statusUpper === "PENDING_CREATE") {
          badge = m.next_create_at ? "BACKOFF" : "QUEUED";
        } else if (failed || err) {
          badge = "ERR";
        } else {
          badge = status || "RUNNING";
        }
        const levels = [];
        if (m.entry != null) levels.push("entry " + fmtProbeNum(m.entry));
        if (m.stop_loss != null) levels.push("sl " + fmtProbeNum(m.stop_loss));
        if (m.take_profit != null) levels.push("tp " + fmtProbeNum(m.take_profit));
        if (m.confidence != null) levels.push("conf " + m.confidence);
        if (m.duration_ms != null) levels.push(m.duration_ms + " ms");
        if (m.create_attempts) levels.push("attempts " + m.create_attempts);
        if (m.next_create_at) levels.push("retry " + String(m.next_create_at));

        let body = "";
        if (m.side) {
          body += '<p class="probe-meta">Side: ' + escapeHtml(String(m.side)) + "</p>";
        }
        if (levels.length) {
          body += '<p class="probe-meta">' + escapeHtml(levels.join(" · ")) + "</p>";
        }
        if (err && statusUpper !== "PENDING_CREATE") {
          body += '<p class="probe-error">' + escapeHtml(String(err)) + "</p>";
        } else if (parseErr) {
          body +=
            '<p class="probe-error">Unparsed response: ' +
            escapeHtml(String(parseErr)) +
            "</p>";
        } else if (decision) {
          // ok
        } else if (
          statusUpper === "FINISHED" ||
          statusUpper === "COMPLETED" ||
          statusUpper === "DONE"
        ) {
          body += '<p class="probe-meta">Empty / unparsed response</p>';
        } else if (statusUpper === "PENDING_CREATE" && m.next_create_at) {
          body +=
            '<p class="probe-meta">Waiting for agent slot / backoff…' +
            (m.create_attempts
              ? " (attempt " + escapeHtml(String(m.create_attempts)) + ")"
              : "") +
            (err ? " — " + escapeHtml(String(err)) : "") +
            "</p>";
        } else if (statusUpper === "PENDING_CREATE") {
          body +=
            '<p class="probe-meta">Queued' +
            (m.create_attempts
              ? " (attempt " + escapeHtml(String(m.create_attempts)) + ")"
              : "") +
            " — launching next.</p>";
        } else if (!m.has_estimate) {
          body += '<p class="probe-meta">Waiting for response…</p>';
        }
        if (m.rationale) {
          body +=
            '<p class="probe-rationale">' + escapeHtml(String(m.rationale)) + "</p>";
        }

        return (
          '<div class="cursor-probe-card' +
          ((failed || err) && statusUpper !== "PENDING_CREATE" ? " is-error" : "") +
          '">' +
          "<h3>" +
          escapeHtml(label) +
          '<span class="cursor-probe-badge ' +
          badgeClass(decision, failed || err, status) +
          '">' +
          escapeHtml(badge) +
          "</span></h3>" +
          body +
          "</div>"
        );
      })
      .join("");
    html += "</div>";
    root.innerHTML = html;
  }

  async function pollProbe(probeId, password, startedAt) {
    const maxMs = 300000;
    const tick = async function () {
      if (Date.now() - startedAt > maxMs) {
        probeRunning = false;
        const runBtn = document.getElementById("cursor-probe-run");
        if (runBtn) runBtn.disabled = false;
        setProbeStatus("Timed out waiting for models. Check System Logs / Cursor worker logs.");
        return;
      }
      try {
        const response = await fetch(probeActionUrl("cursor_probe_poll"), {
          method: "POST",
          headers: { "Content-Type": "application/json", Accept: "application/json" },
          body: JSON.stringify({ password: password, probe_id: probeId }),
        });
        const data = await response.json();
        if (!response.ok) {
          throw new Error(data.error || data.message || "poll_failed");
        }
        renderProbeResults(data);
        const pending = Object.keys(data.models || {}).filter(function (label) {
          const st = String((data.models[label] || {}).status || "").toUpperCase();
          return st === "PENDING_CREATE";
        }).length;
        if (data.signal && data.signal.symbol) {
          const lastPx =
            data.signal.last_price != null ? data.signal.last_price : data.signal.entry;
          setProbeStatus(
            (data.ready ? "Done" : pending ? "Launching models…" : "Polling…") +
              " · " +
              data.signal.symbol +
              (lastPx != null ? " @ " + lastPx : "")
          );
        }
        if (data.ready) {
          probeRunning = false;
          const runBtn = document.getElementById("cursor-probe-run");
          if (runBtn) runBtn.disabled = false;
          const lastPx =
            data.signal.last_price != null ? data.signal.last_price : data.signal.entry;
          setProbeStatus(
            "Probe complete · " +
              (data.signal.symbol || "") +
              (lastPx != null ? " @ " + lastPx : "")
          );
          return;
        }
      } catch (err) {
        probeRunning = false;
        const runBtn = document.getElementById("cursor-probe-run");
        if (runBtn) runBtn.disabled = false;
        setProbeStatus("Poll failed: " + (err && err.message ? err.message : "error"));
        return;
      }
      probePollTimer = setTimeout(tick, 2000);
    };
    tick();
  }

  async function runCursorProbe() {
    if (probeRunning) {
      return;
    }
    const symbolEl = document.getElementById("cursor-probe-symbol");
    const tfEl = document.getElementById("cursor-probe-timeframe");
    if (!symbolEl || !tfEl) {
      return;
    }
    const password = await promptProbePassword();
    if (!password) {
      return;
    }

    probeRunning = true;
    const runBtn = document.getElementById("cursor-probe-run");
    if (runBtn) runBtn.disabled = true;
    if (probePollTimer) {
      clearTimeout(probePollTimer);
      probePollTimer = null;
    }
    setProbeStatus("Starting probe…");
    renderProbeResults({ models: {} });

    try {
      const response = await fetch(probeActionUrl("cursor_probe_start"), {
        method: "POST",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({
          password: password,
          symbol: symbolEl.value,
          timeframe: tfEl.value,
          book: "paper",
        }),
      });
      const data = await response.json();
      if (!response.ok) {
        throw new Error(data.error || data.message || "start_failed");
      }
      renderProbeResults(data);
      if (data.ready) {
        probeRunning = false;
        if (runBtn) runBtn.disabled = false;
        setProbeStatus("Probe complete (all models resolved immediately).");
        return;
      }
      setProbeStatus("Agents launching — waiting for independent analyses…");
      await pollProbe(data.probe_id, password, Date.now());
    } catch (err) {
      probeRunning = false;
      if (runBtn) runBtn.disabled = false;
      setProbeStatus("Start failed: " + (err && err.message ? err.message : "error"));
    }
  }

  function bindCursorProbe() {
    const runBtn = document.getElementById("cursor-probe-run");
    if (!runBtn || runBtn.dataset.bound === "1") {
      return;
    }
    runBtn.dataset.bound = "1";
    runBtn.addEventListener("click", function () {
      runCursorProbe();
    });
  }

  let cursorApiModelsLoaded = false;

  function renderCursorApiModels(payload) {
    const el = document.getElementById("cursor-api-models");
    if (!el) {
      return;
    }
    if (payload && payload.error) {
      el.className = "cursor-api-models probe-error";
      el.textContent =
        "Cursor API models unavailable: " +
        String(payload.message || payload.error || "error");
      return;
    }
    const models = (payload && payload.models) || [];
    const configuredStatus = (payload && payload.configured_status) || {};
    const configuredLabels = Object.keys(configuredStatus);
    let html = "";
    if (configuredLabels.length) {
      html += '<div class="cursor-api-models-configured"><strong>Configured</strong>: ';
      html += configuredLabels
        .map(function (label) {
          const row = configuredStatus[label] || {};
          const ok = !!row.available;
          const resolved = row.resolved_id && row.resolved_id !== row.id
            ? " → " + String(row.resolved_id)
            : "";
          return (
            '<span class="cursor-model-chip ' +
            (ok ? "ok" : "bad") +
            '" title="' +
            escapeHtml(String(row.id || "") + resolved) +
            '">' +
            escapeHtml(label) +
            (ok ? "" : " ✕") +
            "</span>"
          );
        })
        .join(" ");
      html += "</div>";
    }
    if (!models.length) {
      html += '<div class="muted">No models returned by Cursor API.</div>';
    } else {
      html +=
        '<div class="cursor-api-models-list"><strong>API models</strong> (' +
        models.length +
        "): ";
      html += models
        .slice(0, 40)
        .map(function (m) {
          const id = String((m && m.id) || "");
          const name = String((m && m.display_name) || id);
          return (
            '<code class="cursor-model-id" title="' +
            escapeHtml(name) +
            '">' +
            escapeHtml(id) +
            "</code>"
          );
        })
        .join(" ");
      if (models.length > 40) {
        html += " <span class=\"muted\">+" + (models.length - 40) + " more</span>";
      }
      html += "</div>";
    }
    el.className = "cursor-api-models";
    el.innerHTML = html;
  }

  async function loadCursorApiModelsOnce() {
    if (cursorApiModelsLoaded) {
      return;
    }
    cursorApiModelsLoaded = true;
    const el = document.getElementById("cursor-api-models");
    if (!el) {
      return;
    }
    try {
      const response = await fetch(probeActionUrl("cursor_list_models"), {
        method: "GET",
        headers: { Accept: "application/json" },
      });
      const data = await response.json().catch(function () {
        return {};
      });
      if (!response.ok) {
        renderCursorApiModels({
          error: data.error || "cursor_list_models_failed",
          message: data.message || ("HTTP " + response.status),
        });
        return;
      }
      renderCursorApiModels(data);
    } catch (err) {
      renderCursorApiModels({
        error: "cursor_list_models_failed",
        message: err && err.message ? err.message : "network_error",
      });
    }
  }

  function renderSymbols(data) {
    const board = document.getElementById("symbol-board");
    const rows = (data.symbols || []).filter(function (row) {
      return row.symbol !== "…";
    });
    const selected = currentSymbols();

    if (!rows.length) {
      board.innerHTML = '<div class="empty">No symbol breakdown yet.</div>';
      return;
    }

    board.innerHTML = rows
      .map(function (row) {
        const slug = String(row.symbol || "").toUpperCase();
        const active = selected.length > 0 && selected.indexOf(slug) >= 0;
        return (
          '<div class="symbol-card' + (active ? " selected" : "") + '" data-symbol="' + escapeHtml(slug) + '" role="button" tabindex="0">' +
          '<div class="name">' + escapeHtml(row.symbol) + "</div>" +
          '<div class="pnl ' + pnlClass(row.pnl) + '">' + fmtPct(row.pnl) + "</div>" +
          '<div class="muted">' +
          row.trades +
          " trades · WR " +
          (row.win_rate != null ? fmtNum(row.win_rate, 1) + "%" : "—") +
          "</div></div>"
        );
      })
      .join("");

    board.querySelectorAll(".symbol-card[data-symbol]").forEach(function (card) {
      card.addEventListener("click", function () {
        toggleSymbol(card.getAttribute("data-symbol") || "");
      });
    });
  }

  function renderActivity(data) {
    const rows = data.activity || [];

    if (!rows.length) {
      document.getElementById("activity-feed").innerHTML = '<div class="empty">No recent activity.</div>';
      return;
    }

    document.getElementById("activity-feed").innerHTML = rows
      .map(function (row) {
        const label = row.event_type === "open" ? "Opened" : "Closed";
        const pnl =
          row.event_type === "close"
            ? '<span class="mono ' + pnlClass(row.leveraged_pnl_percent) + '">' + fmtPct(row.leveraged_pnl_percent) + "</span>"
            : '<span class="muted">' + row.leverage + "x</span>";

        return (
          '<div class="feed-item">' +
          '<span class="feed-dot ' + escapeHtml(row.event_type) + '"></span>' +
          "<div>" +
          "<strong>" + label + " " + escapeHtml(row.symbol) + "</strong>" +
          '<div class="muted">' + escapeHtml(row.strategy) + " · " + escapeHtml(row.side) + "</div>" +
          "</div>" +
          pnl +
          "</div>"
        );
      })
      .join("");
  }

  function formatLogReason(ctx) {
    if (!ctx || typeof ctx !== "object") {
      return "";
    }
    if (typeof ctx.reason === "string" && ctx.reason.trim()) {
      return ctx.reason.trim();
    }
    if (Array.isArray(ctx.reasons) && ctx.reasons.length) {
      return ctx.reasons
        .map(function (item) {
          return String(item || "").trim();
        })
        .filter(Boolean)
        .slice(0, 4)
        .join("; ");
    }
    if (Array.isArray(ctx.reject_reasons) && ctx.reject_reasons.length) {
      return ctx.reject_reasons
        .map(function (item) {
          return String(item || "").trim();
        })
        .filter(Boolean)
        .slice(0, 4)
        .join("; ");
    }
    return inferRiskBlockReason(ctx);
  }

  function inferRiskBlockReason(ctx) {
    if (!ctx || typeof ctx !== "object") {
      return "";
    }
    if (ctx.panic_halt_active) return "panic halt active";
    if (ctx.min_profit_halt_active) return "min profit protection halt active";
    if (ctx.loss_halt_active) return "daily loss halt active";
    if (ctx.consecutive_loss_halt_active) return "consecutive loss halt active";
    if (ctx.profit_cap_reached) return "daily profit cap reached";
    if (ctx.loss_cap_reached_with_open || ctx.loss_cap_reached) return "daily loss cap reached";
    if (ctx.max_open_reached) return "max open positions reached";
    if (ctx.max_new_trades_reached) return "max new trades per day reached";
    if (ctx.symbol_loss_cooldown) return "symbol in loss cooldown";
    if (ctx.strategy_max_open_reached) return "max open for strategy reached";
    if (ctx.experiment_max_open_reached) return "max open for experiment reached";
    if (ctx.symbol_already_open || ctx.symbol_already_open_for_strategy || ctx.symbol_already_open_for_experiment) {
      return "symbol already open";
    }
    return "";
  }

  function formatRiskSnapshot(ctx) {
    if (!ctx || typeof ctx !== "object") {
      return "";
    }
    const parts = [];
    if (ctx.open_positions != null && ctx.max_open_positions != null) {
      parts.push("open " + ctx.open_positions + "/" + ctx.max_open_positions);
    }
    if (ctx.open_by_strategy != null && ctx.max_open_per_strategy != null) {
      parts.push("strat " + ctx.open_by_strategy + "/" + ctx.max_open_per_strategy);
    }
    if (ctx.live_closed_leveraged_percent_today != null) {
      const maxProfit = ctx.max_profit_percent != null ? "/" + Number(ctx.max_profit_percent).toFixed(2) + "%" : "";
      parts.push("day " + Number(ctx.live_closed_leveraged_percent_today).toFixed(2) + "%" + maxProfit);
    }
    if (ctx.day_net_leveraged_percent != null) {
      const maxLoss = ctx.max_loss_percent != null ? "/-" + Number(ctx.max_loss_percent).toFixed(2) + "%" : "";
      parts.push("net " + Number(ctx.day_net_leveraged_percent).toFixed(2) + "%" + maxLoss);
    }
    return parts.join(" · ");
  }

  function logContextLine(ctx) {
    if (!ctx || typeof ctx !== "object") {
      return "";
    }
    const parts = [];
    ["symbol", "strategy", "strategy_slug", "side", "result", "mode", "book", "confidence"].forEach(function (key) {
      if (ctx[key] == null || ctx[key] === "") {
        return;
      }
      const value = String(ctx[key]);
      if (parts.indexOf(value) < 0) {
        parts.push(value);
      }
    });
    if (Array.isArray(ctx.symbols) && ctx.symbols.length) {
      parts.push(ctx.symbols.length <= 3 ? ctx.symbols.join(", ") : ctx.symbols.length + " symbols");
    }
    if (Array.isArray(ctx.strategies) && ctx.strategies.length) {
      parts.push(ctx.strategies.length <= 3 ? ctx.strategies.join(", ") : ctx.strategies.length + " strategies");
    }
    const reason = formatLogReason(ctx);
    if (reason) {
      parts.push(reason);
    }
    const risk = formatRiskSnapshot(ctx);
    if (risk) {
      parts.push(risk);
    }
    return parts.join(" · ");
  }

  function syncLogsLabel(count) {
    const label = document.getElementById("logs-filter-label");
    const pill = document.getElementById("logs-count");
    const parts = [];
    const strategies = currentStrategies();
    const symbols = currentSymbols();
    const days = currentDays();
    const mode = currentMode();
    const results = currentResults();
    if (mode !== "all") {
      parts.push(mode);
    }
    if (strategies.length) {
      parts.push(strategies.length === 1 ? strategies[0] : strategies.length + " strategies");
    }
    if (symbols.length) {
      parts.push(symbols.length <= 2 ? symbols.join(", ") : symbols.length + " symbols");
    }
    if (results.length) {
      parts.push(results.join(", "));
    }
    if (days === null) {
      parts.push("all time");
    } else if (days === 1) {
      parts.push("today");
    } else {
      parts.push(days + "d");
    }
    if (label) {
      label.textContent = parts.length ? "Matching " + parts.join(" · ") : "Latest application logs";
    }
    if (pill) {
      pill.textContent = count + " line" + (count === 1 ? "" : "s");
    }
  }

  function logEntries(data, book) {
    const logs = data.logs || {};
    if (Array.isArray(logs)) {
      return logs.filter(function (row) {
        return String((row && row.book) || "") === book;
      });
    }
    const bundle = logs[book] || {};
    if (Array.isArray(bundle.entries)) {
      return bundle.entries;
    }
    if (Array.isArray(bundle)) {
      return bundle;
    }
    return [];
  }

  function renderLogStream(el, rows) {
    if (!el) {
      return;
    }
    if (!rows.length) {
      el.innerHTML = '<div class="empty">No log lines for this book.</div>';
      return;
    }
    el.innerHTML = rows
      .map(function (row) {
        const level = String(row.level || "INFO").toUpperCase();
        const ctx = logContextLine(row.context || {});
        const levelClass =
          level === "ERROR" ? "log-error" : level === "WARNING" ? "log-warning" : level === "DEBUG" ? "log-debug" : "log-info";
        return (
          '<div class="log-row ' +
          levelClass +
          '">' +
          '<span class="log-ts">' +
          escapeHtml(row.ts || "") +
          "</span>" +
          '<span class="log-level">' +
          escapeHtml(level) +
          "</span>" +
          '<span class="log-msg">' +
          escapeHtml(row.message || "") +
          "</span>" +
          (ctx ? '<span class="log-ctx">' + escapeHtml(ctx) + "</span>" : "") +
          "</div>"
        );
      })
      .join("");
  }

  function renderLogs(data) {
    const liveRows = logEntries(data, "live");
    const paperRows = logEntries(data, "paper");
    const liveCount = document.getElementById("live-logs-count");
    const paperCount = document.getElementById("paper-logs-count");
    if (liveCount) {
      liveCount.textContent = liveRows.length + " line" + (liveRows.length === 1 ? "" : "s");
    }
    if (paperCount) {
      paperCount.textContent = paperRows.length + " line" + (paperRows.length === 1 ? "" : "s");
    }
    syncLogsLabel(liveRows.length + paperRows.length);
    renderLogStream(document.getElementById("live-logs"), liveRows);
    renderLogStream(document.getElementById("paper-logs"), paperRows);
    const legacy = document.getElementById("app-logs") || document.getElementById("system-logs");
    if (legacy && legacy.id !== "live-logs" && legacy.id !== "paper-logs") {
      renderLogStream(legacy, liveRows.concat(paperRows));
    }
  }

  function renderRecentTrades(data) {
    const rows = data.recent_trades || [];

    if (!rows.length) {
      document.getElementById("recent-trades").innerHTML = '<div class="empty">No closed trades yet.</div>';
      return;
    }

    const html =
      '<table class="data"><thead><tr>' +
      "<th>Time</th><th>Symbol</th><th>Side</th><th>Strategy</th><th>Result</th><th>Lev</th><th>PnL</th><th>Mode</th>" +
      "</tr></thead><tbody>" +
      rows
        .map(function (row) {
          const when = row.closed_at || row.opened_at || "";
          const resultTag =
            row.result === "WIN"
              ? '<span class="tag win">WIN</span>'
              : row.result === "LOSS"
                ? '<span class="tag loss">LOSS</span>'
                : '<span class="tag">' + escapeHtml(row.result || row.status) + "</span>";

          return (
            "<tr>" +
            "<td>" + escapeHtml(when) + "</td>" +
            "<td>" + escapeHtml(row.symbol) + "</td>" +
            '<td class="' + (row.side === "LONG" ? "side-long" : "side-short") + '">' + escapeHtml(row.side) + "</td>" +
            "<td>" + escapeHtml(row.strategy) + "</td>" +
            "<td>" + resultTag + "</td>" +
            "<td>" + row.leverage + "x</td>" +
            '<td class="mono ' + pnlClass(row.leveraged_pnl_percent) + '">' +
            fmtPct(row.leveraged_pnl_percent) +
            (row.realized_pnl_usdt != null
              ? " (" + fmtMoney(row.realized_pnl_usdt) + ")"
              : "") +
            "</td>" +
            "<td>" + (row.is_live ? "LIVE" : "SIM") + "</td></tr>"
          );
        })
        .join("") +
      "</tbody></table>";

    document.getElementById("recent-trades").innerHTML = html;
  }

  function renderMeta(data) {
    const meta = data.meta || {};
    const badge = document.getElementById("mode-badge");
    const mode = String(meta.trading_mode || "paper").toLowerCase();
    badge.textContent = mode.toUpperCase();
    badge.className = "badge " + (mode === "live" ? "live" : "paper");
    document.getElementById("updated-at").textContent = "Updated " + (data.generated_at || "—");
    syncModeButtons();
    syncSettingsButton(data);
  }

  function renderCharts(data) {
    const daily = data.daily_pnl || [];
    const strategies = data.strategies || [];

    const labels = daily.map(function (row) {
      return row.day;
    });
    const cumulative = daily.map(function (row) {
      return Number(row.cumulative_pnl || 0);
    });
    const dailyBars = daily.map(function (row) {
      return Number(row.pnl || 0);
    });

    const equityCtx = document.getElementById("equity-chart");
    if (equityChart) {
      equityChart.destroy();
    }

    equityChart = new Chart(equityCtx, {
      type: "line",
      data: {
        labels: labels,
        datasets: [
          {
            label: "Cumulative PnL %",
            data: cumulative,
            borderColor: "#34d399",
            backgroundColor: "rgba(52, 211, 153, 0.12)",
            fill: true,
            tension: 0.35,
            pointRadius: 2,
            borderWidth: 2,
          },
          {
            label: "Daily PnL %",
            data: dailyBars,
            type: "bar",
            backgroundColor: dailyBars.map(function (value) {
              return value >= 0 ? "rgba(96, 165, 250, 0.55)" : "rgba(251, 113, 133, 0.55)";
            }),
            borderWidth: 0,
            yAxisID: "y",
          },
        ],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: "index", intersect: false },
        plugins: {
          legend: {
            labels: { color: "#cbd5e1", boxWidth: 12 },
          },
        },
        scales: {
          x: {
            ticks: { color: "#94a3b8", maxRotation: 0, autoSkip: true, maxTicksLimit: 8 },
            grid: { color: "rgba(148, 163, 184, 0.08)" },
          },
          y: {
            ticks: { color: "#94a3b8" },
            grid: { color: "rgba(148, 163, 184, 0.08)" },
          },
        },
      },
    });

    const strategyLabels = strategies.map(function (row) {
      return row.strategy;
    });
    const strategyValues = strategies.map(function (row) {
      return Number(row.realized_pnl || 0);
    });
    const palette = ["#60a5fa", "#34d399", "#a78bfa", "#fbbf24", "#fb7185", "#22d3ee", "#f472b6"];

    const strategyCtx = document.getElementById("strategy-chart");
    if (strategyChart) {
      strategyChart.destroy();
    }

    strategyChart = new Chart(strategyCtx, {
      type: "doughnut",
      data: {
        labels: strategyLabels,
        datasets: [
          {
            data: strategyValues.map(function (value) {
              return Math.abs(value);
            }),
            backgroundColor: strategyLabels.map(function (_label, index) {
              return palette[index % palette.length];
            }),
            borderWidth: 0,
          },
        ],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: {
            position: "bottom",
            labels: { color: "#cbd5e1", boxWidth: 10 },
          },
          tooltip: {
            callbacks: {
              label: function (context) {
                const idx = context.dataIndex;
                const raw = strategyValues[idx] || 0;
                return context.label + ": " + fmtPct(raw);
              },
            },
          },
        },
      },
    });
  }

  function renderAll(data) {
    state = data || state;
    renderMeta(data);
    renderStrategyFilter(data);
    renderSymbolFilter(data);
    syncDaysButtons();
    syncResultButtons();
    syncFilterSubtitle();
    syncPanic(data);
    renderHero(data);
    renderBalances(data);
    renderOpenPositions(data);
    renderStrategyBoard(data);
    renderCursorChecks(data);
    renderProbeControls(data);
    bindCursorProbe();
    renderSymbols(data);
    renderActivity(data);
    renderLogs(data);
    renderRecentTrades(data);
    renderCharts(data);
  }

  function apiUrl() {
    const url = new URL(window.location.href);
    url.searchParams.set("format", "json");
    url.searchParams.set("mode", currentMode());
    const strategies = currentStrategies();
    url.searchParams.delete("strategies");
    if (strategies.length) {
      url.searchParams.set("strategy", strategies[0]);
    } else {
      url.searchParams.delete("strategy");
    }
    const symbols = currentSymbols();
    if (symbols.length) {
      url.searchParams.set("symbols", symbols.join(","));
    } else {
      url.searchParams.delete("symbols");
    }
    const days = currentDays();
    if (days === null) {
      url.searchParams.set("days", "all");
    } else {
      url.searchParams.set("days", String(days));
    }
    const results = currentResults();
    if (results.length) {
      url.searchParams.set("result", results.join(","));
    } else {
      url.searchParams.delete("result");
    }
    if (token) {
      url.searchParams.set("token", token);
    }
    const logLevelEl = document.getElementById("log-level");
    const logSourceEl = document.getElementById("log-source");
    const logLabelEl = document.getElementById("log-label");
    if (logLevelEl && logLevelEl.value && logLevelEl.value !== "all") {
      url.searchParams.set("log_level", logLevelEl.value);
    } else {
      url.searchParams.delete("log_level");
    }
    if (logSourceEl && logSourceEl.value && logSourceEl.value !== "all") {
      url.searchParams.set("log_source", logSourceEl.value);
    } else {
      url.searchParams.delete("log_source");
    }
    if (logLabelEl && logLabelEl.value && logLabelEl.value !== "all") {
      url.searchParams.set("log_label", logLabelEl.value);
    } else {
      url.searchParams.delete("log_label");
    }
    return url.toString();
  }

  async function refresh() {
    const button = document.getElementById("refresh-btn");
    button.disabled = true;
    button.textContent = "Refreshing…";

    try {
      const response = await fetch(apiUrl(), { headers: { Accept: "application/json" } });
      if (!response.ok) {
        throw new Error("refresh_failed");
      }
      const payload = await response.json();
      renderAll(payload);
    } catch (_error) {
      button.textContent = "Retry";
    } finally {
      button.disabled = false;
      if (button.textContent === "Refreshing…") {
        button.textContent = "Refresh";
      }
    }
  }

  function scheduleRefresh() {
    if (refreshTimer) {
      clearInterval(refreshTimer);
    }

    const seconds = Number((state.meta && state.meta.refresh_seconds) || 30);
    refreshTimer = setInterval(refresh, Math.max(10, seconds) * 1000);
  }

  const settingsBtn = document.getElementById("settings-btn");
  if (settingsBtn) {
    settingsBtn.addEventListener("click", openSettings);
  }
  document.getElementById("refresh-btn").addEventListener("click", refresh);
  ["log-level", "log-source", "log-label"].forEach(function (id) {
    const el = document.getElementById(id);
    if (!el) {
      return;
    }
    el.addEventListener("change", refresh);
  });
  const logRefreshBtn = document.getElementById("log-refresh-btn");
  if (logRefreshBtn) {
    logRefreshBtn.addEventListener("click", refresh);
  }
  document.querySelectorAll("#data-mode-filter .mode-btn").forEach(function (btn) {
    btn.addEventListener("click", function () {
      setMode(btn.getAttribute("data-mode") || "all");
      refresh();
    });
  });
  document.querySelectorAll("#days-filter .mode-btn").forEach(function (btn) {
    btn.addEventListener("click", function () {
      const raw = btn.getAttribute("data-days") || "all";
      setDays(raw === "all" ? null : Number(raw));
      refresh();
    });
  });
  document.querySelectorAll("#result-filter .mode-btn").forEach(function (btn) {
    btn.addEventListener("click", function () {
      const raw = String(btn.getAttribute("data-result") || "all").toUpperCase();
      if (raw === "ALL") {
        setResults([]);
        refresh();
        return;
      }
      toggleResult(raw);
    });
  });

  const strategyFilterEl = document.getElementById("strategy-filter");
  if (strategyFilterEl) {
    strategyFilterEl.addEventListener("change", function () {
      const slug = strategyFilterEl.value || "all";
      if (slug === "all") {
        setStrategies([]);
      } else {
        setStrategies([slug]);
      }
      refresh();
    });
  }

  const symbolFilterEl = document.getElementById("symbol-filter");
  if (symbolFilterEl) {
    symbolFilterEl.addEventListener("click", function (event) {
      const btn = event.target.closest(".strategy-chip");
      if (!btn || !symbolFilterEl.contains(btn)) {
        return;
      }
      event.preventDefault();
      const slug = btn.getAttribute("data-symbol") || "all";
      if (slug === "all") {
        setSymbols([]);
        refresh();
        return;
      }
      toggleSymbol(slug);
    });
  }

  const panicBtn = document.getElementById("panic-btn");
  if (panicBtn) {
    panicBtn.addEventListener("click", async function () {
      if (!window.confirm("Close ALL open positions and halt new entries until Resume?")) {
        return;
      }
      try {
        await postControl("panic");
        await refresh();
      } catch (_e) {
        window.alert("Panic action failed");
      }
    });
  }

  const resumeBtn = document.getElementById("resume-btn");
  if (resumeBtn) {
    resumeBtn.addEventListener("click", async function () {
      try {
        await postControl("resume");
        await refresh();
      } catch (_e) {
        window.alert("Resume failed");
      }
    });
  }

  setMode(currentMode());
  setStrategies(currentStrategies());
  setSymbols(currentSymbols());
  setDays(currentDays());
  setResults(currentResults());
  renderAll(state);
  loadCursorApiModelsOnce();
  refresh();
  scheduleRefresh();
})();
