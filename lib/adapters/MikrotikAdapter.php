<?php
declare(strict_types=1);

require_once __DIR__ . '/../util.php';

/**
 * MikroTik RouterOS REST API adapter (RouterOS v7+).
 * - Lists devices from /ip/dhcp-server/lease
 * - Blocks/unblocks by adding/removing /ip/firewall/filter rule (forward drop) for the device MAC
 */
class MikrotikAdapter {
    private string $baseUrl;
    private string $username;
    private string $password;
    private int $timeout;

    public function __construct(array $config) {
        $this->baseUrl = rtrim((string) ($config['routerUrl'] ?? ''), '/');
        $this->username = (string) ($config['username'] ?? '');
        $this->password = (string) ($config['password'] ?? '');
        $this->timeout = 8;
    }

    public function testConnection(): array {
        $identity = $this->api('GET', '/system/identity');
        $resource = $this->api('GET', '/system/resource');
        return [
            'identity' => $identity['name'] ?? null,
            'version' => $resource['version'] ?? null,
            'board' => $resource['board-name'] ?? null,
        ];
    }

    public function listDevices(): array {
        $leases = $this->api('GET', '/ip/dhcp-server/lease');
        if (!is_array($leases)) $leases = [];

        $arp = [];
        try {
            $arp = $this->api('GET', '/ip/arp');
            if (!is_array($arp)) $arp = [];
        } catch (Throwable $e) {
            $arp = [];
        }
        $arpByMac = [];
        foreach ($arp as $a) {
            $mac = rc_normalize_mac($a['mac-address'] ?? ($a['mac'] ?? ''));
            if ($mac) $arpByMac[$mac] = $a;
        }

        $rules = [];
        try {
            $rules = $this->api('GET', '/ip/firewall/filter');
            if (!is_array($rules)) $rules = [];
        } catch (Throwable $e) {
            $rules = [];
        }
        $blockedIds = [];
        foreach ($rules as $r) {
            $c = (string) ($r['comment'] ?? '');
            if (strpos($c, 'router-control:') === 0) {
                $blockedIds[substr($c, strlen('router-control:'))] = true;
            }
        }

        $out = [];
        foreach ($leases as $l) {
            $mac = rc_normalize_mac($l['mac-address'] ?? '');
            $ip = (string) ($l['address'] ?? '');
            $hostname = (string) ($l['host-name'] ?? ($l['comment'] ?? ''));
            $id = $mac ?: $ip;
            if (!$id) continue;
            $status = strtolower((string) ($l['status'] ?? ''));
            $arpEntry = $mac && isset($arpByMac[$mac]) ? $arpByMac[$mac] : null;
            $out[] = [
                'id' => $id,
                'name' => $hostname ?: ($mac ?: $ip),
                'hostname' => $hostname,
                'mac' => $mac,
                'ip' => $ip,
                'type' => rc_guess_device_type($hostname ?: $mac),
                'online' => ($status === 'bound') || ($arpEntry !== null),
                'blocked' => isset($blockedIds[$id]),
                'raw' => [
                    'leaseStatus' => $l['status'] ?? null,
                    'server' => $l['server'] ?? null,
                ],
            ];
        }
        return $out;
    }

    public function setBlocked(array $device, bool $blocked): array {
        $id = (string) ($device['id'] ?? '');
        if ($id === '') throw new RuntimeException('Device id is required');

        $existing = $this->findBlockRule($id);
        if ($blocked) {
            if ($existing) return ['ok' => true, 'already' => true];

            $body = [
                'chain' => 'forward',
                'action' => 'drop',
                'comment' => $this->commentFor($id),
                'disabled' => 'no',
            ];
            $mac = rc_normalize_mac($device['mac'] ?? '');
            $ip = (string) ($device['ip'] ?? '');
            if ($mac) {
                $body['src-mac-address'] = $mac;
            } elseif ($ip) {
                $body['src-address'] = $ip;
            } else {
                throw new RuntimeException('Device has no MAC or IP to block.');
            }

            $this->api('PUT', '/ip/firewall/filter', $body);
            return ['ok' => true, 'created' => true];
        }

        if (!$existing) return ['ok' => true, 'already' => true];
        $ruleId = $existing['.id'] ?? null;
        if (!$ruleId) throw new RuntimeException('Could not determine firewall rule id for removal.');
        $this->api('DELETE', '/ip/firewall/filter/' . rawurlencode((string) $ruleId));
        return ['ok' => true, 'removed' => true];
    }

    private function commentFor(string $deviceId): string {
        return 'router-control:' . $deviceId;
    }

    private function findBlockRule(string $deviceId): ?array {
        $comment = $this->commentFor($deviceId);
        // RouterOS REST supports filtering by query params.
        $rules = $this->api('GET', '/ip/firewall/filter?comment=' . rawurlencode($comment));
        if (!is_array($rules)) return null;
        foreach ($rules as $r) {
            if ((string) ($r['comment'] ?? '') === $comment) return $r;
        }
        return null;
    }

    private function api(string $method, string $path, $body = null) {
        if ($this->baseUrl === '') {
            throw new RuntimeException('Router URL is not configured.');
        }
        $url = $this->baseUrl . '/rest' . $path;
        $ch = curl_init($url);
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'Authorization: Basic ' . base64_encode($this->username . ':' . $this->password),
        ];
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        $resp = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($errno) {
            throw new RuntimeException('Could not connect to router: ' . $err);
        }

        $decoded = null;
        if ($resp !== false && $resp !== '') {
            $decoded = json_decode($resp, true);
            if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
                // return raw text as error context
                $decoded = $resp;
            }
        }

        if ($status < 200 || $status >= 300) {
            $msg = 'Router API error (HTTP ' . $status . ')';
            if (is_array($decoded)) {
                $msg .= ': ' . ($decoded['message'] ?? $decoded['detail'] ?? $decoded['error'] ?? json_encode($decoded));
            } elseif (is_string($decoded) && $decoded !== '') {
                $msg .= ': ' . $decoded;
            }
            throw new RuntimeException($msg);
        }

        return $decoded;
    }
}
