(function () {
  let csrfToken = "";
  let pendingChanges = {};
  let originalValues = {};
  let confirmMode = "apply";
  let dailyLimitsState = null;

  const loginScreen = document.getElementById("admin-login-screen");
  const content = document.getElementById("admin-content");
  const groupsEl = document.getElementById("admin-groups");
  const dailyLimitsEl = document.getElementById("admin-daily-limits");
  const confirmOverlay = document.getElementById("admin-confirm-overlay");
  const confirmTitle = document.getElementById("admin-confirm-title");
  const confirmMessage = document.getElementById("admin-confirm-message");
  const diffEl = document.getElementById("admin-diff");
  const toast = document.getElementById("admin-toast");
  const logoutBtn = document.getElementById("admin-logout");
  const passwordInput = document.getElementById("admin-password");
  const loginBtn = document.getElementById("admin-login-btn");
  const saveBtn = document.getElementById("admin-save-btn");
  const cancelBtn = document.getElementById("admin-cancel-btn");
  const confirmBtn = document.getElementById("admin-confirm-btn");

  if (!loginScreen || !content || !confirmOverlay || !passwordInput || !loginBtn || !saveBtn) {
    return;
  }

  function apiUrl(action) {
    return "admin.php?action=" + encodeURIComponent(action);
  }

  function setHidden(el, hidden) {
    if (!el) {
      return;
    }
    el.classList.toggle("is-hidden", hidden);
    if (hidden) {
      el.setAttribute("hidden", "hidden");
      el.style.display = "none";
    } else {
      el.removeAttribute("hidden");
      el.style.display = "";
    }
  }

  function showToast(message) {
    toast.textContent = message;
    setHidden(toast, false);
    setTimeout(function () {
      setHidden(toast, true);
    }, 4000);
  }

  function hideConfirmOverlay() {
    setHidden(confirmOverlay, true);
    delete confirmOverlay.dataset.changes;
    confirmMode = "apply";
    if (confirmMessage) {
      confirmMessage.textContent = "";
      setHidden(confirmMessage, true);
    }
    if (confirmTitle) {
      confirmTitle.innerHTML = 'Confirm Changes <span class="fa-sub">تأیید تغییرات</span>';
    }
    if (confirmBtn) {
      confirmBtn.innerHTML = 'Confirm &amp; Apply <span class="fa-sub">تأیید و اعمال</span>';
    }
  }

  function showLoginScreen() {
    setHidden(loginScreen, false);
    setHidden(content, true);
    setHidden(logoutBtn, true);
    hideConfirmOverlay();
    passwordInput.value = "";
    passwordInput.focus();
  }

  function showSettings() {
    setHidden(loginScreen, true);
    setHidden(content, false);
    setHidden(logoutBtn, false);
    hideConfirmOverlay();
  }

  function showConfirmOverlay() {
    setHidden(confirmOverlay, false);
  }

  function bilingual(en, fa) {
    if (!fa) {
      return en;
    }
    return en + " / " + fa;
  }

  function formatNumber(value, digits) {
    const n = Number(value);
    if (!Number.isFinite(n)) {
      return "0";
    }
    return n.toFixed(digits == null ? 2 : digits);
  }

  function renderDailyLimits(usage) {
    if (!dailyLimitsEl) {
      return;
    }
    dailyLimitsState = usage || {};
    const opened = dailyLimitsState.opened_today || 0;
    const dayNet = formatNumber(dailyLimitsState.day_net_leveraged_percent, 2);
    const closedPct = formatNumber(dailyLimitsState.closed_leveraged_percent_today, 2);
    const resetAt = dailyLimitsState.reset_at || "—";
    const halt = dailyLimitsState.loss_halt_active ? "yes / بله" : "no / خیر";
    const perSymbol = dailyLimitsState.daily_limits_per_symbol ? "on / روشن" : "off / خاموش";

    let symbolRows = "";
    const bySymbol = dailyLimitsState.by_symbol || {};
    const symbols = Object.keys(bySymbol);
    if (symbols.length > 0) {
      symbolRows =
        '<div class="admin-daily-symbol-list">' +
        symbols
          .map(function (sym) {
            const row = bySymbol[sym] || {};
            return (
              '<div class="admin-daily-symbol-row"><strong>' +
              sym +
              "</strong> trades=" +
              (row.opened_today || 0) +
              " net=" +
              formatNumber(row.day_net_leveraged_percent, 2) +
              "% halt=" +
              (row.loss_halt_active ? "yes" : "no") +
              "</div>"
            );
          })
          .join("") +
        "</div>";
    }

    const dayEquity = formatNumber(dailyLimitsState.day_equity_percent, 2);
    const managedEq = formatNumber(dailyLimitsState.managed_equity, 2);
    const equityTarget = formatNumber(dailyLimitsState.target_daily_equity_percent, 1);
    const equityHit = dailyLimitsState.daily_equity_target_reached
      ? "yes / بله"
      : dailyLimitsState.daily_equity_loss_reached
        ? "loss / ضرر"
        : "no / خیر";

    dailyLimitsEl.innerHTML =
      '<div class="panel-head"><h2>Daily Limits <span class="fa-sub">محدودیت‌های روزانه</span></h2></div>' +
      '<div class="admin-daily-limits-body">' +
      '<p class="muted">Opened today / باز شده امروز: <strong>' +
      opened +
      "</strong> · Closed PnL % / سود بسته ٪: <strong>" +
      closedPct +
      "</strong> · Day net % / خالص روز ٪: <strong>" +
      dayNet +
      "</strong></p>" +
      '<p class="muted">Managed equity / اکوئیتی مدیریت‌شده: <strong>' +
      managedEq +
      "</strong> · Day equity % / اکوئیتی روز ٪: <strong>" +
      dayEquity +
      "</strong> · Target / هدف: <strong>" +
      equityTarget +
      "%</strong> · Hit / رسیده: <strong>" +
      equityHit +
      "</strong></p>" +
      '<p class="muted">Loss halt / توقف ضرر: <strong>' +
      halt +
      "</strong> · Per symbol / به ازای نماد: <strong>" +
      perSymbol +
      "</strong> · Reset at / زمان ریست: <strong>" +
      resetAt +
      "</strong></p>" +
      symbolRows +
      '<div class="admin-section-actions">' +
      '<button id="admin-reset-daily-limits" type="button" class="ghost-btn">Reset daily limits <span class="fa-sub">ریست محدودیت‌های روزانه</span></button>' +
      "</div></div>";

    const resetBtn = document.getElementById("admin-reset-daily-limits");
    if (resetBtn) {
      resetBtn.addEventListener("click", function () {
        confirmMode = "reset_daily_limits";
        if (confirmTitle) {
          confirmTitle.innerHTML =
            'Reset Daily Limits <span class="fa-sub">ریست محدودیت‌های روزانه</span>';
        }
        if (confirmMessage) {
          confirmMessage.textContent =
            "Confirm to reset today's usage to zero (trades and PnL counted for limits). Halts will clear. / با تأیید، مصرف امروز برای محدودیت‌ها به صفر برمی‌گردد و توقف‌ها پاک می‌شوند.";
          setHidden(confirmMessage, false);
        }
        if (diffEl) {
          diffEl.innerHTML = "";
        }
        if (confirmBtn) {
          confirmBtn.innerHTML = 'Confirm Reset <span class="fa-sub">تأیید ریست</span>';
        }
        showConfirmOverlay();
      });
    }
  }

  async function request(action, options) {
    const opts = options || {};
    const headers = Object.assign({ "Content-Type": "application/json" }, opts.headers || {});
    if (csrfToken && opts.method && opts.method !== "GET") {
      headers["X-CSRF-Token"] = csrfToken;
    }
    const response = await fetch(apiUrl(action), Object.assign({}, opts, { headers }));
    const data = await response.json().catch(function () {
      return {};
    });
    if (!response.ok) {
      throw new Error(data.error || "request_failed");
    }
    return data;
  }

  function normalizeValue(value) {
    return String(value == null ? "" : value);
  }

  function fieldIsDirty(input) {
    if (!input || !input.dataset.key) {
      return false;
    }
    const original =
      input.dataset.original != null
        ? input.dataset.original
        : originalValues[input.dataset.key] != null
          ? originalValues[input.dataset.key]
          : "";
    return normalizeValue(input.value) !== normalizeValue(original);
  }

  function sectionHasChanges(section) {
    return Array.prototype.some.call(section.querySelectorAll("[data-key]"), fieldIsDirty);
  }

  function syncSectionSave(section) {
    if (!section) {
      return;
    }
    const dirty = sectionHasChanges(section);
    const btn = section.querySelector(".admin-section-save");
    const hint = section.querySelector(".admin-dirty-hint");
    section.classList.toggle("has-changes", dirty);
    if (btn) {
      setHidden(btn, !dirty);
    }
    if (hint) {
      setHidden(hint, !dirty);
    }
  }

  function syncAllSectionSaves() {
    document.querySelectorAll("#admin-groups .admin-panel").forEach(syncSectionSave);
  }

  function collectSectionChanges(section) {
    const changes = {};
    section.querySelectorAll("[data-key]").forEach(function (el) {
      if (fieldIsDirty(el)) {
        changes[el.dataset.key] = el.value;
      }
    });
    return changes;
  }

  function collectDirtyChanges() {
    const changes = {};
    document.querySelectorAll("#admin-content [data-key]").forEach(function (el) {
      if (fieldIsDirty(el)) {
        changes[el.dataset.key] = el.value;
      }
    });
    Object.keys(pendingChanges).forEach(function (key) {
      if (!(key in changes) && originalValues[key] != null) {
        if (normalizeValue(pendingChanges[key]) !== normalizeValue(originalValues[key])) {
          changes[key] = pendingChanges[key];
        }
      }
    });
    return changes;
  }

  async function previewAndConfirm(changes) {
    const preview = await request("preview", {
      method: "POST",
      body: JSON.stringify(changes),
    });
    const diff = preview.diff || {};
    if (Object.keys(diff).length === 0) {
      showToast(bilingual("No changes to save.", "تغییری برای ذخیره نیست."));
      syncAllSectionSaves();
      return;
    }
    confirmMode = "apply";
    if (confirmTitle) {
      confirmTitle.innerHTML = 'Confirm Changes <span class="fa-sub">تأیید تغییرات</span>';
    }
    if (confirmMessage) {
      confirmMessage.textContent = "";
      setHidden(confirmMessage, true);
    }
    if (confirmBtn) {
      confirmBtn.innerHTML = 'Confirm &amp; Apply <span class="fa-sub">تأیید و اعمال</span>';
    }
    renderDiff(diff);
    confirmOverlay.dataset.changes = JSON.stringify(changes);
    showConfirmOverlay();
  }

  function renderField(field, section) {
    const wrap = document.createElement("label");
    wrap.className = "admin-field";
    const title = document.createElement("span");
    title.className = "admin-field-title";
    title.textContent = field.label || field.key;
    wrap.appendChild(title);
    if (field.label_fa) {
      const fa = document.createElement("span");
      fa.className = "admin-field-fa";
      fa.textContent = field.label_fa;
      wrap.appendChild(fa);
    }

    let input;
    if (field.type === "bool") {
      input = document.createElement("select");
      [
        { value: "true", en: "true", fa: "فعال" },
        { value: "false", en: "false", fa: "غیرفعال" },
      ].forEach(function (opt) {
        const option = document.createElement("option");
        option.value = opt.value;
        option.textContent = bilingual(opt.en, opt.fa);
        if (String(field.value).toLowerCase() === opt.value) {
          option.selected = true;
        }
        input.appendChild(option);
      });
    } else if (field.type === "select" && Array.isArray(field.options)) {
      input = document.createElement("select");
      field.options.forEach(function (opt, index) {
        const option = document.createElement("option");
        option.value = opt;
        const faLabel =
          Array.isArray(field.option_labels_fa) && field.option_labels_fa[index]
            ? field.option_labels_fa[index]
            : "";
        option.textContent = bilingual(String(opt), faLabel);
        if (String(field.value).toLowerCase() === String(opt).toLowerCase()) {
          option.selected = true;
        }
        input.appendChild(option);
      });
    } else if (field.type === "longtext") {
      input = document.createElement("textarea");
      input.rows = 8;
      input.value = field.value || "";
    } else {
      input = document.createElement("input");
      input.type = field.type === "int" || field.type === "float" ? "number" : "text";
      input.value = field.value || "";
      if (field.type === "float") {
        input.step = "0.01";
      }
    }

    const original = normalizeValue(field.value);
    input.dataset.key = field.key;
    input.dataset.original = original;
    originalValues[field.key] = original;

    function markDirty() {
      pendingChanges[field.key] = input.value;
      wrap.classList.toggle("is-dirty", fieldIsDirty(input));
      syncSectionSave(section);
    }

    input.addEventListener("change", markDirty);
    input.addEventListener("input", markDirty);
    wrap.appendChild(input);
    return wrap;
  }

  function renderSchema(data) {
    csrfToken = data.csrf_token || csrfToken;
    groupsEl.innerHTML = "";
    pendingChanges = {};
    originalValues = {};
    renderDailyLimits(data.daily_limits || {});

    (data.groups || []).forEach(function (group) {
      const section = document.createElement("section");
      section.className = "panel admin-panel";
      section.dataset.group = group.group || "";
      const head = document.createElement("div");
      head.className = "panel-head";
      const h2 = document.createElement("h2");
      h2.innerHTML =
        (group.group || "") +
        (group.group_fa ? ' <span class="fa-sub">' + group.group_fa + "</span>" : "");
      head.appendChild(h2);
      const dirtyHint = document.createElement("span");
      dirtyHint.className = "muted admin-dirty-hint is-hidden";
      dirtyHint.textContent = bilingual("Unsaved changes", "تغییرات ذخیره‌نشده");
      head.appendChild(dirtyHint);
      section.appendChild(head);

      const grid = document.createElement("div");
      grid.className = "admin-grid";
      (group.fields || []).forEach(function (field) {
        grid.appendChild(renderField(field, section));
      });
      section.appendChild(grid);

      const actions = document.createElement("div");
      actions.className = "admin-section-actions";
      const saveSectionBtn = document.createElement("button");
      saveSectionBtn.type = "button";
      saveSectionBtn.className = "primary-btn admin-section-save is-hidden";
      saveSectionBtn.innerHTML = 'Save Changes <span class="fa-sub">ذخیره تغییرات</span>';
      saveSectionBtn.addEventListener("click", async function () {
        try {
          const changes = collectSectionChanges(section);
          if (Object.keys(changes).length === 0) {
            showToast(bilingual("No changes in this section.", "در این بخش تغییری نیست."));
            syncSectionSave(section);
            return;
          }
          await previewAndConfirm(changes);
        } catch (error) {
          showToast(bilingual("Preview failed:", "پیش‌نمایش ناموفق:") + " " + error.message);
        }
      });
      actions.appendChild(saveSectionBtn);
      section.appendChild(actions);
      groupsEl.appendChild(section);
      syncSectionSave(section);
    });
  }

  function collectChanges() {
    return collectDirtyChanges();
  }

  function renderDiff(diff) {
    diffEl.innerHTML = "";
    const keys = Object.keys(diff || {});
    if (keys.length === 0) {
      diffEl.textContent = bilingual("No changes detected.", "تغییری شناسایی نشد.");
      return;
    }
    keys.forEach(function (key) {
      const row = document.createElement("div");
      row.className = "admin-diff-row";
      row.innerHTML =
        "<strong>" +
        key +
        "</strong><br><span class='muted'>Old / قبلی:</span> " +
        (diff[key].old ?? "(empty)") +
        "<br><span class='muted'>New / جدید:</span> " +
        diff[key].new;
      diffEl.appendChild(row);
    });
  }

  function escapeHtml(text) {
    return String(text)
      .replaceAll("&", "&amp;")
      .replaceAll("<", "&lt;")
      .replaceAll(">", "&gt;")
      .replaceAll('"', "&quot;");
  }

  function renderAnalysis(analysis) {
    const pathsEl = document.getElementById("analysis-paths");
    const strategiesEl = document.getElementById("analysis-strategies");
    const configEl = document.getElementById("analysis-config");
    const logsEl = document.getElementById("analysis-logs");
    if (!pathsEl || !strategiesEl || !configEl || !logsEl) {
      return;
    }

    if (!analysis) {
      pathsEl.textContent = "Analysis snapshot unavailable.";
      strategiesEl.innerHTML = "";
      configEl.innerHTML = "";
      logsEl.innerHTML = "";
      return;
    }

    const paths = analysis.paths || {};
    const pathRows = Object.keys(paths)
      .map(function (key) {
        return "<div><strong>" + escapeHtml(key) + ":</strong> " + escapeHtml(paths[key]) + "</div>";
      })
      .join("");
    pathsEl.innerHTML =
      "<div class='analysis-paths-title'>Where files live</div>" +
      pathRows +
      (analysis.generated_at
        ? "<div class='analysis-generated'>Snapshot: " + escapeHtml(analysis.generated_at) + "</div>"
        : "");

    const enabled = ((analysis.strategies && analysis.strategies.enabled_slugs) || []).join(", ") || "(none)";
    const catalog = (analysis.strategies && analysis.strategies.catalog) || [];
    const chips = catalog
      .map(function (item) {
        const on = !!item.enabled;
        return (
          '<span class="analysis-chip' +
          (on ? " on" : "") +
          '">' +
          escapeHtml(item.slug) +
          (on ? " ON" : " off") +
          " · " +
          escapeHtml(item.direction_mode || "") +
          "/" +
          escapeHtml(item.signal_mode || "") +
          "</span>"
        );
      })
      .join("");
    strategiesEl.innerHTML =
      "<div class='analysis-block-title'>Active strategies</div>" +
      "<div class='analysis-enabled'>Enabled: " +
      escapeHtml(enabled) +
      "</div>" +
      '<div class="analysis-chip-row">' +
      chips +
      "</div>";

    const trading = (analysis.config && analysis.config.trading) || {};
    const summary = [
      ["mode", trading.mode],
      ["leverage", trading.default_leverage],
      ["risk_reward", trading.risk_reward],
      ["atr_sl", trading.atr_sl_multiplier],
      ["min_fee_coverage", trading.min_fee_reward_coverage],
      ["profit_lock", trading.profit_lock_enabled],
      ["lock_activate", trading.profit_lock_activate_percent],
      ["lock_ratio", trading.profit_lock_ratio],
      ["lock_min_net", trading.profit_lock_min_net_percent],
      ["poll_enabled", trading.open_position_poll_enabled],
      ["paper_poll_candles", trading.paper_poll_use_candles],
    ];
    configEl.innerHTML =
      "<div class='analysis-block-title'>Config summary</div>" +
      '<div class="analysis-kv">' +
      summary
        .map(function (row) {
          return (
            "<div><span>" +
            escapeHtml(row[0]) +
            "</span><strong>" +
            escapeHtml(row[1] === undefined || row[1] === null ? "—" : String(row[1])) +
            "</strong></div>"
          );
        })
        .join("") +
      "</div>";

    renderAnalysisLogs(logsEl, analysis.log_tail || []);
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
    if (typeof ctx.exception_message === "string" && ctx.exception_message.trim()) {
      return ctx.exception_message.trim();
    }
    return inferRiskBlockReason(ctx);
  }

  function inferRiskBlockReason(ctx) {
    if (!ctx || typeof ctx !== "object") {
      return "";
    }
    if (ctx.panic_halt_active) return "panic halt active";
    if (ctx.daily_equity_target_reached) return "daily equity profit target reached";
    if (ctx.daily_equity_loss_reached) return "daily equity loss limit reached";
    if (ctx.min_profit_halt_active) return "min profit protection halt active";
    if (ctx.loss_halt_active) return "daily loss halt active";
    if (ctx.consecutive_loss_halt_active) return "consecutive loss halt active";
    if (ctx.profit_cap_reached) {
      return "daily profit cap reached";
    }
    if (ctx.loss_cap_reached_with_open || ctx.loss_cap_reached) {
      return "daily loss cap reached";
    }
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
    function add(label, value, suffix) {
      if (value == null || value === "") {
        return;
      }
      parts.push(label + "=" + value + (suffix || ""));
    }
    if (ctx.open_positions != null && ctx.max_open_positions != null) {
      add("open", ctx.open_positions + "/" + ctx.max_open_positions);
    } else {
      add("open", ctx.open_positions);
      add("max_open", ctx.max_open_positions);
    }
    if (ctx.open_by_strategy != null && ctx.max_open_per_strategy != null) {
      add("strat_open", ctx.open_by_strategy + "/" + ctx.max_open_per_strategy);
    }
    if (ctx.opened_today != null && ctx.max_new_trades_per_day != null && Number(ctx.max_new_trades_per_day) > 0) {
      add("today", ctx.opened_today + "/" + ctx.max_new_trades_per_day);
    }
    if (ctx.live_closed_leveraged_percent_today != null) {
      const maxProfit = ctx.max_profit_percent != null ? " / " + Number(ctx.max_profit_percent).toFixed(2) + "%" : "";
      add("day_pnl", Number(ctx.live_closed_leveraged_percent_today).toFixed(2) + "%" + maxProfit);
    }
    if (ctx.day_net_leveraged_percent != null) {
      const maxLoss = ctx.max_loss_percent != null ? " / -" + Number(ctx.max_loss_percent).toFixed(2) + "%" : "";
      add("day_net", Number(ctx.day_net_leveraged_percent).toFixed(2) + "%" + maxLoss);
    }
    if (Array.isArray(ctx.open_unrealized_percents) && ctx.open_unrealized_percents.length) {
      parts.push(
        "unrealized=" +
          ctx.open_unrealized_percents
            .slice(0, 4)
            .map(function (value) {
              return Number(value).toFixed(2) + "%";
            })
            .join(",")
      );
    } else if (ctx.open_unrealized_percents && typeof ctx.open_unrealized_percents === "object") {
      const unrealized = Object.keys(ctx.open_unrealized_percents)
        .map(function (key) {
          return key + ":" + Number(ctx.open_unrealized_percents[key]).toFixed(2) + "%";
        })
        .slice(0, 4);
      if (unrealized.length) {
        parts.push("unrealized=" + unrealized.join(","));
      }
    }
    [
      "profit_cap_reached",
      "loss_cap_reached",
      "loss_cap_reached_with_open",
      "loss_halt_active",
      "min_profit_halt_active",
      "panic_halt_active",
      "consecutive_loss_halt_active",
      "symbol_loss_cooldown",
      "max_open_reached",
      "max_new_trades_reached",
      "strategy_max_open_reached",
      "symbol_already_open",
    ].forEach(function (flag) {
      if (ctx[flag] === true) {
        parts.push(flag);
      }
    });
    return parts.join(" · ");
  }

  function formatLogContext(ctx) {
    if (!ctx || typeof ctx !== "object") {
      return "";
    }
    const parts = [];
    ["symbol", "strategy", "strategy_slug", "side", "result", "mode", "confidence", "status"].forEach(function (key) {
      if (ctx[key] == null || ctx[key] === "") {
        return;
      }
      const value = String(ctx[key]);
      if (parts.indexOf(value) < 0) {
        parts.push(key + "=" + value);
      }
    });
    if (Array.isArray(ctx.symbols) && ctx.symbols.length) {
      parts.push("symbols=" + (ctx.symbols.length <= 3 ? ctx.symbols.join(",") : ctx.symbols.length + " items"));
    }
    if (Array.isArray(ctx.strategies) && ctx.strategies.length) {
      parts.push("strategies=" + (ctx.strategies.length <= 3 ? ctx.strategies.join(",") : ctx.strategies.length + " items"));
    }
    const risk = formatRiskSnapshot(ctx);
    if (risk) {
      parts.push(risk);
    }
    return parts.join(" · ");
  }

  function parseLogLine(line) {
    const raw = String(line || "").trim();
    if (!raw) {
      return null;
    }
    try {
      const parsed = JSON.parse(raw);
      if (parsed && typeof parsed === "object") {
        return {
          ts: String(parsed.ts || ""),
          level: String(parsed.level || "INFO").toUpperCase(),
          message: String(parsed.message || ""),
          context: parsed.context && typeof parsed.context === "object" ? parsed.context : {},
          raw: raw,
        };
      }
    } catch (_e) {}
    return {
      ts: "",
      level: "INFO",
      message: raw,
      context: {},
      raw: raw,
    };
  }

  function renderAnalysisLogs(logsEl, tail) {
    if (!logsEl) {
      return;
    }
    if (!tail.length) {
      logsEl.innerHTML =
        '<div class="analysis-block-title">Recent logs</div>' +
        '<div class="analysis-logs-empty">No log lines for today yet.</div>';
      return;
    }

    const rows = tail
      .map(parseLogLine)
      .filter(Boolean)
      .reverse();

    logsEl.innerHTML =
      '<div class="analysis-block-title">Recent logs</div>' +
      '<div class="analysis-logs-wrap"><table class="analysis-logs-table"><thead><tr>' +
      "<th>Time</th><th>Level</th><th>Message</th><th>Reason</th><th>Context</th>" +
      "</tr></thead><tbody>" +
      rows
        .map(function (row) {
          const level = row.level || "INFO";
          const levelClass =
            level === "ERROR"
              ? "log-error"
              : level === "WARNING"
                ? "log-warning"
                : level === "DEBUG"
                  ? "log-debug"
                  : "log-info";
          const reason = formatLogReason(row.context);
          const ctx = formatLogContext(row.context);
          return (
            '<tr class="' +
            levelClass +
            '">' +
            '<td class="log-ts">' +
            escapeHtml(row.ts || "—") +
            "</td>" +
            '<td><span class="log-level-badge">' +
            escapeHtml(level) +
            "</span></td>" +
            '<td class="log-msg">' +
            escapeHtml(row.message || "") +
            "</td>" +
            '<td class="log-reason">' +
            escapeHtml(reason || "—") +
            "</td>" +
            '<td class="log-ctx">' +
            escapeHtml(ctx || "—") +
            "</td></tr>"
          );
        })
        .join("") +
      "</tbody></table></div>";
  }

  async function loadAnalysis() {
    const data = await request("analysis");
    renderAnalysis(data);
  }

  async function refreshAnalysis() {
    const button = document.getElementById("analysis-refresh-btn");
    if (button) {
      button.disabled = true;
      button.innerHTML = 'Refreshing… <span class="fa-sub">در حال بروزرسانی…</span>';
    }
    try {
      await loadAnalysis();
      showToast(bilingual("Analysis snapshot refreshed.", "اسنپ‌شات تحلیل بروزرسانی شد."));
    } catch (error) {
      showToast(bilingual("Analysis refresh failed:", "بروزرسانی تحلیل ناموفق:") + " " + error.message);
    } finally {
      if (button) {
        button.disabled = false;
        button.innerHTML = 'Refresh Snapshot <span class="fa-sub">بروزرسانی اسنپ‌شات</span>';
      }
    }
  }

  async function downloadAnalysisFile(file) {
    const names = {
      strategies: "strategies.json",
      config: "config.json",
      logs: "workflow-tail.jsonl",
    };
    const response = await fetch(apiUrl("download") + "&file=" + encodeURIComponent(file), {
      credentials: "same-origin",
    });
    const disposition = response.headers.get("Content-Disposition") || "";
    if (!response.ok || disposition.indexOf("attachment") === -1) {
      const err = await response.json().catch(function () {
        return { error: "download_failed" };
      });
      throw new Error(err.error || "download_failed");
    }
    const blob = await response.blob();
    const url = URL.createObjectURL(blob);
    const anchor = document.createElement("a");
    anchor.href = url;
    anchor.download = names[file] || file;
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    setTimeout(function () {
      URL.revokeObjectURL(url);
    }, 1000);
  }

  async function loadSchema() {
    const data = await request("schema");
    renderSchema(data);
  }

  async function init() {
    showLoginScreen();

    try {
      const status = await request("status");
      if (!status.authenticated) {
        return;
      }
      csrfToken = status.csrf_token || "";
      showSettings();
      await loadSchema();
      await loadAnalysis();
    } catch (error) {
      showLoginScreen();
    }
  }

  async function handleLogin() {
    const password = passwordInput.value;
    const errorEl = document.getElementById("admin-login-error");
    setHidden(errorEl, true);
    try {
      const data = await request("login", {
        method: "POST",
        body: JSON.stringify({ password: password }),
      });
      csrfToken = data.csrf_token || "";
      showSettings();
      await loadSchema();
      await loadAnalysis();
    } catch (error) {
      errorEl.textContent = bilingual("Invalid password.", "رمز عبور نامعتبر است.");
      setHidden(errorEl, false);
    }
  }

  loginBtn.addEventListener("click", handleLogin);
  passwordInput.addEventListener("keydown", function (event) {
    if (event.key === "Enter") {
      event.preventDefault();
      handleLogin();
    }
  });

  saveBtn.addEventListener("click", async function () {
    try {
      const changes = collectDirtyChanges();
      if (Object.keys(changes).length === 0) {
        showToast(bilingual("No changes to save.", "تغییری برای ذخیره نیست."));
        syncAllSectionSaves();
        return;
      }
      await previewAndConfirm(changes);
    } catch (error) {
      showToast(bilingual("Preview failed:", "پیش‌نمایش ناموفق:") + " " + error.message);
    }
  });

  cancelBtn.addEventListener("click", hideConfirmOverlay);

  confirmBtn.addEventListener("click", async function () {
    try {
      if (confirmMode === "reset_daily_limits") {
        const result = await request("reset_daily_limits", {
          method: "POST",
          body: "{}",
        });
        hideConfirmOverlay();
        renderDailyLimits(result.daily_limits || {});
        showToast(
          result.message ||
            bilingual("Daily limits reset to zero for today.", "محدودیت‌های روزانه برای امروز صفر شد.")
        );
        return;
      }
      const changes = JSON.parse(confirmOverlay.dataset.changes || "{}");
      const result = await request("apply", {
        method: "POST",
        body: JSON.stringify(changes),
      });
      hideConfirmOverlay();
      pendingChanges = {};
      showToast(result.message || bilingual("Settings applied.", "تنظیمات اعمال شد."));
      await loadSchema();
    } catch (error) {
      showToast(bilingual("Apply failed:", "اعمال ناموفق:") + " " + error.message);
    }
  });

  logoutBtn.addEventListener("click", async function () {
    try {
      await request("logout", { method: "POST", body: "{}" });
    } catch (error) {
    }
    csrfToken = "";
    groupsEl.innerHTML = "";
    if (dailyLimitsEl) {
      dailyLimitsEl.innerHTML = "";
    }
    showLoginScreen();
  });

  const analysisRefreshBtn = document.getElementById("analysis-refresh-btn");
  if (analysisRefreshBtn) {
    analysisRefreshBtn.addEventListener("click", refreshAnalysis);
  }
  const dlMap = {
    "analysis-dl-strategies": "strategies",
    "analysis-dl-config": "config",
    "analysis-dl-logs": "logs",
  };
  Object.keys(dlMap).forEach(function (id) {
    const el = document.getElementById(id);
    if (!el) {
      return;
    }
    el.addEventListener("click", async function () {
      try {
        await downloadAnalysisFile(dlMap[id]);
        showToast(bilingual("Download started:", "دانلود شروع شد:") + " " + dlMap[id]);
      } catch (error) {
        showToast(bilingual("Download failed:", "دانلود ناموفق:") + " " + error.message);
      }
    });
  });

  init();
})();
