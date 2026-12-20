<?php
declare(strict_types=1);

/**
 * Local Windows network discovery helpers.
 * - Detects the default gateway (your router IP) from the routing table.
 * - Reads the Windows ARP cache to list real devices currently known by this PC.
 * - Optional ping sweep can populate the ARP cache before reading it.
 */

function rc_run_cmd(string $cmd): string {
    $out = @shell_exec($cmd . ' 2>NUL');
    return is_string($out) ? $out : '';
}

function rc_mask_to_cidr(string $mask): ?int {
    $mask = trim($mask);
    if ($mask === '' || !filter_var($mask, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return null;
    return (int) substr_count(decbin((int) ip2long($mask)), '1');
}

function rc_cidr_to_mask(int $cidr): string {
    $cidr = max(0, min(32, $cidr));
    $bits = str_repeat('1', $cidr) . str_repeat('0', 32 - $cidr);
    return long2ip((int) bindec($bits));
}

function rc_detect_network_info(): array {
    static $cache = null;
    if (is_array($cache)) return $cache;

    $gateway = '';
    $localIp = '';
    $subnetMask = '';

    // 1) Default gateway from route table (most reliable).
    $route = rc_run_cmd('route -4 print 0.0.0.0');
    if ($route === '') $route = rc_run_cmd('route print 0.0.0.0');
    if ($route !== '' && preg_match('/^\s*0\.0\.0\.0\s+0\.0\.0\.0\s+(\d{1,3}(?:\.\d{1,3}){3})\s+(\d{1,3}(?:\.\d{1,3}){3})/mi', $route, $m)) {
        $gateway = $m[1];
        if ($localIp === '') $localIp = $m[2];
    }

    // 2) Local IP + subnet mask + gateway from ipconfig.
    $ipconfig = rc_run_cmd('ipconfig');
    if ($ipconfig !== '') {
        $blocks = preg_split('/\r?\n\s*\r?\n/', $ipconfig) ?: [];
        foreach ($blocks as $block) {
            if (!preg_match('/IPv4 Address[^:]*:\s*(\d{1,3}(?:\.\d{1,3}){3})/i', $block, $ipm)) continue;
            $thisIp = $ipm[1];
            $thisGateway = '';
            $thisMask = '';
            if (preg_match('/Default Gateway[^:]*:\s*(\d{1,3}(?:\.\d{1,3}){3})/i', $block, $gm)) {
                $thisGateway = $gm[1];
            }
            if (preg_match('/Subnet Mask[^:]*:\s*(\d{1,3}(?:\.\d{1,3}){3})/i', $block, $sm)) {
                $thisMask = $sm[1];
            }
            if ($thisGateway !== '' && ($gateway === '' || $thisGateway === $gateway)) {
                $gateway = $thisGateway;
                $localIp = $thisIp;
                $subnetMask = $thisMask;
                break;
            }
        }
    }

    if ($localIp === '' && !empty($_SERVER['SERVER_ADDR']) && filter_var($_SERVER['SERVER_ADDR'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $localIp = (string) $_SERVER['SERVER_ADDR'];
    }
    if ($subnetMask === '') $subnetMask = '255.255.255.0'; // sensible fallback for home networks
    if ($gateway === '' && $localIp !== '') {
        $parts = explode('.', $localIp);
        $gateway = $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.1';
    }

    $cidr = rc_mask_to_cidr($subnetMask) ?? 24;
    $routerUrl = $gateway !== '' ? 'http://' . $gateway : '';

    $cache = [
        'gateway' => $gateway,
        'routerUrl' => $routerUrl,
        'localIp' => $localIp,
        'subnetMask' => $subnetMask,
        'cidr' => $cidr,
        'network' => rc_network_base($localIp, $subnetMask),
    ];
    return $cache;
}

function rc_network_base(string $ip, string $mask): string {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return '';
    $ipLong = (int) ip2long($ip);
    $maskLong = (int) ip2long($mask);
    return long2ip($ipLong & $maskLong);
}

function rc_local_mac_addresses(): array {
    static $cache = null;
    if (is_array($cache)) return $cache;
    $cache = [];
    $out = rc_run_cmd('getmac');
    if ($out !== '' && preg_match_all('/([0-9A-F]{2}(?:-[0-9A-F]{2}){5})/', strtoupper($out), $m)) {
        foreach ($m[1] as $mac) {
            $cache[rc_normalize_mac($mac)] = true;
        }
    }
    return $cache;
}

function rc_vendor_from_mac(string $mac): string {
    $prefix = substr(rc_normalize_mac($mac), 0, 8);
    $map = [
        '00:08:22' => 'Unknown NIC',
        '00:1a:2b' => 'Apple',
        '00:1e:65' => 'Apple',
        '00:26:bb' => 'Apple',
        '04:4e:ed' => 'Apple',
        '0c:4d:e9' => 'Samsung',
        '14:7d:da' => 'Samsung',
        '18:5e:0f' => 'Huawei',
        '24:4b:fe' => 'Huawei',
        '28:d2:44' => 'Huawei',
        '3c:22:fb' => 'Xiaomi',
        '4c:49:e3' => 'Google',
        '64:80:99' => 'Google',
        '74:23:44' => 'Microsoft',
        '84:38:35' => 'Sony',
        '98:60:ca' => 'Unknown NIC',
        'a4:5e:60' => 'TP-Link',
        'b0:4e:26' => 'TP-Link',
        'b6:3b:47' => 'Unknown NIC',
        'c8:3a:35' => 'ASUS',
        'cc:e9:fa' => 'Unknown NIC',
        'd8:42:f7' => 'Tozed Kangwei',
        'd6:ec:5d' => 'Unknown NIC',
        'ee:86:ca' => 'Unknown NIC',
        'f4:f5:d8' => 'Google',
        'fc:15:b4' => 'Roku',
    ];
    return $map[$prefix] ?? '';
}

function rc_scan_arp_devices(?array $info = null): array {
    $info = $info ?: rc_detect_network_info();
    $gateway = (string) ($info['gateway'] ?? '');
    $localIp = (string) ($info['localIp'] ?? '');
    $out = rc_run_cmd('arp -a');

    $devices = [];
    $currentInterface = '';
    $lines = preg_split('/\r?\n/', $out) ?: [];
    foreach ($lines as $line) {
        if (preg_match('/^\s*Interface\s*:\s*(\d{1,3}(?:\.\d{1,3}){3})/i', $line, $im)) {
            $currentInterface = $im[1];
            continue;
        }
        if (!preg_match('/^\s*(\d{1,3}(?:\.\d{1,3}){3})\s+([0-9a-f]{2}(?:[-:][0-9a-f]{2}){5})\s+(\w+)/i', $line, $m)) {
            continue;
        }
        $ip = $m[1];
        $mac = rc_normalize_mac($m[2]);
        $kind = strtolower($m[3]);

        // Ignore broadcast/multicast and invalid host addresses.
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) continue;
        if (substr($ip, -2) === '.0' || substr($ip, -3) === '.255') continue;
        if (preg_match('/^(?:224|225|226|227|228|229|230|231|232|233|234|235|236|237|238|239|240|255)\./', $ip)) continue;
        if ($mac === '' || $mac === 'ff:ff:ff:ff:ff:ff') continue;
        if ((hexdec(substr($mac, 0, 2)) & 1) === 1) continue; // multicast MAC

        $isGateway = ($gateway !== '' && $ip === $gateway);
        $host = '';
        $vendor = rc_vendor_from_mac($mac);
        $type = $isGateway ? 'router' : rc_guess_device_type($host);

        $name = $host ?: $ip;
        if ($isGateway) $name = 'Router (Gateway)';
        elseif ($vendor && $vendor !== 'Unknown NIC') $name = $vendor . ' device';

        $devices[] = [
            'id' => $mac,
            'name' => $name,
            'hostname' => $host,
            'mac' => $mac,
            'ip' => $ip,
            'type' => $type,
            'online' => true,
            'blocked' => false,
            'raw' => [
                'source' => 'arp',
                'interface' => $currentInterface,
                'kind' => $kind,
                'vendor' => $vendor ?: null,
                'isGateway' => $isGateway,
                'isThisPc' => ($localIp !== '' && $ip === $localIp),
            ],
        ];
    }

    // Include this PC if it isn't in ARP (common).
    if ($localIp !== '' && !array_filter($devices, fn($d) => ($d['ip'] ?? '') === $localIp)) {
        $localMac = '';
        foreach (array_keys(rc_local_mac_addresses()) as $mac) {
            $localMac = $mac;
            break;
        }
        $devices[] = [
            'id' => $localMac ?: ('local:' . $localIp),
            'name' => 'This PC ' . $localIp,
            'hostname' => gethostname() ?: '',
            'mac' => $localMac,
            'ip' => $localIp,
            'type' => 'laptop',
            'online' => true,
            'blocked' => false,
            'raw' => ['source' => 'local', 'isThisPc' => true],
        ];
    }

    // Deduplicate by id/mac/ip.
    $seen = [];
    $unique = [];
    foreach ($devices as $d) {
        $key = $d['id'] ?: $d['ip'];
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $unique[] = $d;
    }
    return $unique;
}

function rc_ping_sweep(?array $info = null): int {
    $info = $info ?: rc_detect_network_info();
    $ip = (string) ($info['localIp'] ?? '');
    $mask = (string) ($info['subnetMask'] ?? '255.255.255.0');
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) return 0;

    $cidr = rc_mask_to_cidr($mask) ?? 24;
    if ($cidr < 24 || $cidr > 30) return 0; // keep it fast/safe for LAN-sized subnets only

    $base = (int) ip2long(rc_network_base($ip, $mask));
    $hostBits = 32 - $cidr;
    $count = (1 << $hostBits) - 2;
    if ($count <= 0 || $count > 254) return 0;

    $baseIp = long2ip($base);
    $prefix = substr($baseIp, 0, (int) strrpos($baseIp, '.') + 1);
    $cmd = 'for /L %i in (1,1,' . $count . ') do @ping -n 1 -w 50 ' . $prefix . '%i >NUL 2>&1';
    // Prefix is the network address without its final octet (e.g. 192.168.1.),
    // so appending 1..count walks the usable host range of a /24 or smaller LAN.
    rc_run_cmd($cmd);
    return $count;
}
