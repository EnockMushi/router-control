<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/network.php';
require_once __DIR__ . '/adapters/DemoAdapter.php';
require_once __DIR__ . '/adapters/LocalNetworkAdapter.php';
require_once __DIR__ . '/adapters/MikrotikAdapter.php';
require_once __DIR__ . '/adapters/TozedAdapter.php';

function rc_get_config(PDO $pdo): array {
    $s = rc_settings_get_all($pdo);
    $mode = $s['mode'] ?? 'local';
    $routerUrl = $s['routerUrl'] ?? 'http://192.168.1.1';

    // Local mode should always show the actual detected gateway, even on upgrades
    // from older installs that still store a placeholder router URL.
    if ($mode === 'local') {
        $net = rc_detect_network_info();
        if (!empty($net['routerUrl'])) {
            $stored = trim((string) $routerUrl);
            $isPlaceholder = $stored === ''
                || strpos($stored, '192.168.88.1') !== false
                || strpos($stored, '192.168.1.1') !== false;
            if ($isPlaceholder) $routerUrl = $net['routerUrl'];
        }
    }

    return [
        'mode' => $mode,
        'routerUrl' => $routerUrl,
        'username' => $s['username'] ?? 'admin',
        'password' => $s['password'] ?? '',
        'allowSelfBlock' => ($s['allowSelfBlock'] ?? '0') === '1',
        'siteName' => $s['siteName'] ?? 'My Network',
        'setupComplete' => ($s['setupComplete'] ?? '0') === '1',
    ];
}

function rc_public_config(array $config): array {
    return [
        'mode' => $config['mode'],
        'routerUrl' => $config['routerUrl'],
        'username' => $config['username'],
        'hasPassword' => $config['password'] !== '',
        'allowSelfBlock' => (bool) $config['allowSelfBlock'],
        'siteName' => $config['siteName'],
        'setupComplete' => (bool) $config['setupComplete'],
    ];
}

function rc_get_adapter(PDO $pdo) {
    $config = rc_get_config($pdo);
    if ($config['mode'] === 'mikrotik') {
        return new MikrotikAdapter($config);
    }
    if ($config['mode'] === 'tozed') {
        return new TozedAdapter($config);
    }
    if ($config['mode'] === 'local') {
        return new LocalNetworkAdapter();
    }
    return new DemoAdapter($pdo);
}

function rc_is_self_device(array $device): bool {
    $clientIp = rc_client_ip();
    if ($clientIp && !empty($device['ip']) && $clientIp === $device['ip']) return true;
    // Also check common localhost cases where client is ::1 and device ip is 127.0.0.1 (rare for router device records)
    if ($clientIp === '::1' && !empty($device['ip']) && $device['ip'] === '127.0.0.1') return true;

    // Best-effort MAC match on Windows (works on the machine running WAMP).
    $mac = rc_normalize_mac($device['mac'] ?? '');
    if ($mac) {
        $localMacs = rc_local_mac_addresses();
        if (isset($localMacs[$mac])) return true;
    }
    return false;
}

function rc_merge_devices(PDO $pdo, array $remoteDevices, string $mode): array {
    // Map existing by id
    $existing = [];
    foreach ($pdo->query("SELECT * FROM devices")->fetchAll() as $row) {
        $existing[$row['id']] = $row;
    }

    $seen = [];
    $now = rc_now_sql();
    $upsert = $pdo->prepare("INSERT INTO devices
        (id, name, hostname, mac, ip, type, online, blocked, blocked_reason, blocked_at, first_seen, last_seen, raw_json)
        VALUES (:id,:name,:hostname,:mac,:ip,:type,:online,:blocked,:blocked_reason,:blocked_at,:first_seen,:last_seen,:raw_json)
        ON DUPLICATE KEY UPDATE
            name = VALUES(name),
            hostname = VALUES(hostname),
            mac = VALUES(mac),
            ip = VALUES(ip),
            type = VALUES(type),
            online = VALUES(online),
            blocked = VALUES(blocked),
            last_seen = VALUES(last_seen),
            raw_json = VALUES(raw_json)");

    foreach ($remoteDevices as $d) {
        $id = (string) ($d['id'] ?? '');
        $mac = rc_normalize_mac($d['mac'] ?? '');
        $ip = (string) ($d['ip'] ?? '');
        if ($id === '') $id = $mac ?: $ip;
        if ($id === '') continue;
        $seen[$id] = true;

        $prev = $existing[$id] ?? null;
        $remoteName = rc_safe_str($d['name'] ?? '', 190);
        $hostname = rc_safe_str($d['hostname'] ?? ($prev['hostname'] ?? ''), 190);
        $name = $remoteName ?: ($prev['name'] ?? $hostname ?: $id);
        $type = rc_safe_str($d['type'] ?? ($prev['type'] ?? rc_guess_device_type($name ?: $hostname)), 32);
        $online = !empty($d['online']) ? 1 : 0;
        $blocked = !empty($d['blocked']) ? 1 : 0;

        // Prefer a real hostname over a raw IP/MAC name.
        $remoteHostname = rc_safe_str($d['hostname'] ?? '', 190);
        if ($remoteHostname !== '' && $remoteHostname !== '*') {
            $hostname = $remoteHostname;
            if ($name === '' || $name === $ip || $name === $mac || $name === $id) {
                $name = $remoteHostname;
            }
        }

        // Preserve manual name if user renamed (custom name not equal to hostname/ip/mac/id).
        if ($prev && !empty($prev['name'])) {
            $prevName = (string) $prev['name'];
            $looksGeneric = (
                $prevName === ($prev['hostname'] ?? '') ||
                $prevName === ($prev['mac'] ?? '') ||
                $prevName === ($prev['ip'] ?? '') ||
                $prevName === $prev['id'] ||
                filter_var($prevName, FILTER_VALIDATE_IP) !== false
            );
            $remoteIsBetter = ($remoteHostname !== '' && $remoteHostname !== '*' && $looksGeneric);
            if (!$looksGeneric && !$remoteIsBetter) {
                $name = $prevName;
            }
        }

        $upsert->execute([
            ':id' => $id,
            ':name' => $name,
            ':hostname' => $hostname,
            ':mac' => $mac,
            ':ip' => $ip,
            ':type' => $type ?: 'device',
            ':online' => $online,
            ':blocked' => $blocked,
            ':blocked_reason' => $blocked ? ($prev['blocked_reason'] ?? null) : null,
            ':blocked_at' => $blocked ? ($prev['blocked_at'] ?? $now) : null,
            ':first_seen' => $prev['first_seen'] ?? $now,
            ':last_seen' => $now,
            ':raw_json' => json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
    }

    // Mark missing devices as offline (but keep them)
    if (!empty($seen)) {
        $ids = array_keys($seen);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("UPDATE devices SET online = 0 WHERE id NOT IN ($placeholders)");
        $stmt->execute($ids);
    }

    // Return merged list
    return rc_list_devices($pdo);
}

function rc_device_display_name(array $r): string {
    $name = trim((string)($r['name'] ?? ''));
    $hostname = trim((string)($r['hostname'] ?? ''));
    $id = trim((string)($r['id'] ?? ''));
    $mac = rc_normalize_mac($r['mac'] ?? '');
    $ip = trim((string)($r['ip'] ?? ''));
    $isGeneric = function(string $v) use ($id,$mac,$ip): bool {
        $v = trim($v);
        if ($v === '' || $v === '*' ) return true;
        if ($v === $id || $v === $mac || $v === $ip) return true;
        if (filter_var($v, FILTER_VALIDATE_IP)) return true;
        return false;
    };
    if (!$isGeneric($name)) return $name;
    if (!$isGeneric($hostname)) return $hostname;
    if ($ip !== '') return $ip;
    if ($mac !== '') return $mac;
    return $id !== '' ? $id : 'Unknown device';
}

function rc_device_group_key(array $r): string {
    $mac = rc_normalize_mac($r['mac'] ?? '');
    if ($mac !== '') return 'mac:' . $mac;
    $hostname = strtolower(trim((string)($r['hostname'] ?? '')));
    $name = strtolower(trim((string)($r['name'] ?? '')));
    $ip = trim((string)($r['ip'] ?? ''));
    if ($hostname !== '' && $hostname !== '*' && !filter_var($hostname, FILTER_VALIDATE_IP)) return 'host:' . $hostname;
    if ($name !== '' && !filter_var($name, FILTER_VALIDATE_IP)) return 'name:' . $name;
    if ($ip !== '') return 'ip:' . $ip;
    return 'id:' . trim((string)($r['id'] ?? ''));
}

function rc_list_devices(PDO $pdo): array {
    // Attach next pending timer (if any)
    $devices = $pdo->query("SELECT * FROM devices ORDER BY blocked DESC, online DESC, name ASC")->fetchAll();
    $timerStmt = $pdo->query("SELECT * FROM timers WHERE status = 'pending' ORDER BY run_at ASC");
    $timers = $timerStmt->fetchAll();
    $timerByDevice = [];
    foreach ($timers as $t) {
        $did = $t['device_id'];
        if (!isset($timerByDevice[$did])) $timerByDevice[$did] = $t;
    }

    // First pass: normalize rows
    $rows = [];
    foreach ($devices as $r) {
        $t = $timerByDevice[$r['id']] ?? null;
        $raw = [];
        if (!empty($r['raw_json'])) {
            $decoded = json_decode((string) $r['raw_json'], true);
            if (is_array($decoded)) $raw = $decoded;
        }
        $meta = (isset($raw['raw']) && is_array($raw['raw'])) ? $raw['raw'] : $raw;
        $rows[] = [
            'id' => $r['id'],
            'name' => rc_device_display_name($r),
            'hostname' => $r['hostname'] ?: '',
            'mac' => rc_normalize_mac($r['mac'] ?? ''),
            'ip' => $r['ip'] ?: '',
            'type' => $r['type'] ?: 'device',
            'online' => (bool) ((int) $r['online']),
            'blocked' => (bool) ((int) $r['blocked']),
            'blockedReason' => $r['blocked_reason'] ?: null,
            'blockedAt' => rc_sql_to_iso($r['blocked_at'] ?? null),
            'firstSeen' => rc_sql_to_iso($r['first_seen'] ?? null),
            'lastSeen' => rc_sql_to_iso($r['last_seen'] ?? null),
            'source' => $meta['source'] ?? ($raw['source'] ?? null),
            'vendor' => $meta['vendor'] ?? ($raw['vendor'] ?? null),
            'isRouter' => (bool) ($meta['isGateway'] ?? $raw['isGateway'] ?? false),
            'isThisPc' => (bool) ($meta['isThisPc'] ?? $raw['isThisPc'] ?? false),
            'activeTimer' => $t ? [
                'id' => $t['id'],
                'action' => $t['action'],
                'runAt' => rc_sql_to_iso($t['run_at']),
                'status' => $t['status'],
                'reason' => $t['reason'] ?: null,
            ] : null,
            '_rawName' => (string)($r['name'] ?? ''),
        ];
    }

    // Second pass: group duplicates (same MAC OR same real hostname/name) into one logical device
    $groups = [];
    $order = [];
    foreach ($rows as $row) {
        $mac = $row['mac'];
        $hostKey = '';
        $hostname = strtolower(trim((string)$row['hostname']));
        $nameKey = strtolower(trim((string)$row['name']));
        if ($hostname !== '' && $hostname !== '*' && !filter_var($hostname, FILTER_VALIDATE_IP)) $hostKey = 'host:' . $hostname;
        else if ($nameKey !== '' && !filter_var($nameKey, FILTER_VALIDATE_IP) && $nameKey !== strtolower($row['id'])) $hostKey = 'name:' . $nameKey;

        $gid = null;
        if ($mac !== '' && isset($groups['mac:' . $mac])) $gid = 'mac:' . $mac;
        if ($gid === null && $hostKey !== '' && isset($groups[$hostKey])) $gid = $hostKey;
        // also try to find a group that already contains this mac
        if ($gid === null && $mac !== '') {
            foreach ($groups as $k => $g) {
                foreach (($g['macs'] ?? []) as $m) { if ($m === $mac) { $gid = $k; break 2; } }
            }
        }
        // merge by same real hostname/name group even if MAC differs (same device, multiple interfaces/MAC randomization)
        if ($gid === null && $hostKey !== '') {
            foreach ($groups as $k => $g) {
                $gHost = strtolower(trim((string)($g['hostname'] ?? '')));
                $gName = strtolower(trim((string)($g['name'] ?? '')));
                $gHostKey = '';
                if ($gHost !== '' && $gHost !== '*' && !filter_var($gHost, FILTER_VALIDATE_IP)) $gHostKey = 'host:' . $gHost;
                else if ($gName !== '' && !filter_var($gName, FILTER_VALIDATE_IP)) $gHostKey = 'name:' . $gName;
                if ($gHostKey !== '' && $gHostKey === $hostKey) { $gid = $k; break; }
            }
        }
        // merge gateway/router duplicates by same IP
        if ($gid === null) {
            $ip = trim((string)($row['ip'] ?? ''));
            $isRouter = !empty($row['isRouter']) || stripos((string)($row['name'] ?? ''), 'router') !== false || stripos((string)($row['hostname'] ?? ''), 'router') !== false;
            if ($ip !== '' && $isRouter) {
                foreach ($groups as $k => $g) {
                    $gIp = trim((string)($g['ip'] ?? ''));
                    $gIsRouter = !empty($g['isRouter']) || stripos((string)($g['name'] ?? ''), 'router') !== false || stripos((string)($g['hostname'] ?? ''), 'router') !== false;
                    if ($gIp !== '' && $gIp === $ip && $gIsRouter) { $gid = $k; break; }
                }
            }
        }
        if ($gid === null) {
            $gid = $mac !== '' ? ('mac:' . $mac) : ($hostKey !== '' ? $hostKey : ('id:' . $row['id']));
            $groups[$gid] = [
                'id' => $row['id'],
                'ids' => [],
                'name' => $row['name'],
                'hostname' => $row['hostname'],
                'mac' => $row['mac'],
                'macs' => [],
                'ip' => $row['ip'],
                'type' => $row['type'],
                'online' => false,
                'blocked' => false,
                'blockedReason' => null,
                'blockedAt' => null,
                'firstSeen' => $row['firstSeen'],
                'lastSeen' => $row['lastSeen'],
                'source' => $row['source'],
                'vendor' => $row['vendor'],
                'isRouter' => false,
                'isThisPc' => false,
                'activeTimer' => null,
                '_score' => -1,
            ];
            $order[] = $gid;
        }
        $g = &$groups[$gid];
        $g['ids'][] = $row['id'];
        if ($row['mac'] !== '' && !in_array($row['mac'], $g['macs'], true)) $g['macs'][] = $row['mac'];
        $g['online'] = $g['online'] || $row['online'];
        $g['blocked'] = $g['blocked'] || $row['blocked'];
        if ($g['blockedReason'] === null && $row['blockedReason']) $g['blockedReason'] = $row['blockedReason'];
        if ($row['blockedAt'] && (!$g['blockedAt'] || $row['blockedAt'] > $g['blockedAt'])) $g['blockedAt'] = $row['blockedAt'];
        if ($row['lastSeen'] && (!$g['lastSeen'] || $row['lastSeen'] > $g['lastSeen'])) $g['lastSeen'] = $row['lastSeen'];
        if ($row['firstSeen'] && (!$g['firstSeen'] || $row['firstSeen'] < $g['firstSeen'])) $g['firstSeen'] = $row['firstSeen'];
        $g['isRouter'] = $g['isRouter'] || $row['isRouter'];
        $g['isThisPc'] = $g['isThisPc'] || $row['isThisPc'];
        if (!$g['vendor'] && $row['vendor']) $g['vendor'] = $row['vendor'];
        if (!$g['hostname'] && $row['hostname']) $g['hostname'] = $row['hostname'];
        if (($g['ip'] === '' || $g['ip'] === null) && $row['ip']) $g['ip'] = $row['ip'];
        if (($g['type'] === 'device' || $g['type'] === '') && $row['type'] && $row['type'] !== 'device') $g['type'] = $row['type'];
        // prefer a better name
        $gName = (string)$g['name'];
        $rName = (string)$row['name'];
        $gGeneric = ($gName === '' || $gName === $g['id'] || $gName === $g['mac'] || $gName === $g['ip'] || filter_var($gName, FILTER_VALIDATE_IP));
        $rGeneric = ($rName === '' || $rName === $row['id'] || $rName === $row['mac'] || $rName === $row['ip'] || filter_var($rName, FILTER_VALIDATE_IP));
        if ($gGeneric && !$rGeneric) $g['name'] = $rName;
        // prefer representative id: one with IP, then online, then with mac
        $score = ($row['ip'] ? 4 : 0) + ($row['online'] ? 2 : 0) + ($row['mac'] ? 1 : 0);
        if ($score > $g['_score']) { $g['_score'] = $score; $g['id'] = $row['id']; $g['mac'] = $row['mac'] ?: $g['mac']; }
        // active timer: earliest pending
        if ($row['activeTimer']) {
            if (!$g['activeTimer'] || ($row['activeTimer']['runAt'] < $g['activeTimer']['runAt'])) $g['activeTimer'] = $row['activeTimer'];
        }
        unset($g);
    }

    $out = [];
    foreach ($order as $gid) {
        $g = $groups[$gid];
        unset($g['_score']);
        // keep macs unique and also expose primary mac
        $g['macs'] = array_values(array_unique(array_filter($g['macs'])));
        if ($g['mac'] === '' && !empty($g['macs'])) $g['mac'] = $g['macs'][0];
        $g['idCount'] = count(array_unique($g['ids']));
        $g['ids'] = array_values(array_unique($g['ids']));
        $out[] = $g;
    }
    return $out;
}

function rc_get_device(PDO $pdo, string $id): ?array {
    $stmt = $pdo->prepare("SELECT * FROM devices WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    $r = $stmt->fetch();
    if (!$r) return null;
    return [
        'id' => $r['id'],
        'name' => $r['name'] ?: ($r['hostname'] ?: $r['id']),
        'hostname' => $r['hostname'] ?: '',
        'mac' => rc_normalize_mac($r['mac'] ?? ''),
        'ip' => $r['ip'] ?: '',
        'type' => $r['type'] ?: 'device',
        'online' => (bool) ((int) $r['online']),
        'blocked' => (bool) ((int) $r['blocked']),
        'blockedReason' => $r['blocked_reason'] ?: null,
        'blockedAt' => rc_sql_to_iso($r['blocked_at'] ?? null),
        'firstSeen' => rc_sql_to_iso($r['first_seen'] ?? null),
        'lastSeen' => rc_sql_to_iso($r['last_seen'] ?? null),
    ];
}

function rc_refresh_devices(PDO $pdo): array {
    $config = rc_get_config($pdo);
    $adapter = rc_get_adapter($pdo);

    try {
        $remote = $adapter->listDevices();
        if (!is_array($remote)) $remote = [];
        $devices = rc_merge_devices($pdo, $remote, $config['mode']);
        rc_setting_set($pdo, 'lastSync', rc_now_sql());
        rc_setting_set($pdo, 'lastError', '');
        return $devices;
    } catch (Throwable $e) {
        rc_setting_set($pdo, 'lastError', $e->getMessage());
        rc_db_log($pdo, 'error', 'refresh_failed', $e->getMessage());
        // Return cached devices
        return rc_list_devices($pdo);
    }
}

function rc_set_device_blocked(PDO $pdo, string $deviceId, bool $blocked, string $reason = null, string $source = 'manual'): array {
    $config = rc_get_config($pdo);
    $device = rc_get_device($pdo, $deviceId);
    if (!$device) {
        throw new RuntimeException('Device not found.');
    }

    if ($blocked && empty($config['allowSelfBlock']) && rc_is_self_device($device)) {
        throw new RuntimeException('Refusing to block the device running this app (this PC). Enable "Allow blocking this PC" in Settings to override.');
    }

    $adapter = rc_get_adapter($pdo);

    // Apply on router (or no-op in demo)
    $adapter->setBlocked($device, $blocked);

    $stmt = $pdo->prepare("UPDATE devices SET blocked = :b, blocked_reason = :reason, blocked_at = :at WHERE id = :id");
    $stmt->execute([
        ':b' => $blocked ? 1 : 0,
        ':reason' => $blocked ? ($reason ?: $source) : null,
        ':at' => $blocked ? rc_now_sql() : null,
        ':id' => $deviceId,
    ]);

    rc_db_log(
        $pdo,
        'info',
        $blocked ? 'device_blocked' : 'device_unblocked',
        ($blocked ? 'Blocked ' : 'Unblocked ') . ($device['name'] ?: $deviceId) . ($device['ip'] ? " ({$device['ip']})" : ''),
        $deviceId,
        null,
        ['source' => $source, 'reason' => $reason]
    );

    $fresh = rc_get_device($pdo, $deviceId);
    if (!$fresh) throw new RuntimeException('Device not found after update.');
    return $fresh;
}

function rc_ensure_demo_seed(PDO $pdo): void {
    $count = (int) $pdo->query("SELECT COUNT(*) FROM devices")->fetchColumn();
    if ($count === 0) {
        rc_db_seed_demo_devices($pdo);
        rc_db_log($pdo, 'info', 'demo_seed', 'Seeded demo devices.');
    }
}

function rc_router_forget_device(PDO $pdo, array $device): void {
    $config = rc_get_config($pdo);
    if (($config['mode'] ?? '') !== 'tozed') return;
    $mac = rc_normalize_mac($device['mac'] ?? '');
    if ($mac === '') return;

    $adapter = new TozedAdapter($config);
    // Remove any MAC filter rule for this device on the router (forget/unblock).
    $adapter->setBlocked(['mac' => $mac, 'name' => $device['name'] ?? $mac], false);
}
