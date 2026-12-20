<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/config.php';
$cfg = rc_load_config();
$needsSetup = !file_exists(__DIR__ . '/config.php');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover" />
  <meta name="theme-color" content="#1f6a5a" />
  <meta name="mobile-web-app-capable" content="yes" />
  <meta name="apple-mobile-web-app-status-bar-style" content="default" />
  <title>Router Control</title>
  <meta name="description" content="Control your router and connected devices from your PC." />
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=DM+Sans:ital,opsz,wght@0,9..40,400;0,9..40,500;0,9..40,600;0,9..40,700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/styles.css?v=20261220zge" />
</head>
<body>
  <div class="app" id="app">
    <aside class="sidebar">
      <div class="brand">
        <div class="brand-mark" aria-hidden="true">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 2.8v3.2M7.2 7.2 4.9 4.9m11.9 2.3 2.3-2.3M4.8 12H2m20 0h-2.8M7.2 16.8l-2.3 2.3m11.9-2.3 2.3 2.3M12 21.2V18" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>
            <circle cx="12" cy="12" r="4.2" stroke="currentColor" stroke-width="1.6"/>
            <circle cx="12" cy="12" r="1.6" fill="currentColor"/>
          </svg>
        </div>
        <div class="brand-text">
          <span class="brand-name" id="brandName">Router Control</span>
          <span class="brand-sub" id="brandSub">Network command center</span>
        </div>
      </div>

      <nav class="nav" aria-label="Primary">
        <button class="nav-item active" data-tab="devices">
          <span class="nav-icon">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M4 6.5A2.5 2.5 0 0 1 6.5 4h2A2.5 2.5 0 0 1 11 6.5v2A2.5 2.5 0 0 1 8.5 11h-2A2.5 2.5 0 0 1 4 8.5v-2Z" stroke="currentColor" stroke-width="1.7"/><path d="M13 6.5A2.5 2.5 0 0 1 15.5 4h2A2.5 2.5 0 0 1 20 6.5v2a2.5 2.5 0 0 1-2.5 2.5h-2A2.5 2.5 0 0 1 13 8.5v-2Z" stroke="currentColor" stroke-width="1.7"/><path d="M4 15.5A2.5 2.5 0 0 1 6.5 13h2A2.5 2.5 0 0 1 11 15.5v2A2.5 2.5 0 0 1 8.5 20h-2A2.5 2.5 0 0 1 4 17.5v-2Z" stroke="currentColor" stroke-width="1.7"/><path d="M13 15.5a2.5 2.5 0 0 1 2.5-2.5h2a2.5 2.5 0 0 1 2.5 2.5v2a2.5 2.5 0 0 1-2.5 2.5h-2a2.5 2.5 0 0 1-2.5-2.5v-2Z" stroke="currentColor" stroke-width="1.7"/></svg>
          </span>
          <span class="nav-label">Devices</span>
          <span class="nav-count" id="navDeviceCount">0</span>
        </button>
        <button class="nav-item" data-tab="timers">
          <span class="nav-icon">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="8" stroke="currentColor" stroke-width="1.7"/><path d="M12 8v4l2.5 2.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
          </span>
          <span class="nav-label">Timers</span>
          <span class="nav-count" id="navTimerCount">0</span>
        </button>
        <button class="nav-item" data-tab="activity">
          <span class="nav-icon">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M4 7h11M4 12h11M4 17h7" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/><path d="M18 7v10m0 0 2.5-2.5M18 17l-2.5-2.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
          </span>
          <span class="nav-label">Activity</span>
        </button>
        <button class="nav-item" data-tab="router">
          <span class="nav-icon">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M3.5 15.5c0-1.1.9-2 2-2h13c1.1 0 2 .9 2 2v1c0 1.1-.9 2-2 2h-13c-1.1 0-2-.9-2-2v-1Z" stroke="currentColor" stroke-width="1.7"/><path d="M7 16.5h.01M10 16.5h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M8 9.8a5.7 5.7 0 0 1 8 0M5.5 7.3a9.2 9.2 0 0 1 13 0" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
          </span>
          <span class="nav-label">Router</span>
        </button>
        <button class="nav-item" data-tab="settings">
          <span class="nav-icon">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M12 8.8a3.2 3.2 0 1 0 0 6.4 3.2 3.2 0 0 0 0-6.4Z" stroke="currentColor" stroke-width="1.7"/><path d="M18.2 12c0-.5 0-.9-.1-1.3l1.8-1.4-1.5-2.6-2.2.8c-.6-.5-1.3-.9-2.1-1.1l-.3-2.3h-3l-.3 2.3c-.8.2-1.5.6-2.1 1.1l-2.2-.8L4.7 9.3l1.8 1.4c-.1.4-.1.8-.1 1.3s0 .9.1 1.3l-1.8 1.4 1.5 2.6 2.2-.8c.6.5 1.3.9 2.1 1.1l.3 2.3h3l.3-2.3c.8-.2 1.5-.6 2.1-1.1l2.2.8 1.5-2.6-1.8-1.4c.1-.4.1-.8.1-1.3Z" stroke="currentColor" stroke-width="1.3" stroke-linejoin="round"/></svg>
          </span>
          <span class="nav-label">Settings</span>
        </button>
      </nav>

      <div class="sidebar-foot">
        <div class="status-pill" id="modePill" title="Connection mode">
          <span class="status-dot" id="modeDot"></span>
          <span id="modeLabel">Demo mode</span>
        </div>
        <div class="sidebar-meta">
          <p class="sidebar-note">Runs on WAMP (PHP + MySQL). Built for local network control.</p>
          <a class="sidebar-link" href="setup.php">Database setup</a>
        </div>
      </div>
    </aside>

    <main class="main">
      <header class="topbar">
        <div class="topbar-left">
          <div class="mobile-brand" aria-label="Router Control">
            <span class="mobile-brand-mark" aria-hidden="true">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none"><path d="M12 2.8v3.2M7.2 7.2 4.9 4.9m11.9 2.3 2.3-2.3M4.8 12H2m20 0h-2.8M7.2 16.8l-2.3 2.3m11.9-2.3 2.3 2.3M12 21.2V18" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/><circle cx="12" cy="12" r="4.2" stroke="currentColor" stroke-width="1.6"/><circle cx="12" cy="12" r="1.6" fill="currentColor"/></svg>
            </span>
            <span class="mobile-brand-name">Router Control</span>
          </div>
          <p class="eyebrow" id="eyebrow">Network overview</p>
          <h1 class="page-title" id="pageTitle">Devices</h1>
          <p class="page-sub" id="pageSub">See every device on your network and control its access.</p>
        </div>
        <div class="topbar-actions">
          <div class="sync-meta">
            <span class="sync-label">Router</span>
            <span class="sync-value" id="routerInfo">Detecting...</span>
          </div>
          <div class="sync-meta">
            <span class="sync-label">Last sync</span>
            <span class="sync-value" id="lastSync">Not synced yet</span>
          </div>
          <button class="btn btn-secondary" id="refreshBtn" title="Refresh device list">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M20 7v5h-5M4 17v-5h5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/><path d="M20 12a8 8 0 0 0-13.66-5.66L4 9m0 3a8 8 0 0 0 13.66 5.66L20 15" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
            <span>Refresh</span>
          </button>
        </div>
      </header>

      <section class="notice notice-warn" id="setupBanner" style="display:none;">
        <div class="notice-icon" aria-hidden="true">!</div>
        <div class="notice-body">
          <p class="notice-title">Database setup required</p>
          <p class="notice-text">The app needs a MySQL connection before it can store devices, timers, and logs. Open <a href="setup.php">setup.php</a> to connect WAMP MySQL and create the tables.</p>
        </div>
        <a class="btn btn-primary btn-sm" href="setup.php">Open setup</a>
      </section>

      <section class="notice notice-error" id="errorBanner" style="display:none;">
        <div class="notice-icon" aria-hidden="true">!</div>
        <div class="notice-body">
          <p class="notice-title">Something needs attention</p>
          <p class="notice-text" id="errorBannerText"></p>
        </div>
        <button class="btn btn-secondary btn-sm" id="dismissErrorBanner">Dismiss</button>
      </section>

      <section class="stats" id="statsRow">
        <div class="stat-card stat-card-total">
          <div class="stat-top">
            <p class="stat-label">Total devices</p>
            <span class="stat-icon" aria-hidden="true">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none"><path d="M4 7.5A2.5 2.5 0 0 1 6.5 5h2A2.5 2.5 0 0 1 11 7.5v1A2.5 2.5 0 0 1 8.5 11h-2A2.5 2.5 0 0 1 4 8.5v-1Z" stroke="currentColor" stroke-width="1.6"/><path d="M13 7.5A2.5 2.5 0 0 1 15.5 5h2A2.5 2.5 0 0 1 20 7.5v1a2.5 2.5 0 0 1-2.5 2.5h-2A2.5 2.5 0 0 1 13 8.5v-1Z" stroke="currentColor" stroke-width="1.6"/><path d="M8.5 13A2.5 2.5 0 0 0 6 15.5v1A2.5 2.5 0 0 0 8.5 19h2a2.5 2.5 0 0 0 2.5-2.5v-1a2.5 2.5 0 0 0-2.5-2.5h-2Z" stroke="currentColor" stroke-width="1.6"/><path d="M16 14h4M18 12v4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
            </span>
          </div>
          <p class="stat-value" id="statTotal">0</p>
          <p class="stat-meta" id="statTotalMeta">Known on this network</p>
        </div>
        <div class="stat-card stat-card-online">
          <div class="stat-top">
            <p class="stat-label">Allowed connected</p>
            <span class="stat-icon" aria-hidden="true">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none"><path d="M12 20a8 8 0 1 0 0-16 8 8 0 0 0 0 16Z" stroke="currentColor" stroke-width="1.6"/><path d="M8.5 12.2 10.8 14.5 15.6 9.7" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </span>
          </div>
          <p class="stat-value stat-value-online" id="statOnline">0</p>
          <p class="stat-meta">Online and allowed</p>
        </div>
        <div class="stat-card stat-card-blocked">
          <div class="stat-top">
            <p class="stat-label">Blocked</p>
            <span class="stat-icon" aria-hidden="true">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none"><path d="M12 3 19 6v5c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6l7-3Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/><path d="m9.5 9.5 5 5m0-5-5 5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
            </span>
          </div>
          <p class="stat-value stat-value-blocked" id="statBlocked">0</p>
          <p class="stat-meta">Internet access restricted</p>
        </div>
        <div class="stat-card stat-card-timers">
          <div class="stat-top">
            <p class="stat-label">Pending timers</p>
            <span class="stat-icon" aria-hidden="true">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="7.5" stroke="currentColor" stroke-width="1.6"/><path d="M12 8v4l2.5 2.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
            </span>
          </div>
          <p class="stat-value" id="statTimers">0</p>
          <p class="stat-meta">Scheduled actions</p>
        </div>
      </section>

      <!-- DEVICES TAB -->
      <section class="panel tab-panel active" id="tab-devices">
        <div class="panel-head">
          <div class="panel-head-left">
            <h2 class="panel-title">Connected devices</h2>
            <p class="panel-sub">Block a device instantly, or set a timer to block/unblock it later.</p>
          </div>
          <div class="panel-head-right">
            <label class="search-wrap">
              <svg class="search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none"><circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="1.5"/><path d="M20 20l-3.5-3.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
              <input type="search" id="deviceSearch" class="search-input" placeholder="Search name, IP, MAC..." />
            </label>
            <select id="deviceFilter" class="select">
              <option value="all">All devices</option>
              <option value="online">Online</option>
              <option value="offline">Offline</option>
              <option value="blocked">Blocked</option>
              <option value="active">Unblocked</option>
            </select>
            <button class="btn btn-secondary btn-sm" id="cancelSelectionBtn" style="display:none;">Cancel</button>
            <button class="btn btn-danger btn-sm" id="deleteSelectedBtn" style="display:none;">Delete selected</button>
          </div>
        </div>

        <div class="table-wrap">
          <table class="device-table">
            <thead>
              <tr>
                <th class="th-check"><input type="checkbox" id="selectAllDevices" class="row-check" title="Select all" /></th>
                <th>Device</th>
                <th>MAC</th>
                <th>Status / Access</th>
                <th>Timer</th>
                <th class="th-actions">Actions</th>
              </tr>
            </thead>
            <tbody id="deviceTableBody">
              <tr class="empty-row"><td colspan="6">
                <div class="empty-state">
                  <p class="empty-title">Loading devices...</p>
                  <p class="empty-sub">If this takes long, check database setup and router settings.</p>
                </div>
              </td></tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- TIMERS TAB -->
      <section class="panel tab-panel" id="tab-timers">
        <div class="panel-head">
          <div class="panel-head-left">
            <h2 class="panel-title">Scheduled timers</h2>
            <p class="panel-sub">Upcoming automatic block/unblock actions. Timers are stored in MySQL.</p>
          </div>
          <div class="panel-head-right">
            <button class="btn btn-secondary btn-sm" id="cancelTimerSelectionBtn" style="display:none;">Cancel</button>
            <button class="btn btn-danger btn-sm" id="deleteSelectedTimersBtn" style="display:none;">Delete selected</button>
            <button class="btn btn-primary" id="openTimerModalBtn">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
              <span>New timer</span>
            </button>
          </div>
        </div>
        <div class="table-wrap">
          <table class="device-table">
            <thead>
              <tr>
                <th class="th-check"><input type="checkbox" id="selectAllTimers" class="row-check" title="Select all" /></th>
                <th>Device</th>
                <th>Action</th>
                <th>Runs at</th>
                <th>Status</th>
                <th>Reason</th>
                <th class="th-actions">Actions</th>
              </tr>
            </thead>
            <tbody id="timerTableBody">
              <tr class="empty-row"><td colspan="7">
                <div class="empty-state">
                  <p class="empty-title">No timers scheduled</p>
                  <p class="empty-sub">Create a timer to automatically block or unblock a device at a specific time.</p>
                </div>
              </td></tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- ACTIVITY TAB -->
      <section class="panel tab-panel" id="tab-activity">
        <div class="panel-head">
          <div class="panel-head-left">
            <h2 class="panel-title">Activity log</h2>
            <p class="panel-sub">A record of actions and events from this app.</p>
          </div>
          <div class="panel-head-right">
            <button class="btn btn-secondary btn-sm" id="refreshLogsBtn">Refresh log</button>
          </div>
        </div>
        <div class="log-list" id="logList">
          <div class="empty-state">
            <p class="empty-title">No activity yet</p>
            <p class="empty-sub">Actions like blocking a device or running a timer will appear here.</p>
          </div>
        </div>
      </section>

      <!-- ROUTER TAB -->
      <section class="panel tab-panel" id="tab-router">
        <div class="panel-head">
          <div class="panel-head-left">
            <h2 class="panel-title">Router</h2>
            <p class="panel-sub">Live router information and actions (Tozed mode).</p>
          </div>
          <div class="panel-head-right">
            <button class="btn btn-secondary btn-sm" id="refreshRouterInfoBtn">Refresh info</button>
            <button class="btn btn-danger btn-sm" id="rebootRouterBtn">Reboot router</button>
          </div>
        </div>
        <div class="settings-layout" style="padding:20px;">
          <div class="info-card">
            <p class="info-card-title">Router status</p>
            <div class="net-facts" id="routerFacts">
              <div><span>Model</span><strong id="riModel">—</strong></div>
              <div><span>Firmware</span><strong id="riFirmware">—</strong></div>
              <div><span>LAN IP</span><strong id="riLanIp">—</strong></div>
              <div><span>WAN IP</span><strong id="riWanIp">—</strong></div>
              <div><span>Network</span><strong id="riNetwork">—</strong></div>
              <div><span>Signal</span><strong id="riSignal">—</strong></div>
              <div><span>SIM / IMEI</span><strong id="riSim">—</strong></div>
              <div><span>Uptime</span><strong id="riUptime">—</strong></div>
              <div><span>Wi-Fi</span><strong id="riWifi">—</strong></div>
            </div>
          </div>
          <div class="info-card info-card-muted">
            <p class="info-card-title">Notes</p>
            <p class="info-card-body">This page reads live info from your Tozed router when the app is in <strong>Tozed router</strong> mode. Reboot will restart the router (internet will drop temporarily).</p>
          </div>
        </div>
      </section>

      <!-- SETTINGS TAB -->
      <section class="panel tab-panel" id="tab-settings">
        <div class="panel-head">
          <div class="panel-head-left">
            <h2 class="panel-title">Settings</h2>
            <p class="panel-sub">Choose your router mode and connection details. This app runs locally on WAMP.</p>
          </div>
        </div>

        <div class="settings-layout">
          <form class="settings-form" id="settingsForm">
            <div class="field">
              <label class="field-label" for="cfgSiteName">Network name (display)</label>
              <input id="cfgSiteName" class="input" type="text" placeholder="My Network" />
              <p class="field-hint">Shown in the sidebar. For your reference only.</p>
            </div>

            <div class="field">
              <label class="field-label" for="cfgMode">Mode</label>
              <select id="cfgMode" class="input">
                <option value="local">Local network — real router IP + real devices (ARP discovery)</option>
                <option value="tozed">Tozed router (web API, beta) — use router admin login</option>
                <option value="demo">Demo (simulated devices, no router needed)</option>
                <option value="mikrotik">MikroTik RouterOS (REST API, RouterOS v7+)</option>
              </select>
              <p class="field-hint">Local network mode auto-detects this PC's gateway and reads the real devices currently in your Windows ARP table. Use "Tozed router" for the 192.168.1.1 Tozed gateway (admin login required). Blocking support depends on router firmware.</p>
            </div>

            <div class="field-group" id="mikrotikFields">
              <div class="field">
                <label class="field-label" for="cfgRouterUrl">Router URL</label>
                <input id="cfgRouterUrl" class="input" type="text" placeholder="http://192.168.88.1" />
                <p class="field-hint">Your router's web/REST address (for MikroTik, usually http://192.168.88.1).</p>
              </div>
              <div class="field-row">
                <div class="field">
                  <label class="field-label" for="cfgUsername">Username</label>
                  <input id="cfgUsername" class="input" type="text" placeholder="admin" autocomplete="username" />
                </div>
                <div class="field">
                  <label class="field-label" for="cfgPassword">Password</label>
                  <input id="cfgPassword" class="input" type="password" placeholder="Enter router password" autocomplete="current-password" />
                  <p class="field-hint" id="passwordHint">Leave blank to keep the saved password.</p>
                </div>
              </div>

              <div class="field-row field-row-actions">
                <div class="field">
                  <label class="check-label">
                    <input type="checkbox" id="cfgAllowSelfBlock" />
                    <span>Allow blocking this PC (not recommended)</span>
                  </label>
                  <p class="field-hint">Prevents accidental lockout by refusing to block the machine running this app.</p>
                </div>
                <div class="field field-align-end">
                  <button type="button" class="btn btn-secondary" id="testConnectionBtn">Test router connection</button>
                </div>
              </div>

              <div class="callout">
                <p class="callout-title">MikroTik setup (RouterOS v7+)</p>
                <p class="callout-body">Enable the REST API service on the router (terminal / WinBox):</p>
                <pre class="code-block">/ip service set www disabled=no port=80
# then use this app with your router admin user (or a dedicated user)</pre>
                <p class="callout-body">Blocking is done by adding a <code>/ip/firewall/filter</code> "drop" rule for the device MAC (forward chain) with a <code>router-control:</code> comment. Review firewall order on custom setups.</p>
              </div>
            </div>

            <div class="form-actions">
              <button type="submit" class="btn btn-primary" id="saveSettingsBtn">Save settings</button>
              <span class="form-status" id="settingsStatus" aria-live="polite"></span>
            </div>
          </form>

          <div class="settings-side">
            <div class="info-card">
              <p class="info-card-title">Detected network</p>
              <div class="net-facts" id="networkFacts">
                <div><span>Gateway</span><strong id="netGateway">Detecting...</strong></div>
                <div><span>This PC</span><strong id="netLocalIp">—</strong></div>
                <div><span>Subnet</span><strong id="netSubnet">—</strong></div>
                <div><span>ARP devices</span><strong id="netDeviceCount">—</strong></div>
              </div>
              <button type="button" class="btn btn-secondary btn-sm" id="scanNetworkBtn" style="margin-top:12px;">Re-scan network</button>
            </div>
            <div class="info-card">
              <p class="info-card-title">How this app works</p>
              <ul class="info-list">
                <li><span class="info-k">Runs on WAMP.</span> The UI and API are PHP pages served by Apache. No terminal needed to use the GUI.</li>
                <li><span class="info-k">MySQL storage.</span> Devices, timers, settings, and activity logs are stored in your local MySQL database.</li>
                <li><span class="info-k">Timers.</span> Due timers are executed when the app checks in (and the page auto-checks). You can also run <code>api.php?action=run_timers</code> via Windows Task Scheduler for always-on execution.</li>
                <li><span class="info-k">Real control.</span> Real blocking depends on router support. MikroTik RouterOS v7+ is supported out of the box.</li>
              </ul>
            </div>
            <div class="info-card info-card-muted">
              <p class="info-card-title">Compatibility note</p>
              <p class="info-card-body">Most consumer routers (TP-Link/Huawei/ASUS/etc.) do not expose a stable local API for per-device blocking. This app is built with an adapter structure so a router-specific adapter can be added. If you tell me your exact router model, I can add support for it.</p>
            </div>
          </div>
        </div>
      </section>
    </main>
  </div>

  <!-- MODAL -->
  <div class="modal-backdrop" id="modalBackdrop" aria-hidden="true">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
      <div class="modal-head">
        <div>
          <p class="eyebrow" id="modalEyebrow">Device action</p>
          <h2 class="modal-title" id="modalTitle">Modal</h2>
          <p class="modal-sub" id="modalSub"></p>
        </div>
        <button class="icon-btn" id="modalClose" aria-label="Close">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none"><path d="M6 6l12 12M18 6 6 18" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
        </button>
      </div>
      <div class="modal-body" id="modalBody"></div>
      <div class="modal-foot" id="modalFoot"></div>
    </div>
  </div>

  <div class="toast-wrap" id="toastWrap" aria-live="polite" aria-atomic="true"></div>

  <script>
    window.ROUTER_CONTROL_BASE = <?php echo json_encode(rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/router-control/index.php')), '/')); ?>;
    window.ROUTER_CONTROL_NEEDS_SETUP = <?php echo $needsSetup ? 'true' : 'false'; ?>;
  </script>
  <script src="assets/app.js?v=20261220zg"></script>
</body>
</html>
