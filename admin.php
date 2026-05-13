<?php
require_once __DIR__ . '/inc/session.php';
start_secure_session();
if(!isset($_SESSION['admin'])){
  header('Location: index.php');
  exit;
}

// only allow users with full admin role to access this page
if(!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin'){
  header('Location: dashboard.php?error=' . urlencode('Not authorized')); exit;
}

// register admin error logger (logs to logs/errors.log and shows friendly message)
require_once __DIR__ . '/inc/error_logger.php';
init_admin_error_handler();

$cfg = require __DIR__ . '/config.php';
$db_host = $cfg['db_host'];
$db_user = $cfg['db_user'];
$db_pass = $cfg['db_pass'];
$db_name = $cfg['db_name'];

$conn = new mysqli($db_host, $db_user, $db_pass, $db_name);
if($conn->connect_error){
  die('DB connection error');
}

// fetch admins
$hasRoleCol = false;
$colChk = $conn->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'role'");
if($colChk){
  $colChk->bind_param('s', $db_name);
  $colChk->execute();
  $colChk->bind_result($colcnt);
  if($colChk->fetch() && $colcnt) $hasRoleCol = true;
  $colChk->close();
}

if($hasRoleCol){
  $res = $conn->query('SELECT id, username, role, created_at FROM admins ORDER BY id ASC');
} else {
  $res = $conn->query('SELECT id, username, created_at FROM admins ORDER BY id ASC');
}
$admins = [];
if($res){
  while($row = $res->fetch_assoc()){
    if(!$hasRoleCol) $row['role'] = 'admin';
    $admins[] = $row;
  }
}

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Admin Management - Negros Power</title>
  <link rel="stylesheet" href="assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/assets/css/style.css'); ?>">
  <link rel="stylesheet" href="assets/css/theme-futuristic.css?v=<?php echo filemtime(__DIR__ . '/assets/css/theme-futuristic.css'); ?>">
  <link rel="icon" type="image/png" href="assets/images/NegrosPowerimglogo.png">
  <link rel="shortcut icon" href="assets/images/NegrosPowerimglogo.png">
  <style>
    /* allow JS-opened submenus to display */
    .side-nav .has-sub.open .submenu{display:flex}
    .brand-center img.brand-logo{max-width:360px;height:auto;display:block;margin:0 auto}
  </style>
</head>
<body class="dashboard-body futuristic">
  <?php include __DIR__ . '/inc/sidebar.php'; ?>

  <header class="dash-topbar">
    <div style="display:flex;align-items:center;gap:12px;width:100%;max-width:1000px;">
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
    <section class="section" style="max-width:900px; margin:24px auto;">
      <h2 class="section-title">Admin Management</h2>
      <div style="text-align:right;margin-bottom:8px">
        <a href="admin_logs.php?type=error" style="color:#0b7;margin-right:12px">View error log</a>
        <a href="admin_logs.php?type=success" style="color:#0b7;">View success log</a>
      </div>

      
      <?php if(isset($_GET['error'])): ?>
        <div style="color:#b00020; text-align:center; margin-bottom:10px; background:#fff;padding:8px;border-radius:6px"><?php echo htmlspecialchars($_GET['error']); ?></div>
      <?php endif; ?>
      <?php if(isset($_GET['msg'])): ?>
        <div style="color:#086; text-align:center; margin-bottom:10px; background:#fff;padding:8px;border-radius:6px"><?php echo htmlspecialchars($_GET['msg']); ?></div>
      <?php endif; ?>

      <!-- Add New Admin moved to admin_create.php to separate settings from account creation -->
      <div style="height:8px"></div>

      <div style="background:#fff;padding:18px;border-radius:10px;box-shadow:0 6px 18px rgba(0,0,0,0.06)">
        <h3 style="margin-top:0">Existing Admins</h3>
        <table style="width:100%;border-collapse:collapse">
          <thead>
            <tr style="text-align:left;color:#666"><th>Username</th><th>Role</th><th>Created</th><th>Action</th></tr>
          </thead>
          <tbody>
            <?php foreach($admins as $a): ?>
              <tr>
                <td><?php echo htmlspecialchars($a['username']); ?></td>
                <td><?php echo htmlspecialchars($a['role'] ?? 'admin'); ?></td>
                <td><?php echo htmlspecialchars($a['created_at']); ?></td>
                <td>
                  <?php if($a['username'] !== $_SESSION['admin']): ?>
                    <form method="post" action="admin_actions.php" style="display:inline" class="confirm-delete-form" data-username="<?php echo h($a['username']); ?>">
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?php echo (int)$a['id']; ?>">
                      <?php echo csrf_input(); ?>
                      <button class="btn" type="submit">Delete</button>
                    </form>
                  <?php else: ?>
                    <span style="color:#888">(current)</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div style="height:18px"></div>

      <div style="background:#fff;padding:18px;border-radius:10px;box-shadow:0 6px 18px rgba(0,0,0,0.06)">
        <h3 style="margin-top:0">Change Your Password</h3>
        <form method="post" action="admin_actions.php">
          <input type="hidden" name="action" value="change_self_pw">
          <?php echo csrf_input(); ?>
          <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap">
            <input name="current_password" placeholder="Current Password" type="password" required style="flex:1;padding:8px;border:1px solid #ddd;border-radius:6px">
            <input name="new_password" placeholder="New Password" type="password" required style="flex:1;padding:8px;border:1px solid #ddd;border-radius:6px">
            <button class="btn" type="submit">Change</button>
          </div>
        </form>
      </div>
    </section>
  </main>

  <script src="assets/js/main.js"></script>
</body>
</html>

<?php $conn->close(); ?>
