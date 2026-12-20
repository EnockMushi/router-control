# Router Control (WAMP / PHP + MySQL)

A local router/device control dashboard that runs on **WAMP** (Apache + PHP + MySQL).  
No terminal is needed to use the GUI.

## What it does
- View connected devices (from your router in MikroTik mode, or sample devices in Demo mode)
- Block / unblock a device's internet access
- Set a connection timer (auto-unblock after X minutes, or schedule block/unblock at a specific time)
- Activity log + status dashboard
- Stores devices/timers/logs/settings in **MySQL**

## 1) Open in WAMP
1. Make sure WAMP is running (Apache + MySQL green).
2. Open:
   - `http://localhost/router-control/`
3. On first run, complete setup:
   - `http://localhost/router-control/setup.php`

Default WAMP MySQL values usually work:
- Host: `127.0.0.1`
- Port: `3306`
- User: `root`
- Password: *(empty)*

The setup page will create the database and tables automatically.

## 2) Choose a mode (in Settings)
### Demo mode (default)
- Works immediately with sample devices.
- Lets you test blocking/timers/UI safely (no real router changes).

### MikroTik RouterOS mode (real control)
- Supports **MikroTik RouterOS v7+** via the REST API (`/rest`).
- Lists devices from DHCP leases.
- Blocks/unblocks by adding/removing a firewall filter rule:
  - chain: `forward`
  - action: `drop`
  - match: device MAC (`src-mac-address`) (or IP fallback)
  - comment: `router-control:<device-id>`

**MikroTik setup (on the router):**
```routeros
/ip service set www disabled=no port=80
```
Then in the app Settings, set:
- Router URL (e.g. `http://192.168.88.1`)
- Username / Password (router user with permission to read leases and manage firewall rules)

Use the **Test router connection** button after saving.

## Timers (important note)
Timers are stored in MySQL. The app executes due timers when:
- the dashboard loads / refreshes
- the page auto-polls (every 15 seconds while open)
- `api.php?action=run_timers` is called

For **always-on** timer execution even when the page is closed, add a Windows Task Scheduler task to call:
- `http://localhost/router-control/api.php?action=run_timers`

(You can do this with a browser shortcut is not enough for background runs; use Task Scheduler + `curl` or PowerShell `Invoke-WebRequest`.)

## Security / safety
- Designed for local use on your PC (localhost). Setup defaults to localhost-only access.
- The app refuses to block the PC it's running on by default (can be overridden in Settings).
- Router credentials are stored locally in `config.php` (created by setup). Keep this folder private.

## Project structure
- `index.php` - main dashboard UI (served by WAMP)
- `setup.php` - MySQL setup page (creates DB/tables)
- `api.php` - JSON API (PHP backend)
- `assets/styles.css` - UI styles
- `assets/app.js` - UI logic (vanilla JS)
- `lib/db.php` - MySQL connection + schema
- `lib/router.php` - router/device logic
- `lib/timers.php` - timer scheduling/execution
- `lib/adapters/MikrotikAdapter.php` - MikroTik RouterOS adapter
- `lib/adapters/DemoAdapter.php` - demo adapter
- `config.php` - created after setup (DB credentials, local config)

## Router compatibility
Real per-device blocking requires a router API. This build includes:
- **Demo** adapter
- **MikroTik RouterOS v7+** adapter

If you tell me your router brand/model (TP-Link, Deco, Huawei, ASUS, UniFi, etc.), I can add a matching adapter in `lib/adapters/` and wire it into the settings.
