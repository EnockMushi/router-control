(() => {
  "use strict";

  const state = {
    devices: [],
    timers: [],
    logs: [],
    config: null,
    status: null,
    network: null,
    arpDeviceCount: 0,
    activeTab: "devices",
    filter: "all",
    search: "",
    modal: null,
    loading: false,
    selected: new Set(),
    selectedTimers: new Set(),
    knownDeviceIds: new Set(),
    devicesPrimed: false,
  };

  const BASE = (window.ROUTER_CONTROL_BASE || "").replace(/\/$/, "");
  const API = BASE + "/api.php";
  const NEEDS_SETUP = Boolean(window.ROUTER_CONTROL_NEEDS_SETUP);

  const $ = (id) => document.getElementById(id);
  const qsa = (sel, ctx = document) => Array.from(ctx.querySelectorAll(sel));

  function escapeHtml(str) {
    return String(str ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/\"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }

  function fmtTime(iso) {
    if (!iso) return "—";
    const d = new Date(iso);
    if (isNaN(d.getTime())) return "—";
    return d.toLocaleString([], { year: "numeric", month: "short", day: "2-digit", hour: "2-digit", minute: "2-digit" });
  }

  function fmtRelative(iso) {
    if (!iso) return "";
    const d = new Date(iso);
    if (isNaN(d.getTime())) return "";
    const diff = d.getTime() - Date.now();
    const abs = Math.abs(diff);
    const mins = Math.round(abs / 60000);
    if (mins < 1) return diff >= 0 ? "in under a minute" : "just now";
    if (mins < 60) return diff >= 0 ? `in ${mins}m` : `${mins}m ago`;
    const hrs = Math.floor(mins / 60);
    const rem = mins % 60;
    const label = rem ? `${hrs}h ${rem}m` : `${hrs}h`;
    return diff >= 0 ? `in ${label}` : `${label} ago`;
  }

  function shortId(id) {
    if (!id) return "";
    const s = String(id);
    return s.length > 20 ? s.slice(0, 8) + "…" + s.slice(-5) : s;
  }

  function toast(msg, kind = "info") {
    const wrap = $("toastWrap");
    const el = document.createElement("div");
    el.className = `toast ${kind === "error" ? "error" : kind === "success" ? "success" : ""}`.trim();
    el.textContent = msg;
    wrap.appendChild(el);
    setTimeout(() => {
      el.style.opacity = "0";
      el.style.transition = "opacity 200ms ease";
      setTimeout(() => el.remove(), 220);
    }, 3200);
  }

  function showErrorBanner(msg) {
    const banner = $("errorBanner");
    const text = $("errorBannerText");
    if (!msg) {
      banner.style.display = "none";
      text.textContent = "";
      return;
    }
    text.textContent = msg;
    banner.style.display = "flex";
  }

  async function api(action, opts = {}) {
    const method = (opts.method || "GET").toUpperCase();
    const params = new URLSearchParams(opts.params || {});
    params.set("action", action);
    const url = API + "?" + params.toString();

    const fetchOpts = { method, headers: { "Accept": "application/json" } };
    if (opts.body !== undefined) {
      fetchOpts.headers["Content-Type"] = "application/json";
      fetchOpts.body = JSON.stringify(opts.body);
    }

    const res = await fetch(url, fetchOpts);
    const text = await res.text();
    let data = null;
    try { data = text ? JSON.parse(text) : {}; } catch { data = { ok: false, error: text || `Request failed (${res.status})` }; }

    if (!res.ok || !data || data.ok === false) {
      const err = (data && data.error) ? data.error : `Request failed (${res.status})`;
      const e = new Error(err);
      e.status = res.status;
      e.payload = data;
      throw e;
    }
    return data;
  }

  // ---------- Loaders ----------
  async function loadSetupStatus() {
    try {
      const data = await api("setup_status");
      const banner = $("setupBanner");
      if (!data.configured || !data.dbReady) {
        banner.style.display = "flex";
      } else {
        banner.style.display = "none";
      }
      return data;
    } catch (e) {
      // If setup_status fails (PHP error), show banner.
      $("setupBanner").style.display = "flex";
      return null;
    }
  }

  async function loadStatus() {
    const data = await api("status");
    state.status = data;
    if (data.network) state.network = data.network;
    renderStatus();
    renderNetwork();
  }

  async function loadNetwork() {
    const data = await api("network_info");
    state.network = data.network || null;
    state.arpDeviceCount = Number(data.arpDeviceCount || 0);
    renderNetwork();
    renderStatus();
  }

  async function loadConfig() {
    const data = await api("config_get");
    state.config = data.config;
    renderSettings();
    renderStatus();
  }

  function notifyNewDevices(newOnes) {
    if (!newOnes || !newOnes.length) return;
    const names = newOnes.slice(0, 3).map(d => d.name || d.ip || d.mac || d.id).join(', ');
    const more = newOnes.length > 3 ? ` +${newOnes.length - 3} more` : '';
    const msg = newOnes.length === 1
      ? `New device connected: ${names}`
      : `New devices connected: ${names}${more}`;
    toast(msg, 'success');
    try { if (navigator.vibrate) navigator.vibrate([30, 40, 30]); } catch (_) {}
    try {
      if (window.AndroidNotifier && typeof window.AndroidNotifier.notify === 'function') {
        window.AndroidNotifier.notify('Router Control', msg);
      }
    } catch (_) {}
    try {
      if ('Notification' in window) {
        if (Notification.permission === 'granted') {
          new Notification('Router Control', { body: msg });
        } else if (Notification.permission !== 'denied') {
          Notification.requestPermission().then(p => { if (p === 'granted') new Notification('Router Control', { body: msg }); }).catch(()=>{});
        }
      }
    } catch (_) {}
  }

  async function loadDevices() {
    const data = await api("devices");
    const list = data.devices || [];
    const prev = state.knownDeviceIds || new Set();
    const newOnes = [];
    if (state.devicesPrimed) {
      for (const d of list) {
        const id = String(d.id || '');
        if (id && !prev.has(id)) newOnes.push(d);
      }
    }
    state.devices = list;
    state.knownDeviceIds = new Set(list.map(d => String(d.id || '')).filter(Boolean));
    state.devicesPrimed = true;
    renderDevices();
    renderStats();
    if (newOnes.length) notifyNewDevices(newOnes);
  }

  async function loadTimers() {
    const data = await api("timers");
    state.timers = data.timers || [];
    renderTimers();
    renderStats();
  }

  async function loadLogs() {
    const data = await api("logs", { params: { limit: 200 } });
    state.logs = data.logs || [];
    renderLogs();
  }

  async function loadAllSafe() {
    try {
      showErrorBanner(null);
      await Promise.all([loadNetwork(), loadStatus()]);
      await Promise.all([loadConfig(), loadDevices(), loadTimers()]);
      if (state.activeTab === "activity") await loadLogs();
    } catch (e) {
      if (e && e.payload && e.payload.setup) {
        $("setupBanner").style.display = "flex";
        showErrorBanner("Database setup is required before the app can load data.");
      } else {
        showErrorBanner(e.message || "Something went wrong.");
      }
      console.error(e);
    }
  }

  // ---------- Render ----------
  function renderStatus() {
    const cfg = state.config || {};
    const st = state.status || {};
    const mode = cfg.mode || st.mode || "local";

    const modeLabels = {
      local: "Local network mode",
      mikrotik: "MikroTik mode",
      tozed: "Tozed router mode",
      demo: "Demo mode",
    };
    $("modeLabel").textContent = modeLabels[mode] || mode;
    $("modeDot").className = "status-dot " + (mode === "demo" ? "" : "live");

    const siteName = (cfg.siteName || st.siteName || "My Network").trim();
    $("brandSub").textContent = siteName;

    const net = state.network || st.network || {};
    const routerIp = net.gateway || "";
    $("routerInfo").textContent = routerIp
      ? routerIp
      : (cfg.routerUrl || st.routerUrl || "Detecting...").replace(/^https?:\/\//, "").replace(/\/$/, "");
    $("routerInfo").title = routerIp ? `Router gateway: ${routerIp}` : "";

    if (st.lastSync) {
      $("lastSync").textContent = fmtTime(st.lastSync);
    } else if (st.lastError) {
      $("lastSync").textContent = "Sync error";
      $("lastSync").title = st.lastError;
    } else {
      $("lastSync").textContent = "Not synced yet";
      $("lastSync").title = "";
    }

    // Show last error as a non-blocking banner (except setup errors which are handled elsewhere)
    if (st.lastError && !($("setupBanner").style.display !== "none")) {
      showErrorBanner("Last router sync error: " + st.lastError);
    }
  }

  function renderStats() {
    const devices = state.devices || [];
    const timers = (state.timers || []).filter(t => t.status === "pending");
    const online = devices.filter(d => d.online && !d.blocked).length;
    const blocked = devices.filter(d => d.blocked).length;

    $("statTotal").textContent = String(devices.length);
    $("statOnline").textContent = String(online);
    $("statBlocked").textContent = String(blocked);
    $("statTimers").textContent = String(timers.length);
    $("navDeviceCount").textContent = String(devices.length);
    $("navTimerCount").textContent = String(timers.length);
    try {
      if (window.AndroidNotifier && typeof window.AndroidNotifier.updateWidget === 'function') {
        window.AndroidNotifier.updateWidget(String(devices.length), String(online), String(blocked), String(timers.length));
      }
    } catch (_) {}
  }

  function renderNetwork() {
    const net = state.network || {};
    if ($("netGateway")) $("netGateway").textContent = net.gateway || "—";
    if ($("netLocalIp")) $("netLocalIp").textContent = net.localIp || "—";
    if ($("netSubnet")) $("netSubnet").textContent = net.subnetMask
      ? `${net.network || ""}/${net.cidr || ""}`.trim()
      : "—";
    if ($("netDeviceCount")) {
      $("netDeviceCount").textContent = state.arpDeviceCount
        ? String(state.arpDeviceCount)
        : String((state.devices || []).length || 0);
    }
  }

  function getFilteredDevices() {
    const q = state.search.trim().toLowerCase();
    return (state.devices || []).filter(d => {
      if (d.isRouter) return false;
      if (state.filter === "online" && !d.online) return false;
      if (state.filter === "offline" && d.online) return false;
      if (state.filter === "blocked" && !d.blocked) return false;
      if (state.filter === "active" && d.blocked) return false;
      if (q) {
        const hay = `${d.name || ""} ${d.hostname || ""} ${d.ip || ""} ${d.mac || ""} ${d.id || ""}`.toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });
  }

  function deviceIconSvg(type) {
    const common = 'width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"';
    switch (type) {
      case "phone":
        return `<svg ${common}><rect x="7" y="3" width="10" height="18" rx="2.2"/><path d="M10 17h4" stroke-linecap="round"/></svg>`;
      case "laptop":
        return `<svg ${common}><rect x="4" y="5" width="16" height="11" rx="1.5"/><path d="M2.5 18.5h19" stroke-linecap="round"/></svg>`;
      case "tv":
        return `<svg ${common}><rect x="3" y="5" width="18" height="12" rx="1.5"/><path d="M8 20h8" stroke-linecap="round"/></svg>`;
      case "console":
        return `<svg ${common}><rect x="3" y="7" width="18" height="10" rx="3"/><path d="M8 12h2m-1-1v2m5.5-.2h.01M16.5 10.8h.01" stroke-linecap="round"/></svg>`;
      case "tablet":
        return `<svg ${common}><rect x="5" y="3.5" width="14" height="17" rx="2"/><path d="M10 17h4" stroke-linecap="round"/></svg>`;
      case "camera":
        return `<svg ${common}><path d="M4 8.5A2.5 2.5 0 0 1 6.5 6h4.2l1.2-1.5h2.8L16 6h1.5A2.5 2.5 0 0 1 20 8.5v7a2.5 2.5 0 0 1-2.5 2.5h-11A2.5 2.5 0 0 1 4 15.5v-7Z"/><circle cx="12" cy="12" r="2.7"/></svg>`;
      case "router":
        return `<svg ${common}><rect x="3" y="14" width="18" height="6" rx="1.5"/><path d="M7 17h.01M10.5 17h.01" stroke-linecap="round"/><path d="M8 10.5a6 6 0 0 1 8 0M5.5 8a9.5 9.5 0 0 1 13 0" stroke-linecap="round"/></svg>`;
      default:
        return `<svg ${common}><circle cx="12" cy="12" r="7.5"/><path d="M4.5 12h15M12 4.5c2.5 2 4 4.5 4 7.5s-1.5 5.5-4 7.5c-2.5-2-4-4.5-4-7.5s1.5-5.5 4-7.5Z"/></svg>`;
    }
  }

  function syncBulkDeleteBtn() {
    const btn = $("deleteSelectedBtn");
    const cancel = $("cancelSelectionBtn");
    const count = state.selected.size;
    if (btn) {
      btn.style.display = count > 0 ? "inline-flex" : "none";
      btn.textContent = count > 0 ? `Delete selected (${count})` : "Delete selected";
    }
    if (cancel) cancel.style.display = count > 0 ? "inline-flex" : "none";
    const all = $("selectAllDevices");
    if (all) {
      const visible = getFilteredDevices();
      const visibleIds = visible.map(d => d.id);
      const selectedVisible = visibleIds.filter(id => state.selected.has(id)).length;
      all.checked = visibleIds.length > 0 && selectedVisible === visibleIds.length;
      all.indeterminate = selectedVisible > 0 && selectedVisible < visibleIds.length;
    }
  }

  function renderDevices(force = false) {
    const tbody = $("deviceTableBody");
    const devices = getFilteredDevices();
    // drop selections that no longer exist
    const existing = new Set((state.devices || []).map(d => d.id));
    for (const id of Array.from(state.selected)) { if (!existing.has(id)) state.selected.delete(id); }

    const sig = JSON.stringify(devices.map(d => [d.id,d.name,d.ip,d.mac,d.online,d.blocked,d.type,d.hostname,d.isRouter,d.isThisPc,d.activeTimer?.id || "",d.activeTimer?.action || "",d.activeTimer?.runAt || ""])) + "|" + JSON.stringify(Array.from(state.selected).sort());
    if (!force && tbody.dataset.sig === sig) { syncBulkDeleteBtn(); return; }
    tbody.dataset.sig = sig;

    if (devices.length === 0) {
      const hasAny = (state.devices || []).length > 0;
      const msg = hasAny
        ? "No devices match your filter."
        : "No devices found. In Local network mode, click Refresh (or Re-scan network in Settings) to read real devices from your network.";
      tbody.innerHTML = `<tr class="empty-row"><td colspan="6"><div class="empty-state"><p class="empty-title">Nothing to show</p><p class="empty-sub">${escapeHtml(msg)}</p></div></td></tr>`;
      syncBulkDeleteBtn();
      return;
    }

    tbody.innerHTML = devices.map(d => {
      const name = escapeHtml(d.name || d.hostname || d.id);
      const subParts = [];
      if (d.hostname && d.hostname !== d.name) subParts.push(d.hostname);
      if (d.vendor && d.vendor !== "Unknown NIC") subParts.push(d.vendor);
      if (d.isRouter) subParts.push("gateway");
      if (d.isThisPc) subParts.push("this PC");
      if (!subParts.length) subParts.push(d.type || "device");
      const sub = escapeHtml(subParts.join(" · "));
      const ip = escapeHtml(d.ip || "—");
      const mac = escapeHtml(d.mac || "—");
      const onlineBadge = d.online
        ? '<span class="badge badge-online"><span class="badge-dot"></span>Online</span>'
        : '<span class="badge badge-offline"><span class="badge-dot"></span>Offline</span>';
      const accessBadge = d.blocked
        ? '<span class="badge badge-blocked"><span class="badge-dot"></span>Blocked</span>'
        : '<span class="badge badge-allowed"><span class="badge-dot"></span>Allowed</span>';

      const timer = d.activeTimer;
      const timerCell = timer
        ? `<span class="timer-chip" title="${escapeHtml(fmtTime(timer.runAt))}">${timer.action === "unblock" ? "Unblocks" : "Blocks"} ${escapeHtml(fmtRelative(timer.runAt))}</span>`
        : '<span class="timer-chip timer-chip-muted">—</span>';

      const blockBtn = d.blocked
        ? `<button class="btn btn-secondary btn-sm" data-action="unblock" data-id="${escapeHtml(d.id)}">Unblock</button>`
        : `<button class="btn btn-danger btn-sm" data-action="block" data-id="${escapeHtml(d.id)}">Block</button>`;

      const ipLine = d.ip ? `<div class="device-ip mono">${escapeHtml(d.ip)}</div>` : "";
      const checked = state.selected.has(d.id) ? " checked" : "";
      const selected = state.selected.has(d.id);
      return `<tr class="${selected ? "is-selected" : ""}" data-device-id="${escapeHtml(d.id)}">
        <td class="check-cell"><input type="checkbox" class="row-check device-select" data-id="${escapeHtml(d.id)}"${checked} /></td>
        <td data-label="Device">
          <div class="device-name-cell">
            <div class="device-icon ${d.blocked ? "is-blocked" : ""}">${deviceIconSvg(d.type)}</div>
            <div>
              <div class="device-name" title="${escapeHtml(d.id)}">${name} ${d.isRouter ? '<span class="badge badge-pending">Router</span>' : ""} ${d.isThisPc ? '<span class="badge badge-done">This PC</span>' : ""}</div>
              ${ipLine}
              <div class="device-sub">${sub}</div>
            </div>
          </div>
        </td>
        <td data-label="MAC"><span class="mono">${mac}</span></td>
        <td data-label="Status"><div class="status-stack">${onlineBadge}${accessBadge}</div></td>
        <td data-label="Timer">${timerCell}</td>
        <td class="actions-cell" data-label="Actions">
          <div class="actions-group">
            ${blockBtn}
            <button class="btn btn-ghost btn-sm" data-action="timer" data-id="${escapeHtml(d.id)}" title="Schedule timer">Timer</button>
            <button class="btn btn-ghost btn-sm" data-action="rename" data-id="${escapeHtml(d.id)}" title="Rename device">Rename</button>
            <button class="btn btn-ghost btn-sm btn-danger" data-action="delete" data-id="${escapeHtml(d.id)}" title="Remove from list">Delete</button>
          </div>
        </td>
      </tr>`;
    }).join("");
    syncBulkDeleteBtn();
  }

  function renderTimerStatus(status) {
    switch (status) {
      case "pending": return '<span class="badge badge-pending"><span class="badge-dot"></span>Pending</span>';
      case "done": return '<span class="badge badge-done"><span class="badge-dot"></span>Done</span>';
      case "failed": return '<span class="badge badge-failed"><span class="badge-dot"></span>Failed</span>';
      case "cancelled": return '<span class="badge badge-cancelled"><span class="badge-dot"></span>Cancelled</span>';
      case "running": return '<span class="badge badge-pending"><span class="badge-dot"></span>Running</span>';
      default: return `<span class="badge badge-offline">${escapeHtml(status || "unknown")}</span>`;
    }
  }

  function syncBulkDeleteTimersBtn() {
    const btn = $("deleteSelectedTimersBtn");
    const cancel = $("cancelTimerSelectionBtn");
    const count = state.selectedTimers.size;
    if (btn) {
      btn.style.display = count > 0 ? "inline-flex" : "none";
      btn.textContent = count > 0 ? `Delete selected (${count})` : "Delete selected";
    }
    if (cancel) cancel.style.display = count > 0 ? "inline-flex" : "none";
    const all = $("selectAllTimers");
    if (all) {
      const ids = (state.timers || []).map(t => t.id);
      const selectedVisible = ids.filter(id => state.selectedTimers.has(id)).length;
      all.checked = ids.length > 0 && selectedVisible === ids.length;
      all.indeterminate = selectedVisible > 0 && selectedVisible < ids.length;
    }
  }

  function renderTimers() {
    const tbody = $("timerTableBody");
    const timers = [...(state.timers || [])].sort((a, b) => {
      const ap = a.status === "pending" ? 0 : 1;
      const bp = b.status === "pending" ? 0 : 1;
      if (ap !== bp) return ap - bp;
      return new Date(b.runAt) - new Date(a.runAt);
    });

    const existing = new Set((state.timers || []).map(t => t.id));
    for (const id of Array.from(state.selectedTimers)) { if (!existing.has(id)) state.selectedTimers.delete(id); }

    if (timers.length === 0) {
      tbody.innerHTML = `<tr class="empty-row"><td colspan="7"><div class="empty-state"><p class="empty-title">No timers scheduled</p><p class="empty-sub">Create a timer to automatically block or unblock a device at a specific time.</p></div></td></tr>`;
      syncBulkDeleteTimersBtn();
      return;
    }

    tbody.innerHTML = timers.map(t => {
      const device = (state.devices || []).find(d => d.id === t.deviceId);
      const name = escapeHtml(t.deviceName || (device && device.name) || t.deviceId);
      const actionBadge = t.action === "block"
        ? '<span class="badge badge-blocked"><span class="badge-dot"></span>Block</span>'
        : '<span class="badge badge-online"><span class="badge-dot"></span>Unblock</span>';
      const statusBadge = renderTimerStatus(t.status);
      const runAt = `<div>${escapeHtml(fmtTime(t.runAt))}</div><div class="device-sub">${escapeHtml(fmtRelative(t.runAt))}</div>`;
      const reason = escapeHtml(t.reason || "—");
      const checked = state.selectedTimers.has(t.id) ? " checked" : "";
      const cancelBtn = t.status === "pending"
        ? `<button class="btn btn-ghost btn-sm" data-action="cancel-timer" data-timer-id="${escapeHtml(t.id)}">Cancel</button>`
        : "";
      const deleteBtn = `<button class="btn btn-ghost btn-sm btn-danger" data-action="delete-timer" data-timer-id="${escapeHtml(t.id)}">Delete</button>`;
      const errLine = t.error ? `<div class="device-sub" style="color:#b14f43;margin-top:4px;">${escapeHtml(t.error)}</div>` : "";

      const selected = state.selectedTimers.has(t.id);
      return `<tr class="${selected ? "is-selected" : ""}" data-timer-id="${escapeHtml(t.id)}">
        <td class="check-cell"><input type="checkbox" class="row-check timer-select" data-timer-id="${escapeHtml(t.id)}"${checked} /></td>
        <td data-label="Device"><div class="device-name">${name}</div><div class="device-sub mono">${escapeHtml(shortId(t.deviceId))}</div></td>
        <td data-label="Action">${actionBadge}</td>
        <td data-label="Runs at">${runAt}</td>
        <td data-label="Status">${statusBadge}${errLine}</td>
        <td data-label="Reason"><span class="muted">${reason}</span></td>
        <td class="actions-cell" data-label="Actions"><div class="actions-group">${cancelBtn}${deleteBtn}</div></td>
      </tr>`;
    }).join("");
    syncBulkDeleteTimersBtn();
  }

  function renderLogs() {
    const wrap = $("logList");
    const logs = state.logs || [];
    if (logs.length === 0) {
      wrap.innerHTML = `<div class="empty-state"><p class="empty-title">No activity yet</p><p class="empty-sub">Actions like blocking a device or running a timer will appear here.</p></div>`;
      return;
    }
    wrap.innerHTML = logs.map(l => {
      const level = l.level === "error" ? "error" : "info";
      const meta = [l.event, l.deviceId ? `device:${shortId(l.deviceId)}` : null, l.timerId ? `timer:${shortId(l.timerId)}` : null].filter(Boolean).join(" · ");
      return `<div class="log-item">
        <div class="log-time">${escapeHtml(fmtTime(l.at))}</div>
        <div><span class="log-level ${level}">${escapeHtml(level)}</span></div>
        <div>
          <div class="log-msg">${escapeHtml(l.message || "")}</div>
          ${meta ? `<div class="log-meta">${escapeHtml(meta)}</div>` : ""}
        </div>
      </div>`;
    }).join("");
  }

  function renderSettings() {
    const cfg = state.config || {};
    $("cfgSiteName").value = cfg.siteName || "My Network";
    $("cfgMode").value = cfg.mode || "local";
    $("cfgRouterUrl").value = cfg.routerUrl || "";
    $("cfgUsername").value = cfg.username || "";
    $("cfgPassword").value = "";
    $("cfgPassword").placeholder = cfg.hasPassword ? "******** (saved)" : "Enter router password";
    $("cfgAllowSelfBlock").checked = Boolean(cfg.allowSelfBlock);
    syncSettingsVisibility();
  }

  function syncSettingsVisibility() {
    const mode = $("cfgMode").value;
    $("mikrotikFields").style.display = mode === "mikrotik" ? "flex" : "none";
  }
  // ---------- Actions ----------
  async function refreshDevices() {
    const btn = $("refreshBtn");
    btn.disabled = true;
    try {
      await api("devices_refresh", { method: "POST" });
      await Promise.all([loadDevices(), loadStatus(), loadTimers()]);
      toast("Devices refreshed", "success");
    } catch (e) {
      toast(e.message, "error");
    } finally {
      btn.disabled = false;
    }
  }

  function chooseDeviceTarget(device, actionLabel) {
    const ids = Array.isArray(device.ids) && device.ids.length ? device.ids : [device.id];
    const macs = Array.isArray(device.macs) && device.macs.length ? device.macs : (device.mac ? [device.mac] : []);
    if (ids.length <= 1 && macs.length <= 1) return Promise.resolve({ ids, macs: macs.length ? macs : (device.mac ? [device.mac] : []) });

    return new Promise((resolve) => {
      const options = ids.map((id, idx) => {
        const mac = macs[idx] || macs[0] || id;
        const label = mac || id;
        return `<label class="option-card" style="margin-bottom:8px;">` +
          `<input type="radio" name="targetPick" value="${escapeHtml(id)}" ${idx===0?'checked':''} />` +
          `<div><span class="option-card-title">${escapeHtml(label)}</span><span class="option-card-desc">Use this MAC/device record</span></div>` +
        `</label>`;
      }).join('');
      openModal({
        eyebrow: 'Multiple MACs found',
        title: actionLabel + ' which one?',
        sub: 'This device has multiple MAC addresses/records. Choose one, or apply to all.',
        bodyHtml: `
          <label class="option-card" style="margin-bottom:8px;">
            <input type="radio" name="targetPick" value="__all__" />
            <div><span class="option-card-title">All MACs / records</span><span class="option-card-desc">Apply action to every record for this device</span></div>
          </label>
          ${options}
        `,
        footHtml: `
          <button class="btn btn-secondary" id="pickTargetCancel">Cancel</button>
          <button class="btn btn-primary" id="pickTargetOk">Continue</button>
        `
      });
      $("pickTargetCancel").addEventListener("click", () => { closeModal(); resolve(null); });
      $("pickTargetOk").addEventListener("click", () => {
        const picked = document.querySelector('input[name="targetPick"]:checked');
        const val = picked ? picked.value : '__all__';
        closeModal();
        if (val === '__all__') resolve({ ids });
        else resolve({ ids: [val] });
      });
    });
  }

  async function handleDeviceAction(action, id) {
    const device = (state.devices || []).find(d => d.id === id);
    if (!device) return;

    const target = await chooseDeviceTarget(device, action.charAt(0).toUpperCase() + action.slice(1));
    if (!target) return;
    const targetDevice = { ...device, id: target.ids[0], ids: target.ids };

    if (action === "block") return openBlockModal(targetDevice);
    if (action === "timer") return openTimerModal(targetDevice);
    if (action === "rename") return openRenameModal(device);
    if (action === "delete") return deleteDevice(targetDevice);
    if (action === "unblock") {
      try {
        await api("device_unblock", { method: "POST", body: { ids: target.ids } });
        toast(`Unblocked ${device.name || id}`, "success");
        await Promise.all([loadDevices(), loadTimers(), loadStatus(), loadLogsSafe()]);
      } catch (e) {
        toast(e.message, "error");
      }
    }
  }

  async function deleteDevice(device) {
    const name = device.name || device.ip || device.id;
    if (!confirm(`Delete "${name}"?\n\nThis removes it from the dashboard and also removes its router MAC-filter rule (Tozed mode). If the device is still connected, it may appear again on next sync.`)) {
      return;
    }
    try {
      const res = await api("device_delete", { method: "POST", body: { id: device.id } });
      if (res.routerError) toast(`Removed locally, but router rule removal failed: ${res.routerError}`, "error");
      else toast(`Deleted ${name}`, "success");
      await Promise.all([loadDevices(), loadTimers(), loadStatus(), loadLogsSafe()]);
    } catch (e) {
      toast(e.message, "error");
    }
  }

  async function cancelTimer(timerId) {
    try {
      await api("timer_cancel", { method: "POST", body: { id: timerId } });
      toast("Timer cancelled", "success");
      await Promise.all([loadTimers(), loadDevices(), loadStatus(), loadLogsSafe()]);
    } catch (e) {
      toast(e.message, "error");
    }
  }

  async function deleteTimer(timerId) {
    if (!confirm("Delete this timer?")) return;
    try {
      await api("timer_delete", { method: "POST", body: { id: timerId } });
      state.selectedTimers.delete(timerId);
      toast("Timer deleted", "success");
      await Promise.all([loadTimers(), loadDevices(), loadStatus(), loadLogsSafe()]);
    } catch (e) {
      toast(e.message, "error");
    }
  }

  async function loadLogsSafe() {
    try { await loadLogs(); } catch (e) { /* ignore */ }
  }

  // ---------- Modal ----------
  function openModal({ eyebrow, title, sub, bodyHtml, footHtml }) {
    $("modalEyebrow").textContent = eyebrow || "";
    $("modalTitle").textContent = title || "";
    $("modalSub").textContent = sub || "";
    $("modalSub").style.display = sub ? "block" : "none";
    $("modalBody").innerHTML = bodyHtml || "";
    $("modalFoot").innerHTML = footHtml || "";
    $("modalBackdrop").classList.add("open");
    $("modalBackdrop").setAttribute("aria-hidden", "false");
  }

  function closeModal() {
    $("modalBackdrop").classList.remove("open");
    $("modalBackdrop").setAttribute("aria-hidden", "true");
    state.modal = null;
  }

  function openBlockModal(device) {
    state.modal = { type: "block", deviceId: device.id };
    openModal({
      eyebrow: "Block device",
      title: device.name || device.id,
      sub: `${device.ip || "No IP"}  ·  ${device.mac || "No MAC"}`,
      bodyHtml: `
        <div class="field">
          <span class="field-label">How long?</span>
          <div class="option-cards">
            <label class="option-card selected" id="blockModeIndefCard">
              <input type="radio" name="blockMode" value="indefinite" checked />
              <span>
                <span class="option-card-title">Until I unblock</span>
                <span class="option-card-desc">Block now and keep blocked until you manually allow it again.</span>
              </span>
            </label>
            <label class="option-card" id="blockModeTimedCard">
              <input type="radio" name="blockMode" value="timed" />
              <span>
                <span class="option-card-title">For a set time</span>
                <span class="option-card-desc">Block now, then automatically unblock after a duration.</span>
              </span>
            </label>
          </div>
        </div>
        <div class="field" id="blockDurationField" style="display:none;">
          <label class="field-label" for="blockMinutes">Duration (minutes)</label>
          <input id="blockMinutes" class="input" type="number" min="1" step="1" placeholder="e.g. 30" />
          <div class="duration-presets">
            <button type="button" class="preset-btn" data-mins="15">15 min</button>
            <button type="button" class="preset-btn" data-mins="30">30 min</button>
            <button type="button" class="preset-btn" data-mins="60">1 hour</button>
            <button type="button" class="preset-btn" data-mins="120">2 hours</button>
            <button type="button" class="preset-btn" data-mins="240">4 hours</button>
            <button type="button" class="preset-btn" data-mins="until-morning">Until tomorrow 7:00 AM</button>
          </div>
        </div>
        <div class="field">
          <label class="field-label" for="blockReason">Reason (optional)</label>
          <input id="blockReason" class="input" type="text" placeholder="e.g. bedtime, homework time" />
        </div>
      `,
      footHtml: `
        <button class="btn btn-secondary" id="modalCancel">Cancel</button>
        <button class="btn btn-danger-solid" id="confirmBlockBtn">Block device</button>
      `,
    });

    const sync = () => {
      const timed = document.querySelector('input[name="blockMode"]:checked')?.value === "timed";
      $("blockDurationField").style.display = timed ? "flex" : "none";
      $("blockModeIndefCard").classList.toggle("selected", !timed);
      $("blockModeTimedCard").classList.toggle("selected", timed);
    };
    qsa('input[name="blockMode"]').forEach(r => r.addEventListener("change", sync));
    qsa(".preset-btn[data-mins]").forEach(btn => btn.addEventListener("click", () => {
      const val = btn.getAttribute("data-mins");
      const input = $("blockMinutes");
      if (val === "until-morning") {
        const now = new Date();
        const tomorrow = new Date(now);
        tomorrow.setDate(tomorrow.getDate() + 1);
        tomorrow.setHours(7, 0, 0, 0);
        const diff = Math.max(1, Math.round((tomorrow - now) / 60000));
        input.value = String(diff);
      } else {
        input.value = val;
      }
      document.querySelector('input[name="blockMode"][value="timed"]').checked = true;
      sync();
    }));

    $("modalCancel").addEventListener("click", closeModal);
    $("confirmBlockBtn").addEventListener("click", async () => {
      const timed = document.querySelector('input[name="blockMode"]:checked')?.value === "timed";
      const minutes = timed ? Number($("blockMinutes").value) : null;
      const reason = $("blockReason").value.trim();
      if (timed && (!Number.isFinite(minutes) || minutes <= 0)) {
        toast("Enter a valid duration in minutes.", "error");
        return;
      }
      const btn = $("confirmBlockBtn");
      btn.disabled = true;
      btn.textContent = "Blocking...";
      try {
        await api("device_block", { method: "POST", body: { ids: (device.ids && device.ids.length ? device.ids : [device.id]), minutes: minutes || undefined, reason: reason || undefined } });
        toast(`Blocked ${device.name || device.id}${minutes ? ` for ${minutes} min` : ""}`, "success");
        closeModal();
        await Promise.all([loadDevices(), loadTimers(), loadStatus(), loadLogsSafe()]);
      } catch (e) {
        toast(e.message, "error");
        btn.disabled = false;
        btn.textContent = "Block device";
      }
    });
  }

  function toLocalInputValue(date) {
    const pad = (n) => String(n).padStart(2, "0");
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
  }

  function openTimerModal(device) {
    state.modal = { type: "timer", deviceId: device ? device.id : null };
    const deviceOptions = (state.devices || []).map(d => {
      const sel = device && d.id === device.id ? " selected" : "";
      return `<option value="${escapeHtml(d.id)}"${sel}>${escapeHtml(d.name || d.id)} (${escapeHtml(d.ip || d.mac || "no address")})</option>`;
    }).join("");

    openModal({
      eyebrow: "Schedule timer",
      title: device ? `Timer for ${device.name || device.id}` : "New timer",
      sub: "Automatically block/unblock a device, or allow it only during a specific time window.",
      bodyHtml: `
        <div class="field">
          <label class="field-label" for="timerDevice">Device</label>
          <select id="timerDevice" class="input">${deviceOptions || '<option value="">No devices available</option>'}</select>
        </div>
        <div class="inline-fields">
          <div class="field">
            <label class="field-label" for="timerAction">Action</label>
            <select id="timerAction" class="input">
              <option value="block">Block internet access</option>
              <option value="unblock">Unblock (restore access)</option>
              <option value="allow_for">Allow for a duration (then block)</option>
              <option value="window">Allow only during a time window</option>
            </select>
          </div>
          <div class="field" id="timerModeField">
            <label class="field-label" for="timerMode">When</label>
            <select id="timerMode" class="input">
              <option value="in">After a duration</option>
              <option value="at">At a specific time</option>
            </select>
          </div>
        </div>
        <div class="field" id="timerMinutesWrap">
          <label class="field-label" for="timerMinutes">Minutes from now</label>
          <input id="timerMinutes" class="input" type="number" min="1" step="1" value="30" />
          <div class="duration-presets">
            <button type="button" class="preset-btn" data-timer-mins="15">15 min</button>
            <button type="button" class="preset-btn" data-timer-mins="30">30 min</button>
            <button type="button" class="preset-btn" data-timer-mins="60">1 hour</button>
            <button type="button" class="preset-btn" data-timer-mins="120">2 hours</button>
            <button type="button" class="preset-btn" data-timer-mins="240">4 hours</button>
            <button type="button" class="preset-btn" data-timer-mins="1440">24 hours</button>
          </div>
        </div>
        <div class="field" id="timerAtWrap" style="display:none;">
          <label class="field-label" for="timerAt">Date &amp; time</label>
          <input id="timerAt" class="input" type="datetime-local" />
        </div>
        <div class="inline-fields" id="timerWindowWrap" style="display:none;">
          <div class="field">
            <label class="field-label" for="timerWindowStart">Allow from</label>
            <input id="timerWindowStart" class="input" type="datetime-local" />
          </div>
          <div class="field">
            <label class="field-label" for="timerWindowEnd">Block again at</label>
            <input id="timerWindowEnd" class="input" type="datetime-local" />
          </div>
        </div>
        <p class="field-hint" id="timerWindowHint" style="display:none;">This creates two timers: unblock at the start time, then block at the end time.</p>
        <div class="field">
          <label class="field-label" for="timerReason">Reason (optional)</label>
          <input id="timerReason" class="input" type="text" placeholder="e.g. bedtime, homework break" />
        </div>
      `,
      footHtml: `
        <button class="btn btn-secondary" id="modalCancel">Cancel</button>
        <button class="btn btn-primary" id="confirmTimerBtn">Schedule timer</button>
      `,
    });

    const syncMode = () => {
      const action = $("timerAction").value;
      const isWindow = action === "window";
      const isAllowFor = action === "allow_for";
      const mode = $("timerMode").value;
      $("timerModeField").style.display = (isWindow || isAllowFor) ? "none" : "flex";
      $("timerMinutesWrap").style.display = (isAllowFor || (!isWindow && mode === "in")) ? "flex" : "none";
      $("timerAtWrap").style.display = (!isWindow && !isAllowFor && mode === "at") ? "flex" : "none";
      $("timerWindowWrap").style.display = isWindow ? "grid" : "none";
      $("timerWindowHint").style.display = isWindow ? "block" : "none";
      if (isAllowFor && !$("timerMinutes").dataset.touched) $("timerMinutes").value = "1440";
    };
    $("timerMode").addEventListener("change", syncMode);
    $("timerAction").addEventListener("change", syncMode);
    qsa("[data-timer-mins]").forEach(btn => btn.addEventListener("click", () => {
      $("timerMinutes").value = btn.getAttribute("data-timer-mins");
      $("timerMinutes").dataset.touched = "1";
      $("timerMode").value = "in";
      syncMode();
    }));
    $("timerMinutes").addEventListener("input", () => { $("timerMinutes").dataset.touched = "1"; });

    const soon = new Date(Date.now() + 60 * 60 * 1000);
    const soon2 = new Date(Date.now() + 2 * 60 * 60 * 1000);
    $("timerAt").value = toLocalInputValue(soon);
    $("timerWindowStart").value = toLocalInputValue(soon);
    $("timerWindowEnd").value = toLocalInputValue(soon2);
    syncMode();

    $("modalCancel").addEventListener("click", closeModal);
    $("confirmTimerBtn").addEventListener("click", async () => {
      const deviceId = $("timerDevice").value;
      const action = $("timerAction").value;
      const mode = $("timerMode").value;
      const reason = $("timerReason").value.trim();
      if (!deviceId) { toast("Select a device.", "error"); return; }

      const btn = $("confirmTimerBtn");
      btn.disabled = true;
      btn.textContent = "Scheduling...";
      try {
        if (action === "window") {
          const startVal = $("timerWindowStart").value;
          const endVal = $("timerWindowEnd").value;
          if (!startVal || !endVal) { throw new Error("Pick both start and end times."); }
          const startIso = new Date(startVal).toISOString();
          const endIso = new Date(endVal).toISOString();
          if (new Date(endIso) <= new Date(startIso)) { throw new Error("End time must be after start time."); }
          if (new Date(endIso) <= new Date()) { throw new Error("End time must be in the future."); }

          const startInPast = new Date(startIso) <= new Date();
          if (!startInPast) {
            await api("timer_create", { method: "POST", body: { deviceId, ids: deviceIds, action: "unblock", at: startIso, reason: reason || "Access window start" } });
          } else {
            // Start time already passed/now: unblock immediately.
            await api("device_unblock", { method: "POST", body: { id: deviceId, reason: reason || "Access window start" } });
          }
          await api("timer_create", { method: "POST", body: { deviceId, ids: deviceIds, action: "block", at: endIso, reason: reason || "Access window end" } });

          toast(startInPast ? "Access window started now; end timer scheduled" : "Access window scheduled", "success");
          closeModal();
          await Promise.all([loadTimers(), loadDevices(), loadStatus(), loadLogsSafe()]);
          return;
        }

        if (action === "allow_for") {
          const minutes = Number($("timerMinutes").value);
          if (!Number.isFinite(minutes) || minutes <= 0) { throw new Error("Enter a valid number of minutes."); }
          await api("device_unblock", { method: "POST", body: { ids: deviceIds, reason: reason || `Allowed for ${minutes} min` } });
          const runAtIso = new Date(Date.now() + minutes * 60000).toISOString();
          await api("timer_create", { method: "POST", body: { deviceId, ids: deviceIds, action: "block", at: runAtIso, reason: reason || `Auto-block after ${minutes} min allow` } });
          toast(`Device allowed for ${minutes} min`, "success");
          closeModal();
          await Promise.all([loadTimers(), loadDevices(), loadStatus(), loadLogsSafe()]);
          return;
        }

        const payload = { deviceId, ids: deviceIds, action, reason: reason || undefined };
        if (mode === "in") {
          const minutes = Number($("timerMinutes").value);
          if (!Number.isFinite(minutes) || minutes <= 0) { throw new Error("Enter a valid number of minutes."); }
          payload.minutes = minutes;
        } else {
          const at = $("timerAt").value;
          if (!at) { throw new Error("Pick a date and time."); }
          payload.at = new Date(at).toISOString();
        }

        await api("timer_create", { method: "POST", body: payload });
        toast("Timer scheduled", "success");
        closeModal();
        await Promise.all([loadTimers(), loadDevices(), loadStatus(), loadLogsSafe()]);
      } catch (e) {
        toast(e.message, "error");
        btn.disabled = false;
        btn.textContent = "Schedule timer";
      }
    });
  }

  function openRenameModal(device) {
    openModal({
      eyebrow: "Rename device",
      title: device.name || device.id,
      sub: `${device.ip || "No IP"}  ·  ${device.mac || "No MAC"}`,
      bodyHtml: `
        <div class="field">
          <label class="field-label" for="renameInput">Display name</label>
          <input id="renameInput" class="input" type="text" value="${escapeHtml(device.name || "")}" placeholder="e.g. Amy's Phone" />
        </div>
      `,
      footHtml: `
        <button class="btn btn-secondary" id="modalCancel">Cancel</button>
        <button class="btn btn-primary" id="confirmRenameBtn">Save name</button>
      `,
    });
    $("modalCancel").addEventListener("click", closeModal);
    $("confirmRenameBtn").addEventListener("click", async () => {
      const name = $("renameInput").value.trim();
      if (!name) { toast("Name cannot be empty.", "error"); return; }
      const btn = $("confirmRenameBtn");
      btn.disabled = true;
      btn.textContent = "Saving...";
      try {
        await api("device_rename", { method: "POST", body: { id: device.id, name } });
        toast("Device renamed", "success");
        closeModal();
        await Promise.all([loadDevices(), loadLogsSafe()]);
      } catch (e) {
        toast(e.message, "error");
        btn.disabled = false;
        btn.textContent = "Save name";
      }
    });
    setTimeout(() => { const i = $("renameInput"); if (i) { i.focus(); i.select(); } }, 50);
  }
  // ---------- Tabs / Events ----------
  async function loadRouterInfo() {
    try {
      const data = await api("router_info");
      if (!data.supported) {
        $("riModel").textContent = "Not available in this mode";
        return;
      }
      const info = data.info || {};
      const dev = info.device || {};
      const pre = info.pre || {};
      const loop = info.loop || {};
      $("riModel").textContent = dev.real_device || dev.board_type || "—";
      $("riFirmware").textContent = dev.idu_firmware_version || dev.fake_version || "—";
      $("riLanIp").textContent = dev.lan_ip || "—";
      $("riWanIp").textContent = pre.wan_ip || "—";
      $("riNetwork").textContent = [pre.network_type_str, pre.currentband ? `Band ${pre.currentband}` : ""].filter(Boolean).join(" · ") || "—";
      $("riSignal").textContent = [pre.RSRP ? `RSRP ${pre.RSRP} dBm` : "", pre.SINR ? `SINR ${pre.SINR}` : "", pre.RSSI ? `RSSI ${pre.RSSI}` : ""].filter(Boolean).join(" · ") || "—";
      $("riSim").textContent = [dev.sim_slot, dev.module_imei ? `IMEI ${dev.module_imei}` : ""].filter(Boolean).join(" · ") || "—";
      const up = Number(dev.uptime || 0);
      if (up > 0) {
        const h = Math.floor(up / 3600); const m = Math.floor((up % 3600) / 60);
        $("riUptime").textContent = `${h}h ${m}m`;
      } else {
        $("riUptime").textContent = "—";
      }
      const wifi = [];
      if (loop.wlan2g_switch === "1") wifi.push("2.4G on"); else if (loop.wlan2g_switch === "0") wifi.push("2.4G off");
      if (loop.wlan5g_switch === "1") wifi.push("5G on"); else if (loop.wlan5g_switch === "0") wifi.push("5G off");
      $("riWifi").textContent = wifi.join(" · ") || "—";
    } catch (e) {
      toast(e.message, "error");
    }
  }

  function switchTab(tab) {
    state.activeTab = tab;
    qsa(".nav-item[data-tab]").forEach(btn => {
      btn.classList.toggle("active", btn.getAttribute("data-tab") === tab);
    });
    qsa(".tab-panel").forEach(panel => {
      panel.classList.toggle("active", panel.id === `tab-${tab}`);
    });

    const meta = {
      devices:  { eyebrow: "Network overview", title: "Devices",  sub: "See every device on your network and control its access." },
      timers:   { eyebrow: "Automation",       title: "Timers",   sub: "Schedule automatic block and unblock actions for devices." },
      activity: { eyebrow: "History",          title: "Activity", sub: "A record of actions taken by this app." },
      router:   { eyebrow: "Router",           title: "Router",   sub: "Live router status and actions." },
      settings: { eyebrow: "Configuration",    title: "Settings", sub: "Configure how this app connects to your router." },
    }[tab] || { eyebrow: "", title: tab, sub: "" };

    $("eyebrow").textContent = meta.eyebrow;
    $("pageTitle").textContent = meta.title;
    $("pageSub").textContent = meta.sub;
    $("statsRow").style.display = (tab === "settings" || tab === "router") ? "none" : "grid";

    if (tab === "activity") loadLogsSafe();
    if (tab === "settings") loadConfig().catch(() => {});
    if (tab === "router") loadRouterInfo();
  }

  function bindEvents() {
    qsa(".nav-item[data-tab]").forEach(btn => {
      btn.addEventListener("click", () => switchTab(btn.getAttribute("data-tab")));
    });

    $("refreshBtn").addEventListener("click", refreshDevices);

    const scanBtn = $("scanNetworkBtn");
    if (scanBtn) {
      scanBtn.addEventListener("click", async () => {
        scanBtn.disabled = true;
        scanBtn.textContent = "Scanning network...";
        try {
          const data = await api("network_scan", { method: "POST" });
          state.network = data.network || state.network;
          state.devices = data.devices || [];
          renderNetwork();
          renderStatus();
          renderDevices();
          renderStats();
          await Promise.all([loadStatus(), loadTimers(), loadLogsSafe()]);
          toast(`Network scan complete: ${state.devices.length} device(s) found`, "success");
        } catch (e) {
          toast(e.message, "error");
        } finally {
          scanBtn.disabled = false;
          scanBtn.textContent = "Re-scan network";
        }
      });
    }

    $("refreshLogsBtn").addEventListener("click", async () => {
      try { await loadLogs(); toast("Activity refreshed", "success"); } catch (e) { toast(e.message, "error"); }
    });

    $("refreshRouterInfoBtn").addEventListener("click", async () => {
      const btn = $("refreshRouterInfoBtn");
      btn.disabled = true; btn.textContent = "Refreshing...";
      try { await loadRouterInfo(); toast("Router info refreshed", "success"); }
      catch (e) { toast(e.message, "error"); }
      finally { btn.disabled = false; btn.textContent = "Refresh info"; }
    });

    $("rebootRouterBtn").addEventListener("click", async () => {
      if (!confirm("Reboot the router now?\n\nInternet will disconnect temporarily while the router restarts.")) return;
      const btn = $("rebootRouterBtn");
      btn.disabled = true; btn.textContent = "Rebooting...";
      try {
        await api("router_reboot", { method: "POST" });
        toast("Reboot command sent. Router will restart.", "success");
      } catch (e) {
        toast(e.message, "error");
      } finally {
        setTimeout(() => { btn.disabled = false; btn.textContent = "Reboot router"; }, 4000);
      }
    });

    $("deviceSearch").addEventListener("input", (e) => { state.search = e.target.value; renderDevices(); });
    $("deviceFilter").addEventListener("change", (e) => { state.filter = e.target.value; renderDevices(); });

    $("selectAllDevices").addEventListener("change", (e) => {
      const checked = e.target.checked;
      getFilteredDevices().forEach(d => { if (checked) state.selected.add(d.id); else state.selected.delete(d.id); });
      renderDevices(true);
    });

    $("cancelSelectionBtn").addEventListener("click", () => {
      state.selected.clear();
      renderDevices(true);
    });

    $("deleteSelectedBtn").addEventListener("click", async () => {
      const ids = Array.from(state.selected);
      if (ids.length === 0) return;
      if (!confirm(`Delete ${ids.length} selected device(s)?\n\nThis removes them from the dashboard and also removes their router MAC-filter rules (Tozed mode). Devices still connected may appear again on next sync.`)) return;
      const btn = $("deleteSelectedBtn");
      btn.disabled = true;
      try {
        const res = await api("devices_delete", { method: "POST", body: { ids } });
        state.selected.clear();
        if (res.routerErrors && res.routerErrors.length) {
          toast(`Deleted ${res.deleted} device(s), but some router rule removals failed.`, "error");
        } else {
          toast(`Deleted ${res.deleted} device(s)`, "success");
        }
        await Promise.all([loadDevices(), loadTimers(), loadStatus(), loadLogsSafe()]);
      } catch (e) {
        toast(e.message, "error");
      } finally {
        btn.disabled = false;
        syncBulkDeleteBtn();
      }
    });

    // Device selection: long-press to start, tap cards to toggle when in selection mode
    let deviceLongPressTimer = null;
    let deviceLongPressFired = false;
    const deviceTbody = $("deviceTableBody");

    function getDeviceRowId(target) {
      const row = target.closest("tr");
      if (!row || !deviceTbody.contains(row)) return null;
      const cb = row.querySelector(".device-select");
      return cb ? cb.getAttribute("data-id") : null;
    }
    function toggleDeviceSelection(id) {
      if (!id) return;
      if (state.selected.has(id)) state.selected.delete(id); else state.selected.add(id);
      renderDevices(true);
    }
    function clearDeviceSelection() { state.selected.clear(); renderDevices(true); }

    deviceTbody.addEventListener("pointerdown", (e) => {
      if (e.target.closest("[data-action]") || e.target.closest("a") || e.target.closest("button") || e.target.closest("input")) return;
      const id = getDeviceRowId(e.target);
      if (!id) return;
      deviceLongPressFired = false;
      clearTimeout(deviceLongPressTimer);
      deviceLongPressTimer = setTimeout(() => {
        deviceLongPressFired = true;
        if (!state.selected.has(id)) {
          state.selected.add(id);
          renderDevices(true);
          if (navigator.vibrate) try { navigator.vibrate(20); } catch (_) {}
        }
      }, 450);
    });
    deviceTbody.addEventListener("pointermove", () => { clearTimeout(deviceLongPressTimer); });
    deviceTbody.addEventListener("pointerup", () => { clearTimeout(deviceLongPressTimer); });
    deviceTbody.addEventListener("pointerleave", () => { clearTimeout(deviceLongPressTimer); });
    deviceTbody.addEventListener("pointercancel", () => { clearTimeout(deviceLongPressTimer); });

    deviceTbody.addEventListener("click", (e) => {
      const sel = e.target.closest(".device-select");
      if (sel) {
        const id = sel.getAttribute("data-id");
        if (sel.checked) state.selected.add(id); else state.selected.delete(id);
        syncBulkDeleteBtn();
        return;
      }
      const btn = e.target.closest("[data-action]");
      if (btn) {
        handleDeviceAction(btn.getAttribute("data-action"), btn.getAttribute("data-id"));
        return;
      }
      if (deviceLongPressFired) { deviceLongPressFired = false; return; }
      // In selection mode, tapping a card toggles it
      if (state.selected.size > 0) {
        const id = getDeviceRowId(e.target);
        if (id) toggleDeviceSelection(id);
      }
    });

    // Timer selection: long-press to start, tap cards to toggle when in selection mode
    let timerLongPressTimer = null;
    let timerLongPressFired = false;
    const timerTbody = $("timerTableBody");

    function getTimerRowId(target) {
      const row = target.closest("tr");
      if (!row || !timerTbody.contains(row)) return null;
      const cb = row.querySelector(".timer-select");
      return cb ? cb.getAttribute("data-timer-id") : null;
    }
    function toggleTimerSelection(id) {
      if (!id) return;
      if (state.selectedTimers.has(id)) state.selectedTimers.delete(id); else state.selectedTimers.add(id);
      renderTimers();
    }

    timerTbody.addEventListener("pointerdown", (e) => {
      if (e.target.closest("[data-action]") || e.target.closest("a") || e.target.closest("button") || e.target.closest("input")) return;
      const id = getTimerRowId(e.target);
      if (!id) return;
      timerLongPressFired = false;
      clearTimeout(timerLongPressTimer);
      timerLongPressTimer = setTimeout(() => {
        timerLongPressFired = true;
        if (!state.selectedTimers.has(id)) {
          state.selectedTimers.add(id);
          renderTimers();
          if (navigator.vibrate) try { navigator.vibrate(20); } catch (_) {}
        }
      }, 450);
    });
    timerTbody.addEventListener("pointermove", () => { clearTimeout(timerLongPressTimer); });
    timerTbody.addEventListener("pointerup", () => { clearTimeout(timerLongPressTimer); });
    timerTbody.addEventListener("pointerleave", () => { clearTimeout(timerLongPressTimer); });
    timerTbody.addEventListener("pointercancel", () => { clearTimeout(timerLongPressTimer); });

    timerTbody.addEventListener("click", (e) => {
      const sel = e.target.closest(".timer-select");
      if (sel) {
        const id = sel.getAttribute("data-timer-id");
        if (sel.checked) state.selectedTimers.add(id); else state.selectedTimers.delete(id);
        syncBulkDeleteTimersBtn();
        return;
      }
      const btn = e.target.closest("[data-action]");
      if (btn) {
        const action = btn.getAttribute("data-action");
        const timerId = btn.getAttribute("data-timer-id");
        if (action === "cancel-timer") return cancelTimer(timerId);
        if (action === "delete-timer") return deleteTimer(timerId);
        return;
      }
      if (timerLongPressFired) { timerLongPressFired = false; return; }
      if (state.selectedTimers.size > 0) {
        const id = getTimerRowId(e.target);
        if (id) toggleTimerSelection(id);
      }
    });

    $("selectAllTimers").addEventListener("change", (e) => {
      const checked = e.target.checked;
      (state.timers || []).forEach(t => { if (checked) state.selectedTimers.add(t.id); else state.selectedTimers.delete(t.id); });
      renderTimers();
    });

    $("cancelTimerSelectionBtn").addEventListener("click", () => {
      state.selectedTimers.clear();
      renderTimers();
    });

    $("deleteSelectedTimersBtn").addEventListener("click", async () => {
      const ids = Array.from(state.selectedTimers);
      if (ids.length === 0) return;
      if (!confirm(`Delete ${ids.length} selected timer(s)?`)) return;
      const btn = $("deleteSelectedTimersBtn");
      btn.disabled = true;
      try {
        const res = await api("timers_delete", { method: "POST", body: { ids } });
        state.selectedTimers.clear();
        toast(`Deleted ${res.deleted || ids.length} timer(s)`, "success");
        await Promise.all([loadTimers(), loadDevices(), loadStatus(), loadLogsSafe()]);
      } catch (e) {
        toast(e.message, "error");
      } finally {
        btn.disabled = false;
        syncBulkDeleteTimersBtn();
      }
    });

    $("openTimerModalBtn").addEventListener("click", () => openTimerModal(null));

    $("modalClose").addEventListener("click", closeModal);
    $("modalBackdrop").addEventListener("click", (e) => { if (e.target === $("modalBackdrop")) closeModal(); });
    document.addEventListener("keydown", (e) => { if (e.key === "Escape") closeModal(); });

    $("dismissErrorBanner").addEventListener("click", () => showErrorBanner(null));

    $("cfgMode").addEventListener("change", syncSettingsVisibility);

    $("testConnectionBtn").addEventListener("click", async () => {
      const btn = $("testConnectionBtn");
      btn.disabled = true;
      btn.textContent = "Testing...";
      try {
        const data = await api("test_router", { method: "POST" });
        let info = "";
        if (data.info && data.info.gateway) {
          info = ` (gateway ${data.info.gateway}${data.info.localIp ? ", this PC " + data.info.localIp : ""})`;
        } else if (data.info) {
          info = ` (${[data.info.identity, data.info.version].filter(Boolean).join(", ")})`;
        }
        toast((data.message || "Connection OK") + info, "success");
      } catch (e) {
        toast(e.message, "error");
      } finally {
        btn.disabled = false;
        btn.textContent = "Test router connection";
      }
    });

    $("settingsForm").addEventListener("submit", async (e) => {
      e.preventDefault();
      const btn = $("saveSettingsBtn");
      const status = $("settingsStatus");
      btn.disabled = true;
      status.textContent = "Saving...";
      status.className = "form-status";
      try {
        const payload = {
          siteName: $("cfgSiteName").value.trim(),
          mode: $("cfgMode").value,
          routerUrl: $("cfgRouterUrl").value.trim(),
          username: $("cfgUsername").value.trim(),
          password: $("cfgPassword").value,
          allowSelfBlock: $("cfgAllowSelfBlock").checked,
        };
        const data = await api("config_save", { method: "POST", body: payload });
        state.config = data.config;
        renderSettings();
        status.textContent = "Settings saved.";
        status.className = "form-status ok";
        toast("Settings saved", "success");
        await Promise.all([loadStatus(), loadDevices(), loadTimers(), loadLogsSafe()]);
      } catch (err) {
        status.textContent = err.message;
        status.className = "form-status err";
        toast(err.message, "error");
      } finally {
        btn.disabled = false;
      }
    });
  }

  let _pollCount = 0;
  async function poll() {
    // Run due timers + refresh data.
    try {
      _pollCount++;
      await api("run_timers", { method: "POST" }).catch(() => null);
      // Every 3rd tick, refresh from network/router so newly connected devices are detected.
      if (_pollCount % 3 === 0) {
        await api("devices_refresh", { method: "POST" }).catch(() => null);
      }
      await loadStatus();
      await loadDevices();
      await loadTimers();
      if (state.activeTab === "activity") await loadLogsSafe();
    } catch (e) {
      // keep silent-ish; banner will show on next manual action/load
      console.warn("poll failed", e);
    }
  }

  async function init() {
    bindEvents();
    switchTab("devices");

    if (!NEEDS_SETUP) await loadSetupStatus();
    await loadNetwork().catch(() => {});

    await loadAllSafe();

    // Auto-refresh / timer execution tick
    setInterval(poll, 15000);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
