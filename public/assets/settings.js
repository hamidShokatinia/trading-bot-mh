(function () {
  const SETTINGS_TOKEN_KEY = "dashboard_settings_token";
  const token = window.__DASHBOARD_TOKEN__ || localStorage.getItem("dashboard_token") || "";
  const MOBILE_MQ = "(max-width: 960px)";

  if (token) {
    localStorage.setItem("dashboard_token", token);
  }

  const GROUP_ICONS = {
    dashboard: "◈",
    market: "◉",
    live: "⚡",
    paper: "◇",
    live_risk: "◎",
    paper_risk: "○",
    live_strategies: "▣",
    paper_strategies: "▤",
    live_caps: "◆",
    paper_caps: "◇",
    live_polling: "↻",
    paper_polling: "↺",
    shared: "⇄",
    ai: "✦",
    ai_strategy: "🤖",
    fees: "₿",
    indicators: "⌁",
  };

  const NAV_SECTIONS = [
    {
      id: "live",
      title_en: "Live",
      title_fa: "لایو",
      icon: "⚡",
      groups: ["live", "live_risk", "live_strategies", "live_caps", "live_polling"],
    },
    {
      id: "paper",
      title_en: "Paper",
      title_fa: "پیپر",
      icon: "◇",
      groups: ["paper", "paper_risk", "paper_strategies", "paper_caps", "paper_polling"],
    },
    {
      id: "shared",
      title_en: "Shared",
      title_fa: "مشترک",
      icon: "⇄",
      groups: ["dashboard", "market", "shared", "ai", "ai_strategy", "fees", "indicators"],
    },
  ];

  let state = {
    groups: {},
    fields: [],
    values: {},
    original: {},
    fieldMap: {},
    activeGroup: "",
    activeSection: "live",
    expanded: { live: true, paper: false, shared: false },
    envPath: ".env",
  };

  function escapeHtml(text) {
    return String(text)
      .replaceAll("&", "&amp;")
      .replaceAll("<", "&lt;")
      .replaceAll(">", "&gt;")
      .replaceAll('"', "&quot;");
  }

  function isMobileNav() {
    return window.matchMedia(MOBILE_MQ).matches;
  }

  function apiUrl(action) {
    const url = new URL(window.location.href);
    const apiPath = url.pathname.replace(/(?:settings|admin)\.php$/i, "dashboard_settings.php");
    const api = new URL(apiPath, url.origin);
    api.searchParams.set("action", action);
    if (token) {
      api.searchParams.set("token", token);
    }
    return api.toString();
  }

  function apiHeaders() {
    const headers = { Accept: "application/json", "Content-Type": "application/json" };
    const settingsToken = sessionStorage.getItem(SETTINGS_TOKEN_KEY) || "";
    if (settingsToken) {
      headers["X-Settings-Token"] = settingsToken;
    }
    return headers;
  }

  function dashboardUrl() {
    const url = new URL(window.location.href);
    const dash = url.pathname.replace(/(?:settings|admin)\.php$/i, "dashboard.php");
    const target = new URL(dash, url.origin);
    if (token) {
      target.searchParams.set("token", token);
    }
    return target.toString();
  }

  function showToast(message, isError) {
    const toast = document.getElementById("settings-toast");
    toast.textContent = message;
    toast.className = "settings-toast" + (isError ? " error" : "");
    toast.hidden = false;
    clearTimeout(showToast._timer);
    showToast._timer = setTimeout(function () {
      toast.hidden = true;
    }, 3200);
  }

  function openModal(html) {
    const root = document.getElementById("settings-modal-root");
    root.innerHTML = html;
    return root.firstElementChild;
  }

  function closeModal() {
    document.getElementById("settings-modal-root").innerHTML = "";
  }

  function collectValues() {
    const out = {};
    document.querySelectorAll("[data-setting-key]").forEach(function (el) {
      const key = el.getAttribute("data-setting-key");
      if (el.type === "checkbox") {
        out[key] = el.checked ? "true" : "false";
      } else {
        out[key] = el.value;
      }
    });
    return out;
  }

  function getChanges() {
    const current = collectValues();
    const changes = {};
    Object.keys(current).forEach(function (key) {
      if (String(current[key]) !== String(state.original[key] ?? "")) {
        changes[key] = { from: state.original[key] ?? "", to: current[key] };
      }
    });
    TRANSPORT_EXCLUSIVE_PAIRS.forEach(function (pair) {
      pair.forEach(function (key) {
        if (key in current) {
          return;
        }
        if (!(key in state.values)) {
          return;
        }
        if (String(state.values[key]) !== String(state.original[key] ?? "")) {
          changes[key] = { from: state.original[key] ?? "", to: state.values[key] };
        }
      });
    });
    return changes;
  }

  function updateChangeUi() {
    const changes = getChanges();
    const count = Object.keys(changes).length;
    const pill = document.getElementById("settings-change-count");
    const saveTop = document.getElementById("settings-save-top");
    const dock = document.getElementById("settings-dock");

    pill.hidden = count === 0;
    pill.textContent = count + (count === 1 ? " change" : " changes");
    saveTop.disabled = count === 0;

    if (dock) {
      dock.hidden = count === 0;
      const dockCount = dock.querySelector("[data-dock-count]");
      if (dockCount) {
        dockCount.textContent = String(count);
      }
    }

    document.querySelectorAll(".settings-card").forEach(function (card) {
      const key = card.getAttribute("data-field");
      card.classList.toggle("changed", key in changes);
    });
  }

  function renderFieldControl(field, value) {
    const type = field.type || "string";
    const key = field.key;
    const current = value == null ? "" : String(value);

    if (type === "bool") {
      const checked = current === "true" || current === "1";
      return (
        '<label class="settings-toggle">' +
        '<input type="checkbox" data-setting-key="' + escapeHtml(key) + '" data-type="bool"' + (checked ? " checked" : "") + ">" +
        '<span class="settings-toggle-track"><span class="settings-toggle-thumb"></span></span>' +
        '<span class="settings-toggle-label">' + (checked ? "true" : "false") + "</span>" +
        "</label>"
      );
    }

    if (type === "enum" && Array.isArray(field.options)) {
      return (
        '<select data-setting-key="' + escapeHtml(key) + '" data-type="enum">' +
        field.options
          .map(function (opt) {
            const selected = String(opt).toLowerCase() === current.toLowerCase() ? " selected" : "";
            return '<option value="' + escapeHtml(String(opt)) + '"' + selected + ">" + escapeHtml(String(opt)) + "</option>";
          })
          .join("") +
        "</select>"
      );
    }

    if (type === "time") {
      const timeValue = /^(\d{1,2}):(\d{2})$/.test(current)
        ? current.split(":").map(function (part, index) {
            return index === 0 ? String(part).padStart(2, "0") : part;
          }).join(":")
        : current;
      return (
        '<input type="time" data-setting-key="' + escapeHtml(key) + '" data-type="time" value="' + escapeHtml(timeValue) + '">'
      );
    }

    if (type === "text") {
      return (
        '<textarea data-setting-key="' +
        escapeHtml(key) +
        '" data-type="text" rows="12" spellcheck="false">' +
        escapeHtml(current) +
        "</textarea>"
      );
    }

    const inputType = type === "password" ? "password" : "text";
    return (
      '<input type="' + inputType + '" data-setting-key="' + escapeHtml(key) + '" data-type="' + escapeHtml(type === "password" ? "string" : type) + '" value="' + escapeHtml(current) + '" autocomplete="off">'
    );
  }

  function fieldsForGroup(groupKey) {
    return state.fields.filter(function (field) {
      return field.group === groupKey;
    });
  }

  function availableSections() {
    return NAV_SECTIONS.map(function (section) {
      const groups = section.groups.filter(function (groupKey) {
        return !!state.groups[groupKey] && fieldsForGroup(groupKey).length > 0;
      });
      return Object.assign({}, section, { groups: groups });
    }).filter(function (section) {
      return section.groups.length > 0;
    });
  }

  function sectionForGroup(groupKey) {
    return availableSections().find(function (section) {
      return section.groups.indexOf(groupKey) !== -1;
    }) || null;
  }

  function firstGroupInSection(sectionId) {
    const section = availableSections().find(function (item) {
      return item.id === sectionId;
    });
    return section && section.groups.length ? section.groups[0] : "";
  }

  function selectGroup(groupKey, options) {
    const opts = options || {};
    if (!groupKey || !state.groups[groupKey]) {
      return;
    }

    const section = sectionForGroup(groupKey);
    state.activeGroup = groupKey;
    if (section) {
      state.activeSection = section.id;
      if (opts.expand !== false) {
        state.expanded[section.id] = true;
      }
    }

    if (!opts.skipNav) {
      renderNav();
    } else {
      syncActiveNav();
    }

    renderGroupContent(state.activeGroup);

    if (!opts.skipScroll) {
      const main = document.querySelector(".settings-main");
      if (main) {
        main.scrollTop = 0;
      }
    }
  }

  function syncActiveNav() {
    document.querySelectorAll(".settings-nav-btn[data-group]").forEach(function (btn) {
      btn.classList.toggle("active", btn.getAttribute("data-group") === state.activeGroup);
    });
    document.querySelectorAll(".settings-book-tab").forEach(function (tab) {
      tab.classList.toggle("active", tab.getAttribute("data-section") === state.activeSection);
      tab.setAttribute("aria-selected", tab.getAttribute("data-section") === state.activeSection ? "true" : "false");
    });
  }

  function renderGroupContent(groupKey) {
    const group = state.groups[groupKey] || {};
    const fields = fieldsForGroup(groupKey);
    const title = document.getElementById("settings-group-title");
    const subtitle = document.getElementById("settings-group-subtitle");
    const content = document.getElementById("settings-content");
    const query = (document.getElementById("settings-search").value || "").trim().toLowerCase();

    title.textContent = group.title_en || groupKey;
    subtitle.textContent = group.title_fa || "";

    if (!fields.length) {
      content.innerHTML = '<div class="settings-empty">No settings in this group.</div>';
      return;
    }

    content.innerHTML = fields
      .map(function (field) {
        const val = state.values[field.key] ?? "";
        const haystack = [
          field.key,
          field.title_en,
          field.title_fa,
          field.desc_en,
          field.desc_fa,
        ]
          .join(" ")
          .toLowerCase();
        const hidden = query !== "" && !haystack.includes(query);

        return (
          '<article class="settings-card' + (hidden ? " hidden-by-search" : "") + '" data-field="' + escapeHtml(field.key) + '">' +
          '<div class="settings-card-head">' +
          '<span class="settings-card-dot"></span>' +
          '<div class="settings-card-text">' +
          '<div class="key">' + escapeHtml(field.key) + "</div>" +
          '<div class="desc">' + escapeHtml(field.desc_en || "") + "</div>" +
          '<div class="desc desc-fa">' + escapeHtml(field.desc_fa || "") + "</div>" +
          "</div></div>" +
          '<div class="settings-control">' +
          renderFieldControl(field, val) +
          "</div></article>"
        );
      })
      .join("");

    content.querySelectorAll("[data-setting-key]").forEach(function (el) {
      el.addEventListener("input", onFieldChange);
      el.addEventListener("change", onFieldChange);
    });

    updateChangeUi();
  }

  const TRANSPORT_EXCLUSIVE_PAIRS = [
    ["LIVE_OPEN_POSITION_POLL_ENABLED", "LIVE_OPEN_POSITION_WS_ENABLED"],
    ["PAPER_OPEN_POSITION_POLL_ENABLED", "PAPER_OPEN_POSITION_WS_ENABLED"],
  ];

  function onFieldChange(event) {
    const el = event.target;
    if (el.type === "checkbox") {
      const label = el.closest(".settings-toggle");
      const text = label ? label.querySelector(".settings-toggle-label") : null;
      if (text) {
        text.textContent = el.checked ? "true" : "false";
      }
      const key = el.getAttribute("data-setting-key");
      state.values[key] = el.checked ? "true" : "false";
      if (el.checked) {
        enforceOpenPositionTransportExclusive(key);
      }
    }
    updateChangeUi();
  }

  function setBoolSettingValue(key, checked) {
    state.values[key] = checked ? "true" : "false";
    const el = document.querySelector('[data-setting-key="' + key + '"]');
    if (!el || el.type !== "checkbox") {
      return;
    }
    el.checked = checked;
    const label = el.closest(".settings-toggle");
    const text = label ? label.querySelector(".settings-toggle-label") : null;
    if (text) {
      text.textContent = checked ? "true" : "false";
    }
  }

  function enforceOpenPositionTransportExclusive(key) {
    TRANSPORT_EXCLUSIVE_PAIRS.forEach(function (pair) {
      let other = null;
      if (key === pair[0]) {
        other = pair[1];
      } else if (key === pair[1]) {
        other = pair[0];
      }
      if (!other) {
        return;
      }
      setBoolSettingValue(other, false);
    });
  }

  function normalizeTransportExclusivityValues(values) {
    TRANSPORT_EXCLUSIVE_PAIRS.forEach(function (pair) {
      const pollKey = pair[0];
      const wsKey = pair[1];
      const pollOn = values[pollKey] === "true" || values[pollKey] === "1";
      const wsOn = values[wsKey] === "true" || values[wsKey] === "1";
      if (wsOn && pollOn) {
        values[pollKey] = "false";
      }
    });
  }

  function childButtonHtml(groupKey) {
    const group = state.groups[groupKey] || {};
    const count = fieldsForGroup(groupKey).length;
    const active = groupKey === state.activeGroup ? " active" : "";
    const icon = GROUP_ICONS[groupKey] || "•";

    return (
      '<button type="button" class="settings-nav-btn settings-nav-child' + active + '" data-group="' + escapeHtml(groupKey) + '">' +
      '<span class="settings-nav-icon">' + icon + "</span>" +
      '<span class="settings-nav-label">' +
      '<span class="en">' + escapeHtml(group.title_en || groupKey) + "</span>" +
      '<span class="fa">' + escapeHtml(group.title_fa || "") + "</span>" +
      "</span>" +
      '<span class="settings-nav-count">' + count + "</span>" +
      "</button>"
    );
  }

  function bindChildButtons(root) {
    root.querySelectorAll(".settings-nav-btn[data-group]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        selectGroup(btn.getAttribute("data-group") || "", { skipNav: isMobileNav() });
        if (isMobileNav()) {
          syncActiveNav();
        }
      });
    });
  }

  function renderBookTabs(sections) {
    const tabs = document.getElementById("settings-book-tabs");
    if (!tabs) {
      return;
    }

    if (!isMobileNav()) {
      tabs.innerHTML = "";
      tabs.hidden = true;
      return;
    }

    tabs.hidden = false;
    tabs.innerHTML = sections
      .map(function (section) {
        const active = section.id === state.activeSection ? " active" : "";
        return (
          '<button type="button" class="settings-book-tab' + active + '" role="tab" data-section="' + escapeHtml(section.id) + '" aria-selected="' + (section.id === state.activeSection ? "true" : "false") + '">' +
          '<span class="settings-book-tab-icon">' + section.icon + "</span>" +
          '<span class="settings-book-tab-label">' +
          '<span class="en">' + escapeHtml(section.title_en) + "</span>" +
          '<span class="fa">' + escapeHtml(section.title_fa) + "</span>" +
          "</span>" +
          "</button>"
        );
      })
      .join("");

    tabs.querySelectorAll(".settings-book-tab").forEach(function (tab) {
      tab.addEventListener("click", function () {
        const sectionId = tab.getAttribute("data-section") || "";
        if (sectionId === state.activeSection) {
          return;
        }
        state.activeSection = sectionId;
        const nextGroup = sectionForGroup(state.activeGroup) && sectionForGroup(state.activeGroup).id === sectionId
          ? state.activeGroup
          : firstGroupInSection(sectionId);
        selectGroup(nextGroup);
      });
    });
  }

  function renderDesktopNav(sections) {
    const nav = document.getElementById("settings-nav");
    nav.classList.remove("is-mobile");
    nav.classList.add("is-desktop");

    nav.innerHTML = sections
      .map(function (section) {
        const expanded = !!state.expanded[section.id];
        const sectionActive = section.id === state.activeSection ? " is-active-section" : "";
        const openClass = expanded ? " is-open" : "";
        const children = section.groups.map(childButtonHtml).join("");

        return (
          '<div class="settings-nav-section' + openClass + sectionActive + '" data-section="' + escapeHtml(section.id) + '">' +
          '<button type="button" class="settings-nav-parent" data-section-toggle="' + escapeHtml(section.id) + '" aria-expanded="' + (expanded ? "true" : "false") + '">' +
          '<span class="settings-nav-icon">' + section.icon + "</span>" +
          '<span class="settings-nav-label">' +
          '<span class="en">' + escapeHtml(section.title_en) + "</span>" +
          '<span class="fa">' + escapeHtml(section.title_fa) + "</span>" +
          "</span>" +
          '<span class="settings-nav-count">' + section.groups.length + "</span>" +
          '<span class="settings-nav-chevron" aria-hidden="true"></span>' +
          "</button>" +
          '<div class="settings-nav-children"' + (expanded ? "" : " hidden") + ">" +
          children +
          "</div>" +
          "</div>"
        );
      })
      .join("");

    nav.querySelectorAll("[data-section-toggle]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        const sectionId = btn.getAttribute("data-section-toggle") || "";
        const willOpen = !state.expanded[sectionId];
        state.expanded[sectionId] = willOpen;
        if (willOpen) {
          state.activeSection = sectionId;
          if (!sectionForGroup(state.activeGroup) || sectionForGroup(state.activeGroup).id !== sectionId) {
            selectGroup(firstGroupInSection(sectionId));
            return;
          }
        }
        renderNav();
      });
    });

    bindChildButtons(nav);
  }

  function renderMobileNav(sections) {
    const nav = document.getElementById("settings-nav");
    nav.classList.remove("is-desktop");
    nav.classList.add("is-mobile");

    const section = sections.find(function (item) {
      return item.id === state.activeSection;
    }) || sections[0];

    if (!section) {
      nav.innerHTML = "";
      return;
    }

    if (state.activeSection !== section.id) {
      state.activeSection = section.id;
    }

    nav.innerHTML = section.groups.map(childButtonHtml).join("");
    bindChildButtons(nav);
  }

  function renderNav() {
    const sections = availableSections();
    if (!sections.length) {
      document.getElementById("settings-nav").innerHTML = "";
      const tabs = document.getElementById("settings-book-tabs");
      if (tabs) {
        tabs.innerHTML = "";
        tabs.hidden = true;
      }
      return;
    }

    if (!sections.some(function (section) { return section.id === state.activeSection; })) {
      state.activeSection = sections[0].id;
    }

    if (!sectionForGroup(state.activeGroup)) {
      state.activeGroup = firstGroupInSection(state.activeSection);
    }

    renderBookTabs(sections);

    if (isMobileNav()) {
      renderMobileNav(sections);
    } else {
      renderDesktopNav(sections);
    }
  }

  function confirmSave(changes) {
    return new Promise(function (resolve) {
      const items = Object.keys(changes)
        .map(function (key) {
          const field = state.fieldMap[key] || {};
          const change = changes[key];
          return (
            '<li class="settings-confirm-item">' +
            '<div class="key">' + escapeHtml(key) + "</div>" +
            '<div class="label">' + escapeHtml(field.desc_en || "") + "</div>" +
            '<div class="vals"><span class="from">' + escapeHtml(String(change.from)) + '</span><span class="arrow">→</span><span class="to">' + escapeHtml(String(change.to)) + "</span></div>" +
            "</li>"
          );
        })
        .join("");

      openModal(
        '<div class="settings-modal-backdrop" data-close="backdrop">' +
        '<div class="settings-modal" role="dialog" aria-modal="true">' +
        '<div class="settings-modal-head">' +
        "<h3>Confirm changes</h3>" +
        "<p>These values will be written to your .env file.</p>" +
        '<p class="fa-line">این مقادیر در فایل .env ذخیره می‌شوند.</p>' +
        "</div>" +
        '<div class="settings-modal-body"><ul class="settings-confirm-list">' + items + "</ul></div>" +
        '<div class="settings-modal-foot">' +
        '<button type="button" class="cancel" data-act="cancel">Cancel</button>' +
        '<button type="button" class="confirm" data-act="ok">Confirm & save</button>' +
        "</div></div></div>"
      );

      const backdrop = document.querySelector(".settings-modal-backdrop");
      backdrop.querySelector('[data-act="cancel"]').addEventListener("click", function () {
        closeModal();
        resolve(false);
      });
      backdrop.querySelector('[data-act="ok"]').addEventListener("click", function () {
        closeModal();
        resolve(true);
      });
      backdrop.addEventListener("click", function (event) {
        if (event.target === backdrop) {
          closeModal();
          resolve(false);
        }
      });
    });
  }

  async function saveChanges() {
    const changes = getChanges();

    if (!Object.keys(changes).length) {
      showToast("No changes to save / تغییری نیست", true);
      return;
    }

    const confirmed = await confirmSave(changes);
    if (!confirmed) {
      return;
    }

    const payload = {};
    Object.keys(changes).forEach(function (key) {
      payload[key] = changes[key].to;
    });

    const buttons = [document.getElementById("settings-save-top"), document.getElementById("settings-save-dock")].filter(Boolean);
    buttons.forEach(function (btn) {
      btn.disabled = true;
      btn.textContent = "Saving…";
    });

    try {
      const response = await fetch(apiUrl("save"), {
        method: "POST",
        headers: apiHeaders(),
        body: JSON.stringify({ changes: payload }),
      });
      const data = await response.json();

      if (!response.ok) {
        throw new Error(data.error || "save_failed");
      }

      Object.assign(state.original, data.values || payload);
      Object.assign(state.values, data.values || payload);
      updateChangeUi();
      showToast("Saved successfully / با موفقیت ذخیره شد");
    } catch (_err) {
      showToast("Save failed / خطا در ذخیره", true);
    } finally {
      buttons.forEach(function (btn) {
        btn.disabled = Object.keys(getChanges()).length === 0;
        btn.textContent = btn.id === "settings-save-dock" ? "Save" : "Save changes";
      });
    }
  }

  function ensureDock() {
    if (document.getElementById("settings-dock")) {
      return;
    }

    const dock = document.createElement("div");
    dock.id = "settings-dock";
    dock.className = "settings-dock";
    dock.hidden = true;
    dock.innerHTML =
      '<span class="settings-dock-text"><strong data-dock-count>0</strong> unsaved changes</span>' +
      '<div class="settings-dock-actions">' +
      '<button type="button" class="ghost-btn" id="settings-discard-dock">Discard</button>' +
      '<button type="button" class="settings-save-btn" id="settings-save-dock">Save</button>' +
      "</div>";
    document.body.appendChild(dock);

    document.getElementById("settings-save-dock").addEventListener("click", saveChanges);
    document.getElementById("settings-discard-dock").addEventListener("click", function () {
      Object.keys(state.values).forEach(function (key) {
        state.values[key] = state.original[key] ?? "";
      });
      renderGroupContent(state.activeGroup);
      updateChangeUi();
    });
  }

  async function loadSettings() {
    if (!sessionStorage.getItem(SETTINGS_TOKEN_KEY)) {
      window.location.href = dashboardUrl();
      return;
    }

    let response = await fetch(apiUrl("meta"), { headers: apiHeaders() });

    if (response.status === 403) {
      sessionStorage.removeItem(SETTINGS_TOKEN_KEY);
      window.location.href = dashboardUrl();
      return;
    }

    if (!response.ok) {
      document.getElementById("settings-content").innerHTML =
        '<div class="settings-empty">Unable to load settings. <a href="' + escapeHtml(dashboardUrl()) + '">Back to dashboard</a></div>';
      return;
    }

    const data = await response.json();
    state.groups = data.groups || {};
    state.fields = data.fields || [];
    state.values = Object.assign({}, data.values || {});
    state.original = Object.assign({}, data.values || {});
    normalizeTransportExclusivityValues(state.values);
    normalizeTransportExclusivityValues(state.original);
    state.envPath = data.env_path || ".env";
    state.fieldMap = {};
    state.fields.forEach(function (field) {
      state.fieldMap[field.key] = field;
    });

    const sections = availableSections();
    state.activeSection = sections[0] ? sections[0].id : "live";
    state.expanded = { live: false, paper: false, shared: false };
    if (state.activeSection) {
      state.expanded[state.activeSection] = true;
    }
    state.activeGroup = firstGroupInSection(state.activeSection);

    const envLabel = document.getElementById("settings-env-label");
    if (envLabel) {
      envLabel.textContent = state.envPath;
    }

    renderNav();
    renderGroupContent(state.activeGroup);
    ensureDock();

    document.getElementById("settings-search").addEventListener("input", function () {
      renderGroupContent(state.activeGroup);
    });

    document.getElementById("settings-save-top").addEventListener("click", saveChanges);

    let lastMobile = isMobileNav();
    window.addEventListener("resize", function () {
      const nowMobile = isMobileNav();
      if (nowMobile !== lastMobile) {
        lastMobile = nowMobile;
        renderNav();
      }
    });
  }

  loadSettings();
})();
