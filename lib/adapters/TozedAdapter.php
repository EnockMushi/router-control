<?php
declare(strict_types=1);

require_once __DIR__ . '/../util.php';

/**
 * Tozed ZLT web-gateway adapter.
 *
 * Confirmed against a Tozed ZLT X17U (firmware 1.2.9) web API:
 *   - Login: GET token (3830c61a...) then POST login (d2aa9843...) with sha256(token+password)
 *   - Device list: GET 5332f5ee-5be9-4843-b85f-1b251aa5f4ff -> dhcp_list_info / wlan*_wifi_info
 *   - MAC filter (block): GET/POST cmd 23 (numeric) with {getfun:true} / {datas:[...]}
 *
 * Blocking is implemented by adding/removing MAC rules in the router's MAC filter list (cmd 23),
 * matching the behavior of the router's own "Connected Devices" page.
 */
class TozedAdapter {
    private string $baseUrl;
    private string $username;
    private string $password;
    private string $sessionId = '';
    private string $token = '';
    private string $cookieFile = '';

    public function __construct(array $config) {
        $this->baseUrl = rtrim((string) ($config['routerUrl'] ?? 'http://192.168.1.1'), '/');
        $this->username = (string) ($config['username'] ?? 'admin');
        $this->password = (string) ($config['password'] ?? '');
        $this->sessionId = bin2hex(random_bytes(16)) . bin2hex(random_bytes(16));
        $this->cookieFile = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'router_control_tozed_cookie.txt';
    }

    private function endpoint(): string {
        return $this->baseUrl . '/cgi-bin/http.cgi';
    }

    private function post(array $payload): array {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $ch = curl_init($this->endpoint());
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json;charset=UTF-8',
                'Accept: application/json, text/plain, */*',
                'X-Requested-With: XMLHttpRequest',
                'Origin: ' . $this->baseUrl,
                'Referer: ' . $this->baseUrl . '/',
            ],
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false) throw new RuntimeException('Could not connect to router: ' . $err);
        $data = json_decode((string) $body, true);
        if (!is_array($data)) {
            $snippet = trim(substr((string) $body, 0, 160));
            throw new RuntimeException('Router returned an unexpected response (HTTP ' . $status . '): ' . $snippet);
        }
        return $data;
    }

    private function req($cmd, string $method = 'GET', array $extra = []): array {
        $payload = array_merge($extra, [
            'cmd' => $cmd,
            'method' => $method,
            'sessionId' => $this->sessionId,
            'token' => $this->token,
        ]);
        return $this->post($payload);
    }

    private function refreshToken(): void {
        try {
            $resp = $this->req('f3b70f2f-8721-48c4-87ec-22d8c92dd3c9', 'GET');
            if (!empty($resp['token'])) $this->token = (string) $resp['token'];
        } catch (Throwable $e) {
            // best-effort
        }
    }

    public function login(): array {
        if ($this->username === '' || $this->password === '') {
            throw new RuntimeException('Router username and password are required.');
        }

        // Pre-login (best-effort, some firmwares expect it).
        try { $this->req('835e31b3-a45a-4504-80df-586bf8a509aa', 'GET'); } catch (Throwable $e) { /* ignore */ }

        $tok = $this->req('3830c61a-620d-47da-ae47-33d8401401c4', 'GET');
        $this->token = (string) ($tok['token'] ?? '');
        if ($this->token === '') {
            throw new RuntimeException('Could not get router login token.');
        }

        $resp = $this->req('d2aa9843-494b-4947-9621-a46ec652ecd9', 'POST', [
            'username' => $this->username,
            'passwd' => hash('sha256', $this->token . $this->password),
            'token' => $this->token,
            'sessionId' => '',
        ]);

        if (!empty($resp['success']) && empty($resp['login_fail']) && empty($resp['login_fail2'])) {
            if (!empty($resp['sessionId'])) $this->sessionId = (string) $resp['sessionId'];
            if (!empty($resp['token'])) $this->token = (string) $resp['token'];
            return $resp;
        }

        $msg = 'Router login failed.';
        if (($resp['login_fail'] ?? '') === 'fail') $msg = 'Router login failed: wrong username or password.';
        if (($resp['login_fail2'] ?? '') === 'fail') $msg = 'Router login failed (account/lockout response).';
        if (!empty($resp['login_time'])) $msg .= ' Wait ' . (int) $resp['login_time'] . 's before trying again.';
        throw new RuntimeException($msg);
    }

    public function testConnection(): array {
        $login = $this->login();
        $info = $this->req('ece6b6d4-61c7-4dad-af23-c8249c75c58c', 'GET'); // deviceInfo
        $name = (string) ($info['real_device'] ?? $info['board_type'] ?? 'Tozed router');
        $ver = (string) ($info['idu_firmware_version'] ?? $info['fake_version'] ?? '');
        return [
            'ok' => true,
            'identity' => $name,
            'version' => $ver,
            'router' => $this->baseUrl,
            'lanIp' => $info['lan_ip'] ?? null,
        ];
    }

    public function getRouterInfo(): array {
        $this->login();
        $device = $this->req('ece6b6d4-61c7-4dad-af23-c8249c75c58c', 'GET'); // deviceInfo
        $pre = $this->req('7c6906a3-f7de-4795-a17e-ef032ffacda4', 'GET'); // preInfo
        $loop = $this->req('2ee26212-96cc-45d3-8f0d-808e4cde884a', 'GET'); // loopData
        return [
            'device' => $device,
            'pre' => $pre,
            'loop' => $loop,
        ];
    }

    public function reboot(): array {
        $this->login();
        $this->refreshToken();
        $resp = $this->req('7a9cfe11-78bb-43aa-8041-4bcb0b839565', 'POST', ['rebootType' => 2]);
        if (empty($resp['success'])) {
            $msg = $resp['message'] ?? $resp['error'] ?? 'unknown error';
            throw new RuntimeException('Router reboot request failed: ' . $msg);
        }
        return $resp;
    }

    private function getMacFilterList(): array {
        $resp = $this->req(23, 'GET', ['getfun' => true]);
        $list = $resp['datas'] ?? [];
        return is_array($list) ? $list : [];
    }

    private function saveMacFilterList(array $list): array {
        $this->refreshToken();
        $resp = $this->req(23, 'POST', [
            'success' => true,
            'datas' => array_values($list),
        ]);
        if (empty($resp['success'])) {
            $msg = $resp['message'] ?? $resp['error'] ?? 'unknown error';
            throw new RuntimeException('Router rejected MAC filter update: ' . $msg);
        }
        return $resp;
    }

    private function isBlockedMac(array $filterList, string $mac): bool {
        $mac = rc_normalize_mac($mac);
        foreach ($filterList as $rule) {
            if (!is_array($rule)) continue;
            $rm = rc_normalize_mac((string) ($rule['mac'] ?? ''));
            if ($rm === $mac && !empty($rule['enableRule'])) return true;
        }
        return false;
    }

    public function listDevices(): array {
        $this->login();
        $resp = $this->req('5332f5ee-5be9-4843-b85f-1b251aa5f4ff', 'GET');
        $dhcp = is_array($resp['dhcp_list_info'] ?? null) ? $resp['dhcp_list_info'] : [];
        $filterList = [];
        try { $filterList = $this->getMacFilterList(); } catch (Throwable $e) { /* non-fatal */ }

        $gatewayIp = parse_url($this->baseUrl, PHP_URL_HOST) ?: '192.168.1.1';
        $gatewayMac = rc_normalize_mac((string) ($resp['idu_mac_address'] ?? ''));

        $blockedMacs = [];
        foreach ($filterList as $rule) {
            if (!is_array($rule)) continue;
            $mac = rc_normalize_mac((string) ($rule['mac'] ?? ''));
            if ($mac !== '' && !empty($rule['enableRule'])) $blockedMacs[$mac] = true;
        }

        $wifi24 = $this->mapByIp($resp['wlan24g_wifi_info'] ?? []);
        $wifi5  = $this->mapByIp($resp['wlan5g_wifi_info'] ?? []);
        $wifi6  = $this->mapByIp($resp['wlan6g_wifi_info'] ?? []);

        $devices = [];
        foreach ($dhcp as $row) {
            if (!is_array($row)) continue;
            $mac = rc_normalize_mac((string) ($row['mac'] ?? ''));
            $ip = trim((string) ($row['ip'] ?? ''));
            if ($ip === '' && $mac === '') continue;
            $hostname = trim((string) ($row['hostname'] ?? ''));
            if ($hostname === '*') $hostname = '';

            $iface = strtolower(trim((string) ($row['interface'] ?? '')));
            $type = ($iface === 'wlan' || $iface === 'wifi') ? rc_guess_device_type($hostname) : 'desktop';
            $wifi = $wifi24[$ip] ?? $wifi5[$ip] ?? $wifi6[$ip] ?? null;
            $band = null;
            if (isset($wifi24[$ip])) $band = '2.4G';
            if (isset($wifi5[$ip])) $band = '5G';
            if (isset($wifi6[$ip])) $band = '6G';

            $id = $mac ?: $ip;
            $name = $hostname ?: ($ip ?: $id);
            $devices[] = [
                'id' => $id,
                'name' => $name,
                'hostname' => $hostname,
                'mac' => $mac,
                'ip' => $ip,
                'type' => $type,
                'online' => true,
                'blocked' => $mac !== '' ? isset($blockedMacs[$mac]) : false,
                'raw' => [
                    'source' => 'tozed',
                    'interface' => $iface,
                    'band' => $band,
                    'ipv6' => $row['ipv6'] ?? null,
                    'expires' => $row['expires'] ?? null,
                    'rssi' => $wifi['rssi'] ?? null,
                    'ssid' => $wifi['ssid'] ?? null,
                ],
            ];
        }

        // Also include blocked MACs that are not currently in DHCP list so the user can still unblock them.
        foreach ($filterList as $rule) {
            if (!is_array($rule)) continue;
            $mac = rc_normalize_mac((string) ($rule['mac'] ?? ''));
            if ($mac === '' || empty($rule['enableRule'])) continue;
            $exists = false;
            foreach ($devices as $d) { if (($d['mac'] ?? '') === $mac) { $exists = true; break; } }
            if ($exists) continue;
            $remark = trim((string) ($rule['remark'] ?? ''));
            $devices[] = [
                'id' => $mac,
                'name' => $remark !== '' ? $remark : $mac,
                'hostname' => $remark,
                'mac' => $mac,
                'ip' => '',
                'type' => 'device',
                'online' => false,
                'blocked' => true,
                'raw' => ['source' => 'tozed-filter', 'remark' => $remark],
            ];
        }

        // Include the gateway/router itself so it stays visible in the UI.
        $hasGateway = false;
        foreach ($devices as $d) {
            if (($d['ip'] ?? '') === $gatewayIp) { $hasGateway = true; break; }
        }
        if (!$hasGateway) {
            $devices[] = [
                'id' => $gatewayIp ?: ($gatewayMac ?: 'gateway'),
                'name' => 'Router (Tozed Gateway)',
                'hostname' => 'router.gateway',
                'mac' => $gatewayMac,
                'ip' => $gatewayIp,
                'type' => 'router',
                'online' => true,
                'blocked' => false,
                'raw' => ['source' => 'tozed-gateway', 'isGateway' => true],
            ];
        }

        return $devices;
    }

    private function mapByIp($list): array {
        $out = [];
        if (!is_array($list)) return $out;
        foreach ($list as $row) {
            if (!is_array($row)) continue;
            $ip = trim((string) ($row['ip'] ?? ''));
            if ($ip !== '') $out[$ip] = $row;
        }
        return $out;
    }

    public function setBlocked(array $device, bool $blocked): array {
        $mac = rc_normalize_mac($device['mac'] ?? '');
        if ($mac === '') {
            throw new RuntimeException('This device has no MAC address. MAC is required to block/unblock on this router.');
        }

        $this->login();
        $this->refreshToken();
        $list = $this->getMacFilterList();

        // Remove existing entries for this MAC (both IPV4/IPV6/IPV4V6) so we can apply a clean state.
        $new = [];
        $keptRemark = '';
        foreach ($list as $rule) {
            if (!is_array($rule)) continue;
            $rm = rc_normalize_mac((string) ($rule['mac'] ?? ''));
            if ($rm === $mac) {
                if ($keptRemark === '' && !empty($rule['remark'])) $keptRemark = (string) $rule['remark'];
                continue; // drop old entries for this MAC
            }
            $new[] = $rule;
        }

        if ($blocked) {
            $remark = trim((string) ($device['name'] ?? $keptRemark));
            $new[] = [
                'enableRule' => true,
                'enableLink' => false,
                'remark' => $remark,
                'ippro' => 'IPV4V6',
                'mac' => strtoupper($mac),
                'checkedDel' => false,
            ];
        }

        $this->saveMacFilterList($new);
        return ['ok' => true, 'blocked' => $blocked, 'mac' => $mac];
    }
}
