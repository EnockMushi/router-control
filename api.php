<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/config.php';
require_once __DIR__ . '/lib/util.php';

function rc_bootstrap(bool $requireSetup = true): array {
    $cfg = rc_load_config();
    rc_require_local_if_configured($cfg);

    $dbReady = false;
    $pdo = null;
    $dbError = null;
    try {
        // Try connect (and create DB if config exists). If no config, try defaults but don't force-create unless setup.
        if (rc_configured()) {
            require_once __DIR__ . '/lib/db.php';
            $pdo = rc_pdo($cfg, true);
            rc_db_init($pdo);
            $dbReady = true;
        }
    } catch (Throwable $e) {
        $dbError = $e->getMessage();
    }

    if ($requireSetup && (!$dbReady || !$pdo)) {
        rc_err('Setup required. Open setup.php to configure the database.', 503, [
            'setup' => true,
            'dbError' => $dbError,
        ]);
    }

    return ['cfg' => $cfg, 'pdo' => $pdo, 'dbReady' => $dbReady, 'dbError' => $dbError];
}

function rc_require_method(string ...$methods): void {
    $m = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    foreach ($methods as $allowed) {
        if ($m === strtoupper($allowed)) return;
    }
    rc_err('Method not allowed.', 405);
}

function rc_action(): string {
    $a = $_GET['action'] ?? $_POST['action'] ?? '';
    $a = trim((string) $a);
    if ($a === '') $a = 'status';
    return preg_replace('/[^a-z0-9_]/i', '', $a);
}

$action = rc_action();

// Setup-status endpoint is allowed without DB.
if ($action === 'setup_status') {
    $cfg = rc_load_config();
    rc_require_local_if_configured($cfg);
    $configured = rc_configured();
    $dbReady = false;
    $dbError = null;
    if ($configured) {
        try {
            require_once __DIR__ . '/lib/db.php';
            $pdo = rc_pdo($cfg, false);
            $pdo->query("SELECT 1");
            $dbReady = true;
        } catch (Throwable $e) {
            $dbError = $e->getMessage();
        }
    }
    rc_ok([
        'configured' => $configured,
        'dbReady' => $dbReady,
        'dbError' => $dbError,
        'config' => [
            'db_host' => $cfg['db_host'],
            'db_port' => $cfg['db_port'],
            'db_name' => $cfg['db_name'],
            'db_user' => $cfg['db_user'],
            'local_only' => (bool) $cfg['local_only'],
        ],
    ]);
}

if ($action === 'setup_save') {
    rc_require_method('POST');
    $cfg = rc_load_config();
    rc_require_local_if_configured($cfg);
    $body = rc_json_input();
    $new = $cfg;
    $new['db_host'] = rc_safe_str($body['db_host'] ?? $cfg['db_host'], 120) ?: '127.0.0.1';
    $new['db_port'] = (int) ($body['db_port'] ?? $cfg['db_port']);
    if ($new['db_port'] <= 0 || $new['db_port'] > 65535) $new['db_port'] = 3306;
    $new['db_name'] = rc_safe_str($body['db_name'] ?? $cfg['db_name'], 64) ?: 'router_control';
    // Basic DB name safety
    if (!preg_match('/^[A-Za-z0-9_]+$/', $new['db_name'])) {
        rc_err('Database name may only contain letters, numbers, and underscores.');
    }
    $new['db_user'] = rc_safe_str($body['db_user'] ?? $cfg['db_user'], 120);
    if (array_key_exists('db_pass', $body)) $new['db_pass'] = (string) $body['db_pass'];
    $new['local_only'] = array_key_exists('local_only', $body) ? (bool) $body['local_only'] : (bool) $cfg['local_only'];

    try {
        require_once __DIR__ . '/lib/db.php';
        $pdo = rc_pdo($new, true);
        rc_db_init($pdo);
        rc_save_config($new);
        rc_db_log($pdo, 'info', 'setup_saved', 'Database configured and initialized.');
        rc_ok(['message' => 'Setup saved. Database is ready.', 'config' => [
            'db_host' => $new['db_host'],
            'db_port' => $new['db_port'],
            'db_name' => $new['db_name'],
            'db_user' => $new['db_user'],
            'local_only' => (bool) $new['local_only'],
        ]]);
    } catch (Throwable $e) {
        rc_err('Could not connect/create the database: ' . $e->getMessage(), 400);
    }
}

// All other actions require DB ready.
$boot = rc_bootstrap(true);
$pdo = $boot['pdo'];
$cfg = $boot['cfg'];

require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/network.php';
require_once __DIR__ . '/lib/router.php';
require_once __DIR__ . '/lib/timers.php';

function rc_run_timers_safely(PDO $pdo): void {
    try {
        rc_run_due_timers($pdo, 20);
    } catch (Throwable $e) {
        // Don't break the main request because of a timer execution issue; it is logged per-timer.
        error_log('[router-control] timer run error: ' . $e->getMessage());
    }
}

try {
    switch ($action) {
        case 'status': {
            rc_require_method('GET');
            rc_run_timers_safely($pdo);
            $config = rc_get_config($pdo);
            $lastSync = rc_setting_get($pdo, 'lastSync', null);
            $lastError = rc_setting_get($pdo, 'lastError', null);
            $deviceCount = (int) $pdo->query("SELECT COUNT(*) FROM devices")->fetchColumn();
            $timerCount = (int) $pdo->query("SELECT COUNT(*) FROM timers WHERE status='pending'")->fetchColumn();
            $blockedCount = (int) $pdo->query("SELECT COUNT(*) FROM devices WHERE blocked=1")->fetchColumn();
            $onlineCount = (int) $pdo->query("SELECT COUNT(*) FROM devices WHERE online=1")->fetchColumn();
            rc_ok([
                'mode' => $config['mode'],
                'routerUrl' => $config['routerUrl'],
                'siteName' => $config['siteName'],
                'lastSync' => $lastSync ? rc_sql_to_iso($lastSync) : null,
                'lastError' => $lastError ?: null,
                'deviceCount' => $deviceCount,
                'timerCount' => $timerCount,
                'blockedCount' => $blockedCount,
                'onlineCount' => $onlineCount,
                'network' => rc_detect_network_info(),
                'serverTime' => rc_now_iso(),
            ]);
        }

        case 'config_get': {
            rc_require_method('GET');
            $config = rc_get_config($pdo);
            rc_ok(['config' => rc_public_config($config)]);
        }

        case 'config_save': {
            rc_require_method('POST');
            $body = rc_json_input();
            $config = rc_get_config($pdo);

            $mode = isset($body['mode']) ? strtolower(trim((string) $body['mode'])) : $config['mode'];
            if (!in_array($mode, ['local', 'demo', 'mikrotik', 'tozed'], true)) {
                rc_err('Mode must be "local", "demo", "mikrotik", or "tozed".');
            }

            $routerUrl = array_key_exists('routerUrl', $body) ? rc_safe_str($body['routerUrl'], 255) : $config['routerUrl'];
            $username = array_key_exists('username', $body) ? rc_safe_str($body['username'], 120) : $config['username'];
            $password = $config['password'];
            if (array_key_exists('password', $body)) {
                $p = (string) $body['password'];
                if ($p !== '') $password = $p; // blank means keep existing
            }
            $allowSelfBlock = array_key_exists('allowSelfBlock', $body) ? ((bool) $body['allowSelfBlock']) : (bool) $config['allowSelfBlock'];
            $siteName = array_key_exists('siteName', $body) ? rc_safe_str($body['siteName'], 80) : $config['siteName'];
            if ($siteName === '') $siteName = 'My Network';

            rc_setting_set($pdo, 'mode', $mode);
            rc_setting_set($pdo, 'routerUrl', $routerUrl);
            rc_setting_set($pdo, 'username', $username);
            rc_setting_set($pdo, 'password', $password);
            rc_setting_set($pdo, 'allowSelfBlock', $allowSelfBlock ? '1' : '0');
            rc_setting_set($pdo, 'siteName', $siteName);
            rc_setting_set($pdo, 'setupComplete', '1');

            rc_db_log($pdo, 'info', 'config_changed', "Settings updated (mode: {$mode}).");

            if ($mode === 'demo') {
                rc_ensure_demo_seed($pdo);
            }

            // Try refresh after config change (non-fatal)
            try { rc_refresh_devices($pdo); } catch (Throwable $e) { /* logged in refresh */ }

            $config = rc_get_config($pdo);
            rc_ok(['config' => rc_public_config($config)]);
        }

        case 'test_router': {
            rc_require_method('POST');
            $config = rc_get_config($pdo);
            if ($config['mode'] === 'local') {
                $net = rc_detect_network_info();
                rc_ok([
                    'message' => 'Local network mode is active. Real devices are read from this PC’s ARP table.',
                    'mode' => 'local',
                    'info' => $net,
                ]);
            }
            if ($config['mode'] === 'demo') {
                rc_ok(['message' => 'Demo mode is active. No router connection needed.', 'mode' => 'demo']);
            }
            if ($config['mode'] === 'tozed') {
                $adapter = new TozedAdapter($config);
                $info = $adapter->testConnection();
                rc_ok(['message' => 'Connected to Tozed router.', 'info' => $info]);
            }
            $adapter = new MikrotikAdapter($config);
            $info = $adapter->testConnection();
            rc_ok(['message' => 'Connected to MikroTik router.', 'info' => $info]);
        }

        case 'devices': {
            rc_require_method('GET');
            rc_run_timers_safely($pdo);
            $config = rc_get_config($pdo);
            $devices = [];
            if ($config['mode'] === 'demo') {
                rc_ensure_demo_seed($pdo);
                $devices = rc_list_devices($pdo);
            } else {
                $devices = rc_refresh_devices($pdo);
            }
            rc_ok(['devices' => $devices, 'serverTime' => rc_now_iso()]);
        }

        case 'devices_refresh': {
            rc_require_method('POST');
            rc_run_timers_safely($pdo);
            $config = rc_get_config($pdo);
            if ($config['mode'] === 'demo') {
                rc_ensure_demo_seed($pdo);
                $devices = rc_list_devices($pdo);
                rc_setting_set($pdo, 'lastSync', rc_now_sql());
                rc_ok(['devices' => $devices, 'serverTime' => rc_now_iso()]);
            }
            $devices = rc_refresh_devices($pdo);
            rc_ok(['devices' => $devices, 'serverTime' => rc_now_iso()]);
        }

        case 'device_block': {
            rc_require_method('POST');
            rc_run_timers_safely($pdo);
            $body = rc_json_input();
            $idsIn = $body['ids'] ?? null;
            if (is_array($idsIn)) {
                $ids = array_values(array_filter(array_map(fn($v) => rc_safe_str((string)$v, 128), $idsIn), fn($v) => $v !== ''));
            } else {
                $one = rc_safe_str($body['id'] ?? '', 128);
                $ids = $one !== '' ? [$one] : [];
            }
            if (empty($ids)) rc_err('Device id is required.');
            $reason = rc_safe_str($body['reason'] ?? 'manual', 255);
            $minutes = $body['minutes'] ?? null;
            $minutesVal = null;
            if ($minutes !== null && $minutes !== '') {
                $minutesVal = (int) $minutes;
                if ($minutesVal <= 0 || $minutesVal > 525600) rc_err('Minutes must be between 1 and 525600.');
            }

            $device = null;
            $timer = null;
            foreach ($ids as $id) {
                $device = rc_set_device_blocked($pdo, $id, true, $reason, 'manual');
                if ($minutesVal) {
                    rc_cancel_pending_timers_for_device($pdo, $id, 'unblock');
                    $runAtIso = gmdate('Y-m-d\TH:i:s\Z', time() + ($minutesVal * 60));
                    $timer = rc_schedule_timer($pdo, $id, 'unblock', $runAtIso, "Auto-unblock after {$minutesVal} min" . ($reason && $reason !== 'manual' ? " ({$reason})" : ''));
                } else {
                    rc_cancel_pending_timers_for_device($pdo, $id, 'unblock');
                }
            }

            rc_ok(['device' => $device, 'timer' => $timer, 'ids' => $ids]);
        }

        case 'device_unblock': {
            rc_require_method('POST');
            rc_run_timers_safely($pdo);
            $body = rc_json_input();
            $idsIn = $body['ids'] ?? null;
            if (is_array($idsIn)) {
                $ids = array_values(array_filter(array_map(fn($v) => rc_safe_str((string)$v, 128), $idsIn), fn($v) => $v !== ''));
            } else {
                $one = rc_safe_str($body['id'] ?? '', 128);
                $ids = $one !== '' ? [$one] : [];
            }
            if (empty($ids)) rc_err('Device id is required.');
            $reason = rc_safe_str($body['reason'] ?? 'manual', 255);

            $device = null;
            foreach ($ids as $id) {
                $device = rc_set_device_blocked($pdo, $id, false, $reason, 'manual');
                rc_cancel_pending_timers_for_device($pdo, $id, 'unblock');
            }
            rc_ok(['device' => $device, 'ids' => $ids]);
        }

        case 'device_rename': {
            rc_require_method('POST');
            $body = rc_json_input();
            $id = rc_safe_str($body['id'] ?? '', 128);
            $name = rc_safe_str($body['name'] ?? '', 190);
            if ($id === '' || $name === '') rc_err('Device id and name are required.');
            $stmt = $pdo->prepare("UPDATE devices SET name=:name WHERE id=:id");
            $stmt->execute([':name' => $name, ':id' => $id]);
            if ($stmt->rowCount() === 0) {
                // ensure it exists
                $exists = rc_get_device($pdo, $id);
                if (!$exists) rc_err('Device not found.', 404);
            }
            rc_db_log($pdo, 'info', 'device_renamed', "Renamed device to \"{$name}\"", $id);
            rc_ok(['device' => rc_get_device($pdo, $id)]);
        }

        case 'device_delete': {
            rc_require_method('POST');
            $body = rc_json_input();
            $id = rc_safe_str($body['id'] ?? '', 128);
            if ($id === '') rc_err('Device id is required.');
            $device = rc_get_device($pdo, $id);
            if (!$device) rc_err('Device not found.', 404);

            $routerError = null;
            try {
                rc_router_forget_device($pdo, $device);
            } catch (Throwable $e) {
                $routerError = $e->getMessage();
                rc_db_log($pdo, 'error', 'router_forget_failed', 'Router forget failed for ' . ($device['name'] ?: $id) . ': ' . $e->getMessage(), $id);
            }

            $stmt = $pdo->prepare("DELETE FROM timers WHERE device_id = :id");
            $stmt->execute([':id' => $id]);
            $stmt = $pdo->prepare("DELETE FROM devices WHERE id = :id");
            $stmt->execute([':id' => $id]);

            rc_db_log($pdo, 'info', 'device_deleted', 'Removed device "' . ($device['name'] ?: $id) . '" from the list' . ($routerError ? ' (router rule removal failed)' : ' and router rules') . '.', $id);
            rc_ok(['deleted' => true, 'id' => $id, 'routerError' => $routerError]);
        }

        case 'devices_delete': {
            rc_require_method('POST');
            $body = rc_json_input();
            $ids = $body['ids'] ?? [];
            if (!is_array($ids) || empty($ids)) rc_err('ids array is required.');
            $ids = array_values(array_filter(array_map(fn($v) => rc_safe_str((string)$v, 128), $ids), fn($v) => $v !== ''));
            if (empty($ids)) rc_err('No valid device ids provided.');

            $deleted = 0;
            $routerErrors = [];
            $delTimers = $pdo->prepare("DELETE FROM timers WHERE device_id = :id");
            $delDevice = $pdo->prepare("DELETE FROM devices WHERE id = :id");
            foreach ($ids as $id) {
                $device = rc_get_device($pdo, $id);
                if (!$device) continue;
                try {
                    rc_router_forget_device($pdo, $device);
                } catch (Throwable $e) {
                    $routerErrors[] = ($device['name'] ?: $id) . ': ' . $e->getMessage();
                }
                $delTimers->execute([':id' => $id]);
                $delDevice->execute([':id' => $id]);
                $deleted++;
            }
            rc_db_log($pdo, 'info', 'devices_deleted', "Removed {$deleted} device(s) from the list/router rules.");
            rc_ok(['deleted' => $deleted, 'ids' => $ids, 'routerErrors' => $routerErrors]);
        }

        case 'timers': {
            rc_require_method('GET');
            rc_run_timers_safely($pdo);
            rc_ok(['timers' => rc_list_timers($pdo, 300), 'serverTime' => rc_now_iso()]);
        }

        case 'timer_create': {
            rc_require_method('POST');
            rc_run_timers_safely($pdo);
            $body = rc_json_input();
            $idsIn = $body['ids'] ?? null;
            if (is_array($idsIn)) {
                $ids = array_values(array_filter(array_map(fn($v) => rc_safe_str((string)$v, 128), $idsIn), fn($v) => $v !== ''));
            } else {
                $one = rc_safe_str($body['deviceId'] ?? $body['device_id'] ?? '', 128);
                $ids = $one !== '' ? [$one] : [];
            }
            if (empty($ids)) rc_err('Device id is required.');
            $actionType = strtolower(rc_safe_str($body['action'] ?? '', 16));
            $runAtIso = rc_safe_str($body['runAt'] ?? $body['run_at'] ?? '', 64);
            $reason = rc_safe_str($body['reason'] ?? '', 255);
            if (!in_array($actionType, ['block', 'unblock'], true)) rc_err('action must be block or unblock.');
            $runAt = rc_parse_client_iso_to_utc_sql($runAtIso);
            if ($runAt === null) rc_err('Invalid runAt. Use an ISO datetime like 2026-01-01T18:30:00Z or 2026-01-01T18:30.');
            $runTs = strtotime($runAt . ' UTC');
            if ($runTs === false) rc_err('Invalid runAt.');
            if ($runTs < (time() - 30)) rc_err('runAt must be in the future.');

            $device = rc_get_device($pdo, $ids[0]);
            if (!$device) rc_err('Device not found.', 404);
            $config = rc_get_config($pdo);
            if ($actionType === 'block' && empty($config['allowSelfBlock']) && rc_is_self_device($device)) {
                rc_err('Refusing to schedule a block for the device running this app (this PC). Enable "Allow blocking this PC" in Settings to override.');
            }

            if ($actionType === 'unblock') {
                foreach ($ids as $did) rc_cancel_pending_timers_for_device($pdo, $did, 'unblock');
            }

            $lastTimer = null;
            foreach ($ids as $did) {
                $lastTimer = rc_schedule_timer($pdo, $did, $actionType, $runAtIso, $reason ?: 'scheduled');
            }
            rc_ok(['timer' => $lastTimer, 'ids' => $ids]);
        }

        case 'timer_cancel': {
            rc_require_method('POST');
            $body = rc_json_input();
            $id = rc_safe_str($body['id'] ?? ($_GET['id'] ?? ''), 64);
            if ($id === '') rc_err('Timer id is required.');
            $timer = rc_cancel_timer($pdo, $id);
            if (!$timer) rc_err('Timer not found.', 404);
            rc_ok(['timer' => $timer]);
        }

        case 'timer_delete': {
            rc_require_method('POST');
            $body = rc_json_input();
            $id = rc_safe_str($body['id'] ?? '', 64);
            if ($id === '') rc_err('Timer id is required.');
            $stmt = $pdo->prepare("SELECT id, device_id FROM timers WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch();
            if (!$row) rc_err('Timer not found.', 404);
            $del = $pdo->prepare("DELETE FROM timers WHERE id = :id");
            $del->execute([':id' => $id]);
            rc_db_log($pdo, 'info', 'timer_deleted', "Deleted timer {$id}.", $row['device_id'] ?? null, $id);
            rc_ok(['deleted' => true, 'id' => $id]);
        }

        case 'timers_delete': {
            rc_require_method('POST');
            $body = rc_json_input();
            $ids = $body['ids'] ?? [];
            if (!is_array($ids) || empty($ids)) rc_err('ids array is required.');
            $ids = array_values(array_filter(array_map(fn($v) => rc_safe_str((string)$v, 64), $ids), fn($v) => $v !== ''));
            if (empty($ids)) rc_err('No valid timer ids provided.');
            $del = $pdo->prepare("DELETE FROM timers WHERE id = :id");
            $deleted = 0;
            foreach ($ids as $id) {
                $del->execute([':id' => $id]);
                $deleted += $del->rowCount();
            }
            rc_db_log($pdo, 'info', 'timers_deleted', "Deleted {$deleted} timer(s).");
            rc_ok(['deleted' => $deleted, 'ids' => $ids]);
        }

        case 'logs': {
            rc_require_method('GET');
            $limit = (int) ($_GET['limit'] ?? 200);
            $limit = max(1, min(1000, $limit));
            $stmt = $pdo->query("SELECT * FROM logs ORDER BY id DESC LIMIT " . (int) $limit);
            $rows = $stmt->fetchAll();
            $logs = array_map(function ($r) {
                return [
                    'id' => (int) $r['id'],
                    'at' => rc_sql_to_iso($r['at']),
                    'level' => $r['level'],
                    'event' => $r['event'],
                    'message' => $r['message'],
                    'deviceId' => $r['device_id'],
                    'timerId' => $r['timer_id'],
                ];
            }, $rows);
            rc_ok(['logs' => $logs]);
        }

        case 'network_info': {
            rc_require_method('GET');
            rc_ok([
                'network' => rc_detect_network_info(),
                'arpDeviceCount' => count(rc_scan_arp_devices()),
            ]);
        }

        case 'network_scan': {
            rc_require_method('POST');
            $info = rc_detect_network_info();
            $pinged = rc_ping_sweep($info);
            $devices = rc_refresh_devices($pdo);
            rc_setting_set($pdo, 'lastSync', rc_now_sql());
            rc_ok([
                'network' => $info,
                'pinged' => $pinged,
                'devices' => $devices,
                'serverTime' => rc_now_iso(),
            ]);
        }

        case 'router_info': {
            rc_require_method('GET');
            $config = rc_get_config($pdo);
            if ($config['mode'] !== 'tozed') {
                rc_ok(['supported' => false, 'mode' => $config['mode'], 'message' => 'Router info is available in Tozed mode.']);
            }
            $adapter = new TozedAdapter($config);
            $info = $adapter->getRouterInfo();
            rc_ok(['supported' => true, 'info' => $info]);
        }

        case 'router_reboot': {
            rc_require_method('POST');
            $config = rc_get_config($pdo);
            if ($config['mode'] !== 'tozed') rc_err('Router reboot is available only in Tozed mode.');
            $adapter = new TozedAdapter($config);
            $resp = $adapter->reboot();
            rc_db_log($pdo, 'info', 'router_reboot', 'Router reboot requested from dashboard.');
            rc_ok(['message' => 'Reboot command sent to router.', 'response' => $resp]);
        }

        case 'run_timers': {
            // Can be called by UI poller or Windows Task Scheduler.
            rc_require_method('POST', 'GET');
            $ran = rc_run_due_timers($pdo, 50);
            rc_ok(['ran' => $ran, 'count' => count($ran), 'serverTime' => rc_now_iso()]);
        }

        default:
            rc_err('Unknown action: ' . $action, 404);
    }
} catch (InvalidArgumentException $e) {
    rc_err($e->getMessage(), 400);
} catch (Throwable $e) {
    error_log('[router-control] API error: ' . $e->getMessage());
    rc_err($e->getMessage(), 500);
}
