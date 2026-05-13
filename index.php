<?php
require_once __DIR__ . '/inc/session.php';
start_secure_session();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Login - Negros Power</title>
  <link rel="stylesheet" href="assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/assets/css/style.css'); ?>">
  <link rel="stylesheet" href="assets/css/theme-futuristic.css?v=<?php echo filemtime(__DIR__ . '/assets/css/theme-futuristic.css'); ?>">
  <link rel="icon" type="image/png" href="assets/images/NegrosPowerimglogo.png">
  <link rel="shortcut icon" href="assets/images/NegrosPowerimglogo.png">
  <style>
    /* page-specific tweaks: small logo in header and keep login card centered */
    .topbar{display:flex;align-items:center;gap:12px}
    .topbar .title{margin-left:18px;color:#fff;font-size:34px;font-weight:700;padding:12px 0}
    /* place logo on the far right to give the title room on the left */
    /* slightly larger so the logo reads clearly without overpowering the header */
    .topbar img.logo-small{width:70px;height:70px;object-fit:contain;margin-left:auto;margin-right:18px}
    /* ensure center-page centers its contents and remove forced left margin */
    .center-page{justify-content:center}
    .login-card{margin-left:0}
    /* Demo save-password modal (lightweight, page-local styles) */
    .np-modal-backdrop{position:fixed;inset:0;background:rgba(0,0,0,0.55);display:none;align-items:center;justify-content:center;z-index:99998}
    .np-modal{width:420px;max-width:92%;background:#111214;color:#e6efe9;border-radius:12px;padding:18px;box-shadow:0 12px 40px rgba(0,0,0,0.6);font-family:Inter,system-ui,Segoe UI,Arial}
    .np-modal h3{margin:0 0 8px;font-size:18px}
    .np-modal .row{display:flex;gap:10px;align-items:center;margin:8px 0}
    .np-modal .field input{width:100%;padding:10px;border-radius:8px;border:1px solid rgba(255,255,255,0.06);background:rgba(255,255,255,0.02);color:#fff}
    .np-modal .actions{display:flex;gap:10px;justify-content:flex-end;margin-top:12px}
    .np-btn{padding:10px 16px;border-radius:999px;border:none;cursor:pointer}
    .np-btn.save{background:#c6e7b9;color:#082200}
    .np-btn.never{background:#2a3b27;color:#eaf6e7}
    .np-modal .note{font-size:12px;color:#cfe3ce;margin-top:8px}
  </style>
</head>
<body class="futuristic">
  <header class="topbar"><div class="title">LOGIN</div><img src="assets/images/NegrosPowerimglogo.png" alt="logo" class="logo-small">
    <div style="display:inline-block;margin-left:8px">
      <button id="dark-toggle" class="btn light" aria-pressed="false" title="Toggle dark mode">
        <img src="assets/images/icons/icon-moon.svg" class="svg-icon" alt="Dark mode">
        <span class="btn-label" style="margin-left:6px">Dark</span>
      </button>
    </div>
  </header>

  <main class="center-page">
    <div class="login-card">
      <div class="logo-wrap">
        <img src="assets/images/NegrosPowerimglong.png" alt="Negros Power" style="max-width:220px; width:100%; height:auto;">
      </div>

      <?php if(isset($_GET['error'])): ?>
        <div style="color:#b00020; text-align:center; margin-bottom:10px;"><?php echo htmlspecialchars($_GET['error']); ?></div>
      <?php endif; ?>

      <form id="loginForm" class="login-form" method="post" action="login.php">
        <?php echo csrf_input(); ?>
        <label class="field">
          <span class="field-label">Username</span>
          <div class="field-row">
            <input type="text" name="username" required autocomplete="username" />
            <img src="assets/images/icons/icon-user.svg" class="svg-icon" alt="User">
          </div>
        </label>

        <label class="field">
          <span class="field-label">Password</span>
          <div class="field-row">
            <input id="password" type="password" name="password" required autocomplete="current-password" />
            <button type="button" id="togglePw" class="icon-btn" aria-label="toggle password"><img src="assets/images/icons/icon-eye-toggle.svg" class="svg-icon" alt="Toggle password"></button>
          </div>
        </label>

        <button class="btn primary" type="submit">Login</button>
      </form>
    </div>
  </main>

  <!-- Demo: Save password modal (appears when user submits login) -->
  <div id="np-save-backdrop" class="np-modal-backdrop" aria-hidden="true">
    <div class="np-modal" role="dialog" aria-modal="true" aria-labelledby="np-save-title">
      <div style="display:flex;align-items:center;gap:12px;">
        <div style="width:44px;height:44px;border-radius:8px;background:linear-gradient(180deg,#2a7a3a,#1f5b2a);display:flex;align-items:center;justify-content:center;font-weight:700;color:#fff">NP</div>
        <div style="flex:1">
          <h3 id="np-save-title">Save password?</h3>
          <div style="font-size:13px;color:#bcd5bd">Save to Negros Power Password Manager (stored locally in this browser).</div>
        </div>
        <button id="np-save-close" aria-label="Close" style="background:transparent;border:none;color:#fff;font-size:18px">✕</button>
      </div>

      <div style="margin-top:12px">
        <div class="row field">
          <label style="font-size:12px;color:#cfe3ce;min-width:70px">Username</label>
          <input id="np-save-username" type="text" readonly />
        </div>
        <div class="row field">
          <label style="font-size:12px;color:#cfe3ce;min-width:70px">Password</label>
          <input id="np-save-password" type="password" readonly />
        </div>
        <div class="note">Credentials are stored locally in your browser and not sent to the server.</div>
        <div class="actions">
          <button id="np-save-action" class="np-btn save">Save</button>
          <button id="np-save-never" class="np-btn never">Never</button>
        </div>
      </div>
    </div>
  </div>

  <script src="assets/js/main.js"></script>
</body>
</html>
