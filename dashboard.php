<?php
// Start output buffering as early as possible to prevent "headers already sent"
// when included files or later logic emit unexpected output.
if(function_exists('ob_start')) ob_start();
require_once __DIR__ . '/inc/session.php';
start_secure_session();
// If the caller is requesting dashboard metrics and is not authenticated,
// log the attempt with details and return a 401 JSON response instead of redirecting.
if(!isset($_SESSION['admin'])){
  if(isset($_GET['action']) && $_GET['action'] === 'dashboard_metrics'){
    $log = [
      'type' => 'unauth_metrics',
      'time' => date('c'),
      'uri' => $_SERVER['REQUEST_URI'] ?? 'dashboard.php',
      'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
      'ua' => $_SERVER['HTTP_USER_AGENT'] ?? '',
    ];
    @file_put_contents(__DIR__ . '/logs/errors.log', json_encode($log) . "\n", FILE_APPEND | LOCK_EX);
    if(function_exists('ob_get_level')){ while(ob_get_level() > 0){ @ob_end_clean(); } }
    header('Content-Type: application/json', true, 401);
    echo json_encode(['error' => 'authentication_required']);
    exit;
  }
  // Discard any buffered output before redirecting so headers can be sent.
  if(function_exists('ob_get_level')){ while(ob_get_level() > 0){ @ob_end_clean(); } }
  header('Location: index.php');
  exit;
}
require_once __DIR__ . '/inc/error_logger.php';
init_admin_error_handler();
// simple server-side category filtering
$cat = isset($_GET['cat']) ? trim($_GET['cat']) : '';
$view = isset($_GET['view']) ? trim($_GET['view']) : '';
// Ensure a safe default for the assignee label so it's always defined
if (!isset($assignee_label)) {
  $assignee_label = (isset($view) && in_array($view, ['returned','onsite'])) ? 'Previous Owner' : 'Assignee';
}
// pagination & search defaults
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$per_page = 10;
$search = isset($_GET['q']) ? trim($_GET['q']) : '';
$show_hardware = $cat === '' || $cat === 'hardware';
$show_software = $cat === '' || $cat === 'software';
$show_contracts = $cat === '' || $cat === 'contracts';

// normalize view keys for hardware
$hw_view = ($cat === 'hardware' && $view) ? $view : '';
// connect to DB to fetch live numbers when available
$cfg = require __DIR__ . '/config.php';
$db = new mysqli($cfg['db_host'], $cfg['db_user'], $cfg['db_pass'], $cfg['db_name']);
// Early AJAX endpoints: return JSON and exit before any HTML is emitted
if(isset($_GET['action']) && isset($_GET['id']) && ($db && !$db->connect_error)){
  $id = (int)$_GET['id'];
  if($_GET['action'] === 'view_software'){
    $stmt = $db->prepare("SELECT * FROM software_onsite WHERE id = ? LIMIT 1");
    if($stmt){ $stmt->bind_param('i', $id); $stmt->execute(); $res = $stmt->get_result(); $out = ['error'=>'Not found']; if($res && $row = $res->fetch_assoc()) $out = $row; $stmt->close(); header('Content-Type: application/json'); echo json_encode($out); exit; }
  }
  if($_GET['action'] === 'view_contracts'){
    $stmt = $db->prepare("SELECT * FROM contracts_onsite WHERE id = ? LIMIT 1");
    if($stmt){ $stmt->bind_param('i', $id); $stmt->execute(); $res = $stmt->get_result(); $out = ['error'=>'Not found']; if($res && $row = $res->fetch_assoc()) $out = $row; $stmt->close(); header('Content-Type: application/json'); echo json_encode($out); exit; }
  }
  if($_GET['action'] === 'view_hardware'){
    // Prefer the view-specific hardware table first (if caller provided), then fall back to the others
    $out = ['error'=>'Not found'];
    $map = ['returned'=>'hardware_returned','borrowed'=>'hardware_borrowed','onsite'=>'hardware_onsite'];
    $preferred = '';
    if(isset($_GET['view']) && isset($map[$_GET['view']])) $preferred = $map[$_GET['view']];
    $tables = [];
    if($preferred) $tables[] = $preferred;
    // ensure we still try all tables (avoid duplicates)
    foreach(['hardware_onsite','hardware_borrowed','hardware_returned'] as $t){ if($t !== $preferred) $tables[] = $t; }

    foreach($tables as $tbl){
      // allow lookup by hardware table id OR by issued_record_id (some rows reference issued_records)
      $stmt = $db->prepare("SELECT * FROM `" . $db->real_escape_string($tbl) . "` WHERE id = ? OR issued_record_id = ? LIMIT 1");
      if(!$stmt) continue;
      $stmt->bind_param('ii',$id,$id);
      $stmt->execute();
      $res = $stmt->get_result();
      if($res && $row = $res->fetch_assoc()){
        // determine status label from table name
        $status = ($tbl === 'hardware_onsite') ? 'ONSITE' : (($tbl === 'hardware_borrowed') ? 'BORROWED' : 'RETURNED');
        $out = [];
        $out['id'] = (int)$row['id'];
        $out['item_type'] = isset($row['item']) ? $row['item'] : (isset($row['item_type']) ? $row['item_type'] : '');
        $out['serial_number'] = isset($row['serial_number']) ? $row['serial_number'] : '';
        $out['status'] = $status;
        $out['assignee_name'] = isset($row['assignee']) ? $row['assignee'] : (isset($row['assignee_name']) ? $row['assignee_name'] : '');
        $out['group_name'] = isset($row['group']) ? $row['group'] : (isset($row['group_name']) ? $row['group_name'] : '');
        $desc = [];
        // If a JSON-encoded 'description' column exists, decode and merge it first
        if(isset($row['description']) && is_string($row['description']) && strlen($row['description'])){
          $decoded = json_decode($row['description'], true);
          if(is_array($decoded)){
            foreach($decoded as $dk => $dv){ if($dv !== null) $desc[$dk] = $dv; }
          }
        }
        // Collect direct columns and common alternate keys
        $keys = ['department','division','model','model_number','model_no','modelname','brand','host_name','hostname','host','position','adapter_sn','mouse_sn'];
        foreach($keys as $k){ if(isset($row[$k]) && $row[$k] !== null && $row[$k] !== '') $desc[$k] = $row[$k]; }
        // If common onsite detail keys are missing, try to look up matching item in `items` table by serial_number
        $needKeys = ['host_name','hostname','host','model','model_number','brand','department','division','position'];
        $missing = false;
        foreach($needKeys as $nk){ if(empty($desc[$nk])) { $missing = true; break; } }
        if($missing && !empty($out['serial_number'])){
          $sstmt = $db->prepare("SELECT description FROM items WHERE serial_number = ? LIMIT 1");
          if($sstmt){
            $sstmt->bind_param('s', $out['serial_number']);
            $sstmt->execute(); $sr = $sstmt->get_result();
            if($sr && ($ir = $sr->fetch_assoc()) && isset($ir['description'])){
              $itemDesc = $ir['description'];
              if(is_string($itemDesc) && strlen($itemDesc)){
                $decoded2 = json_decode($itemDesc, true);
                if(is_array($decoded2)){
                  foreach($decoded2 as $dk => $dv){ if($dv !== null && (!isset($desc[$dk]) || $desc[$dk] === '')) $desc[$dk] = $dv; }
                }
              }
            }
            $sstmt->close();
          }
        }
        $out['description'] = $desc;
        if($tbl === 'hardware_onsite'){
          $out['date_issued'] = isset($row['last_seen']) ? $row['last_seen'] : '';
          $out['date_borrowed'] = '';
          $out['due_date'] = '';
        } elseif($tbl === 'hardware_borrowed'){
          $out['date_issued'] = '';
          $out['date_borrowed'] = isset($row['date_borrowed']) ? $row['date_borrowed'] : '';
          $out['due_date'] = isset($row['due_date']) ? $row['due_date'] : '';
        } else {
          $out['date_issued'] = isset($row['date_returned']) ? $row['date_returned'] : '';
          $out['date_borrowed'] = isset($row['date_borrowed']) ? $row['date_borrowed'] : '';
          $out['due_date'] = '';
        }
        $out['employee_id'] = isset($row['employee_id']) ? $row['employee_id'] : '';
        $out['branch'] = isset($row['branch']) ? $row['branch'] : '';
        $out['condition_note'] = isset($row['condition']) ? $row['condition'] : (isset($row['condition_note']) ? $row['condition_note'] : '');
        if(isset($row['file'])) $out['file_path'] = $row['file']; elseif(isset($row['file_path'])) $out['file_path'] = $row['file_path']; else $out['file_path'] = '';

        $stmt->close();
        header('Content-Type: application/json'); echo json_encode($out); exit;
      }
      $stmt->close();
    }
    header('Content-Type: application/json'); echo json_encode($out); exit;
  }
}
  if($db && !$db->connect_error){
  // get category id for hardware/software/contracts
  $cat_ids = [];
  $res = $db->query("SELECT id, slug FROM categories WHERE slug IN ('hardware','software','contracts')");
  if($res){
    while($r = $res->fetch_assoc()) $cat_ids[$r['slug']] = (int)$r['id'];
    $res->free();
  }

  // counts for hardware statuses
  $hw_counts = ['ISSUED'=>0,'RETURNED'=>0,'BORROWED'=>0,'ONSITE'=>0];
  if(isset($cat_ids['hardware'])){
    // Prefer dedicated hardware tables if they exist
    $try = $db->query("SELECT COUNT(*) AS c FROM hardware_onsite");
    if($try !== false){ $row = $try->fetch_assoc(); $hw_counts['ONSITE'] = (int)$row['c']; $try->free(); }
    $try = $db->query("SELECT COUNT(*) AS c FROM hardware_borrowed");
    if($try !== false){ $row = $try->fetch_assoc(); $hw_counts['BORROWED'] = (int)$row['c']; $try->free(); }
    $try = $db->query("SELECT COUNT(*) AS c FROM hardware_returned");
    if($try !== false){ $row = $try->fetch_assoc(); $hw_counts['RETURNED'] = (int)$row['c']; $try->free(); }
    // For ISSUED, fall back to issued_records if no dedicated issued table exists
    $sql = "SELECT r.status, COUNT(*) AS c FROM issued_records r JOIN items i ON r.item_id=i.id WHERE i.category_id = " . (int)$cat_ids['hardware'] . " GROUP BY r.status";
    $res = $db->query($sql);
    if($res){
      while($row = $res->fetch_assoc()){
        $s = $row['status']; $hw_counts[$s] = max($hw_counts[$s], (int)$row['c']);
      }
      $res->free();
    }
  }

  // counts for software and contracts (onsite)
  $sw_count = 0; $ct_count = 0;
  // Prefer counting from the dedicated onsite tables if they exist, otherwise fallback to issued_records join
  if(isset($cat_ids['software'])){
    $res = $db->query("SELECT COUNT(*) AS c FROM software_onsite");
    if($res && $res->num_rows>0){ $row = $res->fetch_assoc(); $sw_count = (int)$row['c']; $res->free(); }
    else {
      $sql = "SELECT COUNT(*) AS c FROM issued_records r JOIN items i ON r.item_id=i.id WHERE i.category_id = " . (int)$cat_ids['software'];
      $res2 = $db->query($sql);
      if($res2){ $row2 = $res2->fetch_assoc(); $sw_count = (int)$row2['c']; $res2->free(); }
    }
  }
  if(isset($cat_ids['contracts'])){
    $res = $db->query("SELECT COUNT(*) AS c FROM contracts_onsite");
    if($res && $res->num_rows>0){ $row = $res->fetch_assoc(); $ct_count = (int)$row['c']; $res->free(); }
    else {
      $sql = "SELECT COUNT(*) AS c FROM issued_records r JOIN items i ON r.item_id=i.id WHERE i.category_id = " . (int)$cat_ids['contracts'];
      $res2 = $db->query($sql);
      if($res2){ $row2 = $res2->fetch_assoc(); $ct_count = (int)$row2['c']; $res2->free(); }
    }
  }
} else {
  $db = null; // no DB connection
  $hw_counts = ['ISSUED'=>250,'RETURNED'=>14,'BORROWED'=>25,'ONSITE'=>107];
  $sw_count = 3; $ct_count = 3;
}
// ensure $cat_ids exists and provide safe numeric category ids for bindings
$cat_ids = (isset($cat_ids) && is_array($cat_ids)) ? $cat_ids : [];
$hw_cat = isset($cat_ids['hardware']) ? (int)$cat_ids['hardware'] : 0;
$sw_cat = isset($cat_ids['software']) ? (int)$cat_ids['software'] : 0;
$ct_cat = isset($cat_ids['contracts']) ? (int)$cat_ids['contracts'] : 0;

// Shared view icon used by hardware, software and contracts lists.
$png_path_rel = 'assets/images/icons/Viewicon.png';
$png_path_abs = __DIR__ . '/assets/images/icons/Viewicon.png';
$fallback_svg = 'assets/images/icons/icon-eye.svg';
$use_src = file_exists($png_path_abs) ? $png_path_rel : $fallback_svg;
$eye_svg_inner = '<img src="' . $use_src . '" class="svg-icon" alt="View">';
$eye_svg = '<span class="view-badge">' . $eye_svg_inner . '</span>';
// Note: `esc()` is provided centrally by `inc/session.php` to avoid duplicate definitions.

// AJAX: dashboard metrics endpoint (return JSON for charts)
if(isset($_GET['action']) && $_GET['action'] === 'dashboard_metrics'){
  // Ensure we return only JSON for this AJAX endpoint — suppress any accidental warnings/HTML
  @ini_set('display_errors', 0);
  if(function_exists('ob_start')) ob_start();
  header('Content-Type: application/json');
  $out = [];
  // Build last 6 months labels
  $labels = [];
  for($i=5;$i>=0;$i--){ $labels[] = date('Y-m', strtotime("-$i month")); }
  if($db && !$db->connect_error){
    // issued per month (best-effort)
    $issued = [];
    // Build a safe COALESCE of available date columns in `issued_records` to avoid SQL errors
    $possibleDates = ['date_issued','date_borrowed','due_date','date_returned','created_at'];
    $available = [];
    foreach($possibleDates as $cname){
      $q = $db->query("SHOW COLUMNS FROM `issued_records` LIKE '" . $db->real_escape_string($cname) . "'");
      if($q && $q->num_rows > 0){ $available[] = $cname; $q->free(); }
    }
    if(count($available) > 0){
      $coalesce = implode(', ', array_map(function($c){ return $c; }, $available));
      $sql = "SELECT DATE_FORMAT(COALESCE($coalesce),'%Y-%m') AS m, COUNT(*) AS c FROM issued_records GROUP BY m ORDER BY m DESC LIMIT 12";
      if($res = $db->query($sql)){
        while($r = $res->fetch_assoc()) $issued[$r['m']] = (int)$r['c'];
        $res->free();
      }
    }
    $issued_data = [];
    foreach($labels as $m) $issued_data[] = isset($issued[$m]) ? $issued[$m] : 0;

    // tasks completed per category (returned = completed)
    $tasks = [];
    $sql2 = "SELECT i.category_id AS cid, COUNT(*) AS c FROM issued_records r JOIN items i ON r.item_id=i.id WHERE r.status='RETURNED' GROUP BY i.category_id";
    if($res2 = $db->query($sql2)){
      while($r2 = $res2->fetch_assoc()) $tasks[(int)$r2['cid']] = (int)$r2['c'];
      $res2->free();
    }
    // categories table may use `title` or older `name` column names; prefer title then name then slug
    $catnames = [];
    $catLabelCol = 'slug';
    $qTitle = $db->query("SHOW COLUMNS FROM `categories` LIKE 'title'");
    if($qTitle && $qTitle->num_rows>0){ $catLabelCol = 'title'; $qTitle->free(); }
    else {
      $qName = $db->query("SHOW COLUMNS FROM `categories` LIKE 'name'");
      if($qName && $qName->num_rows>0){ $catLabelCol = 'name'; $qName->free(); }
    }
    if($res3 = $db->query("SELECT id, " . $db->real_escape_string($catLabelCol) . " AS label FROM categories")){
      while($r3 = $res3->fetch_assoc()) $catnames[(int)$r3['id']] = $r3['label'];
      $res3->free();
    }
    // Build a stable categories breakdown for the Activity Overview doughnut.
    // Prefer onsite counts per major category (hardware/software/contracts)
    $categories = [
      ['label' => 'Hardware', 'count' => isset($hw_counts['ONSITE']) ? (int)$hw_counts['ONSITE'] : 0],
      ['label' => 'Software', 'count' => (int)$sw_count],
      ['label' => 'Contracts', 'count' => (int)$ct_count],
    ];

    // attempt to derive logins / actions counts and approximate session hours by parsing server-side logs
    $logfile = __DIR__ . '/logs/errors.log';
    $login_counts = array_fill_keys($labels, 0);
    $action_counts = array_fill_keys($labels, 0);
    $hours_seconds = array_fill_keys($labels, 0);
    // sessions map: identifier => stack of login timestamps (allow multiple concurrent logins per id)
    $openSessions = [];
    if(file_exists($logfile) && is_readable($logfile)){
      $fh = @fopen($logfile, 'r');
      if($fh){
        while(($line = fgets($fh)) !== false){
          $line = trim($line);
          if($line === '') continue;
          $start = strpos($line, '{');
          if($start === false) continue;
          $json = substr($line, $start);
          $data = json_decode($json, true);
          if(!is_array($data)) continue;
          $time = isset($data['time']) ? $data['time'] : (isset($data['data']['time']) ? $data['data']['time'] : null);
          if(!$time) continue;
          $m = @date('Y-m', strtotime($time));
          if(!$m || !in_array($m, $labels)) continue;
          // actions: edit_request/edit_redirect markers in logs
          if(isset($data['type']) && ($data['type'] === 'edit_request' || $data['type'] === 'edit_redirect')) $action_counts[$m]++;
          if(isset($data['0']) && $data['0'] === 'edit_redirect') $action_counts[$m]++;
          // auth events: try to capture login/logout and attribute durations
          if(isset($data['type']) && $data['type'] === 'auth'){
            $msg = strtolower(isset($data['message']) ? $data['message'] : (isset($data['msg']) ? $data['msg'] : ''));
            // identify actor (username/ip/remote)
            $who = isset($data['user']) ? $data['user'] : (isset($data['username']) ? $data['username'] : (isset($data['ip']) ? $data['ip'] : (isset($data['remote']) ? $data['remote'] : 'unknown')));
            $ts = @strtotime($time);
            if(strpos($msg, 'logout') !== false || strpos($msg, 'session end') !== false || strpos($msg, 'signed out') !== false){
              // close most recent open login for this actor
              if(isset($openSessions[$who]) && count($openSessions[$who])>0){
                $loginTs = array_pop($openSessions[$who]);
                if($loginTs && $ts && $ts > $loginTs){
                  $delta = $ts - $loginTs;
                  // attribute seconds to the month of the login time (best-effort)
                  $monthKey = date('Y-m', $loginTs);
                  if(!isset($hours_seconds[$monthKey])) $hours_seconds[$monthKey] = 0;
                  $hours_seconds[$monthKey] += $delta;
                }
              }
            } else {
              // treat as a login-type event when message contains 'login' or generic auth
              if(strpos($msg, 'login') !== false || strpos($msg, 'auth') !== false || strpos($msg, 'signin') !== false){
                $login_counts[$m]++;
                $openSessions[$who][] = $ts ?: strtotime($time);
              }
            }
          }
        }
        fclose($fh);
      }
    }
    // For any still-open sessions, attribute a default 1 hour each (heuristic)
    foreach($openSessions as $who => $stack){
      if(!is_array($stack)) continue;
      foreach($stack as $loginTs){
        $monthKey = date('Y-m', $loginTs);
        if(!isset($hours_seconds[$monthKey])) $hours_seconds[$monthKey] = 0;
        $hours_seconds[$monthKey] += 3600; // 1 hour per orphaned login
      }
    }
    // build arrays for JSON output
    $logins = [];
    $actions = [];
    $hours = [];
    foreach($labels as $m){
      $logins[] = isset($login_counts[$m]) ? (int)$login_counts[$m] : 0;
      $actions[] = isset($action_counts[$m]) ? (int)$action_counts[$m] : 0;
      $secs = isset($hours_seconds[$m]) ? (int)$hours_seconds[$m] : 0;
      $hours[] = round($secs / 3600, 2);
    }

    $out = ['labels'=>$labels,'issued'=>$issued_data,'logins'=>$logins,'actions'=>$actions,'hours'=>$hours,'categories'=>$categories,'software_on_site'=>(int)$sw_count,'contracts_on_site'=>(int)$ct_count,'hardware_on_site'=> (int)$hw_counts['ONSITE']];
    // discard any buffered output that may have been produced by warnings/notices
    if(function_exists('ob_get_level')){ while(ob_get_level() > 0){ @ob_end_clean(); } }
    echo json_encode($out);
    exit;
  }
  // fallback sample (also include small logins/actions samples)
  $out = ['labels'=>$labels,'issued'=>[12,9,15,10,18,14],'logins'=>[6,8,5,9,7,10],'actions'=>[20,34,18,27,22,30],'hours'=>[8,9,7,10,6,11],'categories'=>[['label'=>'Hardware','count'=>34],['label'=>'Software','count'=>8],['label'=>'Contracts','count'=>3]],'software_on_site'=>$sw_count,'contracts_on_site'=>$ct_count,'hardware_on_site'=> $hw_counts['ONSITE']];
  if(function_exists('ob_get_level')){ while(ob_get_level() > 0){ @ob_end_clean(); } }
  echo json_encode($out); exit;
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Dashboard - Negros Power</title>
  <link rel="stylesheet" href="assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/assets/css/style.css'); ?>">
  <link rel="icon" type="image/png" href="assets/images/NegrosPowerimglogo.png">
  <link rel="shortcut icon" href="assets/images/NegrosPowerimglogo.png">
  <link rel="stylesheet" href="assets/css/theme-futuristic.css?v=<?php echo filemtime(__DIR__ . '/assets/css/theme-futuristic.css'); ?>">
  <style>
    /* Sidebar submenu for Categories */
    .side-nav .has-sub{display:flex;flex-direction:column}
    .side-nav .has-sub > a.submenu-toggle{cursor:pointer}
    .side-nav .has-sub .submenu{display:none;flex-direction:column;margin-left:10px}
    .side-nav .has-sub:hover .submenu{display:flex}
    .side-nav .has-sub.open .submenu{display:flex}
    .side-nav .has-sub .submenu a{padding:8px 12px;color:#fff;opacity:0.95;font-size:14px;text-decoration:none}
    .side-nav .has-sub .submenu a:hover{background:rgba(255,255,255,0.03)}
    /* nested submenu specifics */
    .side-nav .has-sub .submenu .has-sub{margin-left:6px}
    .side-nav .has-sub .submenu .submenu{margin-left:12px;font-size:13px}
    .side-nav .has-sub .submenu .submenu a{padding:6px 12px;color:#eee}
    .side-nav .has-sub .submenu a.active{background:rgba(255,255,255,0.06);font-weight:700;border-radius:4px}
    /* brand logo sizing */
    .brand-center img.brand-logo{max-width:360px;height:auto;display:block;margin:0 auto}
    /* Sidebar overrides to ensure consistent layout (collapsed by default; expands on hover on desktop) */
    .sidebar{width:72px}
    .sidebar-brand{display:flex;align-items:center;gap:12px;font-weight:800;font-size:18px;text-transform:uppercase;letter-spacing:1px;margin-bottom:20px}
    .sidebar-brand .brand-icon{width:36px;height:36px;flex:0 0 36px;border-radius:6px;background-repeat:no-repeat;background-position:center;background-size:contain;background-image:url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'><rect x='3' y='3' width='8' height='8' fill='%23ffffff' rx='1'/><rect x='13' y='3' width='8' height='8' fill='%23ffffff' rx='1'/><rect x='3' y='13' width='8' height='8' fill='%23ffffff' rx='1'/><rect x='13' y='13' width='8' height='8' fill='%23ffffff' rx='1'/></svg>")}
    .dash-topbar{margin-left:72px}
    .dash-main{margin-left:72px}
    /* make cards clearly clickable */
    .card{cursor:pointer}
    .card-link{display:block;color:inherit;text-decoration:none}
    /* Table and form UI tweaks */
    /* Let the table grow horizontally when content needs space; wrapper will scroll */
    .detail-table { width:auto; min-width:100%; border-collapse:collapse; font-size:14px; table-layout:auto }
    .detail-table thead th { background:#fafafa; padding:8px 10px; border-bottom:1px solid #eee; color:#444 }
    .detail-table tbody td { padding:10px 8px; border-bottom:1px solid #f1f1f1; white-space:nowrap }
    .detail-table tbody tr:nth-child(odd){ background:#fff }
    .detail-table tbody tr:nth-child(even){ background:#fbfbfb }
    form.search-inline input[type="text"]{ border:1px solid #ddd; padding:8px; border-radius:6px }
    form.search-inline button{ background:#0078d4;color:#fff;border:none;padding:8px 12px;border-radius:6px }
    .pagination a{ color:#0078d4; text-decoration:none }
    .pagination strong{ padding:4px 8px; background:#eee; border-radius:4px }
    /* compact pager style similar to sample: Previous | Page X of Y | Next */
    .table-pager{display:flex;align-items:center;gap:12px}
    .pager-button{display:inline-block;padding:8px 14px;border-radius:6px;text-decoration:none;font-weight:700;border:1px solid transparent;transition:all 120ms ease}
    /* previous button: pale-to-light green with subtle inset */
    .pager-prev{background:linear-gradient(#eaf7ed,#dff4e1);color:#1f7a33;border-color:#cfe9c9;box-shadow:inset 0 -2px 0 rgba(0,0,0,0.03)}
    .pager-prev:hover{background:linear-gradient(#dff4e1,#cfeec7)}
    /* next button: stronger green, solid with subtle lift */
    .pager-next{background:linear-gradient(#3cc456,#2e9e3e);color:#ffffff;border-color:#2b8f36;box-shadow:0 2px 0 rgba(0,0,0,0.08)}
    .pager-next:hover{background:linear-gradient(#45c458,#3cc456);transform:translateY(-1px)}
    .pager-button:active{transform:translateY(0)}
    .pager-button.disabled{background:#f3f3f3;color:#999;pointer-events:none;border-color:#e0e0e0;box-shadow:none}
    .pager-info{color:#666;font-weight:600}
    .card.highlight{ box-shadow:0 4px 14px rgba(0,0,0,0.08); transform:translateY(-2px) }
    /* inline stat for detail headers (left column) */
    .inline-stat { width:260px; background:#fff;padding:16px;border-radius:10px;box-shadow:0 6px 18px rgba(0,0,0,0.06); display:flex;align-items:center; gap:12px; margin:18px 0 }
    .inline-stat .icon-wrap{width:56px;height:56px;border-radius:50%;background:#eaf7ed;display:flex;align-items:center;justify-content:center;font-size:20px}
    .inline-stat .stat-body{font-size:18px}
    .inline-stat .stat-num{font-size:28px;font-weight:700}
    /* Improve table column alignment and sizing */
    .detail-table thead th, .detail-table tbody td { vertical-align: middle; }
    .detail-table thead th:nth-child(1), .detail-table tbody td:nth-child(1) { text-align: center; width:36px; }
    .detail-table thead th:nth-child(2), .detail-table tbody td:nth-child(2) { text-align: center; width:36px; }
    .detail-table thead th, .detail-table tbody td { padding:8px 10px; }
    .detail-table td.view-cell, .detail-table thead th.view-cell { text-align:center; }
    /* prevent long text from pushing layout — allow truncation with ellipsis on Item/Serial */
    .detail-table td:nth-child(4), .detail-table td:nth-child(5) { max-width:180px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    /* defective row highlight: stronger red with white text for readability */
    .detail-table tbody tr.defective { background:#c62828; color:#ffffff }
    .detail-table tbody tr.defective td { color:#ffffff }
    .detail-table tbody tr.defective a { color:#ffffff; text-decoration:underline }
    .detail-table tbody tr.expired { background:#ff9800; color:#1b1200 }
    .detail-table tbody tr.expired td { color:#1b1200 }
    .detail-table tbody tr.expired a { color:#1b1200; text-decoration:underline }
    /* legend styles for status swatches */
    .legend{display:flex;gap:12px;align-items:center;margin:10px 0 14px}
    .legend .item{display:flex;align-items:center;gap:8px;font-weight:600;color:#333}
    .legend .swatch{width:18px;height:18px;border-radius:4px;border:1px solid #ddd;display:inline-block}
    .legend .swatch.good{background:#ffffff}
    .legend .swatch.def{background:#c62828}
    .legend .swatch.exp{background:#ff9800}
    .legend .legend-label{font-weight:600;color:#333}
    /* Responsive adjustments */
    /* Modal base styles (desktop-first, enhanced for small screens below) */
    /* Modal: hide when aria-hidden, show when open; ensure clicks register */
    .detail-modal{position:fixed;top:0;left:0;width:100%;height:100%;display:none;align-items:center;justify-content:center;background:rgba(0,0,0,0.35);z-index:9999}
    .detail-modal[aria-hidden="false"]{display:flex}
    .detail-modal-inner{background:#fff;max-width:900px;width:90%;border-radius:10px;box-shadow:0 10px 40px rgba(0,0,0,0.25);padding:18px;max-height:86vh;overflow:auto;position:relative}
    .detail-close{position:absolute;right:18px;top:12px;z-index:10001;cursor:pointer}

    /* Make tables horizontally scrollable on smaller viewports */
    .table-wrap.inner-scroll{overflow-x:auto; -webkit-overflow-scrolling:touch; padding-bottom:18px}
    .table-wrap.inner-scroll .detail-wrap{overflow-x:auto;padding-bottom:14px}
    .table-wrap.inner-scroll .detail-wrap .detail-table{width:max-content; min-width:100%; table-layout:auto}
    .table-wrap.inner-scroll .detail-wrap .detail-table thead th,
    .table-wrap.inner-scroll .detail-wrap .detail-table tbody td{white-space:nowrap; padding:14px 18px}

    @media (max-width: 1100px){
      .sidebar{width:64px}
      .dash-topbar{margin-left:64px}
      .dash-main{margin-left:64px}
      .brand-center img.brand-logo{max-width:260px}
      .detail-table td:nth-child(4), .detail-table td:nth-child(5){max-width:160px}
    }

    @media (max-width: 800px){
      .sidebar{width:56px}
      .dash-topbar{margin-left:56px}
      .dash-main{margin-left:56px}
      .cards{gap:10px}
      .cards .card{flex:1 1 48%;min-width:140px}
      .inline-stat{width:100%;flex-direction:row}
      .detail-table thead th, .detail-table tbody td{font-size:13px;padding:6px}
      .detail-table td:nth-child(4), .detail-table td:nth-child(5){max-width:120px}
      .table-wrap.inner-scroll{overflow:auto}
    }

    @media (max-width: 520px){
      /* Hide sidebar on very small screens to maximize space */
      .sidebar{display:none}
      .dash-topbar{margin-left:0}
      .dash-main{margin-left:0}
      .brand-center img.brand-logo{max-width:180px}
      .cards{flex-direction:column}
      .cards .card{flex:1 1 100%;min-width:0}
      .card-icon{font-size:20px}
      .btn-row{display:flex;flex-wrap:wrap;gap:8px}
      .btn-row .btn{flex:1 1 auto}
      .search-form{display:flex;flex-direction:column;gap:8px}
      .search-input{width:100%}
      .detail-table{font-size:12px}
      .detail-table thead th, .detail-table tbody td{white-space:nowrap}
      .detail-wrap{min-width:320px}
      /* Convert modal to bottom-sheet style on phones */
      .detail-modal-inner{max-width:96%;margin:0;position:fixed;left:8px;right:8px;bottom:10px;border-radius:12px 12px 6px 6px;max-height:72vh}
      .detail-modal .detail-body{max-height:55vh;overflow:auto}
    }
      /* Light-mode adjustments for futuristic theme: ensure modal and flash text is dark for contrast */
      body.futuristic:not(.dark-mode) .detail-modal-inner,
      body.futuristic:not(.dark-mode) .confirm-modal-inner { background: #ffffff !important; color: #062814 !important; border:1px solid rgba(0,0,0,0.06) !important; box-shadow:0 18px 60px rgba(0,0,0,0.06) !important }
      body.futuristic:not(.dark-mode) .confirm-modal-header strong,
      body.futuristic:not(.dark-mode) .confirm-modal-body,
      body.futuristic:not(.dark-mode) .confirm-modal-actions .btn,
      body.futuristic:not(.dark-mode) .flash-message { color: #062814 !important }

    /* Activity Overview layout tweaks */
    .activity-overview{ display:flex; gap:18px; align-items:flex-start; margin-top:14px }
    .activity-left{ flex:1 }
    .activity-right{ width:280px; min-width:220px }
    .activity-card{ background:var(--card-bg); padding:14px; border-radius:10px; box-shadow:var(--card-shadow); }
    #issued-line-chart{ width:100%; height:320px; }
    #activity-pie{ width:100%; height:180px; max-width:180px; margin:0 auto; }
    .pie-wrap{ display:flex; align-items:center; gap:12px }
    .onsite-stats{ display:flex; flex-direction:column; gap:6px; font-size:0.95rem }
  </style>
</head>
<body class="dashboard-body futuristic">
  <?php include __DIR__ . '/inc/sidebar.php'; ?>

  <header class="dash-topbar">
    <div class="topbar-inner">
      <div class="brand-center">
        <img src="assets/images/NegrosPowerimglong.png" alt="Negros Power" class="brand-logo">
      </div>
      <div class="topbar-controls">
        <button id="sidebar-toggle" class="btn light" aria-expanded="false" title="Toggle sidebar">
          <span class="btn-label" style="margin-left:4px">☰</span>
        </button>
        <button id="dark-toggle" class="btn light" aria-pressed="false" title="Toggle dark mode">
          <img src="assets/images/icons/icon-moon.svg" class="svg-icon" alt="Dark mode">
          <span class="btn-label" style="margin-left:8px">Dark</span>
        </button>
      </div>
    </div>
  </header>

  <main class="dash-main">
    <?php $flash = get_flash(); if($flash): ?>
      <div class="flash-wrap">
        <?php if($flash['type']==='success'): ?>
          <div class="flash flash-success">
            <div class="flash-message"><?php echo esc($flash['message']); ?></div>
            <button type="button" class="flash-close" aria-label="Dismiss message">×</button>
          </div>
        <?php else: ?>
          <div class="flash flash-error">
            <div class="flash-message"><?php echo esc($flash['message']); ?></div>
            <button type="button" class="flash-close" aria-label="Dismiss message">×</button>
          </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php if($show_hardware): ?>
    <section class="section">
      <h2 class="section-title">HARDWARE</h2>
      <div class="cards">
        <a href="dashboard.php?cat=hardware&view=issued" class="card-link">
          <div class="card<?php echo ($hw_view === 'issued') ? ' highlight' : ''; ?>">
            <div class="card-icon"><img src="assets/images/icons/icon-laptop.svg" class="svg-icon" alt="Issued"></div>
            <div class="card-body"><div class="card-num"><?php echo isset($hw_counts['ISSUED']) ? $hw_counts['ISSUED'] : 0; ?></div><div class="card-sub">Issued</div></div>
          </div>
        </a>
        <a href="dashboard.php?cat=hardware&view=returned" class="card-link">
          <div class="card<?php echo ($hw_view === 'returned') ? ' highlight' : ''; ?>">
            <div class="card-icon"><img src="assets/images/icons/icon-rotate.svg" class="svg-icon" alt="Returned"></div>
            <div class="card-body"><div class="card-num"><?php echo isset($hw_counts['RETURNED']) ? $hw_counts['RETURNED'] : 0; ?></div><div class="card-sub">Returned / On Stock</div></div>
          </div>
        </a>
        <a href="dashboard.php?cat=hardware&view=borrowed" class="card-link">
          <div class="card<?php echo ($hw_view === 'borrowed') ? ' highlight' : ''; ?>">
            <div class="card-icon"><img src="assets/images/icons/icon-sync.svg" class="svg-icon" alt="Borrowed"></div>
            <div class="card-body"><div class="card-num"><?php echo isset($hw_counts['BORROWED']) ? $hw_counts['BORROWED'] : 0; ?></div><div class="card-sub">Borrowed</div></div>
          </div>
        </a>
        <a href="dashboard.php?cat=hardware&view=onsite" class="card-link">
          <div class="card<?php echo ($hw_view === 'onsite') ? ' highlight' : ''; ?>">
            <div class="card-icon"><img src="assets/images/icons/icon-building.svg" class="svg-icon" alt="On-site"></div>
            <div class="card-body"><div class="card-num"><?php echo isset($hw_counts['ONSITE']) ? $hw_counts['ONSITE'] : 0; ?></div><div class="card-sub">On-Site</div></div>
          </div>
        </a>
      </div>
    </section>
    <?php endif; ?>

    <?php
    // If viewing hardware->issued show a detailed list (server-side)
    if($cat === 'hardware' && in_array($view, ['issued','returned','borrowed','onsite']) && $db):
      // server-side search + pagination for hardware detail views
      $offset = ($page - 1) * $per_page;

      // map view to status value
      $status_map = ['issued'=>'ISSUED','returned'=>'RETURNED','borrowed'=>'BORROWED','onsite'=>'ONSITE'];
      $statusFilter = isset($status_map[$view]) ? $status_map[$view] : 'ISSUED';

      // count total matching rows and build data query
      $use_hw_table = false;
      $hw_table = '';
      if(in_array($view, ['returned','borrowed','onsite'])){
        $map = ['returned'=>'hardware_returned','borrowed'=>'hardware_borrowed','onsite'=>'hardware_onsite'];
        $hw_table = $map[$view] ?? '';
        if($hw_table){
          $chk = $db->query("SELECT 1 FROM `" . $db->real_escape_string($hw_table) . "` LIMIT 1");
          if($chk !== false){ $use_hw_table = true; if($chk->num_rows>0){ $chk->free(); } }
        }
      }

      $total_rows = 0;
      if($use_hw_table){
        // count on dedicated hardware table
        if($search !== ''){
          $searchTerm = '%' . $search . '%';
          $count_sql = "SELECT COUNT(*) AS cnt FROM `" . $db->real_escape_string($hw_table) . "` WHERE (serial_number LIKE ? OR item LIKE ? OR assignee LIKE ? OR `group` LIKE ? OR employee_id LIKE ? )";
          $sc = $db->prepare($count_sql);
          $sc->bind_param('sssss', $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm);
        } else {
          $count_sql = "SELECT COUNT(*) AS cnt FROM `" . $db->real_escape_string($hw_table) . "`";
          $sc = $db->prepare($count_sql);
        }
        $sc->execute(); $cr = $sc->get_result(); if($cr){ $crow = $cr->fetch_assoc(); if($crow) $total_rows = (int)$crow['cnt']; } $sc->close();

        // build data SQL mapping dedicated table columns to expected aliases
        $data_sql = "SELECT id AS rid, issued_record_id, item AS item_type, serial_number, '' AS description, status, assignee AS assignee_name, `group` AS group_name, ";
        if($view === 'returned') $data_sql .= "date_returned AS date_issued, date_borrowed, NULL AS due_date, employee_id, branch, `condition` AS condition_note, file AS file_path";
        elseif($view === 'borrowed') $data_sql .= "NULL AS date_issued, date_borrowed, due_date, employee_id, branch, `condition` AS condition_note, file AS file_path";
        else $data_sql .= "last_seen AS date_issued, NULL AS date_borrowed, NULL AS due_date, employee_id, branch, `condition` AS condition_note, file AS file_path";
        $data_sql .= " FROM `" . $db->real_escape_string($hw_table) . "`";
        if($search !== ''){ $data_sql .= " WHERE (serial_number LIKE ? OR item LIKE ? OR assignee LIKE ? OR `group` LIKE ? OR employee_id LIKE ?)"; }
        $data_sql .= " ORDER BY created_at DESC LIMIT ? OFFSET ?";

        $q = $db->prepare($data_sql);
        if($search !== ''){ $limit = $per_page; $offsetVar = $offset; $q->bind_param('sssssii', $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $limit, $offsetVar); }
        else { $limit = $per_page; $offsetVar = $offset; $q->bind_param('ii', $limit, $offsetVar); }
        $q->execute(); $res = $q->get_result();
      } else {
        // fallback to issued_records join
        if($search !== ''){
          $searchTerm = '%' . $search . '%';
          $count_sql = "SELECT COUNT(*) AS cnt FROM issued_records r JOIN items i ON r.item_id=i.id WHERE i.category_id = ? AND r.status = ? AND (i.serial_number LIKE ? OR i.item_type LIKE ? OR r.assignee_name LIKE ? OR r.group_name LIKE ? OR r.employee_id LIKE ? )";
          $sc = $db->prepare($count_sql);
          $sc->bind_param('issssss', $hw_cat, $statusFilter, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm);
        } else {
          $count_sql = "SELECT COUNT(*) AS cnt FROM issued_records r JOIN items i ON r.item_id=i.id WHERE i.category_id = ? AND r.status = ?";
          $sc = $db->prepare($count_sql);
          $sc->bind_param('is', $hw_cat, $statusFilter);
        }
        $sc->execute(); $cr = $sc->get_result(); if($cr){ $crow = $cr->fetch_assoc(); if($crow) $total_rows = (int)$crow['cnt']; } $sc->close();
        $total_pages = max(1, (int)ceil($total_rows / $per_page));

        // data query with LIMIT/OFFSET
        $data_sql = "SELECT r.id AS rid, i.item_type, i.serial_number, i.description, r.status, r.assignee_name, r.group_name, r.date_issued, r.date_borrowed, r.due_date, r.employee_id, r.branch, r.condition_note, r.file_path FROM issued_records r JOIN items i ON r.item_id=i.id WHERE i.category_id = ? AND r.status = ?";
        if($search !== ''){
          $data_sql .= " AND (i.serial_number LIKE ? OR i.item_type LIKE ? OR r.assignee_name LIKE ? OR r.group_name LIKE ? OR r.employee_id LIKE ?)";
        }
        $data_sql .= " ORDER BY r.date_issued DESC LIMIT ? OFFSET ?";

        $q = $db->prepare($data_sql);
        if($search !== ''){
          $limit = $per_page; $offsetVar = $offset;
          $q->bind_param('issssssii', $hw_cat, $statusFilter, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $limit, $offsetVar);
        } else {
          $limit = $per_page; $offsetVar = $offset;
          $q->bind_param('isii', $hw_cat, $statusFilter, $limit, $offsetVar);
        }
        $q->execute();
        $res = $q->get_result();
      }
      // ensure total_pages available for hw_table branch as well
      if(!$use_hw_table){} else { $total_pages = max(1, (int)ceil($total_rows / $per_page)); }

      // view-specific UI labels/icons
      $view_labels = [
        'issued'=>['title'=>'Issued Items','date_label'=>'Date Issued','icon'=>
          '<svg class="svg-icon" width="20" height="20" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z" stroke="#0a5b33" stroke-width="1.4" fill="#0a5b33" opacity="0.12"/><circle cx="12" cy="12" r="3" fill="#004d2b"/></svg>'
        ],
        'returned'=>['title'=>'Returned / On Stock','date_label'=>'Date Borrowed','icon'=>
          '<svg class="svg-icon" width="20" height="20" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M20 12a8 8 0 1 0-2.3 5.4" stroke="#00763f" stroke-width="1.6" fill="none"/><path d="M20 7v5h-5" stroke="#004d2b" stroke-width="1.6" fill="none"/></svg>'
        ],
        'borrowed'=>['title'=>'Borrowed Items','date_label'=>'Date Borrowed','icon'=>
          '<svg class="svg-icon" width="20" height="20" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M21 12a9 9 0 0 0-9-9" stroke="#00a152" stroke-width="1.6" fill="none"/><path d="M3 12a9 9 0 0 0 9 9" stroke="#00763f" stroke-width="1.6" fill="none"/><polyline points="16 3 21 3 21 8" stroke="#004d2b" stroke-width="1.6" fill="none"/><polyline points="8 21 3 21 3 16" stroke="#004d2b" stroke-width="1.6" fill="none"/></svg>'
        ],
        'onsite'=>['title'=>'On-Site Items','date_label'=>'Last Seen','icon'=>
          '<svg class="svg-icon" width="20" height="20" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><rect x="3" y="3" width="8" height="8" fill="#0a5b33" rx="1"/><rect x="13" y="3" width="8" height="8" fill="#0a5b33" rx="1"/><rect x="3" y="13" width="8" height="8" fill="#0a5b33" rx="1"/><rect x="13" y="13" width="8" height="8" fill="#0a5b33" rx="1"/></svg>'
        ],
      ];
      $detail_title = isset($view_labels[$view]) ? $view_labels[$view]['title'] : 'Items';
      $date_col_label = isset($view_labels[$view]) ? $view_labels[$view]['date_label'] : 'Date Issued';
      // $eye_svg is defined globally above to allow reuse across categories
      $view_icon = $eye_svg;
    ?>
    <section class="section">
      <h2 class="section-title"><?php echo esc($detail_title); ?></h2>
        <?php if($cat==='hardware'): ?>
          <div class="legend">
            <?php if(in_array($view, ['borrowed'])): ?>
              <div class="item"><span class="swatch good" aria-hidden="true"></span><span class="legend-label">White = Good and On Date</span></div>
              <div class="item"><span class="swatch def" aria-hidden="true"></span><span class="legend-label">Red = Defective</span></div>
              <div class="item"><span class="swatch exp" aria-hidden="true"></span><span class="legend-label">Orange = Expired</span></div>
            <?php else: ?>
              <div class="item"><span class="swatch good" aria-hidden="true"></span><span class="legend-label">White = Good</span></div>
              <div class="item"><span class="swatch def" aria-hidden="true"></span><span class="legend-label">Red = Defective</span></div>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      <div class="content-wrap">
        <?php if(in_array($cat, ['hardware','software','contracts']) && in_array($view, ['issued','returned','borrowed','onsite'])): ?>
        <div class="btn-row">
          <a href="issued_add.php?cat=<?php echo urlencode($cat); ?>&view=<?php echo urlencode($view); ?>" class="btn">Add</a>
          <button class="btn btn-edit" data-cat="<?php echo esc($cat); ?>" data-view="<?php echo esc($view); ?>" disabled>Edit</button>
          
          <form id="delete-form" method="post" action="issued_actions.php?action=delete" style="display:inline">
            <?php echo csrf_input(); ?>
            <input type="hidden" name="cat" value="<?php echo esc($cat); ?>">
              <input type="hidden" name="view" value="<?php echo esc($view); ?>">
            <input type="hidden" name="ids" id="delete-ids">
            <button type="submit" id="btn-delete" disabled class="btn light">Delete Selected</button>
          </form>
          <a href="issued_actions.php?action=export&cat=<?php echo urlencode($cat); ?>&view=<?php echo urlencode($view); ?>&q=<?php echo urlencode($search); ?>" class="btn">Download .csv file</a>
        </div>
        <?php endif; ?>
        <form method="get" class="search-form">
          <input type="hidden" name="cat" value="<?php echo esc($cat); ?>">
          <input type="hidden" name="view" value="<?php echo esc($view); ?>">
          <input type="text" name="q" value="<?php echo esc($search); ?>" placeholder="Search serial, item, assignee, group, emp id" class="search-input">
          <button type="submit" class="search-btn">Search</button>
        </form>
        <div class="table-wrap inner-scroll">
          <div class="detail-wrap">
            <table class="detail-table">
          <thead>
            <tr style="text-align:left;color:#666">
              <?php $assignee_label = (isset($view) && in_array($view, ['returned','onsite'])) ? 'Previous Owner' : 'Assignee'; ?>
              <?php if(in_array($cat, ['hardware','software','contracts']) && in_array($view, ['issued','returned','borrowed','onsite'])): ?><th style="width:36px"><input type="checkbox" id="select-all"></th><?php endif; ?>
              <th></th>
              <th class="col-status">Status</th>
              <th>Item</th>
              <th>Serial Number</th>
              <th><?php echo esc($assignee_label); ?></th>
              <th>Group</th>
              <th><?php echo esc($date_col_label); ?></th>
              <?php if($view === 'borrowed'): ?><th>Due Date</th><?php endif; ?>
              <?php if($view === 'returned'): ?><th>Date Returned</th><?php endif; ?>
              <th>Employee ID</th>
              <th>Branch</th>
              <th class="col-condition">Condition</th>
              <th>File</th>
            </tr>
          </thead>
          <tbody>
          <?php if(isset($res) && $res): while($row = $res->fetch_assoc()): ?>
            <?php
              $desc = json_decode($row['description'] ?? '[]', true) ?: [];
              // determine a sensible "last seen" value: prefer date_issued, then date_borrowed, then due_date, then description.last_seen
              $last_seen = '';
              if(!empty($row['date_issued'])) $last_seen = $row['date_issued'];
              elseif(!empty($row['date_borrowed'])) $last_seen = $row['date_borrowed'];
              elseif(!empty($row['due_date'])) $last_seen = $row['due_date'];
              elseif(!empty($desc['last_seen'])) $last_seen = $desc['last_seen'];
              // employee id fallback to description keys if missing
              $empval = '';
              if(!empty($row['employee_id'])) $empval = $row['employee_id'];
              elseif(!empty($desc['employee_id'])) $empval = $desc['employee_id'];
              elseif(!empty($desc['emp_id'])) $empval = $desc['emp_id'];
            ?>
            <?php
              // Determine if this item should be highlighted (defective or due)
                $is_defective = false;
                $cond_text = '';
                if(!empty($row['condition_note'])) $cond_text = $row['condition_note'];
                elseif(!empty($desc['condition'])) $cond_text = $desc['condition'];
                elseif(!empty($desc['status'])) $cond_text = $desc['status'];

                // If viewing returned/borrowed, detect expired (past due) separately
                // Also, for returned items, consider explicit condition/status markers (e.g. "defective")
                $is_expired = false;
                if(in_array($view, ['returned','borrowed'])){
                  $due_date = '';
                  if(!empty($row['due_date'])) $due_date = $row['due_date'];
                  elseif(!empty($desc['due_date'])) $due_date = $desc['due_date'];
                  if(!empty($due_date)){
                    $due_ts = @strtotime($due_date);
                    $today_ts = strtotime(date('Y-m-d'));
                    // mark as expired when due date is today or in the past
                    if($due_ts !== false && $due_ts <= $today_ts){
                      $is_expired = true;
                    }
                  }

                  // Also check condition/status text for defect indicators (applies to returned items too)
                  if(!empty($cond_text) && preg_match('/defec|defect|broken|faulty|damag|not working/i', $cond_text)){
                    $is_defective = true;
                  }
                  if(isset($row['status']) && preg_match('/defec|defective|faulty/i', $row['status'])){
                    $is_defective = true;
                  }
                } else {
                  // Normalize and check for common defect indicators for other views
                  if(!empty($cond_text) && preg_match('/defec|defect|broken|faulty|damag|not working/i', $cond_text)){
                    $is_defective = true;
                  }
                  if(isset($row['status']) && preg_match('/defec|defective|faulty/i', $row['status'])){
                    $is_defective = true;
                  }
                }
            ?>
            <tr<?php echo $is_defective ? ' class="defective"' : ($is_expired ? ' class="expired"' : ''); ?>>
              <?php if(in_array($cat, ['hardware','software','contracts']) && in_array($view, ['issued','returned','borrowed','onsite'])): ?><td><input type="checkbox" class="row-select" value="<?php echo (int)$row['rid']; ?>"></td><?php endif; ?>
              <td class="view-cell" title="View details" data-type="<?php echo ($use_hw_table ? 'hardware' : 'issued'); ?>" data-id="<?php echo (int)(isset($row['issued_record_id']) && $row['issued_record_id'] ? $row['issued_record_id'] : $row['rid']); ?>"><?php echo $view_icon; ?></td>
              <td class="col-status"><?php echo esc($row['status']); ?></td>
              <td><?php echo esc($row['item_type']); ?></td>
              <td><?php echo esc($row['serial_number']); ?></td>
              <td><?php echo esc($row['assignee_name']); ?></td>
              <td><?php echo esc($row['group_name']); ?></td>
              <td><?php echo esc($last_seen ?: '-'); ?></td>
              <?php if($view === 'borrowed'): ?><td><?php echo esc($row['due_date']); ?></td><?php endif; ?>
              <?php if($view === 'returned'): ?><td><?php echo esc($row['date_borrowed']); ?></td><?php endif; ?>
              <td><?php echo esc($empval ?: '-'); ?></td>
              <td class="col-branch"><?php echo esc($row['branch']); ?></td>
              <td class="col-condition"><?php echo esc($row['condition_note']); ?></td>
              <td><?php if(!empty($row['file_path'])): ?><a href="view_file.php?file=<?php echo urlencode($row['file_path']); ?>" target="_blank">View File</a><?php else: ?>-<?php endif; ?></td>
            </tr>
          <?php endwhile; else: ?>
            <tr><td colspan="13" style="color:#666;padding:12px">No issued items found.</td></tr>
          <?php endif; ?>
          </tbody>
          </table>

          <div class="table-footer">
          <div class="table-count">Showing <?php echo ($total_rows>0) ? ($offset+1) : 0; ?> - <?php echo min($offset+$per_page,$total_rows); ?> of <?php echo $total_rows; ?></div>
          <div class="table-pager">
            <?php if($page>1): ?>
              <a href="?cat=<?php echo urlencode($cat); ?>&view=<?php echo urlencode($view); ?>&q=<?php echo urlencode($search); ?>&page=<?php echo $page-1; ?>" class="pager-button pager-prev">Previous</a>
            <?php else: ?>
              <span class="pager-button pager-prev disabled">Previous</span>
            <?php endif; ?>
            <span class="pager-info">Page <?php echo $page; ?> of <?php echo $total_pages; ?></span>
            <?php if($page<$total_pages): ?>
              <a href="?cat=<?php echo urlencode($cat); ?>&view=<?php echo urlencode($view); ?>&q=<?php echo urlencode($search); ?>&page=<?php echo $page+1; ?>" class="pager-button pager-next">Next</a>
            <?php else: ?>
              <span class="pager-button pager-next disabled">Next</span>
            <?php endif; ?>
          </div>
        </div>
            </div> <!-- .detail-wrap -->
        </div> <!-- .table-wrap.inner-scroll -->

    </section>
    <?php
      if(isset($res)) $res->free();
      if(isset($q)) $q->close();
    endif;
    ?>

    <?php
    // Software onsite detailed view

    if($cat === 'software' && $view === 'onsite' && $db):
      $offset = ($page - 1) * $per_page;
      // Build count query
      if($search !== ''){
        $searchTerm = '%' . $search . '%';
        $count_sql = "SELECT COUNT(*) AS cnt FROM software_onsite WHERE serial_number LIKE ? OR assignee_name LIKE ? OR license LIKE ? OR software LIKE ? OR `group` LIKE ? OR department LIKE ? OR division LIKE ?";
        $sc = $db->prepare($count_sql);
        $sc->bind_param('sssssss', $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm);
      } else {
        $count_sql = "SELECT COUNT(*) AS cnt FROM software_onsite";
        $sc = $db->prepare($count_sql);
      }
      $sc->execute();
      $cr = $sc->get_result();
      $total_rows = 0; if($cr){ $crow = $cr->fetch_assoc(); if($crow) $total_rows = (int)$crow['cnt']; }
      $sc->close();
      $total_pages = max(1, (int)ceil($total_rows / $per_page));

      // Build data query
      $data_sql = "SELECT * FROM software_onsite";
      if($search !== ''){
        $data_sql .= " WHERE serial_number LIKE ? OR assignee_name LIKE ? OR license LIKE ? OR software LIKE ? OR `group` LIKE ? OR department LIKE ? OR division LIKE ?";
      }
      $data_sql .= " ORDER BY date_issued DESC LIMIT ? OFFSET ?";
      $q = $db->prepare($data_sql);
      if($search !== ''){
        $limit = $per_page; $offsetVar = $offset;
        $q->bind_param('sssssssi', $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $limit, $offsetVar);
      } else {
        $limit = $per_page; $offsetVar = $offset;
        $q->bind_param('ii', $limit, $offsetVar);
      }
      $q->execute();
      $res_sw = $q->get_result();

      $detail_title_sw = 'Software On-Site';
      $stat_sw_html = '<div class="inline-stat center"><div class="icon-wrap"><img src="assets/images/icons/icon-code.svg" class="svg-icon" alt="Software"></div><div class="stat-body"><div class="stat-num">'.(int)$sw_count.'</div><div class="stat-sub">On-Site</div></div></div>';
    ?>
      <section class="section">
        <h2 class="section-title"><?php echo esc($detail_title_sw); ?></h2>
        <?php echo $stat_sw_html; ?>
      <div class="content-wrap">
        <div class="legend">
          <div class="item"><span class="swatch good" aria-hidden="true"></span><span class="legend-label">White = Not yet Due</span></div>
          <div class="item"><span class="swatch exp" aria-hidden="true"></span><span class="legend-label">Orange = Expired</span></div>
        </div>
        <div class="btn-row">
          <a href="issued_add.php?cat=software&view=<?php echo urlencode($view); ?>" class="btn">Add</a>
          <button class="btn btn-edit" data-cat="software" data-view="<?php echo esc($view); ?>" disabled>Edit</button>
          
          <form id="delete-form" method="post" action="issued_actions.php?action=delete" style="display:inline">
            <?php echo csrf_input(); ?>
            <input type="hidden" name="ids" id="delete-ids">
            <button type="submit" id="btn-delete" disabled class="btn light">Delete Selected</button>
          </form>
          <a href="issued_actions.php?action=export&cat=software&view=onsite&q=<?php echo urlencode($search); ?>" class="btn" style="background:#28a745;color:#fff;padding:8px 14px;border-radius:6px;text-decoration:none">Download .csv file</a>
        </div>
        <form method="get" class="search-form">
          <input type="hidden" name="cat" value="software">
          <input type="hidden" name="view" value="onsite">
          <input type="text" name="q" value="<?php echo esc($search); ?>" placeholder="Search serial, item, assignee, group, emp id" class="search-input">
          <button type="submit" class="search-btn">Search</button>
        </form>
        <div class="table-wrap inner-scroll">
          <div class="detail-wrap">
            <table class="detail-table">
          <thead>
            <tr>
              <th style="width:36px"><input type="checkbox" id="select-all"></th>
              <th></th>
              <th>Serial Number</th>
              <th>Assignee Name</th>
              <th>Expiry</th>
              <th>License</th>
              <th>Software</th>
              <th>Group</th>
              <th>Department</th>
              <th>Division</th>
              <th>Date Issued</th>
              <th>File</th>
            </tr>
          </thead>
          <tbody>
          <?php if($res_sw && $res_sw->num_rows>0): while($row = $res_sw->fetch_assoc()): ?>
            <?php
              $is_expired = false;
              if(!empty($row['expiry'])){
                $exp_ts = @strtotime($row['expiry']);
                $today_ts = strtotime(date('Y-m-d'));
                if($exp_ts !== false && $exp_ts <= $today_ts) $is_expired = true;
              }
            ?>
            <tr<?php echo $is_expired ? ' class="expired"' : ''; ?>>
              <td><input type="checkbox" class="row-select" value="<?php echo (int)$row['id']; ?>"></td>
              <td class="view-cell" title="View details" data-type="software" data-id="<?php echo (int)$row['id']; ?>">
                <?php echo $eye_svg; ?>
              </td>
              <td><?php echo esc($row['serial_number']); ?></td>
              <td><?php echo esc($row['assignee_name']); ?></td>
              <td><?php echo esc($row['expiry']); ?></td>
              <td><?php echo esc($row['license']); ?></td>
              <td><?php echo esc($row['software']); ?></td>
              <td><?php echo esc($row['group']); ?></td>
              <td><?php echo esc($row['department']); ?></td>
              <td><?php echo esc($row['division']); ?></td>
              <td><?php echo esc($row['date_issued']); ?></td>
              <td><?php if(!empty($row['file'])): ?><a href="view_file.php?file=<?php echo urlencode($row['file']); ?>" target="_blank">View</a><?php else: ?>-<?php endif; ?></td>
            </tr>
          <?php endwhile; else: ?>
            <tr><td colspan="12" style="color:#666;padding:12px">No software onsite items found.</td></tr>
          <?php endif; ?>
          </tbody>
            </table>
          </div> <!-- .detail-wrap -->
        </div> <!-- .table-wrap.inner-scroll -->
        <div class="table-footer">
          <div class="table-count">Showing <?php echo ($total_rows>0) ? ($offset+1) : 0; ?> - <?php echo min($offset+$per_page,$total_rows); ?> of <?php echo $total_rows; ?></div>
          <div class="table-pager">
            <?php if($page>1): ?>
              <a href="?cat=software&view=onsite&q=<?php echo urlencode($search); ?>&page=<?php echo $page-1; ?>" class="pager-button pager-prev">Previous</a>
            <?php else: ?>
              <span class="pager-button pager-prev disabled">Previous</span>
            <?php endif; ?>
            <span class="pager-info">Page <?php echo $page; ?> of <?php echo $total_pages; ?></span>
            <?php if($page<$total_pages): ?>
              <a href="?cat=software&view=onsite&q=<?php echo urlencode($search); ?>&page=<?php echo $page+1; ?>" class="pager-button pager-next">Next</a>
            <?php else: ?>
              <span class="pager-button pager-next disabled">Next</span>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </section>
    <?php if(isset($res_sw)) { $res_sw->free(); } if(isset($q)){ $q->close(); } endif; ?>

    <?php
    // Contracts onsite detailed view
    if($cat === 'contracts' && $view === 'onsite' && $db && isset($cat_ids['contracts'])):
      $offset = ($page - 1) * $per_page;
      if($search !== ''){
        $searchTerm = '%' . $search . '%';
        $count_sql = "SELECT COUNT(*) AS cnt FROM contracts_onsite WHERE project_name LIKE ? OR description LIKE ? OR vendor LIKE ? OR `group` LIKE ? OR department LIKE ? OR division LIKE ?";
        $sc = $db->prepare($count_sql);
        $sc->bind_param('ssssss', $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm);
      } else {
        $count_sql = "SELECT COUNT(*) AS cnt FROM contracts_onsite";
        $sc = $db->prepare($count_sql);
      }
      $sc->execute();
      $cr = $sc->get_result();
      $total_rows = 0; if($cr){ $crow = $cr->fetch_assoc(); if($crow) $total_rows = (int)$crow['cnt']; }
      $sc->close();
      $total_pages = max(1, (int)ceil($total_rows / $per_page));

      $data_sql = "SELECT * FROM contracts_onsite";
      if($search !== ''){
        $data_sql .= " WHERE project_name LIKE ? OR description LIKE ? OR vendor LIKE ? OR `group` LIKE ? OR department LIKE ? OR division LIKE ?";
      }
      $data_sql .= " ORDER BY contract_date DESC LIMIT ? OFFSET ?";
      $q = $db->prepare($data_sql);
      if($search !== ''){
        $limit = $per_page; $offsetVar = $offset;
        $q->bind_param('ssssssii', $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $limit, $offsetVar);
      } else {
        $limit = $per_page; $offsetVar = $offset;
        $q->bind_param('ii', $limit, $offsetVar);
      }
      $q->execute();
      $res_ct = $q->get_result();

      $detail_title_ct = 'Contracts On-Site'; $date_col_label_ct = 'Contract Date'; $view_icon_ct = "<img src='assets/images/icons/icon-doc.svg' class='svg-icon' alt='Contract'>";
      $stat_ct_html = '<div class="inline-stat center"><div class="icon-wrap"><img src="assets/images/icons/icon-doc.svg" class="svg-icon" alt="Contracts"></div><div class="stat-body"><div class="stat-num">'.(int)$ct_count.'</div><div class="stat-sub">On-Site</div></div></div>';
    ?>
    <section class="section">
      <h2 class="section-title"><?php echo esc($detail_title_ct); ?></h2>
      <?php echo $stat_ct_html; ?>
      <div class="content-wrap">
        <div class="legend">
          <div class="item"><span class="swatch good" aria-hidden="true"></span><span class="legend-label">White = Not yet Due</span></div>
          <div class="item"><span class="swatch exp" aria-hidden="true"></span><span class="legend-label">Orange = Expired</span></div>
        </div>
        <div class="btn-row">
          <a href="issued_add.php?cat=contracts&view=<?php echo urlencode($view); ?>" class="btn">Add</a>
          <button class="btn btn-edit" data-cat="contracts" data-view="<?php echo esc($view); ?>" disabled>Edit</button>
          
          <form id="delete-form" method="post" action="issued_actions.php?action=delete" style="display:inline">
            <?php echo csrf_input(); ?>
            <input type="hidden" name="ids" id="delete-ids">
            <button type="submit" id="btn-delete" disabled class="btn light">Delete Selected</button>
          </form>
          <a href="issued_actions.php?action=export&cat=contracts&view=onsite&q=<?php echo urlencode($search); ?>" class="btn" style="background:#28a745;color:#fff;padding:8px 14px;border-radius:6px;text-decoration:none">Download .csv file</a>
        </div>
        <form method="get" class="search-form">
          <input type="hidden" name="cat" value="contracts">
          <input type="hidden" name="view" value="onsite">
          <input type="text" name="q" value="<?php echo esc($search); ?>" placeholder="Search project, description, vendor, group" class="search-input">
          <button type="submit" class="search-btn">Search</button>
        </form>
        <div class="table-wrap inner-scroll">
          <div class="detail-wrap">
            <table class="detail-table">
          <thead>
            <tr>
              <th style="width:36px"><input type="checkbox" id="select-all"></th>
              <th></th>
              <th>Project Name</th>
              <th>Description</th>
              <th>Vendor</th>
              <th>Group</th>
              <th>Department</th>
              <th>Division</th>
              <th>Contract Date</th>
              <th>End Date</th>
              <th>File</th>
            </tr>
          </thead>
          <tbody>
          <?php if($res_ct && $res_ct->num_rows>0): while($row = $res_ct->fetch_assoc()): ?>
            <?php
              $is_expired = false;
              if(!empty($row['end_date'])){
                $end_ts = @strtotime($row['end_date']);
                $today_ts = strtotime(date('Y-m-d'));
                if($end_ts !== false && $end_ts <= $today_ts) $is_expired = true;
              }
            ?>
            <tr<?php echo $is_expired ? ' class="expired"' : ''; ?>>
              <td><input type="checkbox" class="row-select" value="<?php echo (int)$row['id']; ?>"></td>
              <td class="view-cell" title="View details" data-type="contracts" data-id="<?php echo (int)$row['id']; ?>">
                <?php echo $eye_svg; ?>
              </td>
              <td><?php echo esc($row['project_name'] ?: '-'); ?></td>
              <td><?php echo esc($row['description'] ?: '-'); ?></td>
              <td><?php echo esc($row['vendor'] ?: '-'); ?></td>
              <td><?php echo esc($row['group'] ?: '-'); ?></td>
              <td><?php echo esc($row['department'] ?: '-'); ?></td>
              <td><?php echo esc($row['division'] ?: '-'); ?></td>
              <td><?php echo esc($row['contract_date'] ?: '-'); ?></td>
              <td><?php echo esc($row['end_date'] ?: '-'); ?></td>
              <td><?php if(!empty($row['file'])): ?><a href="view_file.php?file=<?php echo urlencode($row['file']); ?>" target="_blank">View</a><?php else: ?>-<?php endif; ?></td>
            </tr>
          <?php endwhile; else: ?>
            <tr><td colspan="11" style="color:#666;padding:12px">No contracts onsite items found.</td></tr>
          <?php endif; ?>
          </tbody>
            </table>
            <div class="table-footer">
              <div class="table-count">Showing <?php echo ($total_rows>0) ? ($offset+1) : 0; ?> - <?php echo min($offset+$per_page,$total_rows); ?> of <?php echo $total_rows; ?></div>
              <div class="table-pager">
            <?php if($page>1): ?>
              <a href="?cat=contracts&view=onsite&q=<?php echo urlencode($search); ?>&page=<?php echo $page-1; ?>" class="pager-button pager-prev">Previous</a>
            <?php else: ?>
              <span class="pager-button pager-prev disabled">Previous</span>
            <?php endif; ?>
            <span class="pager-info">Page <?php echo $page; ?> of <?php echo $total_pages; ?></span>
            <?php if($page<$total_pages): ?>
              <a href="?cat=contracts&view=onsite&q=<?php echo urlencode($search); ?>&page=<?php echo $page+1; ?>" class="pager-button pager-next">Next</a>
            <?php else: ?>
              <span class="pager-button pager-next disabled">Next</span>
            <?php endif; ?>
              </div>
            </div>
          </div> <!-- .detail-wrap -->
        </div> <!-- .table-wrap.inner-scroll -->
      </div>
    </section>
    <?php if(isset($res_ct)) { $res_ct->free(); } if(isset($q)){ $q->close(); } endif; ?>

    <?php if($cat === ''): ?>
    <section class="section two-column">
      <?php if($show_software): ?>
      <div>
        <h2 class="section-title">SOFTWARE</h2>
        <div class="cards single">
          <a href="dashboard.php?cat=software&view=onsite" class="card-link">
            <div class="card small"><div class="card-icon"><img src="assets/images/icons/icon-code.svg" class="svg-icon" alt="Software"></div><div class="card-body"><div class="card-num"><?php echo (int)$sw_count; ?></div><div class="card-sub">On-Site</div></div></div>
          </a>
        </div>
      </div>
      <?php endif; ?>

      <?php if($show_contracts): ?>
      <div>
        <h2 class="section-title">CONTRACTS</h2>
        <div class="cards single">
          <a href="dashboard.php?cat=contracts&view=onsite" class="card-link">
            <div class="card small"><div class="card-icon"><img src="assets/images/icons/icon-doc.svg" class="svg-icon" alt="Contracts"></div><div class="card-body"><div class="card-num"><?php echo (int)$ct_count; ?></div><div class="card-sub">On-Site</div></div></div>
          </a>
        </div>
      </div>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <section class="section">
      <h2 class="section-title">Activity Overview</h2>
      <div class="cards activity-cards" style="display:flex;justify-content:center;">
        <div class="card right-chart" style="width:900px;max-width:95%;min-height:320px;padding:20px;box-sizing:border-box;display:flex;flex-direction:column;align-items:center;margin:0 auto;">
          <h3 style="margin-top:0;margin-bottom:12px;font-size:18px;color:inherit;text-align:center">Completed by Category</h3>
          <div class="pie-wrap" style="display:flex;flex-direction:row;align-items:flex-start;gap:28px;width:100%;justify-content:center">
            <canvas id="category-pie-chart" height="380" style="width:360px;height:360px;display:block;flex:0 0 360px"></canvas>
            <div style="flex:1;display:flex;flex-direction:column;align-items:flex-start;gap:12px;min-width:260px;max-width:420px">
              <div id="pie-legend" style="width:100%;text-align:left;font-size:15px;line-height:1.4;margin-top:6px"></div>
              <div id="onsite-stats" style="margin-top:6px;font-size:15px;color:inherit;text-align:left;width:100%">
              <div>Hardware Issued: <strong><?php echo isset($hw_counts['ISSUED']) ? (int)$hw_counts['ISSUED'] : 0; ?></strong></div>
              <div>Hardware Returned / On-stock: <strong><?php echo isset($hw_counts['RETURNED']) ? (int)$hw_counts['RETURNED'] : 0; ?></strong></div>
              <div>Hardware Borrowed: <strong><?php echo isset($hw_counts['BORROWED']) ? (int)$hw_counts['BORROWED'] : 0; ?></strong></div>
              <div>Hardware On-site: <strong><?php echo isset($hw_counts['ONSITE']) ? (int)$hw_counts['ONSITE'] : 0; ?></strong></div>
              <div style="height:8px"></div>
              <div>Software On-site: <strong><?php echo (int)$sw_count; ?></strong></div>
              <div>Contracts On-site: <strong><?php echo (int)$ct_count; ?></strong></div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>
  </main>
<?php
        ?>
  <script>
    // when individual checkboxes change
      var rowChecks = window.rowChecks || Array.prototype.slice.call(document.querySelectorAll('.row-select'));
      var selectAll = window.selectAll || document.getElementById('select-all');
      var btnEdits = window.btnEdits || Array.prototype.slice.call(document.querySelectorAll('.btn-edit'));
      var btnDelete = window.btnDelete || document.getElementById('btn-delete');
      var deleteIds = window.deleteIds || document.getElementById('delete-ids');
      var getSelectedIds = window.getSelectedIds || function(){ return rowChecks.filter(function(cb){ return cb.checked; }).map(function(cb){ return cb.value; }); };
      var refreshButtons = window.refreshButtons || function(){ var sel = getSelectedIds(); var n = sel.length; if(btnEdits && btnEdits.length){ btnEdits.forEach(function(b){ b.disabled = !(n===1); }); } if(btnDelete) btnDelete.disabled = !(n>=1); };
      // Attach row click toggle and view-cell handlers (bind now so they work for software/contracts pages)
      document.querySelectorAll('table tbody tr').forEach(function(tr){
        tr.addEventListener('click', function(ev){
          if(ev.target && ev.target.closest && ev.target.closest('.view-cell')) return;
          var tag = (ev.target && ev.target.tagName) ? ev.target.tagName.toLowerCase() : '';
          if(tag === 'input' || tag === 'a' || tag === 'button' || tag === 'select' || tag === 'label') return;
          var cb = tr.querySelector('.row-select');
          if(cb){ cb.checked = !cb.checked; cb.dispatchEvent(new Event('change')); }
        });
      });

      var _views = document.querySelectorAll('.view-cell');
      console.log('binding view-cells', _views.length);
      _views.forEach(function(td){
        td.addEventListener('click', function(ev){
          ev.stopPropagation();
          var type = td.getAttribute('data-type');
          var id = td.getAttribute('data-id');
          console.log('view-cell clicked', type, id);
          if(!id) return;
          // Fetch record details and populate the detail modal
          // Use category-specific view endpoints so software/contracts return their native fields
          var url = 'issued_actions.php?action=view&id=' + encodeURIComponent(id);
          if(type === 'software') url = 'dashboard.php?action=view_software&id=' + encodeURIComponent(id);
          else if(type === 'contracts') url = 'dashboard.php?action=view_contracts&id=' + encodeURIComponent(id);
          else if(type === 'hardware') url = 'dashboard.php?action=view_hardware&id=' + encodeURIComponent(id);
          fetch(url, { credentials: 'same-origin' }).then(function(resp){
            if(!resp.ok) throw new Error('Network response was not ok');
            return resp.json();
          }).then(function(rec){
            console && console.log && console.log('detail fetch result', rec);
            var body = document.getElementById('detail-body');
            if(!body) return;
            var assigneeLabel = <?php echo json_encode($assignee_label ?? 'Assignee'); ?>;
            function row(label, value){ var tr = document.createElement('div'); tr.style.display='flex'; tr.style.padding='8px 0'; var l = document.createElement('div'); l.style.width='180px'; l.style.fontWeight='700'; l.textContent = label + ':'; var v = document.createElement('div'); v.style.flex='1'; v.textContent = value || ''; tr.appendChild(l); tr.appendChild(v); return tr; }
            body.innerHTML = '';
            if(rec && !rec.error){
                if(type === 'software'){
                body.appendChild(row('ID', rec.id));
                body.appendChild(row('Serial Number', rec.serial_number));
                body.appendChild(row('Assignee Name', rec.assignee_name));
                body.appendChild(row('Expiry', (rec.description && rec.description.expiry_date) ? rec.description.expiry_date : (rec.expiry || '')));
                body.appendChild(row('License', (rec.description && rec.description.license) ? rec.description.license : (rec.license || '')));
                body.appendChild(row('Software', rec.software || ''));
                body.appendChild(row('Group', rec.group_name || rec.group || ''));
                body.appendChild(row('Department', rec.department || ''));
                body.appendChild(row('Division', rec.division || ''));
                body.appendChild(row('Date Issued', rec.date_issued || ''));
                if(rec.file_path){ var fl = document.createElement('div'); fl.style.marginTop='8px'; var a=document.createElement('a'); a.href = rec.file_path; a.target='_blank'; a.textContent='Download / View File'; fl.appendChild(a); body.appendChild(fl); }
              } else if(type === 'contracts'){
                body.appendChild(row('ID', rec.id));
                body.appendChild(row('Project Name', rec.project_name || ''));
                body.appendChild(row('Description', rec.description || ''));
                body.appendChild(row('Vendor', rec.vendor || ''));
                body.appendChild(row('Group', rec.group || rec.group_name || ''));
                body.appendChild(row('Department', rec.department || ''));
                body.appendChild(row('Division', rec.division || ''));
                body.appendChild(row('Contract Date', rec.contract_date || ''));
                body.appendChild(row('End Date', rec.end_date || ''));
                if(rec.file_path){ var fl = document.createElement('div'); fl.style.marginTop='8px'; var a=document.createElement('a'); a.href = rec.file_path; a.target='_blank'; a.textContent='Download / View File'; fl.appendChild(a); body.appendChild(fl); }
                } else {
                body.appendChild(row('ID', rec.id));
                if(rec.item_type) body.appendChild(row('Item', rec.item_type));
                if(rec.serial_number) body.appendChild(row('Serial', rec.serial_number));
                body.appendChild(row('Status', rec.status));
                if(rec.assignee_name) body.appendChild(row(assigneeLabel, rec.assignee_name));
                var desc = rec.description || {};
                if(desc.expiry_date) body.appendChild(row('Expiry Date', desc.expiry_date));
                if(desc.license) body.appendChild(row('License', desc.license));
                if(desc.supplier) body.appendChild(row('Supplier', desc.supplier));
                if(desc.receiver) body.appendChild(row('Receiver', desc.receiver));
                body.appendChild(row('Group', rec.group_name || rec.group || ''));
                if(desc.department) body.appendChild(row('Department', desc.department));
                if(desc.division) body.appendChild(row('Division', desc.division));
                if(desc.position) body.appendChild(row('Position', desc.position));
                var hostVal = desc.host_name || desc.hostname || desc.host;
                if(hostVal) body.appendChild(row('Host Name', hostVal));
                var modelVal = desc.model || desc.model_number || desc.model_no || desc.modelname;
                if(modelVal) body.appendChild(row('Model', modelVal));
                if(desc.brand) body.appendChild(row('Brand', desc.brand));
                if(desc.mouse_sn) body.appendChild(row('Mouse (SN)', desc.mouse_sn));
                if(desc.adapter_sn) body.appendChild(row('Adapter (SN)', desc.adapter_sn));
                var _current_view = '<?php echo addslashes($view); ?>';
                if(type === 'hardware' && _current_view === 'returned'){
                  if(rec.date_borrowed) body.appendChild(row('Date Borrowed', rec.date_borrowed));
                  else if(rec.date_issued) body.appendChild(row('Date Borrowed', rec.date_issued));
                } else if(type === 'hardware' && _current_view === 'onsite'){
                  if(rec.date_issued) body.appendChild(row('Last Seen', rec.date_issued));
                } else {
                  if(rec.date_issued) body.appendChild(row('Date Issued', rec.date_issued));
                  if(rec.date_borrowed) body.appendChild(row('Date Borrowed', rec.date_borrowed));
                }
                if(rec.due_date) body.appendChild(row('Due Date', rec.due_date));
                if(rec.employee_id) body.appendChild(row('Employee ID', rec.employee_id));
                if(rec.branch) body.appendChild(row('Branch', rec.branch));
                if(rec.condition_note) body.appendChild(row('Condition', rec.condition_note));
                for(var k in desc){ if(!desc.hasOwnProperty(k)) continue; if(!desc[k]) continue; var label = k.replace(/_/g,' '); if(['expiry_date','license','supplier','receiver','department','division','position','host_name','hostname','host','model','model_number','model_no','brand','mouse_sn','adapter_sn','date_issued','date_borrowed','due_date','date_returned'].indexOf(k) !== -1) continue; body.appendChild(row(label.charAt(0).toUpperCase()+label.slice(1), desc[k])); }
                if(rec.file_path){ var fl = document.createElement('div'); fl.style.marginTop='8px'; var a=document.createElement('a'); a.href = rec.file_path; a.target='_blank'; a.textContent='Download / View File'; fl.appendChild(a); body.appendChild(fl); }
              }
              var modal = document.getElementById('detail-modal'); if(modal) modal.setAttribute('aria-hidden','false');
            }
          }).catch(function(err){ console && console.error && console.error('detail fetch failed', err); });
        });
      });
      rowChecks.forEach(function(cb){ cb.addEventListener('change', function(){
        // sync select-all
        if(selectAll){ selectAll.checked = rowChecks.length > 0 && rowChecks.every(function(x){ return x.checked; }); }
        refreshButtons();
      }); });

      if(selectAll){ selectAll.addEventListener('change', function(){ var v = selectAll.checked; rowChecks.forEach(function(cb){ cb.checked = v; cb.dispatchEvent(new Event('change')); }); }); }

      // Edit: go to single edit page (per-button; include view for correct context)
      if(btnEdits && btnEdits.length){ btnEdits.forEach(function(btn){ btn.addEventListener('click', function(){ var sel = getSelectedIds(); if(sel.length!==1) return; var cat = btn.dataset.cat || '<?php echo addslashes($cat); ?>'; var viewParam = btn.dataset.view || '<?php echo addslashes($view); ?>'; var url = 'issued_edit.php?id=' + encodeURIComponent(sel[0]) + '&cat=' + encodeURIComponent(cat); url += '&view=' + encodeURIComponent(viewParam); window.location = url; }); }); }

      // Note: Update action removed (unused 'Update' button eliminated)

      // Delete: ensure hidden input is populated before submit
      var delForm = document.getElementById('delete-form');
      if(delForm){ delForm.addEventListener('submit', function(e){ var sel = getSelectedIds(); if(sel.length===0){ e.preventDefault(); return false; } deleteIds.value = sel.join(','); return true; }); }

      // modal close: robust handler that works even if modal element is added after this script
      function closeDetailModal(){ var m = document.getElementById('detail-modal'); if(m) m.setAttribute('aria-hidden','true'); }
      var detailClose = document.getElementById('detail-close');
      if(detailClose){ detailClose.addEventListener('click', closeDetailModal); }
      // delegated click handler (fallback for dynamically inserted modal/close button)
      document.addEventListener('click', function(ev){
        var t = ev.target;
        if(!t) return;
        if(t.id === 'detail-close') return closeDetailModal();
        var modalEl = document.getElementById('detail-modal');
        if(modalEl && t === modalEl) return closeDetailModal();
      });
      // allow Esc to close
      document.addEventListener('keydown', function(ev){ if(ev.key === 'Escape') closeDetailModal(); });

      // close modal when navigating categories or clicking sidebar links (so overlay won't block navigation)
      var sideNav = document.querySelector('.side-nav');
      if(sideNav){
        sideNav.addEventListener('click', function(ev){
          var a = ev.target.closest && ev.target.closest('a');
          if(a) closeDetailModal();
        });
      }

      // expose certain helpers to global so separated script can reuse them
      try{
        window.rowChecks = rowChecks;
        window.selectAll = selectAll;
        window.btnEdits = btnEdits;
        window.btnDelete = btnDelete;
        window.deleteIds = deleteIds;
        window.getSelectedIds = getSelectedIds;
        window.refreshButtons = refreshButtons;
      }catch(e){}
      // initial state
      refreshButtons();
  </script>
  <!-- Shared Details Modal (available for all categories) -->
  <div id="detail-modal" class="detail-modal" aria-hidden="true">
    <div class="detail-modal-inner">
      <button id="detail-close" class="detail-close">Close</button>
      <h3 id="detail-title">Item Details</h3>
          <div id="detail-body" class="detail-body">
        <div><strong>Item:</strong> <span id="d-item"></span></div>
        <div><strong>Serial:</strong> <span id="d-serial"></span></div>
        <div><strong>Status:</strong> <span id="d-status"></span></div>
        <div><strong><?php echo esc($assignee_label ?? 'Assignee'); ?>:</strong> <span id="d-assignee"></span></div>
        <div><strong>Group:</strong> <span id="d-group"></span></div>
        <div><strong>Employee ID:</strong> <span id="d-emp"></span></div>
        <div><strong>Branch:</strong> <span id="d-branch"></span></div>
        <div><strong>Condition:</strong> <span id="d-cond"></span></div>
        <div id="d-more" class="detail-more"></div>
      </div>
    </div>
  </div>

  <script src="assets/js/main.js?v=<?php echo filemtime(__DIR__ . '/assets/js/main.js'); ?>"></script>
  <!-- Chart.js for Activity Overview -->
  <style>
    /* Ensure readable text in dark mode for activity cards */
    body.dark-mode.futuristic .cards.activity-cards .card,
    body.dark-mode.futuristic .cards.activity-cards .card h3,
    body.dark-mode.futuristic #onsite-stats { color: #d8ffea !important; }
    body.dark-mode.futuristic #onsite-stats div { color: #d8ffea !important; }

    /* Ensure legend and generated HTML legend are visible in dark mode (use white for max contrast) */
    body.dark-mode.futuristic #pie-legend,
    body.dark-mode.futuristic #pie-legend div,
    body.dark-mode.futuristic #pie-legend span,
    body.dark-mode.futuristic #pie-legend small,
    body.dark-mode.futuristic #onsite-stats,
    body.dark-mode.futuristic #onsite-stats div {
      color: #ffffff !important;
    }

    /* Provide stronger contrast for small legend boxes in dark mode */
    body.dark-mode.futuristic #pie-legend span.swatch, body.dark-mode.futuristic #pie-legend span { color: #d8ffea !important; }

    /* Activity overview layout tweaks to give charts breathing room */
    .cards.activity-cards { align-items:stretch; }
    .cards.activity-cards .card { padding:20px; box-sizing:border-box; }
    .cards.activity-cards .card h3 { margin:0 0 12px 0; font-size:15px; color:inherit; }
    /* Make left chart take available height and right column stack pie + stats */
    .cards.activity-cards .card.left-chart { display:flex; flex-direction:column; justify-content:center; }
    .cards.activity-cards .card.right-chart { display:flex; flex-direction:column; gap:12px; }
    .cards.activity-cards .chart-wrap { flex:1 1 auto; min-height:140px; max-height:260px; }
    .cards.activity-cards .chart-wrap canvas{ width:100% !important; height:100% !important; display:block; }
    /* Ensure pie stays compact and not oversized */
    .cards.activity-cards .pie-wrap{ align-self:center; width:160px; max-width:40%; }
    .cards.activity-cards #onsite-stats{ margin-top:6px; font-size:14px; line-height:1.35; }
    /* Legend spacing */
    .cards.activity-cards .chart-legend{ margin-top:8px; font-size:13px; color:inherit }
    /* Hide any Chart.js auto-generated legend to avoid duplicates; we render #pie-legend ourselves */
    .chartjs-legend, .cards.activity-cards .card .chartjs-legend { display:none !important; }
  </style>
  <script src="assets/js/chart.umd.min.js?v=<?php echo filemtime(__DIR__ . '/assets/js/chart.umd.min.js'); ?>"></script>
  <script>
    document.addEventListener('DOMContentLoaded', function(){
      try{
        // Holder for Chart.js instances so we can destroy on re-render
        window._dashboardCharts = window._dashboardCharts || {};

        function renderCharts(json){
          if(!json) return;
          var labels = json.labels || [];
          var issued = json.issued || [];
          var logins = json.logins || [];
          var actions = json.actions || [];
          var hours = json.hours || [];
          var categories = json.categories || [];

          var dark = document.body && document.body.classList && document.body.classList.contains('dark-mode');
          var textColor = dark ? '#ffffff' : '#223';

          // Mixed chart: actions (bar) + issued (line) + logins (line)
          var elLine = document.getElementById('issued-line-chart');
          if(elLine && elLine.getContext){
            // destroy previous chart if exists
            try{ if(window._dashboardCharts.line instanceof Chart){ window._dashboardCharts.line.destroy(); } }catch(e){}
              if(typeof Chart !== 'undefined'){
              var ctx = elLine.getContext('2d');
              window._dashboardCharts.line = new Chart(ctx, {
                type: 'bar',
                data: {
                  labels: labels,
                  datasets: [
                    { type: 'bar', label: 'Hours Logged', data: hours, backgroundColor: 'rgba(38,194,129,0.95)', borderColor: 'rgba(38,194,129,1)', yAxisID: 'y1', barPercentage: 0.55, categoryPercentage: 0.7 },
                    { type: 'line', label: 'Issued', data: issued, borderColor: '#0a5b33', backgroundColor: 'rgba(10,91,51,0.12)', fill: true, tension:0.3, pointRadius:4, yAxisID: 'y' },
                    { type: 'line', label: 'Logins', data: logins, borderColor: '#ffb74d', backgroundColor: 'rgba(255,183,77,0.08)', fill: false, borderDash:[4,4], pointRadius:3, yAxisID: 'y' }
                  ]
                },
                options: {
                  responsive:true, maintainAspectRatio:false,
                  interaction: { mode: 'index', intersect: false },
                  plugins:{ legend:{ labels:{ color: textColor, font:{ size:13 } }, position: 'bottom' } },
                  layout: { padding: { top: 6, right: 12, bottom: 12, left: 6 } },
                  elements: { point: { radius: 3 } },
                  scales: {
                    x: {
                      ticks:{ color: textColor, maxRotation:30, minRotation:0, maxTicksLimit:6, font:{ size:12 }, callback: function(val, idx){ try{ var v = labels[idx] || labels[val]; if(!v) return ''; var parts = (''+v).split('-'); var m = parts.length===2 ? parseInt(parts[1],10) : null; var months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec']; return m ? months[(m-1+12)%12] : (v.length>6? v.slice(-5) : v); }catch(e){ return ''; } }, autoSkip:true },
                      grid:{ color: dark ? 'rgba(255,255,255,0.03)' : 'rgba(0,0,0,0.06)' }
                    },
                    y: { position:'left', beginAtZero:true, ticks:{ color: textColor, font:{ size:12 } }, grid:{ color: dark ? 'rgba(255,255,255,0.03)' : 'rgba(0,0,0,0.06)' } },
                    y1: { position:'right', beginAtZero:true, ticks:{ color: textColor, font:{ size:12 } }, grid:{ display:false } }
                  }
                }
              });
            } else {
              // Simple fallback draw when Chart.js is not available
              try{
                  drawFallbackMixed(elLine, labels, hours, issued, logins, textColor);
              }catch(e){ console.error('Fallback draw failed', e); }
            }
          }

          // Pie / doughnut for categories (respect text color)
          var elPie = document.getElementById('category-pie-chart');
          if(elPie && elPie.getContext){
            var pieCtx = elPie.getContext('2d');
            var pieLabels = categories.map(function(c){ return c.label; });
            var pieData = categories.map(function(c){ return c.count; });
            var palette = ['#26c281','#00a152','#ffb74d','#42a5f5','#ab47bc','#ef5350'];
            if(typeof Chart !== 'undefined'){
              if(window._dashboardCharts.pie instanceof Chart) try{ window._dashboardCharts.pie.destroy(); }catch(e){}
              // Determine a good radius for the larger canvas so the doughnut fills more of the space
              var outerStyle = { radius: '60%' };
              window._dashboardCharts.pie = new Chart(pieCtx, {
                type: 'doughnut',
                data: { labels: pieLabels, datasets:[{ 
                    data: pieData, 
                    backgroundColor: pieLabels.map(function(_,i){ return palette[i % palette.length]; }),
                    borderColor: pieLabels.map(function(){ return dark ? '#062814' : '#ffffff'; }),
                    borderWidth: 6
                }] },
                options: { 
                  responsive:true, maintainAspectRatio:false, cutout: '40%', layout:{ padding:8 },
                  elements: { arc: { borderAlign: 'center' } },
                  plugins:{ legend:{ display:false } }
                }
              });
              // Build our own HTML legend into #pie-legend so we control spacing and dark-mode color
              try{
                var lg = document.getElementById('pie-legend');
                if(lg){
                    var total = pieData.reduce(function(a,b){ return a + (b||0); },0) || 1;
                    var html = '<div style="display:flex;flex-direction:column;gap:8px;align-items:stretch;width:100%">';
                    for(var i=0;i<pieLabels.length;i++){
                      var pct = Math.round((pieData[i]||0)/total*100);
                      var color = palette[i % palette.length];
                        html += '<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;width:100%">'
                          + '<div style="display:flex;align-items:center;gap:10px;flex:1">'
                            + '<span style="width:14px;height:14px;display:inline-block;background:'+color+';border-radius:3px;flex:0 0 14px"></span>'
                            + '<span style="color:'+textColor+';font-size:15px;line-height:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">'+(pieLabels[i]||'')+'</span>'
                          + '</div>'
                          + '<div style="flex:0 0 56px;text-align:right;color:'+textColor+';font-size:13px">('+pct+'%)</div>'
                          + '</div>';
                    }
                    html += '</div>';
                    lg.innerHTML = html;
                  }
              }catch(e){}
            } else {
              try{ window._dashboardPieLabels = pieLabels; drawFallbackDoughnut(elPie, pieData, palette); }catch(e){ console.error('Fallback doughnut failed', e); }
            }
          }
        }

        // Fallback drawing helpers: simple mixed bar+line and doughnut using raw canvas
        function drawFallbackMixed(canvas, labels, bars, lineA, lineB, textColor){
          var ctx = canvas.getContext('2d');
          var w = canvas.clientWidth || 600;
          var h = canvas.clientHeight || 260;
          var ratio = window.devicePixelRatio || 1;
          canvas.width = Math.max(1, Math.floor(w * ratio));
          canvas.height = Math.max(1, Math.floor(h * ratio));
          ctx.setTransform(ratio,0,0,ratio,0,0);
          ctx.clearRect(0,0,w,h);
          var leftPad = 52; var rightPad = 18; var bottomPad = 40; var topPad = 14;
          // compute max and nice tick spacing
          var allVals = (bars||[]).concat(lineA||[]).concat(lineB||[]).map(function(v){ return v||0; });
          var rawMax = Math.max.apply(null, allVals.length? allVals : [1]);
          var pow = Math.pow(10, Math.floor(Math.log10(Math.max(1, rawMax))));
          var niceMax = Math.ceil(rawMax / pow * 2) / 2 * pow; // round to half-step
          if(niceMax === 0) niceMax = 1;
          var stepY = niceMax / 4;
          // draw horizontal gridlines and y labels
          ctx.strokeStyle = 'rgba(0,0,0,0.06)'; ctx.lineWidth = 1; ctx.fillStyle = textColor; ctx.font = '12px sans-serif';
          for(var s=0;s<=4;s++){
            var val = stepY * s;
            var y = topPad + ( (4 - s) / 4 ) * (h - topPad - bottomPad);
            ctx.beginPath(); ctx.moveTo(leftPad, y); ctx.lineTo(w - rightPad, y); ctx.stroke();
            ctx.fillText(String(Math.round(val)), 6, y + 4);
          }
          var plotW = w - leftPad - rightPad; var plotH = h - topPad - bottomPad;
          var stepX = plotW / Math.max(labels.length,1);
          // draw bars for actions
          for(var i=0;i<labels.length;i++){
            var val = (bars[i]||0);
            var bw = Math.max(8, stepX * 0.45);
            var x = leftPad + i*stepX + (stepX - bw)/2;
            var bh = (val / niceMax) * plotH;
            ctx.fillStyle = 'rgba(66,165,245,0.95)';
            ctx.fillRect(x, topPad + (plotH - bh), bw, bh);
          }
          // draw lines
          function plotLine(arr,color,fill){
            ctx.beginPath(); ctx.strokeStyle = color; ctx.lineWidth = 2;
            for(var j=0;j<labels.length;j++){ var v = (arr[j]||0); var xv = leftPad + j*stepX + stepX/2; var yv = topPad + (plotH - (v / niceMax) * plotH); if(j===0) ctx.moveTo(xv,yv); else ctx.lineTo(xv,yv); }
            ctx.stroke();
            for(var j=0;j<labels.length;j++){ var v=(arr[j]||0); var xv=leftPad + j*stepX + stepX/2; var yv=topPad + (plotH - (v / niceMax) * plotH); ctx.fillStyle = color; ctx.beginPath(); ctx.arc(xv,yv,3,0,Math.PI*2); ctx.fill(); }
          }
          plotLine(lineA,'#0a5b33'); plotLine(lineB,'#ffb74d');
          // x labels
          ctx.fillStyle = textColor; ctx.font='12px sans-serif';
          for(var i=0;i<labels.length;i++){
            var lbl = labels[i] || '';
            try{ var p = (''+lbl).split('-'); var months=['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec']; lbl = (p.length===2) ? months[(parseInt(p[1],10)-1+12)%12] : (lbl.length>6? lbl.slice(-5) : lbl); }catch(e){}
            var cx = leftPad + i*stepX + stepX/2;
            ctx.save(); ctx.translate(cx, h - bottomPad + 14); ctx.rotate(-0.25); ctx.fillText(lbl, -10, 0); ctx.restore();
          }
        }

        function drawFallbackDoughnut(canvas, data, palette){
          var ctx = canvas.getContext('2d');
          var w = canvas.clientWidth || 300; var h = canvas.clientHeight || 140; var ratio = window.devicePixelRatio || 1;
          canvas.width = Math.max(1, Math.floor(w * ratio)); canvas.height = Math.max(1, Math.floor(h * ratio)); ctx.setTransform(ratio,0,0,ratio,0,0);
          ctx.clearRect(0,0,w,h);
          // draw compact doughnut on left and legend/text on right when space allows
          var total = data.reduce(function(a,b){ return a + (b||0); }, 0) || 1;
          var leftW = Math.min(w * 0.55, 360);
          var cx = leftW/2 + 4; var cy = h/2; var r = Math.min(leftW,h)/2.8;
          var ang = -Math.PI/2;
          var useDark = (document.body && document.body.classList && document.body.classList.contains('dark-mode')) || false;
          var strokeCol = useDark ? '#062814' : '#ffffff';
          var textCol = useDark ? '#d8ffea' : '#223';
          for(var i=0;i<data.length;i++){
            var v = data[i]||0; var slice = (v/total) * Math.PI*2;
            ctx.beginPath(); ctx.moveTo(cx,cy); ctx.fillStyle = palette[i%palette.length] || '#888'; ctx.arc(cx,cy,r,ang,ang+slice);
            ctx.closePath(); ctx.fill();
            ctx.lineWidth = 5; ctx.strokeStyle = strokeCol; ctx.stroke();
            ang += slice;
          }
          // hole
          ctx.save(); ctx.globalCompositeOperation = 'destination-out'; ctx.beginPath(); ctx.arc(cx,cy,r*0.58,0,Math.PI*2); ctx.fill(); ctx.restore();
          // Do NOT draw legend inside the canvas — populate the HTML legend container below the pie instead
          try{
            var lg = document.getElementById('pie-legend');
            if(lg){
              var html = '';
              for(var k=0;k<data.length;k++){
                var pct2 = total? Math.round((data[k]/total)*100) : 0;
                 html += '<div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;justify-content:flex-start">'
                   + '<span style="width:14px;height:14px;display:inline-block;background:'+palette[k%palette.length]+';border-radius:2px;flex:0 0 14px"></span>'
                   + '<span style="color:'+textCol+';font-size:15px;line-height:1">'+(window._dashboardPieLabels && window._dashboardPieLabels[k] ? window._dashboardPieLabels[k] : 'Item')+'</span>'
                   + '<span style="color:'+textCol+';font-size:13px;margin-left:8px"> ('+pct2+'%)</span>'
                   + '</div>';
              }
              lg.innerHTML = html;
            }
          }catch(e){}
        }

        // Fetch metrics from server
        fetch('dashboard.php?action=dashboard_metrics').then(function(r){
          if(!r.ok){ return r.text().then(function(t){ console.error('Metrics endpoint returned status', r.status, t); throw new Error('Metrics HTTP error'); }); }
          return r.text().then(function(txt){ try{ return JSON.parse(txt); }catch(e){ console.error('Invalid JSON from metrics endpoint:', txt); throw e; } });
        }).then(function(json){ renderCharts(json); }).catch(function(e){ console.error('Failed to load dashboard metrics', e);
          // render small fallback charts so user sees something immediately
          renderCharts({ labels:['-','-','-','-','-','-'], issued:[0,0,0,0,0,0], logins:[0,0,0,0,0,0], actions:[0,0,0,0,0,0], hours:[0,0,0,0,0,0], categories:[{label:'No Data',count:1}] });
        });
      }catch(e){ console.error('Chart render error', e); }
    });
  </script>
  <style>
    /* ensure canvases show up with expected sizing */
    .cards.activity-cards canvas{ width:100% !important; height:auto !important; display:block; max-height:420px; }
  </style>
  <script>
    (function(){
      try{
        console.log('force-inner-scroll: preparing injection');
        var css = '\n.table-wrap.inner-scroll{overflow-x:auto!important;-webkit-overflow-scrolling:touch!important;padding-bottom:18px!important;}\n.table-wrap.inner-scroll .detail-wrap{overflow-x:auto!important;padding-bottom:14px!important;}\n.table-wrap.inner-scroll .detail-wrap .detail-table{width:max-content!important;min-width:100%!important;table-layout:auto!important;}\n.table-wrap.inner-scroll .detail-wrap .detail-table thead th, .table-wrap.inner-scroll .detail-wrap .detail-table tbody td{white-space:nowrap!important;padding:14px 18px!important;}\n';
        var id = 'force-inner-scroll';
        var existing = document.getElementById(id);
        if(existing){ existing.innerHTML = css; console.log('force-inner-scroll: updated'); return; }
        var s = document.createElement('style'); s.id = id; s.type = 'text/css';
        s.appendChild(document.createTextNode(css));
        (document.head || document.getElementsByTagName('head')[0]).appendChild(s);
        console.log('force-inner-scroll: injected');
      }catch(e){ console.error('force-inner-scroll: error', e); }
    })();
  </script>
  <script>
    (function(){
      try{
        var css = '\n.flash-wrap{transition:transform 360ms ease,opacity 360ms ease;will-change:transform,opacity}\n.flash-wrap.minimized{opacity:0;transform:translateY(-8px);pointer-events:none;height:0;overflow:hidden}\n.flash{position:relative;display:flex;align-items:center;justify-content:space-between;gap:12px;max-width:100%;box-sizing:border-box;padding:12px 18px;border-radius:8px;background:linear-gradient(180deg, rgba(255,255,255,0.02), rgba(255,255,255,0.01));border:1px solid rgba(255,255,255,0.03)}\n.flash-message{flex:1;color:#eafaf0;font-weight:600}\n.flash-success{background:linear-gradient(180deg, rgba(22,140,76,0.18), rgba(9,96,54,0.12));border:1px solid rgba(17,120,65,0.15);color:#eafaf0}\n.flash-error{background:linear-gradient(180deg, rgba(140,22,22,0.10), rgba(96,9,9,0.06));border:1px solid rgba(120,17,17,0.08);color:#fff}\n.flash-close{position:static;margin-left:12px;background:linear-gradient(180deg,#aef6c2,#37c56e);border:1px solid rgba(255,255,255,0.06);color:#043316;font-weight:700;font-size:16px;line-height:1;cursor:pointer;padding:6px 8px;border-radius:8px;z-index:60;display:inline-flex;align-items:center;justify-content:center;min-width:36px;min-height:36px}\n        .flash-close:hover{filter:brightness(0.95)}\n        .flash-close:focus{outline:2px solid rgba(0,0,0,0.08)}\n';
        var sid = 'flash-auto-minimize';
        if(!document.getElementById(sid)){
          var s = document.createElement('style'); s.id = sid; s.type = 'text/css'; s.appendChild(document.createTextNode(css));
          (document.head || document.getElementsByTagName('head')[0]).appendChild(s);
        }
        // minimize flash after 5 seconds when present
        var wrap = document.querySelector('.flash-wrap');
        if(!wrap) return;
        // only minimize when there is visible content
        var flash = wrap.querySelector('.flash');
        if(!flash) return;
        // wait for DOM ready visual stability
        var defaultDelay = 5000; // 5s for normal flashes
        var sessionDelay = 5 * 60 * 1000; // 5 minutes for session-expired message
        var sessionMsgRegex = /Session expired due to inactivity/i;
        var chosenDelay = defaultDelay;
        try{ if(flash && sessionMsgRegex.test((flash.textContent || '').trim())) chosenDelay = sessionDelay; }catch(e){}
        var minimizeTimer = null;
        window.addEventListener('load', function(){
          // If we're on an add/edit page, don't show the flash (not needed while filling forms)
          var hideOnPages = ['issued_add.php','issued_edit.php','admin_create.php','admin_actions.php'];
          var href = window.location.pathname + (window.location.search || '');
          var skip = hideOnPages.some(function(p){ return href.indexOf(p) !== -1; });
          if(skip){ wrap.classList.add('minimized'); return; }

          minimizeTimer = setTimeout(function(){ wrap.classList.add('minimized'); }, chosenDelay);
          // attach close handlers after load to ensure button exists and clicks behave
          var closeBtns = wrap.querySelectorAll('.flash-close');
          if(closeBtns && closeBtns.length){
            closeBtns.forEach(function(b){ b.addEventListener('click', function(ev){ ev.stopPropagation(); try{ if(minimizeTimer) clearTimeout(minimizeTimer); }catch(e){} wrap.classList.add('minimized'); }); });
          }
        });
      }catch(e){ console.error('flash-auto-minimize error', e); }
    })();
  </script>
</body>
</html>
