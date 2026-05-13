<?php
require_once __DIR__ . '/inc/session.php';
start_secure_session();
if(!isset($_SESSION['admin'])){
  header('Location: index.php');
  exit;
}

// only allow full admins to access account creation
if(!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin'){
  header('Location: dashboard.php?error=' . urlencode('Not authorized')); exit;
}

require_once __DIR__ . '/inc/error_logger.php';
init_admin_error_handler();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Create Account - Negros Power</title>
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
      <h2 class="section-title">Create Account</h2>

      <?php if(isset($_GET['error'])): ?>
        <div style="color:#b00020; text-align:center; margin-bottom:10px; background:#fff;padding:8px;border-radius:6px"><?php echo htmlspecialchars($_GET['error']); ?></div>
      <?php endif; ?>
      <?php if(isset($_GET['msg'])): ?>
        <div style="color:#086; text-align:center; margin-bottom:10px; background:#fff;padding:8px;border-radius:6px"><?php echo htmlspecialchars($_GET['msg']); ?></div>
      <?php endif; ?>

      <div style="background:#fff;padding:18px;border-radius:10px;box-shadow:0 6px 18px rgba(0,0,0,0.06)">
        <h3 style="margin-top:0">Add New Admin</h3>
        <form method="post" action="admin_actions.php" class="confirm-create-form" id="create-admin-form">
          <input type="hidden" name="action" value="add">
          <?php echo csrf_input(); ?>
          <div style="display:flex;gap:12px;align-items:center">
            <input id="create-username" name="username" placeholder="Username" required style="flex:1;padding:8px;border:1px solid #ddd;border-radius:6px">
            <input id="create-password" name="password" placeholder="Password" type="password" required style="flex:1;padding:8px;border:1px solid #ddd;border-radius:6px">
            <input id="create-confirm" name="confirm_password" placeholder="Confirm Password" type="password" required style="flex:1;padding:8px;border:1px solid #ddd;border-radius:6px">
          </div>
          <div style="display:flex;gap:12px;align-items:center;margin-top:12px">
            <label style="display:flex;align-items:center;gap:8px;margin:0">Role:
              <select name="role" id="create-role" style="padding:8px;border:1px solid #ddd;border-radius:6px">
                <option value="admin">Administrator</option>
                <option value="inventory_manager" selected>Inventory Manager</option>
              </select>
            </label>
            <button class="btn" type="submit">Add</button>
          </div>
        </form>
      </div>

    </section>
  </main>

  <script src="assets/js/main.js"></script>
  <script>
    (function(){
      var form = document.getElementById('create-admin-form');
      if(!form) return;
      form.addEventListener('submit', function(e){
        var pw = document.getElementById('create-password');
        var cpw = document.getElementById('create-confirm');
        if(pw && cpw && pw.value !== cpw.value){
          e.preventDefault();
          alert('Passwords do not match');
          return false;
        }
      });
    })();
  </script>
</body>
</html>
