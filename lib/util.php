<?php
declare(strict_types=1);

function rc_json_input(): array {
    $raw = file_get_contents('php://input');
    if (!$raw) return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function rc_respond($data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function rc_ok(array $data = []): void {
    rc_respond(array_merge(['ok' => true], $data), 200);
}

function rc_err(string $message, int $status = 400, array $extra = []): void {
    rc_respond(array_merge(['ok' => false, 'error' => $message], $extra), $status);
}

function rc_now_iso(): string {
    return gmdate('Y-m-d\TH:i:s\Z');
}

function rc_now_sql(): string {
    return gmdate('Y-m-d H:i:s');
}

function rc_sql_to_iso(?string $sql): ?string {
    if (!$sql) return null;
    $ts = strtotime($sql . ' UTC');
    if ($ts === false) return null;
    return gmdate('Y-m-d\TH:i:s\Z', $ts);
}

function rc_iso_to_sql(string $iso): ?string {
    $ts = strtotime($iso);
    if ($ts === false) return null;
    return gmdate('Y-m-d H:i:s', $ts);
}

function rc_id(string $prefix = 'id'): string {
    return $prefix . '_' . base_convert((string) (int) (microtime(true) * 1000), 10, 36) . '_' . bin2hex(random_bytes(3));
}

function rc_normalize_mac($mac): string {
    $mac = strtolower(trim((string) $mac));
    if ($mac === '') return '';
    $mac = str_replace('-', ':', $mac);
    // normalize to aa:bb:cc:dd:ee:ff when possible
    if (preg_match('/^[0-9a-f]{12}$/', $mac)) {
        $mac = implode(':', str_split($mac, 2));
    }
    return $mac;
}

function rc_client_ip(): string {
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
}

function rc_is_private_or_tailscale_ip(string $ip): bool {
    if ($ip === '') return false;
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $parts = array_map('intval', explode('.', $ip));
        if (count($parts) !== 4) return false;
        [$a,$b] = $parts;
        if ($a === 10) return true; // private
        if ($a === 127) return true; // loopback
        if ($a === 192 && $b === 168) return true; // private LAN
        if ($a === 172 && $b >= 16 && $b <= 31) return true; // private
        if ($a === 100 && $b >= 64 && $b <= 127) return true; // Tailscale CGNAT
        return false;
    }
    // IPv6: allow loopback and Tailscale ULA fd7a:115c:a1e0::/48
    $ipLower = strtolower($ip);
    if ($ipLower === '::1') return true;
    if (str_starts_with($ipLower, 'fd7a:115c:a1e0:')) return true;
    return false;
}

function rc_is_local_request(): bool {
    $ip = rc_client_ip();
    return in_array($ip, ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true) || rc_is_private_or_tailscale_ip($ip);
}

function rc_require_local_if_configured(array $cfg): void {
    if (!empty($cfg['local_only']) && !rc_is_local_request()) {
        rc_err('Access denied. This app is restricted to localhost.', 403);
    }
}

function rc_guess_device_type(string $name): string {
    $h = strtolower($name);
    if (preg_match('/iphone|android|phone|pixel|galaxy|oneplus|redmi/', $h)) return 'phone';
    if (preg_match('/ipad|tablet|kindle/', $h)) return 'tablet';
    if (preg_match('/tv|roku|chromecast|bravia|samsung|lgwebos|appletv|firetv/', $h)) return 'tv';
    if (preg_match('/ps5|ps4|xbox|switch|console|steamdeck/', $h)) return 'console';
    if (preg_match('/laptop|macbook|thinkpad|desktop|pc|imac/', $h)) return 'laptop';
    if (preg_match('/camera|cam|doorbell/', $h)) return 'camera';
    return 'device';
}

function rc_safe_str($v, int $max = 255): string {
    $s = trim((string) $v);
    if ($s === '') return '';
    if (mb_strlen($s) > $max) $s = mb_substr($s, 0, $max);
    return $s;
}
