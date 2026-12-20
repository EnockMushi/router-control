<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/config.php';
require_once __DIR__ . '/lib/util.php';

$cfg = rc_load_config();
rc_require_local_if_configured($cfg);

$err = null;
$ok = null;
$defaults = rc_default_config();
$current = array_merge($defaults, $cfg);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $new = $current;
    $new['db_host'] = rc_safe_str($_POST['db_host'] ?? $current['db_host'], 120) ?: '127.0.0.1';
    $new['db_port'] = (int) ($_POST['db_port'] ?? $current['db_port']);
    if ($new['db_port'] <= 0 || $new['db_port'] > 65535) $new['db_port'] = 3306;
    $new['db_name'] = rc_safe_str($_POST['db_name'] ?? $current['db_name'], 64) ?: 'router_control';
    $new['db_user'] = rc_safe_str($_POST['db_user'] ?? $current['db_user'], 120);
    $pass = (string) ($_POST['db_pass'] ?? '');
    // Allow blank to mean "keep existing" only if config already exists; otherwise set blank.
    if ($pass !== '' || !rc_configured()) $new['db_pass'] = $pass;
    $new['local_only'] = isset($_POST['local_only']) ? true : false;

    if (!preg_match('/^[A-Za-z0-9_]+$/', $new['db_name'])) {
        $err = 'Database name may only contain letters, numbers, and underscores.';
    } else {
        try {
            require_once __DIR__ . '/lib/db.php';
            $pdo = rc_pdo($new, true);
            rc_db_init($pdo);
            rc_save_config($new);
            rc_db_log($pdo, 'info', 'setup_saved', 'Database configured and initialized via setup.php.');
            $ok = 'Setup complete. Database connected and tables created.';
            $current = $new;
        } catch (Throwable $e) {
            $err = 'Could not connect/create the database: ' . $e->getMessage();
        }
    }
}

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Router Control Setup</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/styles.css" />
  <style>
    body { background: #f6f5f1; }
    .setup-wrap { max-width: 980px; margin: 0 auto; padding: 40px 20px 60px; }
    .setup-hero { display:flex; align-items:flex-start; justify-content:space-between; gap:24px; margin-bottom: 22px; }
    .setup-card { background:#fff; border:1px solid #e3e1da; border-radius:14px; box-shadow: 0 1px 2px rgba(31,42,46,0.04), 0 8px 18px rgba(31,42,46,0.03); overflow:hidden; }
    .setup-card-head { padding: 22px 24px; border-bottom:1px solid #e3e1da; }
    .setup-card-body { padding: 24px; display:grid; grid-template-columns: minmax(0, 1fr) 320px; gap: 24px; }
    .setup-title { font-size: 28px; font-weight: 700; color:#1f2a2e; letter-spacing:-0.02em; margin:0; }
    .setup-sub { margin:8px 0 0; color:#5f6c72; font-size:14px; line-height:1.7; }
    .setup-form { display:flex; flex-direction:column; gap:16px; }
    .setup-row { display:grid; grid-template-columns: 1fr 160px; gap:14px; }
    .setup-side { display:flex; flex-direction:column; gap:14px; }
    .note { background:#faf9f6; border:1px solid #e3e1da; border-radius:10px; padding:16px; }
    .note h3 { margin:0 0 8px; font-size:13px; color:#1f2a2e; }
    .note p, .note li { margin:0; font-size:12px; color:#5f6c72; line-height:1.75; }
    .note ul { margin:8px 0 0; padding-left:16px; }
    .alert { padding:12px 14px; border-radius:8px; font-size:13px; line-height:1.7; margin-bottom:16px; }
    .alert.err { background:#f9efed; color:#a9473a; border:1px solid #ecd7d4; }
    .alert.ok { background:#eef7f3; color:#2f6f5f; border:1px solid #d7e9e2; }
    .setup-actions { display:flex; gap:10px; align-items:center; margin-top:8px; }
    .muted-link { color:#5f6c72; font-size:13px; text-decoration:none; }
    .muted-link:hover { color:#1f2a2e; text-decoration:underline; }
    @media (max-width: 900px) { .setup-card-body { grid-template-columns: 1fr; } }
    @media (max-width: 640px) { .setup-row { grid-template-columns: 1fr; } .setup-hero { flex-direction:column; } }
  </style>
</head>
<body>
  <div class="setup-wrap">
    <div class="setup-hero">
      <div>
        <p class="eyebrow">Router Control</p>
        <h1 class="setup-title">Connect to MySQL</h1>
        <p class="setup-sub">This app runs on WAMP (PHP + MySQL). Enter your local MySQL details once. The app will create the database and tables automatically.</p>
      </div>
      <div style="padding-top:10px;">
        <a class="btn btn-secondary" href="./">Open app</a>
      </div>
    </div>

    <div class="setup-card">
      <div class="setup-card-head">
        <h2 class="panel-title" style="margin:0;">Database setup</h2>
        <p class="panel-sub" style="margin-top:6px;">Default WAMP settings usually work (host 127.0.0.1, user root, empty password).</p>
      </div>
      <div class="setup-card-body">
        <div>
          <?php if ($err): ?>
            <div class="alert err"><?php echo h($err); ?></div>
          <?php endif; ?>
          <?php if ($ok): ?>
            <div class="alert ok"><?php echo h($ok); ?> <a class="muted-link" href="./" style="margin-left:8px;">Go to dashboard →</a></div>
          <?php endif; ?>

          <form method="post" class="setup-form">
            <div class="field">
              <label class="field-label" for="db_host">MySQL host</label>
              <input class="input" id="db_host" name="db_host" value="<?php echo h($current['db_host']); ?>" placeholder="127.0.0.1" />
            </div>
            <div class="setup-row">
              <div class="field">
                <label class="field-label" for="db_name">Database name</label>
                <input class="input" id="db_name" name="db_name" value="<?php echo h($current['db_name']); ?>" placeholder="router_control" />
                <p class="field-hint">Will be created if it doesn't exist.</p>
              </div>
              <div class="field">
                <label class="field-label" for="db_port">Port</label>
                <input class="input" id="db_port" name="db_port" value="<?php echo h((string)$current['db_port']); ?>" placeholder="3306" />
              </div>
            </div>
            <div class="setup-row">
              <div class="field">
                <label class="field-label" for="db_user">MySQL user</label>
                <input class="input" id="db_user" name="db_user" value="<?php echo h($current['db_user']); ?>" placeholder="root" />
              </div>
              <div class="field">
                <label class="field-label" for="db_pass">Password</label>
                <input class="input" id="db_pass" name="db_pass" type="password" value="" placeholder="<?php echo rc_configured() ? 'Leave blank to keep' : 'WAMP default is empty'; ?>" />
              </div>
            </div>
            <div class="field">
              <label class="check-label">
                <input type="checkbox" name="local_only" <?php echo !empty($current['local_only']) ? 'checked' : ''; ?> />
                <span>Allow access only from this PC (localhost) — recommended</span>
              </label>
            </div>
            <div class="setup-actions">
              <button type="submit" class="btn btn-primary">Save &amp; initialize database</button>
              <a class="muted-link" href="./">Back</a>
            </div>
          </form>
        </div>

        <div class="setup-side">
          <div class="note">
            <h3>What this creates</h3>
            <ul>
              <li>Database (default: <code>router_control</code>)</li>
              <li>Tables: <code>devices</code>, <code>timers</code>, <code>logs</code>, <code>settings</code></li>
              <li>A local config file: <code>config.php</code></li>
            </ul>
          </div>
          <div class="note">
            <h3>After setup</h3>
            <p>Open the dashboard, choose <strong>Demo</strong> mode to test, or switch to <strong>MikroTik</strong> and enter your router details.</p>
          </div>
          <div class="note">
            <h3>Security note</h3>
            <p>This tool is designed for local use on your PC. Keep "localhost only" enabled unless you understand the risks.</p>
          </div>
        </div>
      </div>
    </div>
  </div>
</body>
</html>
