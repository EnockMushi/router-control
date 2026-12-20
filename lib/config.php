<?php
declare(strict_types=1);

function rc_config_path(): string {
    return __DIR__ . '/../config.php';
}

function rc_default_config(): array {
    return [
        'db_host' => '127.0.0.1',
        'db_port' => 3306,
        'db_name' => 'router_control',
        'db_user' => 'root',
        'db_pass' => '',
        'app_key' => bin2hex(random_bytes(16)),
        // If true, only allow requests from localhost.
        'local_only' => true,
    ];
}

function rc_load_config(): array {
    $path = rc_config_path();
    if (!file_exists($path)) {
        return rc_default_config();
    }
    $cfg = require $path;
    if (!is_array($cfg)) return rc_default_config();
    return array_merge(rc_default_config(), $cfg);
}

function rc_save_config(array $cfg): void {
    $path = rc_config_path();
    $cfg = array_merge(rc_default_config(), $cfg);
    $export = var_export($cfg, true);
    $php = "<?php\n// Router Control local configuration.\n// This file is created automatically. Keep it private.\nreturn " . $export . ";\n";
    file_put_contents($path, $php, LOCK_EX);
}

function rc_configured(): bool {
    // Consider configured if config.php exists OR we can connect with defaults.
    return file_exists(rc_config_path());
}
