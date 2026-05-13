<?php
require_once __DIR__ . '/inc/session.php';
start_secure_session();
if(!isset($_SESSION['admin'])){
    header('Location: index.php'); exit;
}
// determine which log type to show: 'error' (default) or 'success'
$type = (isset($_REQUEST['type']) && $_REQUEST['type'] === 'success') ? 'success' : 'error';
$logFile = ($type === 'success') ? __DIR__ . '/logs/success.log' : __DIR__ . '/logs/errors.log';
$title = ($type === 'success') ? 'Success Log' : 'Error Log';
// handle admin actions: clear all logs or delete selected entries
if ($_SERVER['REQUEST_METHOD'] === 'POST'){
  if (!verify_csrf($_POST['csrf_token'] ?? '')){
    set_flash('error', 'Invalid CSRF token');
    header('Location: admin_logs.php?type=' . urlencode($type)); exit;
  }
  $act = $_POST['action'] ?? '';
  if ($act === 'clear'){
    // truncate file
    file_put_contents($logFile, "");
    set_flash('success', 'All logs cleared');
    header('Location: admin_logs.php?type=' . urlencode($type)); exit;
  }
  if ($act === 'dedupe'){
    // run dedupe for both logs (create backups if changes)
    $paths = [__DIR__ . '/logs/errors.log', __DIR__ . '/logs/success.log'];
    $changed = 0;
    foreach($paths as $p){
      if (!file_exists($p)) continue;
      $orig = @file_get_contents($p);
      $lines = @file($p, FILE_IGNORE_NEW_LINES);
      if ($lines === false) continue;
      $out = [];
      $prev = null;
      foreach($lines as $ln){
        if (trim($ln) === ''){ $out[] = $ln; $prev = null; continue; }
        if ($ln === $prev) continue;
        $out[] = $ln; $prev = $ln;
      }
      $new = implode(PHP_EOL, $out) . (count($out) ? PHP_EOL : '');
      if ($new !== $orig){
        @file_put_contents($p . '.bak', $orig);
        @file_put_contents($p, $new);
        $changed++;
      }
    }
    set_flash('success', 'Dedupe completed. Files changed: ' . $changed);
    header('Location: admin_logs.php?type=' . urlencode($type)); exit;
  }
  if ($act === 'delete' && !empty($_POST['del']) && is_array($_POST['del'])){
    // read full file and remove lines with the given keys
    $all = file($logFile, FILE_IGNORE_NEW_LINES);
    $toRemove = array_map('intval', $_POST['del']);
    foreach ($toRemove as $k){ if (isset($all[$k])) unset($all[$k]); }
    // write back remaining lines
    file_put_contents($logFile, implode(PHP_EOL, $all) . (count($all)? PHP_EOL : ''));
    set_flash('success', 'Selected log entries removed');
    header('Location: admin_logs.php?type=' . urlencode($type)); exit;
  }
}

$entries = [];
if (file_exists($logFile)){
  // read full file, keep original keys so we can delete by key
  $all_lines = file($logFile, FILE_IGNORE_NEW_LINES);
  // take last 200 entries, preserving keys
  $lines = array_slice($all_lines, -200, null, true);
  foreach ($lines as $k => $ln) {
    $obj = json_decode($ln, true);
    if ($obj) $entries[$k] = $obj;
    else $entries[$k] = ['raw'=>$ln];
  }
}
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <title><?php echo htmlspecialchars($title); ?></title>
  <link rel="stylesheet" href="assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/assets/css/style.css'); ?>">
  <link rel="stylesheet" href="assets/css/theme-futuristic.css?v=<?php echo filemtime(__DIR__ . '/assets/css/theme-futuristic.css'); ?>">
  <link rel="icon" type="image/png" href="assets/images/NegrosPowerimglogo.png">
  <link rel="shortcut icon" href="assets/images/NegrosPowerimglogo.png">
  <style>pre{white-space:pre-wrap;word-break:break-word}</style>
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
  <main class="dash-main admin-logs" style="max-width:1100px;margin:24px auto;padding:20px">
    <?php $f = get_flash(); if($f): ?>
      <div class="flash flash-<?php echo htmlspecialchars($f['type']); ?>" style="margin-bottom:10px;padding:10px;border-radius:6px"><?php echo htmlspecialchars($f['message']); ?></div>
    <?php endif; ?>
    <h2><?php echo htmlspecialchars($title); ?> (last <?php echo count($entries); ?>)</h2>
    <div style="display:flex;gap:8px;align-items:center;margin-bottom:12px">
      <form method="post" onsubmit="return confirm('Clear all logs? This cannot be undone');" style="display:inline">
        <?php echo csrf_input(); ?>
        <input type="hidden" name="type" value="<?php echo htmlspecialchars($type); ?>">
        <input type="hidden" name="action" value="clear">
        <button class="btn light" type="submit">Clear All Logs</button>
      </form>
      <form id="delete-form" method="post" style="display:inline;margin-left:8px">
        <?php echo csrf_input(); ?>
        <input type="hidden" name="type" value="<?php echo htmlspecialchars($type); ?>">
        <input type="hidden" name="action" value="delete">
        <button id="btn-delete-selected" class="btn light" type="submit" disabled>Delete Selected</button>
      </form>
      <form method="post" onsubmit="return confirm('Run dedupe on logs? This will remove consecutive duplicate lines and create backups.');" style="display:inline;margin-left:8px">
        <?php echo csrf_input(); ?>
        <input type="hidden" name="type" value="<?php echo htmlspecialchars($type); ?>">
        <input type="hidden" name="action" value="dedupe">
        <button class="btn light" type="submit">Dedupe Logs</button>
      </form>
    </div>
    <?php if(empty($entries)): ?>
      <div>No entries</div>
    <?php else: ?>
      <form id="log-list-form" method="post">
      <?php echo csrf_input(); ?>
      <input type="hidden" name="type" value="<?php echo htmlspecialchars($type); ?>">
      <input type="hidden" name="action" value="delete">
      <?php foreach(array_reverse($entries) as $k => $e): ?>
        <div style="background:#fff;padding:12px;border-radius:6px;margin-bottom:8px;box-shadow:0 4px 12px rgba(0,0,0,0.05);display:flex;gap:12px;">
          <div style="flex:0 0 36px;display:flex;align-items:flex-start;padding-top:6px">
            <input type="checkbox" name="del[]" value="<?php echo (int)$k; ?>" class="log-checkbox">
          </div>
          <div style="flex:1">
            <div style="font-size:12px;color:#666;margin-bottom:6px"><?php echo htmlspecialchars($e['time'] ?? date('c')); ?> - <?php echo htmlspecialchars($e['type'] ?? ''); ?> - <?php echo htmlspecialchars($e['uri'] ?? ''); ?></div>
            <pre><?php echo htmlspecialchars(json_encode($e, JSON_PRETTY_PRINT)); ?></pre>
          </div>
        </div>
      <?php endforeach; ?>
      </form>
    <?php endif; ?>
  </main>
  <script>
    // enable delete selected button only when checkboxes selected
    (function(){
      try{
        var btn = document.getElementById('btn-delete-selected');
        var form = document.getElementById('delete-form');
        var listForm = document.getElementById('log-list-form');
        function update(){
          var any = document.querySelectorAll('.log-checkbox:checked').length > 0;
          if(btn) btn.disabled = !any;
        }
        document.addEventListener('change', function(e){ if(e.target && e.target.classList && e.target.classList.contains('log-checkbox')) update(); });
        if(form && listForm){
          // when delete form submitted, clone selected checkboxes into it
          form.addEventListener('submit', function(e){
            e.preventDefault();
            var checks = document.querySelectorAll('.log-checkbox:checked');
            if(!checks.length) return alert('No entries selected');
            // append hidden inputs to form
            checks.forEach(function(c){ var i = document.createElement('input'); i.type='hidden'; i.name='del[]'; i.value = c.value; form.appendChild(i); });
            // append csrf token from listForm if present
            var token = listForm.querySelector('input[name="csrf_token"]'); if(token){ var t2 = document.createElement('input'); t2.type='hidden'; t2.name='csrf_token'; t2.value = token.value; form.appendChild(t2);} 
            form.submit();
          });
        }
      }catch(e){ console && console.error && console.error('log delete script failed', e); }
    })();
  </script>
  <script src="assets/js/main.js"></script>
</body>
</html>
