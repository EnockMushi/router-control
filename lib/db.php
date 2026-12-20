<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function rc_pdo(array $cfg = null, bool $createDb = false): PDO {
    $cfg = $cfg ?: rc_load_config();
    $host = $cfg['db_host'] ?? '127.0.0.1';
    $port = (int) ($cfg['db_port'] ?? 3306);
    $name = $cfg['db_name'] ?? 'router_control';
    $user = $cfg['db_user'] ?? 'root';
    $pass = $cfg['db_pass'] ?? '';

    $dsnDb = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
    $dsnNoDb = "mysql:host={$host};port={$port};charset=utf8mb4";

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    if ($createDb) {
        $pdo0 = new PDO($dsnNoDb, $user, $pass, $options);
        $safeName = str_replace('`', '``', $name);
        $pdo0->exec("CREATE DATABASE IF NOT EXISTS `{$safeName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    return new PDO($dsnDb, $user, $pass, $options);
}

function rc_db_init(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        `key` VARCHAR(64) NOT NULL PRIMARY KEY,
        `value` TEXT NULL,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS devices (
        `id` VARCHAR(128) NOT NULL PRIMARY KEY,
        `name` VARCHAR(190) NULL,
        `hostname` VARCHAR(190) NULL,
        `mac` VARCHAR(32) NULL,
        `ip` VARCHAR(64) NULL,
        `type` VARCHAR(32) NULL,
        `online` TINYINT(1) NOT NULL DEFAULT 0,
        `blocked` TINYINT(1) NOT NULL DEFAULT 0,
        `blocked_reason` VARCHAR(255) NULL,
        `blocked_at` DATETIME NULL,
        `first_seen` DATETIME NULL,
        `last_seen` DATETIME NULL,
        `raw_json` MEDIUMTEXT NULL,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_mac (`mac`),
        INDEX idx_ip (`ip`),
        INDEX idx_online (`online`),
        INDEX idx_blocked (`blocked`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS timers (
        `id` VARCHAR(64) NOT NULL PRIMARY KEY,
        `device_id` VARCHAR(128) NOT NULL,
        `device_name` VARCHAR(190) NULL,
        `action` VARCHAR(16) NOT NULL, -- block|unblock
        `run_at` DATETIME NOT NULL,
        `reason` VARCHAR(255) NULL,
        `status` VARCHAR(16) NOT NULL DEFAULT 'pending', -- pending|running|done|failed|cancelled
        `created_at` DATETIME NOT NULL,
        `executed_at` DATETIME NULL,
        `cancelled_at` DATETIME NULL,
        `error` TEXT NULL,
        INDEX idx_status_runat (`status`, `run_at`),
        INDEX idx_device (`device_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS logs (
        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `at` DATETIME NOT NULL,
        `level` VARCHAR(16) NOT NULL DEFAULT 'info',
        `event` VARCHAR(64) NULL,
        `message` TEXT NULL,
        `device_id` VARCHAR(128) NULL,
        `timer_id` VARCHAR(64) NULL,
        `meta_json` MEDIUMTEXT NULL,
        INDEX idx_at (`at`),
        INDEX idx_level (`level`),
        INDEX idx_event (`event`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    rc_db_seed_defaults($pdo);
}

function rc_db_seed_defaults(PDO $pdo): void {
    $defaults = [
        'mode' => 'local',
        'routerUrl' => 'http://192.168.1.1',
        'username' => 'admin',
        'password' => '',
        'allowSelfBlock' => '0',
        'siteName' => 'My Network',
        'setupComplete' => '0',
    ];
    $stmt = $pdo->prepare("INSERT IGNORE INTO settings (`key`, `value`) VALUES (:k, :v)");
    foreach ($defaults as $k => $v) {
        $stmt->execute([':k' => $k, ':v' => $v]);
    }

    // Demo devices are seeded only when the user explicitly selects Demo mode.
    // Default local mode uses real devices discovered from this PC's network.
}

function rc_db_seed_demo_devices(PDO $pdo): void {
    $now = gmdate('Y-m-d H:i:s');
    $devices = [
        ['id' => 'dev_phone_amy',   'name' => "Amy's Phone",    'mac' => 'aa:bb:cc:11:22:33', 'ip' => '192.168.88.101', 'hostname' => 'iphone-amy',  'type' => 'phone',   'online' => 1],
        ['id' => 'dev_laptop_jake', 'name' => "Jake's Laptop",  'mac' => 'aa:bb:cc:44:55:66', 'ip' => '192.168.88.102', 'hostname' => 'laptop-jake', 'type' => 'laptop',  'online' => 1],
        ['id' => 'dev_tv_living',   'name' => 'Living Room TV', 'mac' => 'aa:bb:cc:77:88:99', 'ip' => '192.168.88.120', 'hostname' => 'smart-tv',    'type' => 'tv',      'online' => 1],
        ['id' => 'dev_console',     'name' => 'Game Console',   'mac' => 'aa:bb:cc:aa:bb:01', 'ip' => '192.168.88.130', 'hostname' => 'ps5',         'type' => 'console', 'online' => 0],
        ['id' => 'dev_tablet',      'name' => 'Kids Tablet',    'mac' => 'aa:bb:cc:aa:bb:02', 'ip' => '192.168.88.140', 'hostname' => 'ipad-kids',   'type' => 'tablet',  'online' => 1],
        ['id' => 'dev_guest',       'name' => 'Guest Device',   'mac' => 'aa:bb:cc:dd:ee:ff', 'ip' => '192.168.88.199', 'hostname' => 'guest-phone', 'type' => 'phone',   'online' => 1],
    ];
    $stmt = $pdo->prepare("INSERT INTO devices (id,name,hostname,mac,ip,type,online,blocked,first_seen,last_seen,raw_json)
        VALUES (:id,:name,:hostname,:mac,:ip,:type,:online,0,:first_seen,:last_seen,:raw_json)");
    foreach ($devices as $d) {
        $stmt->execute([
            ':id' => $d['id'],
            ':name' => $d['name'],
            ':hostname' => $d['hostname'],
            ':mac' => $d['mac'],
            ':ip' => $d['ip'],
            ':type' => $d['type'],
            ':online' => $d['online'],
            ':first_seen' => $now,
            ':last_seen' => $now,
            ':raw_json' => json_encode($d, JSON_UNESCAPED_SLASHES),
        ]);
    }
}

function rc_setting_get(PDO $pdo, string $key, $default = null) {
    $stmt = $pdo->prepare("SELECT `value` FROM settings WHERE `key` = :k LIMIT 1");
    $stmt->execute([':k' => $key]);
    $row = $stmt->fetch();
    if (!$row) return $default;
    return $row['value'];
}

function rc_settings_get_all(PDO $pdo): array {
    $rows = $pdo->query("SELECT `key`, `value` FROM settings")->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $out[$r['key']] = $r['value'];
    }
    return $out;
}

function rc_setting_set(PDO $pdo, string $key, $value): void {
    $stmt = $pdo->prepare("INSERT INTO settings (`key`,`value`) VALUES (:k,:v)
        ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
    $stmt->execute([':k' => $key, ':v' => (string) $value]);
}

function rc_db_log(PDO $pdo, string $level, string $event, string $message, ?string $deviceId = null, ?string $timerId = null, array $meta = []): void {
    $stmt = $pdo->prepare("INSERT INTO logs (`at`,`level`,`event`,`message`,`device_id`,`timer_id`,`meta_json`)
        VALUES (:at,:level,:event,:message,:device_id,:timer_id,:meta_json)");
    $stmt->execute([
        ':at' => gmdate('Y-m-d H:i:s'),
        ':level' => $level,
        ':event' => $event,
        ':message' => $message,
        ':device_id' => $deviceId,
        ':timer_id' => $timerId,
        ':meta_json' => $meta ? json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
    ]);
}



