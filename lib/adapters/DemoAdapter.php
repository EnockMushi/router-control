<?php
declare(strict_types=1);

require_once __DIR__ . '/../util.php';

class DemoAdapter {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function listDevices(): array {
        $stmt = $this->pdo->query("SELECT * FROM devices ORDER BY online DESC, name ASC, id ASC");
        $rows = $stmt->fetchAll();
        return array_map([$this, 'rowToDevice'], $rows);
    }

    public function setBlocked(array $device, bool $blocked): array {
        // Demo mode: state is stored in DB; nothing to call on a real router.
        return ['ok' => true];
    }

    private function rowToDevice(array $r): array {
        return [
            'id' => $r['id'],
            'name' => $r['name'] ?: ($r['hostname'] ?: $r['id']),
            'hostname' => $r['hostname'] ?: '',
            'mac' => rc_normalize_mac($r['mac'] ?? ''),
            'ip' => $r['ip'] ?: '',
            'type' => $r['type'] ?: 'device',
            'online' => (bool) ((int) ($r['online'] ?? 0)),
            'blocked' => (bool) ((int) ($r['blocked'] ?? 0)),
        ];
    }
}
