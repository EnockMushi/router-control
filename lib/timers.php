<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/router.php';

function rc_cancel_pending_timers_for_device(PDO $pdo, string $deviceId, ?string $action = null): int {
    $sql = "UPDATE timers SET status='cancelled', cancelled_at=:now WHERE device_id=:id AND status='pending'";
    $params = [':now' => rc_now_sql(), ':id' => $deviceId];
    if ($action !== null) {
        $sql .= " AND action = :action";
        $params[':action'] = $action;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->rowCount();
}

function rc_schedule_timer(PDO $pdo, string $deviceId, string $action, string $runAtIso, string $reason = 'scheduled'): array {
    $action = strtolower(trim($action));
    if (!in_array($action, ['block', 'unblock'], true)) {
        throw new InvalidArgumentException('Action must be block or unblock.');
    }
    $device = rc_get_device($pdo, $deviceId);
    if (!$device) throw new RuntimeException('Device not found.');

    $runAtSql = rc_iso_to_sql($runAtIso);
    if (!$runAtSql) throw new InvalidArgumentException('Invalid run time.');
    if (strtotime($runAtSql . ' UTC') <= time()) {
        throw new InvalidArgumentException('Run time must be in the future.');
    }

    $timer = [
        'id' => rc_id('tmr'),
        'device_id' => $deviceId,
        'device_name' => $device['name'] ?: $deviceId,
        'action' => $action,
        'run_at' => $runAtSql,
        'reason' => $reason ?: 'scheduled',
        'status' => 'pending',
        'created_at' => rc_now_sql(),
        'executed_at' => null,
        'cancelled_at' => null,
        'error' => null,
    ];

    $stmt = $pdo->prepare("INSERT INTO timers (id, device_id, device_name, action, run_at, reason, status, created_at)
        VALUES (:id,:device_id,:device_name,:action,:run_at,:reason,'pending',:created_at)");
    $stmt->execute([
        ':id' => $timer['id'],
        ':device_id' => $timer['device_id'],
        ':device_name' => $timer['device_name'],
        ':action' => $timer['action'],
        ':run_at' => $timer['run_at'],
        ':reason' => $timer['reason'],
        ':created_at' => $timer['created_at'],
    ]);

    rc_db_log($pdo, 'info', 'timer_scheduled', "Scheduled {$action} for {$timer['device_name']} at {$runAtIso}", $deviceId, $timer['id'], [
        'runAt' => $runAtIso,
        'reason' => $reason,
    ]);

    return [
        'id' => $timer['id'],
        'deviceId' => $deviceId,
        'deviceName' => $timer['device_name'],
        'action' => $action,
        'runAt' => rc_sql_to_iso($timer['run_at']),
        'reason' => $timer['reason'],
        'status' => 'pending',
        'createdAt' => rc_sql_to_iso($timer['created_at']),
        'executedAt' => null,
        'error' => null,
    ];
}

function rc_cancel_timer(PDO $pdo, string $timerId): ?array {
    $stmt = $pdo->prepare("SELECT * FROM timers WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $timerId]);
    $t = $stmt->fetch();
    if (!$t) return null;
    if ($t['status'] !== 'pending') {
        return rc_timer_row_to_api($t);
    }
    $upd = $pdo->prepare("UPDATE timers SET status='cancelled', cancelled_at=:now WHERE id=:id AND status='pending'");
    $upd->execute([':now' => rc_now_sql(), ':id' => $timerId]);
    rc_db_log($pdo, 'info', 'timer_cancelled', "Cancelled timer {$timerId}", $t['device_id'], $timerId);
    $stmt->execute([':id' => $timerId]);
    return rc_timer_row_to_api($stmt->fetch() ?: $t);
}

function rc_timer_row_to_api(array $t): array {
    return [
        'id' => $t['id'],
        'deviceId' => $t['device_id'],
        'deviceName' => $t['device_name'],
        'action' => $t['action'],
        'runAt' => rc_sql_to_iso($t['run_at']),
        'reason' => $t['reason'],
        'status' => $t['status'],
        'createdAt' => rc_sql_to_iso($t['created_at']),
        'executedAt' => rc_sql_to_iso($t['executed_at'] ?? null),
        'cancelledAt' => rc_sql_to_iso($t['cancelled_at'] ?? null),
        'error' => $t['error'] ?? null,
    ];
}

function rc_list_timers(PDO $pdo, int $limit = 200): array {
    $limit = max(1, min(1000, $limit));
    $stmt = $pdo->query("SELECT * FROM timers ORDER BY (status='pending') DESC, run_at DESC, created_at DESC LIMIT " . (int)$limit);
    $rows = $stmt->fetchAll();
    return array_map('rc_timer_row_to_api', $rows);
}

/**
 * Execute due timers. Safe to call repeatedly (uses row locking / atomic claim).
 */
function rc_run_due_timers(PDO $pdo, int $max = 20): array {
    $max = max(1, min(100, $max));
    $ran = [];
    for ($i = 0; $i < $max; $i++) {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM timers WHERE status='pending' AND run_at <= UTC_TIMESTAMP() ORDER BY run_at ASC LIMIT 1 FOR UPDATE");
            $stmt->execute();
            $t = $stmt->fetch();
            if (!$t) {
                $pdo->commit();
                break;
            }
            $claim = $pdo->prepare("UPDATE timers SET status='running' WHERE id=:id AND status='pending'");
            $claim->execute([':id' => $t['id']]);
            if ($claim->rowCount() === 0) {
                $pdo->rollBack();
                continue;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        // Execute outside the claim transaction
        try {
            $action = $t['action'];
            $deviceId = $t['device_id'];
            if ($action === 'block') {
                rc_set_device_blocked($pdo, $deviceId, true, $t['reason'] ?: 'timer', 'timer');
            } elseif ($action === 'unblock') {
                rc_set_device_blocked($pdo, $deviceId, false, $t['reason'] ?: 'timer', 'timer');
            } else {
                throw new RuntimeException('Unknown timer action: ' . $action);
            }
            $upd = $pdo->prepare("UPDATE timers SET status='done', executed_at=:now, error=NULL WHERE id=:id");
            $upd->execute([':now' => rc_now_sql(), ':id' => $t['id']]);
            rc_db_log($pdo, 'info', 'timer_executed', "Timer executed: {$t['action']} {$t['device_name']}", $t['device_id'], $t['id']);
            $ran[] = ['id' => $t['id'], 'status' => 'done'];
        } catch (Throwable $e) {
            $upd = $pdo->prepare("UPDATE timers SET status='failed', executed_at=:now, error=:err WHERE id=:id");
            $upd->execute([':now' => rc_now_sql(), ':err' => $e->getMessage(), ':id' => $t['id']]);
            rc_db_log($pdo, 'error', 'timer_failed', "Timer failed for {$t['device_name']}: " . $e->getMessage(), $t['device_id'], $t['id']);
            $ran[] = ['id' => $t['id'], 'status' => 'failed', 'error' => $e->getMessage()];
        }
    }
    return $ran;
}
