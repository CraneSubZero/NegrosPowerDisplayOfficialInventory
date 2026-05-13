<?php
require_once __DIR__ . '/inc/session.php';
start_secure_session();

// Only allow logged-in admins
if (empty($_SESSION['admin'])){
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/inc/error_logger.php';
init_admin_error_handler();

$locks_file = __DIR__ . '/logs/login_locks.json';
$locks = [];
if (file_exists($locks_file)){
    $j = @file_get_contents($locks_file);
    $locks = $j ? @json_decode($j, true) : [];
}
if (!is_array($locks)) $locks = [];

// Handle POST actions: unlock username or IP
$action_msg = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST'){
    $posted_token = isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
    if (!verify_csrf($posted_token)){
        $action_msg = 'Invalid CSRF token.';
    } else {
        if (isset($_POST['unlock_user'])){
            $u = trim($_POST['unlock_user']);
            if ($u !== '' && isset($locks[$u])){
                unset($locks[$u]);
                @file_put_contents($locks_file, json_encode($locks), LOCK_EX);
                $action_msg = 'Unlocked user ' . htmlspecialchars($u, ENT_QUOTES);
            } else {
                $action_msg = 'User not found.';
            }
        } elseif (isset($_POST['unlock_ip'])){
            $ip = trim($_POST['unlock_ip']);
            if ($ip !== '' && isset($locks['ip'][$ip])){
                unset($locks['ip'][$ip]);
                @file_put_contents($locks_file, json_encode($locks), LOCK_EX);
                $action_msg = 'Unlocked IP ' . htmlspecialchars($ip, ENT_QUOTES);
            } else {
                $action_msg = 'IP not found.';
            }
        }
        // reload locks
        $j = @file_get_contents($locks_file);
        $locks = $j ? @json_decode($j, true) : [];
        if (!is_array($locks)) $locks = [];
    }
}

function fmt_ts($t){ if(empty($t)) return '-'; return date('Y-m-d H:i:s', $t); }
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Auth Locks - Admin</title>
    <link rel="stylesheet" href="assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/assets/css/style.css'); ?>">
    <link rel="stylesheet" href="assets/css/theme-futuristic.css?v=<?php echo filemtime(__DIR__ . '/assets/css/theme-futuristic.css'); ?>">
    <link rel="icon" type="image/png" href="assets/images/NegrosPowerimglogo.png">
    <link rel="shortcut icon" href="assets/images/NegrosPowerimglogo.png">
    <style>
        /* Small layout tweaks for the locks page to match admin UI */
        .section { max-width:980px; margin:24px auto; }
        .locks-card { background:#0f1a13; padding:18px; border-radius:10px; box-shadow:0 6px 18px rgba(0,0,0,0.6); color:var(--text); }
        .locks-card h3{ margin-top:0 }
        /* Ensure unlock buttons align with other admin controls */
        .detail-table thead th{ color:rgba(255,255,255,0.85); }
        .detail-table tbody td{ color:rgba(255,255,255,0.95); }
    </style>
</head>
<body class="dashboard-body futuristic">
    <?php include __DIR__ . '/inc/sidebar.php'; ?>

    <header class="dash-topbar">
        <div style="display:flex;align-items:center;gap:12px;width:100%;max-width:1200px;padding:6px 12px">
            <div class="brand-center" style="flex:1">
                <img src="assets/images/NegrosPowerimglong.png" alt="Negros Power" class="brand-logo">
            </div>
            <div style="display:flex;align-items:center;gap:10px;margin-left:12px">
                <button id="dark-toggle" class="btn light" aria-pressed="false" title="Toggle dark mode">
                    <img src="assets/images/icons/icon-moon.svg" class="svg-icon" alt="Dark mode">
                    <span class="btn-label" style="margin-left:8px">Dark</span>
                </button>
            </div>
        </div>
    </header>

    <main class="dash-main">
        <section class="section">
            <?php if($action_msg): ?>
                <div style="margin-bottom:10px;color:#0b6623;background:#e6f7e6;padding:8px;border-radius:6px"><?php echo h($action_msg); ?></div>
            <?php endif; ?>

            <div class="locks-card">
                <h2 style="margin-top:0">Locked User Accounts</h2>
                <table class="detail-table" style="width:100%;margin-bottom:18px">
                    <thead><tr><th>Username</th><th>Locked Until</th><th>Recent Fails</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php
                    $found = false;
                    foreach($locks as $k => $v){
                            if ($k === 'ip') continue;
                            $found = true;
                            $locked = isset($v['locked_until']) ? $v['locked_until'] : 0;
                            $fails = isset($v['fails']) && is_array($v['fails']) ? count($v['fails']) : 0;
                            echo '<tr><td>'.h($k).'</td><td>'.h(fmt_ts($locked)).'</td><td>'.h($fails).'</td><td>';
                            if($locked && $locked > time()){
                                    echo '<form method="post" style="display:inline">'.csrf_input().'<input type="hidden" name="unlock_user" value="'.h($k).'"> <button class="btn" type="submit">Unlock</button></form>';
                            } else {
                                    echo '-';
                            }
                            echo '</td></tr>';
                    }
                    if(!$found) echo '<tr><td colspan="4">No locked user accounts.</td></tr>';
                    ?>
                    </tbody>
                </table>

                <h2>Blocked IPs</h2>
                <table class="detail-table" style="width:100%;margin-bottom:18px">
                    <thead><tr><th>IP Address</th><th>Locked Until</th><th>Recent Fails</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php
                    if(empty($locks['ip']) || !is_array($locks['ip'])) $locks['ip'] = [];
                    if(count($locks['ip']) === 0){
                            echo '<tr><td colspan="4">No blocked IPs.</td></tr>';
                    } else {
                            foreach($locks['ip'] as $ip => $v){
                                    $locked = isset($v['locked_until']) ? $v['locked_until'] : 0;
                                    $fails = isset($v['fails']) && is_array($v['fails']) ? count($v['fails']) : 0;
                                    echo '<tr><td>'.h($ip).'</td><td>'.h(fmt_ts($locked)).'</td><td>'.h($fails).'</td><td>';
                                    if($locked && $locked > time()){
                                            echo '<form method="post" style="display:inline">'.csrf_input().'<input type="hidden" name="unlock_ip" value="'.h($ip).'"> <button class="btn" type="submit">Unlock</button></form>';
                                    } else {
                                            echo '-';
                                    }
                                    echo '</td></tr>';
                            }
                    }
                    ?>
                    </tbody>
                </table>

                <div style="margin-top:18px"><a href="dashboard.php" class="btn">Back to Dashboard</a></div>
            </div>
        </section>
    </main>

    <script src="assets/js/main.js"></script>
</body>
</html>
