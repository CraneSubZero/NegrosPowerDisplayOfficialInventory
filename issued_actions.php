<?php
require_once __DIR__ . '/inc/session.php';
start_secure_session();
if(!isset($_SESSION['admin'])){ http_response_code(403); echo 'Forbidden'; exit; }
require_once __DIR__ . '/inc/error_logger.php';
init_admin_error_handler();
$cfg = require __DIR__ . '/config.php';
$db = new mysqli($cfg['db_host'], $cfg['db_user'], $cfg['db_pass'], $cfg['db_name']);

// Ensure hardware tables have an `issued_record_id` column to link to issued_records
function ensure_issued_record_link($db){
  $tables = ['hardware_onsite','hardware_borrowed','hardware_returned'];
  foreach($tables as $t){
    $check = $db->query("SHOW COLUMNS FROM `" . $db->real_escape_string($t) . "` LIKE 'issued_record_id'");
    if(!$check || $check->num_rows === 0){
      // try to add the column (ignore failures)
      $sql = "ALTER TABLE `" . $db->real_escape_string($t) . "` ADD COLUMN issued_record_id INT DEFAULT NULL, ADD INDEX (issued_record_id)";
      @$db->query($sql);
    }
    // ensure date_issued exists so edits can persist a user-chosen issued date
    $chk2 = $db->query("SHOW COLUMNS FROM `" . $db->real_escape_string($t) . "` LIKE 'date_issued'");
    if(!$chk2 || $chk2->num_rows === 0){
      $sql2 = "ALTER TABLE `" . $db->real_escape_string($t) . "` ADD COLUMN date_issued DATE DEFAULT NULL";
      @$db->query($sql2);
    }
  }
}
ensure_issued_record_link($db);
// helper to ensure logs are written even if error_log doesn't behave as expected
function write_admin_log($data){
  // choose appropriate log file: successes -> success.log, otherwise errors.log
  $errorsFile = __DIR__ . '/logs/errors.log';
  $successFile = __DIR__ . '/logs/success.log';
  if (!is_dir(__DIR__ . '/logs')) @mkdir(__DIR__ . '/logs', 0755, true);
  $line = is_scalar($data) ? $data : json_encode($data);
  $isSuccess = false;
  if (is_array($data)){
    if (isset($data['ok']) && $data['ok']) $isSuccess = true;
  }
  $target = $isSuccess ? $successFile : $errorsFile;
  // Avoid writing duplicate consecutive entries: compare with last non-empty line
  $shouldAppend = true;
  if (file_exists($target)){
    $existing = @file($target, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($existing !== false && count($existing) > 0){
      $last = $existing[count($existing)-1];
      if ($last === $line) $shouldAppend = false;
    }
  }
  if ($shouldAppend){
    @file_put_contents($target, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
  }
  // fallback: also append to debug_entry.txt so we can always find entries
  @file_put_contents(__DIR__ . '/logs/debug_entry.txt', $line . PHP_EOL, FILE_APPEND | LOCK_EX);
}

// DB debug helper: logs statement error, affected rows and extra context
function dbg_db_stmt($context, $stmt, $extra = []){
  $logfile = __DIR__ . '/logs/errors.log';
  $debugFile = __DIR__ . '/logs/debug_entry.txt';
  $entry = [
    'type' => 'db_debug',
    'context' => $context,
    'time' => date('c'),
    'error' => is_object($stmt) && isset($stmt->error) ? $stmt->error : null,
    'affected_rows' => is_object($stmt) && isset($stmt->affected_rows) ? $stmt->affected_rows : null,
    'extra' => $extra
  ];
  if (!is_dir(__DIR__ . '/logs')) @mkdir(__DIR__ . '/logs', 0755, true);
  @file_put_contents($logfile, json_encode($entry) . PHP_EOL, FILE_APPEND | LOCK_EX);
  @file_put_contents($debugFile, json_encode($entry) . PHP_EOL, FILE_APPEND | LOCK_EX);
}

// Detect the category slug and appropriate dashboard view for a given set of ids.
// Returns array with keys 'cat' and 'view' or null when not determinable.
function detect_cat_view($db, $arr){
  if(empty($arr) || !is_array($arr)) return null;
  $tryId = (int)$arr[0];
  // check software and contracts dedicated tables (they map to 'onsite')
  $s = $db->prepare("SELECT id FROM software_onsite WHERE id = ? OR issued_record_id = ? LIMIT 1");
  if($s){ $s->bind_param('ii', $tryId, $tryId); $s->execute(); $r = $s->get_result(); if($r && $r->fetch_assoc()){ $s->close(); return ['cat'=>'software','view'=>'onsite']; } $s->close(); }
  $c = $db->prepare("SELECT id FROM contracts_onsite WHERE id = ? OR issued_record_id = ? LIMIT 1");
  if($c){ $c->bind_param('ii', $tryId, $tryId); $c->execute(); $r2 = $c->get_result(); if($r2 && $r2->fetch_assoc()){ $c->close(); return ['cat'=>'contracts','view'=>'onsite']; } $c->close(); }

  // hardware tables: first pass - check exact id presence in any hardware table
  $hw_map = ['hardware_onsite'=>'onsite','hardware_borrowed'=>'borrowed','hardware_returned'=>'returned'];
  foreach($hw_map as $tbl => $view){
      $chk = $db->prepare("SELECT id FROM `" . $db->real_escape_string($tbl) . "` WHERE id = ? LIMIT 1");
      if(!$chk) continue;
      $chk->bind_param('i', $tryId);
      $chk->execute(); $r = $chk->get_result();
      if($r && $r->fetch_assoc()){ $chk->close(); return ['cat'=>'hardware','view'=>$view]; }
      $chk->close();
  }
  // second pass - check issued_record_id across hardware tables (fallback)
  foreach($hw_map as $tbl => $view){
    $chk = $db->prepare("SELECT issued_record_id FROM `" . $db->real_escape_string($tbl) . "` WHERE issued_record_id = ? LIMIT 1");
    if(!$chk) continue;
    $chk->bind_param('i', $tryId);
    $chk->execute(); $r = $chk->get_result();
    if($r && $r->fetch_assoc()){ $chk->close(); return ['cat'=>'hardware','view'=>$view]; }
    $chk->close();
  }

  // fallback: if it's an issued_records id, try to resolve item -> category and status
  $stmt = $db->prepare("SELECT r.status, c.slug FROM issued_records r JOIN items i ON r.item_id=i.id JOIN categories c ON i.category_id=c.id WHERE r.id = ? LIMIT 1");
  if($stmt){ $stmt->bind_param('i', $tryId); $stmt->execute(); $res = $stmt->get_result(); if($res && ($row = $res->fetch_assoc())){
    $status = strtoupper(trim((string)$row['status']));
    $map = ['ISSUED'=>'issued','RETURNED'=>'returned','BORROWED'=>'borrowed','ONSITE'=>'onsite'];
    $view = isset($map[$status]) ? $map[$status] : 'issued';
    $cat = isset($row['slug']) ? $row['slug'] : null;
    $stmt->close();
    if($cat) return ['cat'=>$cat,'view'=>$view];
  } $stmt->close(); }
  return null;
}

// Normalize date inputs from dd/mm/YYYY to YYYY-MM-DD. Return null for empty.
function normalize_input_date($d){
  if($d === null) return null;
  $d = trim((string)$d);
  if($d === '') return null;
  // dd/mm/YYYY
  if(preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $d, $m)){
    $day = str_pad($m[1],2,'0',STR_PAD_LEFT); $mon = str_pad($m[2],2,'0',STR_PAD_LEFT); $yr = $m[3];
    return "$yr-$mon-$day";
  }
  // already yyyy-mm-dd
  if(preg_match('#^\d{4}-\d{2}-\d{2}$#', $d)) return $d;
  // try strtotime fallback
  $ts = strtotime($d);
  if($ts !== false) return date('Y-m-d', $ts);
  return $d;
}

// Ensure a column exists on a table; adds it if missing. Returns true if column exists or was added.
function ensure_column_exists($db, $table, $column, $definition){
  if(!$db) return false;
  $chk = $db->query("SHOW COLUMNS FROM `" . $db->real_escape_string($table) . "` LIKE '" . $db->real_escape_string($column) . "'");
  if($chk && $chk->num_rows>0) return true;
  // attempt to add the column
  $sql = "ALTER TABLE `" . $db->real_escape_string($table) . "` ADD COLUMN `" . $db->real_escape_string($column) . "` " . $definition;
  $res = @$db->query($sql);
  if($res) {
    write_admin_log(['schema_change','table'=>$table,'added_column'=>$column,'definition'=>$definition,'time'=>date('c')]);
    return true;
  }
  write_admin_log(['schema_change_failed','table'=>$table,'column'=>$column,'error'=>$db->error,'time'=>date('c')]);
  return false;
}

 $action = isset($_GET['action']) ? $_GET['action'] : (isset($_POST['action']) ? $_POST['action'] : '');

// category slug for operations (hardware | software | contracts)
$cat = isset($_REQUEST['cat']) ? trim($_REQUEST['cat']) : 'hardware';

if($action === 'meta'){
  // return departments/divisions for a given group
  $group = isset($_GET['group']) ? trim($_GET['group']) : '';
  $out = ['departments'=>[], 'divisions'=>[], 'dept_map'=>[]];
  if($group !== ''){
    // static mapping for known groups to provide deterministic department/division lists
    $mapping = [
      'CESRA' => [
        'departments' => ['CESRA'],
        'divisions' => ['ACCOUNTING','INFORMATION TECHNOLOGY']
      ],
      'NDOG' => [
        'departments' => ['NDOG'],
        'divisions' => ['ACCOUNTING','INFORMATION TECHNOLOGY']
      ],
      'CUSTOMER CARE' => [
        'departments' => ['CUSTOMER CARE'],
        'divisions' => ['CUSTOMER SERVICE','COMMUNITY RELATIONS','KEY ACCOUNTS','MARKETING']
      ],
      'FINANCE' => [
        'departments' => ['CONTROLLERSHIP','ADMIN AND GENERAL SERVICES','REVENUE MANAGEMENT'],
        'divisions' => [
          'ACCOUNTING','INFORMATION TECHNOLOGY',
          'ADMIN AND FACILITIES','LOGISTICS',
          'METER READ AND BILL','BILLING AND COLLECTION','TREASURY'
        ]
      ],
      'OFFICE OF THE PRESIDENT' => [
        'departments' => ['OFFICE OF THE PRESIDENT'],
        'divisions' => ['HUMAN CAPITAL MANAGEMENT','LEGAL','PROCUREMENT','SECURITY']
      ],
    ];

    $g = strtoupper($group);
    if(isset($mapping[$g])){
      $out['departments'] = $mapping[$g]['departments'];
      $out['divisions'] = $mapping[$g]['divisions'];
      // build department -> divisions map for client-side filtering
      $dm = [];
      foreach($mapping[$g]['departments'] as $dept){
        $dm[$dept] = [];
      }
      // fill dept map entries from mapping where possible
      if($g === 'FINANCE'){
        $dm['CONTROLLERSHIP'] = ['ACCOUNTING','INFORMATION TECHNOLOGY'];
        $dm['ADMIN AND GENERAL SERVICES'] = ['ADMIN AND FACILITIES','LOGISTICS'];
        $dm['REVENUE MANAGEMENT'] = ['METER READ AND BILL','BILLING AND COLLECTION','TREASURY'];
      } elseif($g === 'CUSTOMER CARE'){
        $dm['CUSTOMER CARE'] = ['CUSTOMER SERVICE','COMMUNITY RELATIONS','KEY ACCOUNTS','MARKETING'];
      } elseif($g === 'CESRA' || $g === 'NDOG'){
        $dm[$mapping[$g]['departments'][0]] = $mapping[$g]['divisions'];
      } elseif($g === 'OFFICE OF THE PRESIDENT'){
        $dm['OFFICE OF THE PRESIDENT'] = $mapping[$g]['divisions'];
      }
      $out['dept_map'] = $dm;
    } else {
      // fallback to DB-driven discovery when group not in static map
      if($db && !$db->connect_error){
        $stmt = $db->prepare("SELECT DISTINCT department, division FROM issued_records WHERE group_name = ? ORDER BY department, division");
        if($stmt){
          $stmt->bind_param('s', $group);
          $stmt->execute();
          $res = $stmt->get_result();
          $depts = [];$divs = [];
          while($r = $res->fetch_assoc()){
            if(!empty($r['department']) && !in_array($r['department'],$depts)) $depts[] = $r['department'];
            if(!empty($r['division']) && !in_array($r['division'],$divs)) $divs[] = $r['division'];
          }
          $out['departments'] = $depts;
          $out['divisions'] = $divs;
          // build dept_map from DB results (grouped)
          $dm = [];
          // query again to map divisions per department
          $stmt2 = $db->prepare("SELECT DISTINCT department, division FROM issued_records WHERE group_name = ? ORDER BY department, division");
          if($stmt2){
            $stmt2->bind_param('s', $group);
            $stmt2->execute();
            $r2 = $stmt2->get_result();
            while($row2 = $r2->fetch_assoc()){
              $dpt = $row2['department']; $divn = $row2['division'];
              if($dpt === '' ) continue;
              if(!isset($dm[$dpt])) $dm[$dpt] = [];
              if($divn !== '' && !in_array($divn, $dm[$dpt])) $dm[$dpt][] = $divn;
            }
            $stmt2->close();
          }
          $out['dept_map'] = $dm;
          $stmt->close();
        }
      }
    }
  }
  header('Content-Type: application/json'); echo json_encode($out); exit;
}

if($action === 'add' && $_SERVER['REQUEST_METHOD'] === 'POST'){
  $token = isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
  if(!verify_csrf($token)){ http_response_code(400); echo 'Invalid CSRF'; exit; }
  // debug: write a short entry so we can verify this handler is reached
  try{
    $dbgPath = __DIR__ . '/logs/debug_entry.txt';
    $d = ['time'=>date('c'),'uri'=>$_SERVER['REQUEST_URI'] ?? '', 'remote'=>$_SERVER['REMOTE_ADDR'] ?? '', 'action'=>'add_entry_reached'];
    @file_put_contents($dbgPath, json_encode($d) . PHP_EOL, FILE_APPEND);
    // also attempt to write to system temp as fallback
    @file_put_contents(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'negros_debug.txt', json_encode($d) . PHP_EOL, FILE_APPEND);
  } catch(Exception $e){ /* ignore */ }
  // server-side validation
  $errs = [];
  $status = isset($_POST['status']) ? $_POST['status'] : 'ISSUED';
  if(!in_array($status, ['ISSUED','RETURNED','BORROWED','ONSITE'])) $errs[] = 'Invalid status';
  $item_type = isset($_POST['item_type']) ? trim($_POST['item_type']) : '';
  $serial = isset($_POST['serial_number']) ? trim($_POST['serial_number']) : '';
  // for contracts we allow no item_type/serial (contracts are tracked by project/vendor)
  if($cat !== 'contracts' && $item_type === '' && $serial === '') $errs[] = 'Please provide item type or serial number.';
  // basic fields
  $status = isset($_POST['status']) ? $_POST['status'] : 'ISSUED';
  $item_type = isset($_POST['item_type']) ? trim($_POST['item_type']) : '';
  $serial = isset($_POST['serial_number']) ? trim($_POST['serial_number']) : '';
  $assignee = isset($_POST['assignee_name']) ? trim($_POST['assignee_name']) : '';
  $group = isset($_POST['group_name']) ? trim($_POST['group_name']) : '';
  $date_issued = !empty($_POST['date_issued']) ? $_POST['date_issued'] : null;
  $date_borrowed = !empty($_POST['date_borrowed']) ? $_POST['date_borrowed'] : null;
  $due_date = !empty($_POST['due_date']) ? $_POST['due_date'] : null;
  $employee_id = isset($_POST['employee_id']) ? trim($_POST['employee_id']) : '';
  $branch = isset($_POST['branch']) ? trim($_POST['branch']) : '';
  $condition = isset($_POST['condition_note']) ? trim($_POST['condition_note']) : null;

  // normalize assignee casing
  if($assignee !== ''){ $assignee = mb_strtoupper($assignee, 'UTF-8'); }

  // Ensure new records have a sensible date_issued so they appear in dashboard lists
  if (empty($date_issued)) {
    $date_issued = date('Y-m-d');
  }

  // gather optional metadata
  $host_name = isset($_POST['host_name']) ? trim($_POST['host_name']) : '';
  $model_number = isset($_POST['model_number']) ? trim($_POST['model_number']) : '';
  $brand = isset($_POST['brand']) ? trim($_POST['brand']) : '';
  $mouse_sn = isset($_POST['mouse_sn']) ? trim($_POST['mouse_sn']) : '';
  $adapter_sn = isset($_POST['adapter_sn']) ? trim($_POST['adapter_sn']) : '';
  $department = isset($_POST['department']) ? trim($_POST['department']) : '';
  $division = isset($_POST['division']) ? trim($_POST['division']) : '';
  $position = isset($_POST['position']) ? trim($_POST['position']) : '';
  // software-specific optional metadata
  $expiry_date = isset($_POST['expiry_date']) ? trim($_POST['expiry_date']) : '';
  $license_info = isset($_POST['license']) ? trim($_POST['license']) : '';
  $supplier = isset($_POST['supplier']) ? trim($_POST['supplier']) : '';
  $receiver = isset($_POST['receiver']) ? trim($_POST['receiver']) : '';
  // contract-specific optional metadata
  $project_name = isset($_POST['project_name']) ? trim($_POST['project_name']) : '';
  $contract_desc = isset($_POST['description']) ? trim($_POST['description']) : '';
  $vendor = isset($_POST['vendor']) ? trim($_POST['vendor']) : '';
  $contract_date = isset($_POST['contract_date']) ? trim($_POST['contract_date']) : '';
  $end_date = isset($_POST['end_date']) ? trim($_POST['end_date']) : '';

  // handle file upload with checks
  $file_path = null;
  if(isset($_FILES['file_upload']) && $_FILES['file_upload']['error'] === UPLOAD_ERR_OK){
    $u = $_FILES['file_upload'];
    $max = 5 * 1024 * 1024; // 5MB
    if($u['size'] > $max){ $errs[] = 'Uploaded file is too large (max 5MB).'; }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $u['tmp_name']);
    finfo_close($finfo);
    $allowed = ['application/pdf','image/png','image/jpeg','application/zip','application/msword','application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
    if(!in_array($mime, $allowed)){ $errs[] = 'Uploaded file type is not allowed.'; }
    $ext = strtolower(pathinfo($u['name'], PATHINFO_EXTENSION));
    $allowedExt = ['pdf','png','jpg','jpeg','zip','doc','docx'];
    if(!in_array($ext, $allowedExt)) $errs[] = 'Uploaded file extension is not allowed.';
    if(empty($errs)){
      $safe = preg_replace('/[^a-zA-Z0-9._-]/','_',basename($u['name']));
      $dest = __DIR__ . '/uploads/' . time() . '_' . bin2hex(random_bytes(6)) . '_' . $safe;
      if(move_uploaded_file($u['tmp_name'],$dest)){
        $file_path = 'uploads/' . basename($dest);
      } else { $errs[] = 'Failed to move uploaded file.'; }
    }
  }

  // if validation errors, set flash and redirect back
  if(!empty($errs)){ set_flash('error', implode(' / ', $errs)); header('Location: issued_add.php?cat='.urlencode($cat)); exit; }

  // ensure DB and find category id
  if(!$db || $db->connect_error){ header('Location: dashboard.php?cat='.urlencode($cat).'&view=issued'); exit; }
  $cat_id = 0;
  $safe_cat = $db->real_escape_string($cat);
  $r = $db->query("SELECT id FROM categories WHERE slug='" . $safe_cat . "' LIMIT 1");
  if($r && $row = $r->fetch_assoc()){
    $cat_id = (int)$row['id'];
  } else {
    // fallback: ensure we at least default to the hardware category id so items land in hardware
    $fb = $db->query("SELECT id FROM categories WHERE slug='hardware' LIMIT 1");
    if($fb && $r2 = $fb->fetch_assoc()){
      $cat_id = (int)$r2['id'];
      error_log(json_encode(['issued_actions','fallback_cat_used','requested'=> $safe_cat,'fallback_cat_id'=>$cat_id]) . PHP_EOL, 3, __DIR__ . '/logs/errors.log');
    }
  }

  // find or create item
  $item_id = null;
  if($serial !== ''){
    $stmt = $db->prepare("SELECT id FROM items WHERE serial_number = ? LIMIT 1");
    if($stmt){ $stmt->bind_param('s',$serial); $stmt->execute(); $res = $stmt->get_result(); if($res && $rr=$res->fetch_assoc()) $item_id = (int)$rr['id']; $stmt->close(); }
  }
  // If a matching item was found by serial but the user provided an explicit item_type,
  // prefer the user's value and update the existing item record so the dashboard shows
  // the submitted item name instead of the previously stored one.
  if(!empty($item_id) && $item_type !== ''){
    $up = $db->prepare("UPDATE items SET item_type = ? WHERE id = ?");
    if($up){
      $up->bind_param('si', $item_type, $item_id);
      $ok = $up->execute();
      if(!$ok){ error_log('items update (item_type) failed: ' . $up->error . PHP_EOL, 3, __DIR__ . '/logs/errors.log'); }
      // small audit entry
      @file_put_contents(__DIR__ . '/logs/debug_entry.txt', json_encode(['marker'=>'item_type_override','item_id'=>$item_id,'new_item_type'=>$item_type,'ok'=>$ok,'time'=>date('c')]) . PHP_EOL, FILE_APPEND | LOCK_EX);
      $up->close();
    }
  }
  if(!$item_id){
    $descArr = ['host_name'=>$host_name,'model'=>$model_number,'brand'=>$brand,'mouse_sn'=>$mouse_sn,'adapter_sn'=>$adapter_sn,'department'=>$department,'division'=>$division,'position'=>$position];
    // include software-specific metadata when present
    if($expiry_date !== '') $descArr['expiry_date'] = $expiry_date;
    if($license_info !== '') $descArr['license'] = $license_info;
    if($supplier !== '') $descArr['supplier'] = $supplier;
    if($receiver !== '') $descArr['receiver'] = $receiver;
    // include contract-specific metadata when present
    if($project_name !== '') $descArr['project_name'] = $project_name;
    if($contract_desc !== '') $descArr['project_description'] = $contract_desc;
    if($vendor !== '') $descArr['vendor'] = $vendor;
    if($contract_date !== '') $descArr['contract_date'] = $contract_date;
    if($end_date !== '') $descArr['end_date'] = $end_date;
    // include borrow metadata when present so non-issued tables still retain the values
    if(!empty($date_borrowed)) $descArr['date_borrowed'] = $date_borrowed;
    if(!empty($due_date)) $descArr['due_date'] = $due_date;
    $desc = json_encode($descArr);
    $stmt = $db->prepare("INSERT INTO items (category_id,item_type,serial_number,description) VALUES (?,?,?,?)");
    if($stmt){
      $stmt->bind_param('isss',$cat_id,$item_type,$serial,$desc);
      $ok = $stmt->execute();
      $item_id = $stmt->insert_id;
      if(!$ok){ error_log('items insert failed: ' . $stmt->error . PHP_EOL, 3, __DIR__ . '/logs/errors.log'); }
      $entry = ['items_insert','ok'=>$ok,'insert_id'=>$item_id,'affected'=>$stmt->affected_rows,'db_error'=>$db->error];
      write_admin_log($entry);
      @file_put_contents(__DIR__ . '/logs/debug_entry.txt', json_encode(array_merge(['marker'=>'items_logged'], $entry, ['time'=>date('c')])) . PHP_EOL, FILE_APPEND | LOCK_EX);
      $stmt->close();
    } else {
      error_log('items prepare failed: ' . $db->error . PHP_EOL, 3, __DIR__ . '/logs/errors.log');
    }
    
  }

  if ($cat === 'software') {
    // Insert into software_onsite. If the table has date_borrowed/due_date columns, include them.
    $hasBorrowCols = false;
    $colCheck = $db->query("SHOW COLUMNS FROM software_onsite LIKE 'date_borrowed'");
    if($colCheck && $colCheck->num_rows>0) $hasBorrowCols = true;

    if ($hasBorrowCols) {
      $sql = "INSERT INTO software_onsite (serial_number, assignee_name, expiry, license, software, `group`, department, division, date_issued, file, date_borrowed, due_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
      $stmt = $db->prepare($sql);
      if ($stmt) {
        $types = 'ssssssssssss';
        $a1 = $serial;
        $a2 = $assignee;
        $a3 = $expiry_date;
        $a4 = $license_info;
        $a5 = $item_type;
        $a6 = $group;
        $a7 = $department;
        $a8 = $division;
        $a9 = $date_issued;
        $a10 = $file_path;
        $a11 = $date_borrowed;
        $a12 = $due_date;
        $stmt->bind_param($types, $a1, $a2, $a3, $a4, $a5, $a6, $a7, $a8, $a9, $a10, $a11, $a12);
        $ok = $stmt->execute();
        if (!$ok) {
          error_log('software_onsite insert failed: ' . $stmt->error . PHP_EOL, 3, __DIR__ . '/logs/errors.log');
          set_flash('error','Failed to add software record.');
        }
        $stmt->close();
      } else {
        error_log('Prepare failed for software_onsite (borrowCols): ' . $db->error . PHP_EOL, 3, __DIR__ . '/logs/errors.log');
        set_flash('error','Internal error adding software record.');
      }
    } else {
      $sql = "INSERT INTO software_onsite (serial_number, assignee_name, expiry, license, software, `group`, department, division, date_issued, file) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
      $stmt = $db->prepare($sql);
      if ($stmt) {
        $types = 'ssssssssss';
        $b1 = $serial;
        $b2 = $assignee;
        $b3 = $expiry_date;
        $b4 = $license_info;
        $b5 = $item_type;
        $b6 = $group;
        $b7 = $department;
        $b8 = $division;
        $b9 = $date_issued;
        $b10 = $file_path;
        $stmt->bind_param($types, $b1, $b2, $b3, $b4, $b5, $b6, $b7, $b8, $b9, $b10);
        $ok = $stmt->execute();
        if (!$ok) {
          error_log('software_onsite insert failed: ' . $stmt->error . PHP_EOL, 3, __DIR__ . '/logs/errors.log');
          set_flash('error','Failed to add software record.');
        }
        $stmt->close();
      } else {
        error_log('Prepare failed for software_onsite: ' . $db->error . PHP_EOL, 3, __DIR__ . '/logs/errors.log');
        set_flash('error','Internal error adding software record.');
      }
    }

    // Success fallback if no error flash already set
    if (empty($_SESSION['__flash'])) set_flash('success','Software onsite record added.');
    header('Location: dashboard.php?cat=software&view=onsite'); exit;
  } elseif ($cat === 'contracts') {
    // Insert into contracts_onsite. If the table has date_borrowed/due_date columns, include them.
    $hasBorrowCols = false;
    $colCheck = $db->query("SHOW COLUMNS FROM contracts_onsite LIKE 'date_borrowed'");
    if($colCheck && $colCheck->num_rows>0) $hasBorrowCols = true;
    if ($hasBorrowCols) {
      $stmt = $db->prepare("INSERT INTO contracts_onsite (project_name, description, vendor, `group`, department, division, contract_date, end_date, file, date_borrowed, due_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
      if ($stmt) {
        $stmt->bind_param('sssssssssss', $project_name, $contract_desc, $vendor, $group, $department, $division, $contract_date, $end_date, $file_path, $date_borrowed, $due_date);
        $stmt->execute();
        $stmt->close();
      }
    } else {
      $stmt = $db->prepare("INSERT INTO contracts_onsite (project_name, description, vendor, `group`, department, division, contract_date, end_date, file) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
      if ($stmt) {
        $stmt->bind_param('sssssssss', $project_name, $contract_desc, $vendor, $group, $department, $division, $contract_date, $end_date, $file_path);
        $stmt->execute();
        $stmt->close();
      }
    }
    set_flash('success','Contract onsite record added.');
    header('Location: dashboard.php?cat=contracts&view=onsite'); exit;
  } elseif ($cat === 'hardware') {
    // Prefer inserting into dedicated hardware tables if they exist (onsite/borrowed/returned).
    // Also keep a backup insert into `issued_records` for compatibility.
    $hw_table = null;
    if($status === 'ONSITE') $hw_table = 'hardware_onsite';
    elseif($status === 'BORROWED') $hw_table = 'hardware_borrowed';
    elseif($status === 'RETURNED') $hw_table = 'hardware_returned';

    $hw_ok = false;
    $hw_insert_id = null;
    if($hw_table && $db){
      // detect which columns the hardware table supports and build insert dynamically
      $available = [];
      $cols_to_check = ['item','serial_number','assignee','`group`','date_issued','date_borrowed','due_date','date_returned','last_seen','employee_id','branch','`condition`','file','department','division','created_at','status'];
      foreach($cols_to_check as $c){
        $colName = str_replace('`','',$c);
        $check = $db->query("SHOW COLUMNS FROM `" . $db->real_escape_string($hw_table) . "` LIKE '" . $db->real_escape_string($colName) . "'");
        if($check && $check->num_rows>0) $available[] = $colName;
      }

      // map incoming values to table columns (use empty string/null defaults when not provided)
      $map = [];
      if(in_array('item',$available)) $map['item'] = $item_type ?: null;
      if(in_array('serial_number',$available)) $map['serial_number'] = $serial ?: null;
      if(in_array('assignee',$available)) $map['assignee'] = $assignee ?: null;
      if(in_array('group',$available) || in_array('group_name',$available)) $map['`group`'] = $group ?: null;
      if(in_array('date_borrowed',$available)) $map['date_borrowed'] = $date_borrowed ?: null;
      if(in_array('date_issued',$available)) $map['date_issued'] = $date_issued ?: null;
      if(in_array('due_date',$available)) $map['due_date'] = $due_date ?: null;
      if(in_array('date_returned',$available)) $map['date_returned'] = $date_issued ?: null;
      if(in_array('last_seen',$available)) $map['last_seen'] = $date_issued ?: null;
      if(in_array('employee_id',$available)) $map['employee_id'] = $employee_id ?: null;
      if(in_array('branch',$available)) $map['branch'] = $branch ?: null;
      if(in_array('condition',$available) || in_array('condition_note',$available)) $map['`condition`'] = $condition ?: null;
      if(in_array('file',$available)) $map['file'] = $file_path ?: null;
      if(in_array('department',$available)) $map['department'] = $department ?: null;
      if(in_array('division',$available)) $map['division'] = $division ?: null;
      if(in_array('status',$available)) $map['status'] = $status ?: null;

      if(!empty($map)){
        $cols = array_keys($map);
        $placeholders = implode(',', array_fill(0, count($cols), '?'));
        $colList = implode(', ', array_map(function($c){ return ($c === '`group`' || $c === '`condition`') ? $c : $c; }, $cols));
        $types = str_repeat('s', count($cols));
        $stmt = $db->prepare("INSERT INTO `" . $db->real_escape_string($hw_table) . "` (" . $colList . ") VALUES (" . $placeholders . ")");
        if($stmt){
          $vals = array_values($map);
          // bind dynamically
          $bind_names = [];
          $bind_names[] = $types;
          for($i=0;$i<count($vals);$i++) $bind_names[] = &$vals[$i];
          call_user_func_array(array($stmt,'bind_param'), $bind_names);
          $ok = $stmt->execute();
          if(!$ok){ error_log('hardware insert failed: ' . $stmt->error . PHP_EOL, 3, __DIR__ . '/logs/errors.log'); }
          // capture inserted hardware id (connection insert_id)
          $hw_insert_id = $db->insert_id ?: null;
          $hentry = ['hardware_insert','table'=>$hw_table,'ok'=>$ok,'affected'=>$stmt->affected_rows,'error'=>$stmt->error,'hw_insert_id'=>$hw_insert_id];
          write_admin_log($hentry);
          @file_put_contents(__DIR__ . '/logs/debug_entry.txt', json_encode(array_merge(['marker'=>'hw_logged'], $hentry, ['time'=>date('c')])) . PHP_EOL, FILE_APPEND | LOCK_EX);
          if($ok && $stmt->affected_rows>0) $hw_ok = true;
          $stmt->close();
        }
      }
      

      // ensure we also captured date_issued into hardware rows where supported
      if($hw_ok && !empty($hw_insert_id) && isset($date_issued) && in_array('date_issued', $available)){
        $upd = $db->prepare("UPDATE `" . $db->real_escape_string($hw_table) . "` SET date_issued = ? WHERE id = ?");
        if($upd){ $upd->bind_param('si', $date_issued, $hw_insert_id); $upd->execute(); $upd->close(); }
      }
    }

    // also keep issued_records insert for compatibility
    $didInsert = false;
    // Build issued_records insert dynamically based on existing columns (some schemas may not have department/division)
    $issuedColsCandidate = ['item_id','status','assignee_name','group_name','date_issued','date_borrowed','due_date','employee_id','branch','condition_note','file_path','department','division'];
    $issuedCols = [];
    foreach($issuedColsCandidate as $c){
      $check = $db->query("SHOW COLUMNS FROM issued_records LIKE '" . $db->real_escape_string($c) . "'");
      if($check && $check->num_rows>0) $issuedCols[] = $c;
    }
    if(!empty($issuedCols)){
      $placeholders = implode(',', array_fill(0, count($issuedCols), '?'));
      $colList = implode(',', $issuedCols);
      $sql = "INSERT INTO issued_records (" . $colList . ") VALUES (" . $placeholders . ")";
      $stmt2 = $db->prepare($sql);
      if($stmt2){
        @file_put_contents(__DIR__ . '/logs/debug_entry.txt', json_encode(['stage'=>'about_to_bind_issued_records_dynamic','item_id'=>$item_id,'status'=>$status,'cols'=>$issuedCols,'time'=>date('c')]) . PHP_EOL, FILE_APPEND | LOCK_EX);
        // build values in the same order as columns
        $vals = [];
        foreach($issuedCols as $col){
          switch($col){
            case 'item_id': $vals[] = $item_id; break;
            case 'status': $vals[] = $status; break;
            case 'assignee_name': $vals[] = $assignee; break;
            case 'group_name': $vals[] = $group; break;
            case 'date_issued': $vals[] = $date_issued; break;
            case 'date_borrowed': $vals[] = $date_borrowed; break;
            case 'due_date': $vals[] = $due_date; break;
            case 'employee_id': $vals[] = $employee_id; break;
            case 'branch': $vals[] = $branch; break;
            case 'condition_note': $vals[] = $condition; break;
            case 'file_path': $vals[] = $file_path; break;
            case 'department': $vals[] = $department ?: null; break;
            case 'division': $vals[] = $division ?: null; break;
            default: $vals[] = null; break;
          }
        }
        // build types string: first is integer for item_id if present, rest strings
        $types = '';
        foreach($issuedCols as $col){ $types .= ($col === 'item_id') ? 'i' : 's'; }
        $bind_names = [];
        $bind_names[] = $types;
        // bind params by reference
        for($i=0;$i<count($vals);$i++){
          $bind_names[] = & $vals[$i];
        }
        if(!call_user_func_array(array($stmt2,'bind_param'), $bind_names)){
          error_log('issued_records bind_param failed (dynamic): ' . $stmt2->error . PHP_EOL, 3, __DIR__ . '/logs/errors.log');
        }
        $ok = $stmt2->execute();
        if(!$ok){ error_log('issued_records insert failed (dynamic): ' . $stmt2->error . PHP_EOL, 3, __DIR__ . '/logs/errors.log'); }
        $rentry = ['issued_records_insert','ok'=>$ok,'affected'=>$stmt2->affected_rows,'insert_id'=>$stmt2->insert_id,'db_error'=>$db->error,'cols_attempted'=>$issuedCols];
        write_admin_log($rentry);
        if($ok && $stmt2->affected_rows>0) $didInsert = true;
        // if both hardware row and issued_records row were created, link them
        $issued_insert_id = $stmt2->insert_id ?: null;
        if($hw_insert_id && $issued_insert_id){
          $upd = $db->prepare("UPDATE `" . $db->real_escape_string($hw_table) . "` SET issued_record_id = ? WHERE id = ?");
          if($upd){ $upd->bind_param('ii', $issued_insert_id, $hw_insert_id); $upd->execute(); $upd->close(); }
        }
        $stmt2->close();
      }
    }
    // If hardware-specific table insert succeeded, treat as success as well
    if($hw_ok) $didInsert = true;
    if($didInsert){
      set_flash('success','Hardware record added.');
    } else {
      // provide a clear log entry when insertion failed so admins can inspect details
      $failEntry = [
        'type' => 'hardware_add_failed',
        'table_attempted' => $hw_table,
        'item_type' => $item_type,
        'serial' => $serial,
        'assignee' => $assignee,
        'status' => $status,
        'db_error' => $db->error ?? null,
        'time' => date('c'),
        'uri' => $_SERVER['REQUEST_URI'] ?? null,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
      ];
      // append to the primary log and the fallback debug file
      write_admin_log($failEntry);
      @file_put_contents(__DIR__ . '/logs/debug_entry.txt', json_encode(array_merge(['marker'=>'hw_add_failed'], $failEntry)) . PHP_EOL, FILE_APPEND | LOCK_EX);

      set_flash('error','Failed to add hardware record. Check logs.');
    }
    // redirect to the view matching status
    $targetView = 'issued';
    if($status === 'ONSITE') $targetView = 'onsite';
    elseif($status === 'BORROWED') $targetView = 'borrowed';
    elseif($status === 'RETURNED') $targetView = 'returned';
    // redirect and include a search query to surface the newly added record in the dashboard list
    $redir_q = '';
    if(!empty($serial)) $redir_q = $serial;
    elseif(!empty($assignee)) $redir_q = $assignee;
    $loc = 'dashboard.php?cat=hardware&view=' . urlencode($targetView);
    if($redir_q !== '') $loc .= '&q=' . urlencode($redir_q);
    header('Location: ' . $loc); exit;
  } else {
    // Default: insert into issued_records (other categories)
    $stmt = $db->prepare("INSERT INTO issued_records (item_id,status,assignee_name,group_name,date_issued,date_borrowed,due_date,employee_id,branch,condition_note,file_path) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
    if($stmt){
      $ids_count = (isset($arr) && is_array($arr)) ? count($arr) : 0;
      write_admin_log(['issued_actions','software_update_prepare','sql'=>isset($upd_sql)?$upd_sql:'','ids'=>$ids_count]);
      $stmt->bind_param('issssssssss',$item_id,$status,$assignee,$group,$date_issued,$date_borrowed,$due_date,$employee_id,$branch,$condition,$file_path);
      $stmt->execute();
      $stmt->close();
    }
    set_flash('success','Issued record added.');
    header('Location: dashboard.php?cat='.urlencode($cat).'&view=issued'); exit;
  }
}

if($action === 'edit' && $_SERVER['REQUEST_METHOD'] === 'POST'){
  $token = isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
  if(!verify_csrf($token)){ http_response_code(400); echo 'Invalid CSRF'; exit; }
  // Debug: dump request details to project log to trace failing edits
  try {
    $dbgFile = __DIR__ . '/logs/errors.log';
    $dbg = [
      'time'=>date('c'),
      'uri'=> $_SERVER['REQUEST_URI'] ?? '',
      'cat'=> isset($_REQUEST['cat']) ? trim($_REQUEST['cat']) : null,
      'ids'=> isset($_POST['ids']) ? $_POST['ids'] : null,
      'post'=> $_POST,
      'files'=> array_keys($_FILES ?? []),
      'remote'=> $_SERVER['REMOTE_ADDR'] ?? null,
    ];
    // do not log the raw csrf token
    if(isset($dbg['post']['csrf_token'])) $dbg['post']['csrf_token'] = '***masked***';
    error_log(json_encode(['type'=>'edit_request','data'=>$dbg]) . PHP_EOL, 3, $dbgFile);
  } catch(Exception $e){ error_log('failed write debug log: '.$e->getMessage()); }
  $errs = [];
  $ids = isset($_POST['ids']) ? trim($_POST['ids']) : '';
  if($ids === ''){ header('Location: dashboard.php?cat='.urlencode($cat).'&view=issued'); exit; }
  $arr = array_values(array_filter(array_map('intval', explode(',', $ids))));
  if(count($arr) === 0){ header('Location: dashboard.php?cat='.urlencode($cat).'&view=issued'); exit; }

  // If caller didn't provide a category, try to detect which table these ids belong to
  // (this ensures edits work when the edit page is opened without `cat=` in the URL)
  if(!isset($_REQUEST['cat']) || trim($_REQUEST['cat']) === ''){
    $tryId = (int)$arr[0];
    $s1 = $db->prepare("SELECT id FROM software_onsite WHERE id = ? LIMIT 1");
    if($s1){ $s1->bind_param('i', $tryId); $s1->execute(); $r1 = $s1->get_result(); if($r1 && $r1->fetch_assoc()){ $cat = 'software'; } $s1->close(); }
    if($cat !== 'software'){
      $s2 = $db->prepare("SELECT id FROM contracts_onsite WHERE id = ? LIMIT 1");
      if($s2){ $s2->bind_param('i', $tryId); $s2->execute(); $r2 = $s2->get_result(); if($r2 && $r2->fetch_assoc()){ $cat = 'contracts'; } $s2->close(); }
    }
      if($cat !== 'software' && $cat !== 'contracts'){
        // check hardware dedicated tables
        // detect hardware rows either by table id OR linked issued_record_id
        $h1 = $db->prepare("SELECT id FROM hardware_onsite WHERE id = ? OR issued_record_id = ? LIMIT 1");
          if($h1){ $h1->bind_param('ii', $tryId, $tryId); $h1->execute(); $rh = $h1->get_result(); if($rh && $rh->fetch_assoc()){ $cat = 'hardware'; } $h1->close(); }
          if($cat !== 'hardware'){
            $h2 = $db->prepare("SELECT id FROM hardware_borrowed WHERE id = ? OR issued_record_id = ? LIMIT 1");
            if($h2){ $h2->bind_param('ii', $tryId, $tryId); $h2->execute(); $rh2 = $h2->get_result(); if($rh2 && $rh2->fetch_assoc()){ $cat = 'hardware'; } $h2->close(); }
          }
          if($cat !== 'hardware'){
            $h3 = $db->prepare("SELECT id FROM hardware_returned WHERE id = ? OR issued_record_id = ? LIMIT 1");
            if($h3){ $h3->bind_param('ii', $tryId, $tryId); $h3->execute(); $rh3 = $h3->get_result(); if($rh3 && $rh3->fetch_assoc()){ $cat = 'hardware'; } $h3->close(); }
          }
      }
  }

  // collect updated values
  $status = isset($_POST['status']) ? $_POST['status'] : null;
  $assignee = isset($_POST['assignee_name']) ? trim($_POST['assignee_name']) : null;
  $group = isset($_POST['group_name']) ? trim($_POST['group_name']) : null;
  $date_issued = isset($_POST['date_issued']) && $_POST['date_issued'] !== '' ? normalize_input_date($_POST['date_issued']) : null;
  $date_borrowed = isset($_POST['date_borrowed']) && $_POST['date_borrowed'] !== '' ? normalize_input_date($_POST['date_borrowed']) : null;
  $due_date = isset($_POST['due_date']) && $_POST['due_date'] !== '' ? normalize_input_date($_POST['due_date']) : null;
  $employee_id = isset($_POST['employee_id']) ? trim($_POST['employee_id']) : null;
  $branch = isset($_POST['branch']) ? trim($_POST['branch']) : null;
  $condition = isset($_POST['condition_note']) ? trim($_POST['condition_note']) : null;

  // item / category-specific posted fields (available for software/contracts edits)
  $serial = isset($_POST['serial_number']) ? trim($_POST['serial_number']) : null;
  $item_type = isset($_POST['item_type']) ? trim($_POST['item_type']) : null;
  $department = isset($_POST['department']) ? trim($_POST['department']) : null;
  $division = isset($_POST['division']) ? trim($_POST['division']) : null;
  // software-specific
  $expiry_date = isset($_POST['expiry_date']) ? trim($_POST['expiry_date']) : null;
  $license_info = isset($_POST['license']) ? trim($_POST['license']) : null;
  // contract-specific
  $project_name = isset($_POST['project_name']) ? trim($_POST['project_name']) : null;
  $contract_desc = isset($_POST['description']) ? trim($_POST['description']) : null;
  $vendor = isset($_POST['vendor']) ? trim($_POST['vendor']) : null;
  $contract_date = isset($_POST['contract_date']) && $_POST['contract_date'] !== '' ? $_POST['contract_date'] : null;
  $end_date = isset($_POST['end_date']) && $_POST['end_date'] !== '' ? $_POST['end_date'] : null;

  // file upload handling with checks
  $file_path = null;
  if(isset($_FILES['file_upload']) && $_FILES['file_upload']['error'] === UPLOAD_ERR_OK){
    $u = $_FILES['file_upload'];
    $max = 5 * 1024 * 1024;
    if($u['size'] > $max){ $errs[] = 'Uploaded file is too large (max 5MB).'; }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $u['tmp_name']);
    finfo_close($finfo);
    $allowed = ['application/pdf','image/png','image/jpeg','application/zip','application/msword','application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
    if(!in_array($mime, $allowed)){ $errs[] = 'Uploaded file type is not allowed.'; }
    $ext = strtolower(pathinfo($u['name'], PATHINFO_EXTENSION));
    $allowedExt = ['pdf','png','jpg','jpeg','zip','doc','docx'];
    if(!in_array($ext, $allowedExt)) $errs[] = 'Uploaded file extension is not allowed.';
    if(empty($errs)){
      $safe = preg_replace('/[^a-zA-Z0-9._-]/','_',basename($u['name']));
      $dest = __DIR__ . '/uploads/' . time() . '_' . bin2hex(random_bytes(6)) . '_' . $safe;
      if(move_uploaded_file($u['tmp_name'],$dest)){
        $file_path = 'uploads/' . basename($dest);
      } else { $errs[] = 'Failed to move uploaded file.'; }
    }
  }

  // If no new file was uploaded during edit, preserve the existing attached file
  if($file_path === null && isset($_POST['existing_file'])){
    $ef = trim((string)$_POST['existing_file']);
    if($ef !== '') $file_path = $ef;
  }

  // normalize assignee casing for edits
  if($assignee !== null && $assignee !== ''){ $assignee = mb_strtoupper($assignee, 'UTF-8'); }

  // track how many rows we actually update for feedback/debug
  $affected_total = 0;
  // track which category/view we actually updated during this edit
  $post_update_choice = null;

  if(!empty($errs)){ set_flash('error', implode(' / ', $errs));
    $viewParam = isset($_REQUEST['view']) ? trim($_REQUEST['view']) : '';
    $redir = 'issued_edit.php?ids=' . urlencode(implode(',', $arr)) . '&cat=' . urlencode($cat);
    if($viewParam !== '') $redir .= '&view=' . urlencode($viewParam);
    header('Location: ' . $redir); exit; }

  // If editing software or contracts, update the dedicated onsite tables
  if($cat === 'software'){
    // Detect whether the software_onsite table has borrow columns and build SQL accordingly
    $hasBorrowCols = false;
    $colCheck = $db->query("SHOW COLUMNS FROM software_onsite LIKE 'date_borrowed'");
    if($colCheck && $colCheck->num_rows>0) $hasBorrowCols = true;

    if ($hasBorrowCols) {
      $upd_sql = "UPDATE software_onsite SET serial_number = ?, assignee_name = ?, `group` = ?, department = ?, division = ?, date_issued = ?, date_borrowed = ?, due_date = ?, file = ? WHERE id = ?";
      $stmt = $db->prepare($upd_sql);
      if($stmt){
        $serial_val = $serial !== null ? $serial : '';
        $assignee_val = $assignee !== null ? $assignee : '';
        $group_val = $group !== null ? $group : '';
        $department_val = $department !== null ? $department : '';
        $division_val = $division !== null ? $division : '';
        $date_issued_val = $date_issued;
        $date_borrowed_val = $date_borrowed;
        $due_date_val = $due_date;
        $file_val = $file_path;
        foreach($arr as $iid){
          // fetch current row so we only overwrite when the user provided a non-empty value
          $cur = $db->prepare("SELECT serial_number, assignee_name, `group`, department, division, date_issued, date_borrowed, due_date, file FROM software_onsite WHERE id = ? LIMIT 1");
          $cur_vals = [];
          if($cur){ $cur->bind_param('i', $iid); $cur->execute(); $res_cur = $cur->get_result(); if($res_cur && ($cv = $res_cur->fetch_assoc())) $cur_vals = $cv; $cur->close(); }
          $bind_serial = ($serial !== null && $serial !== '') ? $serial : ($cur_vals['serial_number'] ?? '');
          $bind_assignee = ($assignee !== null && $assignee !== '') ? $assignee : ($cur_vals['assignee_name'] ?? '');
          $bind_group = ($group !== null && $group !== '') ? $group : ($cur_vals['group'] ?? '');
          $bind_dept = ($department !== null && $department !== '') ? $department : ($cur_vals['department'] ?? '');
          $bind_div = ($division !== null && $division !== '') ? $division : ($cur_vals['division'] ?? '');
          $bind_date_issued = ($date_issued !== null && $date_issued !== '') ? $date_issued : ($cur_vals['date_issued'] ?? null);
          $bind_date_borrowed = ($date_borrowed !== null && $date_borrowed !== '') ? $date_borrowed : ($cur_vals['date_borrowed'] ?? null);
          $bind_due_date = ($due_date !== null && $due_date !== '') ? $due_date : ($cur_vals['due_date'] ?? null);
          $bind_file = ($file_path !== null && $file_path !== '') ? $file_path : ($cur_vals['file'] ?? null);
          write_admin_log(['issued_actions','software_bind','id'=>$iid,'serial'=>$bind_serial,'assignee'=>$bind_assignee,'group'=>$bind_group,'dept'=>$bind_dept,'div'=>$bind_div,'date_issued'=>$bind_date_issued,'date_borrowed'=>$bind_date_borrowed,'due_date'=>$bind_due_date,'file'=>$bind_file]);
          $stmt->bind_param('sssssssssi', $bind_serial, $bind_assignee, $bind_group, $bind_dept, $bind_div, $bind_date_issued, $bind_date_borrowed, $bind_due_date, $bind_file, $iid);
          $ok = $stmt->execute();
          if($ok){
            $affected_total += $stmt->affected_rows;
            if($file_path !== null){
              $oldFile = $cur_vals['file'] ?? (isset($_POST['existing_file']) ? trim((string)$_POST['existing_file']) : null);
              if(!empty($oldFile) && $oldFile !== $file_path){
                $candidate = realpath(__DIR__ . DIRECTORY_SEPARATOR . ltrim($oldFile, '/\\'));
                $docroot = realpath(__DIR__);
                if($candidate && strpos($candidate, $docroot) === 0 && is_file($candidate)){ @unlink($candidate); }
              }
            }
          } else { dbg_db_stmt('software_update_execute', $stmt, ['id'=>$iid,'serial'=>$bind_serial,'assignee'=>$bind_assignee,'file'=> $bind_file]); }
        }
        if($stmt->error){ dbg_db_stmt('software_update_error', $stmt, ['sql'=>$upd_sql]); }
        // prefer redirecting back to the software onsite view when software rows were updated
        $post_update_choice = ['cat'=>'software','view'=>'onsite'];
        $stmt->close();
      } else {
        if($db->error) write_admin_log(['type'=>'db_prepare_failed','context'=>'software','error'=>$db->error]);
      }
    } else {
      // Table doesn't have borrow columns; use simpler UPDATE
      $upd_sql = "UPDATE software_onsite SET serial_number = ?, assignee_name = ?, `group` = ?, department = ?, division = ?, date_issued = ?, file = ? WHERE id = ?";
      $stmt = $db->prepare($upd_sql);
      if($stmt){
        $serial_val = $serial !== null ? $serial : '';
        $assignee_val = $assignee !== null ? $assignee : '';
        $group_val = $group !== null ? $group : '';
        $department_val = $department !== null ? $department : '';
        $division_val = $division !== null ? $division : '';
        $date_issued_val = $date_issued;
        $file_val = $file_path;
        foreach($arr as $iid){
          write_admin_log(['issued_actions','software_bind','id'=>$iid,'serial'=>$serial_val,'assignee'=>$assignee_val,'group'=>$group_val,'dept'=>$department_val,'div'=>$division_val,'date_issued'=>$date_issued_val,'file'=>$file_val]);
          $stmt->bind_param('sssssssi', $serial_val, $assignee_val, $group_val, $department_val, $division_val, $date_issued_val, $file_val, $iid);
          $ok = $stmt->execute();
          if($ok){ $affected_total += $stmt->affected_rows; }
          else { error_log('issued_actions edit software execute failed: ' . $stmt->error . PHP_EOL, 3, __DIR__ . '/logs/errors.log'); }
        }
        if($stmt->error){ error_log('issued_actions software update error: ' . $stmt->error . PHP_EOL, 3, __DIR__ . '/logs/errors.log'); }
        $stmt->close();
      } else {
        if($db->error) write_admin_log(['type'=>'db_prepare_failed','context'=>'software','error'=>$db->error]);
      }
    }
  } elseif($cat === 'contracts'){
    $upd_sql = "UPDATE contracts_onsite SET project_name = ?, description = ?, vendor = ?, `group` = ?, department = ?, division = ?, contract_date = ?, end_date = ?, file = ? WHERE id = ?";
    $stmt = $db->prepare($upd_sql);
    if($stmt){
      $project_name_val = $project_name !== null ? $project_name : '';
      $contract_desc_val = $contract_desc !== null ? $contract_desc : '';
      $vendor_val = $vendor !== null ? $vendor : '';
      $group_val = $group !== null ? $group : '';
      $department_val = $department !== null ? $department : '';
      $division_val = $division !== null ? $division : '';
      $contract_date_val = $contract_date;
      $end_date_val = $end_date;
      $file_val = $file_path;
      foreach($arr as $iid){
        // fetch current contract row to prevent overwriting with empty values
        $cur = $db->prepare("SELECT project_name, description, vendor, `group`, department, division, contract_date, end_date, file FROM contracts_onsite WHERE id = ? LIMIT 1");
        $cur_vals = [];
        if($cur){ $cur->bind_param('i', $iid); $cur->execute(); $res_cur = $cur->get_result(); if($res_cur && ($cv = $res_cur->fetch_assoc())) $cur_vals = $cv; $cur->close(); }
        $bind_project = ($project_name !== null && $project_name !== '') ? $project_name : ($cur_vals['project_name'] ?? '');
        $bind_desc = ($contract_desc !== null && $contract_desc !== '') ? $contract_desc : ($cur_vals['description'] ?? '');
        $bind_vendor = ($vendor !== null && $vendor !== '') ? $vendor : ($cur_vals['vendor'] ?? '');
        $bind_group = ($group !== null && $group !== '') ? $group : ($cur_vals['group'] ?? '');
        $bind_dept = ($department !== null && $department !== '') ? $department : ($cur_vals['department'] ?? '');
        $bind_div = ($division !== null && $division !== '') ? $division : ($cur_vals['division'] ?? '');
        $bind_contract_date = ($contract_date !== null && $contract_date !== '') ? $contract_date : ($cur_vals['contract_date'] ?? null);
        $bind_end_date = ($end_date !== null && $end_date !== '') ? $end_date : ($cur_vals['end_date'] ?? null);
        $bind_file = ($file_path !== null && $file_path !== '') ? $file_path : ($cur_vals['file'] ?? null);
        $ok = $stmt->bind_param('sssssssssi', $bind_project, $bind_desc, $bind_vendor, $bind_group, $bind_dept, $bind_div, $bind_contract_date, $bind_end_date, $bind_file, $iid);
        $ok = $stmt->execute();
        if($ok){ 
          $affected_total += $stmt->affected_rows; 
          // remove previous file when a new one was uploaded
          if($file_path !== null){
            $oldFile = $cur_vals['file'] ?? (isset($_POST['existing_file']) ? trim((string)$_POST['existing_file']) : null);
            if(!empty($oldFile) && $oldFile !== $file_path){
              $candidate = realpath(__DIR__ . DIRECTORY_SEPARATOR . ltrim($oldFile, '/\\'));
              $docroot = realpath(__DIR__);
              if($candidate && strpos($candidate, $docroot) === 0 && is_file($candidate)){@unlink($candidate);} 
            }
          }
        } else { dbg_db_stmt('contracts_update_execute', $stmt, ['id'=>$iid,'project'=>$bind_project,'file'=>$bind_file]); }
      }
      if($stmt->error){ dbg_db_stmt('contracts_update_error', $stmt, ['sql'=>$upd_sql]); }
      // prefer redirecting back to the contracts onsite view when contracts rows were updated
      $post_update_choice = ['cat'=>'contracts','view'=>'onsite'];
      $stmt->close();
    } else {
      if($db->error) error_log('issued_actions prepare failed (contracts): ' . $db->error);
    }
  } else if ($cat !== 'hardware') {
    // Default: update issued_records. For safety, fetch existing row per id and
    // only overwrite columns when the caller provided a non-empty value.
    $upd_sql = "UPDATE issued_records SET status = ?, assignee_name = ?, group_name = ?, date_issued = ?, date_borrowed = ?, due_date = ?, employee_id = ?, branch = ?, condition_note = ?, file_path = ? WHERE id = ?";
    $stmt = $db->prepare($upd_sql);
    if($stmt){
      foreach($arr as $iid){
        // fetch current row so empty POST values won't wipe data
        $cur = $db->prepare("SELECT status, assignee_name, group_name, date_issued, date_borrowed, due_date, employee_id, branch, condition_note, file_path FROM issued_records WHERE id = ? LIMIT 1");
        $cur_vals = [];
        if($cur){
          $cur->bind_param('i', $iid);
          $cur->execute();
          $res_cur = $cur->get_result();
          if($res_cur && ($cv = $res_cur->fetch_assoc())) $cur_vals = $cv;
          $cur->close();
        }

        $bind_status = ($status !== null && $status !== '') ? $status : ($cur_vals['status'] ?? '');
        $bind_assignee = ($assignee !== null && $assignee !== '') ? $assignee : ($cur_vals['assignee_name'] ?? '');
        $bind_group = ($group !== null && $group !== '') ? $group : ($cur_vals['group_name'] ?? '');
        $bind_date_issued = ($date_issued !== null && $date_issued !== '') ? $date_issued : ($cur_vals['date_issued'] ?? null);
        $bind_date_borrowed = ($date_borrowed !== null && $date_borrowed !== '') ? $date_borrowed : ($cur_vals['date_borrowed'] ?? null);
        $bind_due_date = ($due_date !== null && $due_date !== '') ? $due_date : ($cur_vals['due_date'] ?? null);
        $bind_employee = ($employee_id !== null && $employee_id !== '') ? $employee_id : ($cur_vals['employee_id'] ?? null);
        $bind_branch = ($branch !== null && $branch !== '') ? $branch : ($cur_vals['branch'] ?? null);
        $bind_condition = ($condition !== null && $condition !== '') ? $condition : ($cur_vals['condition_note'] ?? null);
        $bind_file = ($file_path !== null && $file_path !== '') ? $file_path : ($cur_vals['file_path'] ?? null);

        $ok = $stmt->bind_param('ssssssssssi', $bind_status, $bind_assignee, $bind_group, $bind_date_issued, $bind_date_borrowed, $bind_due_date, $bind_employee, $bind_branch, $bind_condition, $bind_file, $iid);
        $ok = $stmt->execute();
        if($ok){ 
          $affected_total += $stmt->affected_rows; 
          if($file_path !== null){
            $oldFile = $cur_vals['file_path'] ?? (isset($_POST['existing_file']) ? trim((string)$_POST['existing_file']) : null);
            if(!empty($oldFile) && $oldFile !== $file_path){
              $candidate = realpath(__DIR__ . DIRECTORY_SEPARATOR . ltrim($oldFile, '/\\'));
              $docroot = realpath(__DIR__);
              if($candidate && strpos($candidate, $docroot) === 0 && is_file($candidate)){@unlink($candidate);} 
            }
          }
        } else { dbg_db_stmt('issued_records_update_execute', $stmt, ['id'=>$iid,'status'=>$bind_status,'assignee'=>$bind_assignee,'file'=>$bind_file]); }
      }
      if($stmt->error){ dbg_db_stmt('issued_records_update_error', $stmt, ['sql'=>$upd_sql]); }
      // updated issued_records; redirect to issued view for this category
      $post_update_choice = ['cat'=>$cat,'view'=>'issued'];
      $stmt->close();
    } else {
      if($db->error) error_log('issued_actions prepare failed (issued_records): ' . $db->error);
    }
  }
  // If category is hardware, attempt to update dedicated hardware tables per-id
  if($cat === 'hardware'){
    // prepare statements for each hardware table (some columns may be NULL if absent)
    // Ensure `due_date` exists on hardware_returned so prepare will succeed
    ensure_column_exists($db, 'hardware_returned', 'due_date', 'DATE DEFAULT NULL');
    // Detect whether tables use `file` or `file_path` to store attached file path
    $hw_tables = ['hardware_onsite','hardware_borrowed','hardware_returned'];
    $file_col_map = [];
    foreach($hw_tables as $ht){
      $c1 = $db->query("SHOW COLUMNS FROM `" . $db->real_escape_string($ht) . "` LIKE 'file'");
      $c2 = $db->query("SHOW COLUMNS FROM `" . $db->real_escape_string($ht) . "` LIKE 'file_path'");
      if($c1 && $c1->num_rows>0) $file_col_map[$ht] = 'file';
      elseif($c2 && $c2->num_rows>0) $file_col_map[$ht] = 'file_path';
      else $file_col_map[$ht] = null;
    }

    // Build prepared UPDATEs using the detected file column names (fall back to 'file' token when unknown)
    $onsite_file_col = $file_col_map['hardware_onsite'] ?? null;
    $borrowed_file_col = $file_col_map['hardware_borrowed'] ?? null;
    $returned_file_col = $file_col_map['hardware_returned'] ?? null;

    $onsite_file_sql = ($onsite_file_col !== null) ? " , `" . $onsite_file_col . "` = ?" : "";
    $borrowed_file_sql = ($borrowed_file_col !== null) ? " , `" . $borrowed_file_col . "` = ?" : "";
    $returned_file_sql = ($returned_file_col !== null) ? " , `" . $returned_file_col . "` = ?" : "";

    $upd_onsite_sql = "UPDATE hardware_onsite SET item = ?, serial_number = ?, assignee = ?, `group` = ?, last_seen = ?, employee_id = ?, branch = ?, `condition` = ?" . $onsite_file_sql . " WHERE id = ?";
    $upd_borrowed_sql = "UPDATE hardware_borrowed SET item = ?, serial_number = ?, assignee = ?, `group` = ?, date_issued = ?, due_date = ?, date_borrowed = ?, employee_id = ?, branch = ?, `condition` = ?" . $borrowed_file_sql . " WHERE id = ?";
    $upd_returned_sql = "UPDATE hardware_returned SET item = ?, serial_number = ?, assignee = ?, `group` = ?, date_returned = ?, date_borrowed = ?, due_date = ?, employee_id = ?, branch = ?, `condition` = ?" . $returned_file_sql . " WHERE id = ?";

    $upd_onsite = $db->prepare($upd_onsite_sql);
    $upd_borrowed = $db->prepare($upd_borrowed_sql);
    $upd_returned = $db->prepare($upd_returned_sql);
    if(!$upd_returned){ write_admin_log(['type'=>'db_prepare_failed','context'=>'hardware_returned_prepare','error'=>$db->error,'time'=>date('c')]); }
    foreach($arr as $iid){
      // detect which hardware table contains this id either by table id or linked issued_record_id
      // Prefer the table that matches the provided status to avoid updating the wrong view
      $found = false; $hid = null; $hw_row = [];
      $status_up = strtoupper(trim((string)$status));
      $map = [
        'ONSITE' => 'hardware_onsite',
        'BORROWED' => 'hardware_borrowed',
        'RETURNED' => 'hardware_returned'
      ];
      $map_rev = ['hardware_onsite'=>'onsite','hardware_borrowed'=>'borrowed','hardware_returned'=>'returned'];
      $order = [];
      if(isset($map[$status_up])){ $order[] = $map[$status_up]; }
      foreach(['hardware_onsite','hardware_borrowed','hardware_returned'] as $t){ if(!in_array($t,$order)) $order[] = $t; }

      foreach($order as $tbl){
        $chk_sql = "SELECT * FROM `" . $db->real_escape_string($tbl) . "` WHERE id = ? OR issued_record_id = ? LIMIT 1";
        $chk = $db->prepare($chk_sql);
        if(!$chk) continue;
        $chk->bind_param('ii',$iid,$iid);
        $chk->execute(); $r = $chk->get_result();
        if($r && ($row = $r->fetch_assoc())){ $found = $map_rev[$tbl]; $hid = (int)$row['id']; $hw_row = $row; $chk->close(); break; }
        $chk->close();
      }

      if($found === 'onsite' && $upd_onsite){
        $item_val = ($item_type !== null && $item_type !== '') ? $item_type : ($hw_row['item'] ?? '');
        $serial_val = ($serial !== null && $serial !== '') ? $serial : ($hw_row['serial_number'] ?? '');
        $assignee_val = ($assignee !== null && $assignee !== '') ? $assignee : ($hw_row['assignee'] ?? '');
        $group_val = ($group !== null && $group !== '') ? $group : ($hw_row['group'] ?? ($hw_row['group_name'] ?? ''));
        $last_seen_val = ($date_issued !== null && $date_issued !== '') ? $date_issued : ($hw_row['last_seen'] ?? ($hw_row['date_issued'] ?? null));
        $employee_val = ($employee_id !== null && $employee_id !== '') ? $employee_id : ($hw_row['employee_id'] ?? null);
        $branch_val = ($branch !== null && $branch !== '') ? $branch : ($hw_row['branch'] ?? null);
        $cond_val = ($condition !== null && $condition !== '') ? $condition : ($hw_row['condition'] ?? ($hw_row['condition_note'] ?? null));
        $file_val = ($file_path !== null && $file_path !== '') ? $file_path : ($hw_row['file'] ?? null);
        $use_id = $hid ?: $iid;
        if($onsite_file_col !== null){
          $upd_onsite->bind_param('sssssssssi', $item_val, $serial_val, $assignee_val, $group_val, $last_seen_val, $employee_val, $branch_val, $cond_val, $file_val, $use_id);
        } else {
          $upd_onsite->bind_param('ssssssssi', $item_val, $serial_val, $assignee_val, $group_val, $last_seen_val, $employee_val, $branch_val, $cond_val, $use_id);
        }
        $ok = $upd_onsite->execute();
        if($ok){
            $affected_total += $upd_onsite->affected_rows;
            write_admin_log(['hardware_update','table'=>'hardware_onsite','id'=>$use_id,'orig_id'=>$iid,'affected'=>$upd_onsite->affected_rows,'vals'=>['item'=>$item_val,'serial'=>$serial_val,'assignee'=>$assignee_val,'group'=>$group_val,'file'=>$file_val],'time'=>date('c')]);
                // record that we updated an onsite hardware row so redirect can stay on that view
                $post_update_choice = ['cat'=>'hardware','view'=>'onsite'];
                // If this hardware row is linked to an issued_records row, update the issued_records assignee as well
            if(!empty($hw_row['issued_record_id']) && $assignee !== null && $assignee !== ''){
              $ir_id = (int)$hw_row['issued_record_id'];
              $u = $db->prepare("UPDATE issued_records SET assignee_name = ? WHERE id = ?");
              if($u){ $bind_assignee_up = $assignee; $u->bind_param('si', $bind_assignee_up, $ir_id); $u->execute(); $affected_total += $u->affected_rows; $u->close(); }
            }
                // Also sync employee_id to issued_records when provided
                if(!empty($hw_row['issued_record_id']) && $employee_val !== null && $employee_val !== ''){
                  $ir_id_emp = (int)$hw_row['issued_record_id'];
                  $ue = $db->prepare("UPDATE issued_records SET employee_id = ? WHERE id = ?");
                  if($ue){ $bind_emp = $employee_val; $ue->bind_param('si', $bind_emp, $ir_id_emp); $ue->execute(); $affected_total += $ue->affected_rows; $ue->close(); }
                }
                // If a new file was uploaded, remove the previous file from disk to avoid orphaned files
                if($file_path !== null){
                  $oldFile = $hw_row['file'] ?? ($hw_row['file_path'] ?? null);
                  if(!empty($oldFile) && $oldFile !== $file_path){
                    $candidate = realpath(__DIR__ . DIRECTORY_SEPARATOR . ltrim($oldFile, '/\\'));
                    $docroot = realpath(__DIR__);
                    if($candidate && strpos($candidate, $docroot) === 0 && is_file($candidate)){
                      @unlink($candidate);
                    }
                  }
                }
        } else {
          dbg_db_stmt('hardware_onsite_update', $upd_onsite, ['id'=>$iid,'serial'=>$serial_val,'assignee'=>$assignee_val,'file'=>$file_val]);
        }
      } elseif($found === 'borrowed' && $upd_borrowed){
        $item_val = ($item_type !== null && $item_type !== '') ? $item_type : ($hw_row['item'] ?? '');
        $serial_val = ($serial !== null && $serial !== '') ? $serial : ($hw_row['serial_number'] ?? '');
        $assignee_val = ($assignee !== null && $assignee !== '') ? $assignee : ($hw_row['assignee'] ?? '');
        $group_val = ($group !== null && $group !== '') ? $group : ($hw_row['group'] ?? ($hw_row['group_name'] ?? ''));
        $date_issued_val = ($date_issued !== null && $date_issued !== '') ? $date_issued : ($hw_row['date_issued'] ?? null);
        $due_val = ($due_date !== null && $due_date !== '') ? $due_date : ($hw_row['due_date'] ?? null);
        $date_borrowed_val = ($date_borrowed !== null && $date_borrowed !== '') ? $date_borrowed : ($hw_row['date_borrowed'] ?? null);
        $employee_val = ($employee_id !== null && $employee_id !== '') ? $employee_id : ($hw_row['employee_id'] ?? null);
        $branch_val = ($branch !== null && $branch !== '') ? $branch : ($hw_row['branch'] ?? null);
        $cond_val = ($condition !== null && $condition !== '') ? $condition : ($hw_row['condition'] ?? ($hw_row['condition_note'] ?? null));
        $file_val = ($file_path !== null && $file_path !== '') ? $file_path : ($hw_row['file'] ?? null);
        $use_id = $hid ?: $iid;
        if($borrowed_file_col !== null){
          $upd_borrowed->bind_param('sssssssssssi', $item_val, $serial_val, $assignee_val, $group_val, $date_issued_val, $due_val, $date_borrowed_val, $employee_val, $branch_val, $cond_val, $file_val, $use_id);
        } else {
          $upd_borrowed->bind_param('ssssssssssi', $item_val, $serial_val, $assignee_val, $group_val, $date_issued_val, $due_val, $date_borrowed_val, $employee_val, $branch_val, $cond_val, $use_id);
        }
        $ok = $upd_borrowed->execute();
        if($ok){
            $affected_total += $upd_borrowed->affected_rows;
            write_admin_log(['hardware_update','table'=>'hardware_borrowed','id'=>$use_id,'orig_id'=>$iid,'affected'=>$upd_borrowed->affected_rows,'vals'=>['item'=>$item_val,'serial'=>$serial_val,'assignee'=>$assignee_val,'group'=>$group_val,'file'=>$file_val],'time'=>date('c')]);
            // record that we updated a borrowed hardware row so redirect can stay on that view
            $post_update_choice = ['cat'=>'hardware','view'=>'borrowed'];
            if(!empty($hw_row['issued_record_id']) && $assignee !== null && $assignee !== ''){
              $ir_id = (int)$hw_row['issued_record_id'];
              $u = $db->prepare("UPDATE issued_records SET assignee_name = ? WHERE id = ?");
              if($u){ $bind_assignee_up = $assignee; $u->bind_param('si', $bind_assignee_up, $ir_id); $u->execute(); $affected_total += $u->affected_rows; $u->close(); }
            }
            	// Also sync employee_id to issued_records when provided
            	if(!empty($hw_row['issued_record_id']) && $employee_val !== null && $employee_val !== ''){
            	  $ir_id_emp = (int)$hw_row['issued_record_id'];
            	  $ue = $db->prepare("UPDATE issued_records SET employee_id = ? WHERE id = ?");
            	  if($ue){ $bind_emp = $employee_val; $ue->bind_param('si', $bind_emp, $ir_id_emp); $ue->execute(); $affected_total += $ue->affected_rows; $ue->close(); }
            	}
            // Remove old file from disk when a new file was uploaded
            if($file_path !== null){
              $oldFile = $hw_row['file'] ?? ($hw_row['file_path'] ?? null);
              if(!empty($oldFile) && $oldFile !== $file_path){
                $candidate = realpath(__DIR__ . DIRECTORY_SEPARATOR . ltrim($oldFile, '/\\'));
                $docroot = realpath(__DIR__);
                if($candidate && strpos($candidate, $docroot) === 0 && is_file($candidate)){
                  @unlink($candidate);
                }
              }
            }
        } else {
          dbg_db_stmt('hardware_borrowed_update', $upd_borrowed, ['id'=>$iid,'serial'=>$serial_val,'assignee'=>$assignee_val,'file'=>$file_val]);
        }
      } elseif($found === 'returned' && !$upd_returned){
        // hardware_returned table doesn't support the prepared UPDATE (likely missing column)
        // Fallback: if this hardware row links to an issued_records row, update issued_records.due_date when provided
        if(!empty($hw_row['issued_record_id']) && isset($due_date) && $due_date !== null && $due_date !== ''){
          $ir = (int)$hw_row['issued_record_id'];
          $ud = $db->prepare("UPDATE issued_records SET due_date = ? WHERE id = ?");
          if($ud){ $bd = $due_date; $ud->bind_param('si', $bd, $ir); $ud->execute(); write_admin_log(['hardware_returned_fallback','issued_id'=>$ir,'due_date'=>$due_date,'affected'=>$ud->affected_rows,'time'=>date('c')]); $affected_total += $ud->affected_rows; $ud->close(); }
          else { write_admin_log(['hardware_returned_fallback_failed','error'=>$db->error,'time'=>date('c')]); }
        } else {
          write_admin_log(['hardware_returned_fallback_noissued','id'=>$iid,'time'=>date('c')]);
        }
      } elseif($found === 'returned' && $upd_returned){
        $item_val = ($item_type !== null && $item_type !== '') ? $item_type : ($hw_row['item'] ?? '');
        $serial_val = ($serial !== null && $serial !== '') ? $serial : ($hw_row['serial_number'] ?? '');
        $assignee_val = ($assignee !== null && $assignee !== '') ? $assignee : ($hw_row['assignee'] ?? '');
        $group_val = ($group !== null && $group !== '') ? $group : ($hw_row['group'] ?? ($hw_row['group_name'] ?? ''));
        $date_returned_val = ($date_issued !== null && $date_issued !== '') ? $date_issued : ($hw_row['date_returned'] ?? null);
        $date_borrowed_val = ($date_borrowed !== null && $date_borrowed !== '') ? $date_borrowed : ($hw_row['date_borrowed'] ?? null);
        $due_val = ($due_date !== null && $due_date !== '') ? $due_date : ($hw_row['due_date'] ?? null);
        $employee_val = ($employee_id !== null && $employee_id !== '') ? $employee_id : ($hw_row['employee_id'] ?? null);
        $branch_val = ($branch !== null && $branch !== '') ? $branch : ($hw_row['branch'] ?? null);
        $cond_val = ($condition !== null && $condition !== '') ? $condition : ($hw_row['condition'] ?? ($hw_row['condition_note'] ?? null));
        $file_val = ($file_path !== null && $file_path !== '') ? $file_path : ($hw_row['file'] ?? null);
        $use_id = $hid ?: $iid;
        if($returned_file_col !== null){
          $upd_returned->bind_param('sssssssssssi', $item_val, $serial_val, $assignee_val, $group_val, $date_returned_val, $date_borrowed_val, $due_val, $employee_val, $branch_val, $cond_val, $file_val, $use_id);
        } else {
          $upd_returned->bind_param('ssssssssssi', $item_val, $serial_val, $assignee_val, $group_val, $date_returned_val, $date_borrowed_val, $due_val, $employee_val, $branch_val, $cond_val, $use_id);
        }
        $ok = $upd_returned->execute();
        if($ok){
            $affected_total += $upd_returned->affected_rows;
            write_admin_log(['hardware_update','table'=>'hardware_returned','id'=>$use_id,'orig_id'=>$iid,'affected'=>$upd_returned->affected_rows,'vals'=>['item'=>$item_val,'serial'=>$serial_val,'assignee'=>$assignee_val,'group'=>$group_val,'file'=>$file_val],'time'=>date('c')]);
            // record that we updated a returned hardware row so redirect can stay on that view
            $post_update_choice = ['cat'=>'hardware','view'=>'returned'];
            if(!empty($hw_row['issued_record_id']) && $assignee !== null && $assignee !== ''){
              $ir_id = (int)$hw_row['issued_record_id'];
              $u = $db->prepare("UPDATE issued_records SET assignee_name = ? WHERE id = ?");
              if($u){ $bind_assignee_up = $assignee; $u->bind_param('si', $bind_assignee_up, $ir_id); $u->execute(); $affected_total += $u->affected_rows; $u->close(); }
            }
            // Also sync employee_id to issued_records when provided
            if(!empty($hw_row['issued_record_id']) && $employee_val !== null && $employee_val !== ''){
              $ir_id_emp = (int)$hw_row['issued_record_id'];
              $ue = $db->prepare("UPDATE issued_records SET employee_id = ? WHERE id = ?");
              if($ue){ $bind_emp = $employee_val; $ue->bind_param('si', $bind_emp, $ir_id_emp); $ue->execute(); $affected_total += $ue->affected_rows; $ue->close(); }
            }
            // Remove old file from disk when a new file was uploaded
            if($file_path !== null){
              $oldFile = $hw_row['file'] ?? ($hw_row['file_path'] ?? null);
              if(!empty($oldFile) && $oldFile !== $file_path){
                $candidate = realpath(__DIR__ . DIRECTORY_SEPARATOR . ltrim($oldFile, '/\\'));
                $docroot = realpath(__DIR__);
                if($candidate && strpos($candidate, $docroot) === 0 && is_file($candidate)){
                  @unlink($candidate);
                }
              }
            }
            // Also sync due_date to issued_records when provided
            if(!empty($hw_row['issued_record_id']) && $due_val !== null && $due_val !== ''){
              $ir_id_due = (int)$hw_row['issued_record_id'];
              $ud = $db->prepare("UPDATE issued_records SET due_date = ? WHERE id = ?");
              if($ud){ $bind_due = $due_val; $ud->bind_param('si', $bind_due, $ir_id_due); $ud->execute(); $affected_total += $ud->affected_rows; $ud->close(); }
            }
        } else {
          dbg_db_stmt('hardware_returned_update', $upd_returned, ['id'=>$iid,'serial'=>$serial_val,'assignee'=>$assignee_val,'file'=>$file_val]);
        }
      } else {
        // fallback: update issued_records if present
        $upd_sql = "UPDATE issued_records SET status = ?, assignee_name = ?, group_name = ?, date_issued = ?, date_borrowed = ?, due_date = ?, employee_id = ?, branch = ?, condition_note = ?, file_path = ? WHERE id = ?";
        $stmt = $db->prepare($upd_sql);
        if($stmt){
          // preserve existing issued_records values where POST is empty
          $cur = $db->prepare("SELECT status, assignee_name, group_name, date_issued, date_borrowed, due_date, employee_id, branch, condition_note, file_path FROM issued_records WHERE id = ? LIMIT 1");
          $cur_vals = [];
          if($cur){ $cur->bind_param('i', $iid); $cur->execute(); $res_cur = $cur->get_result(); if($res_cur && ($cv = $res_cur->fetch_assoc())) $cur_vals = $cv; $cur->close(); }
          $bind_status = ($status !== null && $status !== '') ? $status : ($cur_vals['status'] ?? '');
          $bind_assignee = ($assignee !== null && $assignee !== '') ? $assignee : ($cur_vals['assignee_name'] ?? '');
          $bind_group = ($group !== null && $group !== '') ? $group : ($cur_vals['group_name'] ?? '');
          $bind_date_issued = ($date_issued !== null && $date_issued !== '') ? $date_issued : ($cur_vals['date_issued'] ?? null);
          $bind_date_borrowed = ($date_borrowed !== null && $date_borrowed !== '') ? $date_borrowed : ($cur_vals['date_borrowed'] ?? null);
          $bind_due_date = ($due_date !== null && $due_date !== '') ? $due_date : ($cur_vals['due_date'] ?? null);
          $bind_employee = ($employee_id !== null && $employee_id !== '') ? $employee_id : ($cur_vals['employee_id'] ?? null);
          $bind_branch = ($branch !== null && $branch !== '') ? $branch : ($cur_vals['branch'] ?? null);
          $bind_condition = ($condition !== null && $condition !== '') ? $condition : ($cur_vals['condition_note'] ?? null);
          $bind_file = ($file_path !== null && $file_path !== '') ? $file_path : ($cur_vals['file_path'] ?? null);
          $stmt->bind_param('ssssssssssi', $bind_status, $bind_assignee, $bind_group, $bind_date_issued, $bind_date_borrowed, $bind_due_date, $bind_employee, $bind_branch, $bind_condition, $bind_file, $iid);
          $stmt->execute(); $affected_total += $stmt->affected_rows; $stmt->close();
        }
      }
    }
    if($upd_onsite) $upd_onsite->close(); if($upd_borrowed) $upd_borrowed->close(); if($upd_returned) $upd_returned->close();
  }

  // Post-update fallback: ensure `issued_records` rows reflect assignee/group/branch updates
  // This covers cases where the edit targeted hardware rows but `issued_record_id` wasn't linked
  // or was missed earlier. Best-effort: resolve an issued_record id per supplied id and update.
  if(!empty($arr) && ($assignee !== null || $group !== null || $branch !== null || $employee_id !== null)){
    foreach($arr as $maybeId){
      $resolved = null;
      // 1) if issued_records has this id, use it
      $chk = $db->prepare("SELECT id FROM issued_records WHERE id = ? LIMIT 1");
      if($chk){ $chk->bind_param('i', $maybeId); $chk->execute(); $r = $chk->get_result(); if($r && $r->fetch_assoc()){ $resolved = $maybeId; } $chk->close(); }
      // 2) else try to find issued_record_id from hardware tables where id = maybeId
      if($resolved === null){
        foreach(['hardware_onsite','hardware_borrowed','hardware_returned'] as $ht){
          $chk2 = $db->prepare("SELECT issued_record_id FROM `" . $db->real_escape_string($ht) . "` WHERE id = ? LIMIT 1");
          if(!$chk2) continue;
          $chk2->bind_param('i', $maybeId); $chk2->execute(); $r2 = $chk2->get_result(); if($r2 && ($row2 = $r2->fetch_assoc())){ if(!empty($row2['issued_record_id'])){ $resolved = (int)$row2['issued_record_id']; } }
          $chk2->close(); if($resolved !== null) break;
        }
      }
      // 3) else try to find hardware row where issued_record_id = maybeId (handles case arr contains issued id)
      if($resolved === null){
        foreach(['hardware_onsite','hardware_borrowed','hardware_returned'] as $ht){
          $chk3 = $db->prepare("SELECT id FROM `" . $db->real_escape_string($ht) . "` WHERE issued_record_id = ? LIMIT 1");
          if(!$chk3) continue;
          $chk3->bind_param('i', $maybeId); $chk3->execute(); $r3 = $chk3->get_result(); if($r3 && ($row3 = $r3->fetch_assoc())){ $resolved = $maybeId; }
          $chk3->close(); if($resolved !== null) break;
        }
      }
      if($resolved !== null){
        $upd_cols = [];
        $params = [];
        if($assignee !== null && $assignee !== ''){ $upd_cols[] = 'assignee_name = ?'; $params[] = $assignee; }
        if($group !== null && $group !== ''){ $upd_cols[] = 'group_name = ?'; $params[] = $group; }
        if($branch !== null && $branch !== ''){ $upd_cols[] = 'branch = ?'; $params[] = $branch; }
        if($employee_id !== null && $employee_id !== ''){ $upd_cols[] = 'employee_id = ?'; $params[] = $employee_id; }
        if(!empty($upd_cols)){
          $sql = 'UPDATE issued_records SET ' . implode(', ', $upd_cols) . ' WHERE id = ?';
          $u = $db->prepare($sql);
          if($u){
            $types = str_repeat('s', count($params)) . 'i';
            $bind = array_merge([$types], $params, [$resolved]);
            $refs = [];
            foreach($bind as $k => $v) $refs[$k] = & $bind[$k];
            call_user_func_array([$u,'bind_param'], $refs);
            $u->execute(); $affected_total += $u->affected_rows; $u->close();
          }
        }
      }
    }
  }

  // If single id and item fields provided, update items table as well
  if(count($arr) === 1){
    $single_id = $arr[0];
    // get item_id from issued_records; if absent (hardware-only rows), try hardware tables
    $r = $db->prepare("SELECT item_id FROM issued_records WHERE id = ? LIMIT 1");
    if($r){ $r->bind_param('i',$single_id); $r->execute(); $rr = $r->get_result(); if($rr && $row=$rr->fetch_assoc()){ $item_id = (int)$row['item_id']; } $r->close(); }
    if(empty($item_id)){
      // attempt to resolve item via hardware tables by serial_number -> items.id
      foreach(['hardware_onsite','hardware_borrowed','hardware_returned'] as $ht){
        $chk = $db->prepare("SELECT serial_number, item, `file` FROM `" . $db->real_escape_string($ht) . "` WHERE id = ? OR issued_record_id = ? LIMIT 1");
        if(!$chk) continue;
        $chk->bind_param('ii', $single_id, $single_id);
        $chk->execute(); $rchk = $chk->get_result();
        if($rchk && ($h = $rchk->fetch_assoc())){
          $serial_from_hw = $h['serial_number'] ?? '';
          $item_from_hw = $h['item'] ?? '';
          if(!empty($serial_from_hw)){
            $s2 = $db->prepare('SELECT id FROM items WHERE serial_number = ? LIMIT 1');
            if($s2){ $s2->bind_param('s', $serial_from_hw); $s2->execute(); $res2 = $s2->get_result(); if($res2 && ($ir = $res2->fetch_assoc())){ $item_id = (int)$ir['id']; } $s2->close(); }
          }
          // If no serial match, try matching by item_type text
          if(empty($item_id) && !empty($item_from_hw)){
            $s3 = $db->prepare('SELECT id FROM items WHERE item_type = ? LIMIT 1');
            if($s3){ $s3->bind_param('s', $item_from_hw); $s3->execute(); $res3 = $s3->get_result(); if($res3 && ($ir3 = $res3->fetch_assoc())){ $item_id = (int)$ir3['id']; } $s3->close(); }
          }
        }
        $chk->close();
        if(!empty($item_id)) break;
      }
    }
    if(!empty($item_id)){
      $item_type = isset($_POST['item_type']) ? trim($_POST['item_type']) : null;
      $serial = isset($_POST['serial_number']) ? trim($_POST['serial_number']) : null;
      // update description JSON if any item-related extras provided
      $host = isset($_POST['host_name']) ? trim($_POST['host_name']) : null;
      $model = isset($_POST['model_number']) ? trim($_POST['model_number']) : null;
      $brand = isset($_POST['brand']) ? trim($_POST['brand']) : null;
      $mouse = isset($_POST['mouse_sn']) ? trim($_POST['mouse_sn']) : null;
      $adapter = isset($_POST['adapter_sn']) ? trim($_POST['adapter_sn']) : null;
      $department = isset($_POST['department']) ? trim($_POST['department']) : null;
      $division = isset($_POST['division']) ? trim($_POST['division']) : null;
      $position = isset($_POST['position']) ? trim($_POST['position']) : null;
      // software-specific optional metadata
      $expiry_date = isset($_POST['expiry_date']) ? trim($_POST['expiry_date']) : null;
      $license_info = isset($_POST['license']) ? trim($_POST['license']) : null;
      $supplier = isset($_POST['supplier']) ? trim($_POST['supplier']) : null;
      $receiver = isset($_POST['receiver']) ? trim($_POST['receiver']) : null;
      // contract-specific optional metadata
      $project_name = isset($_POST['project_name']) ? trim($_POST['project_name']) : null;
      $contract_desc = isset($_POST['description']) ? trim($_POST['description']) : null;
      $vendor = isset($_POST['vendor']) ? trim($_POST['vendor']) : null;
      $contract_date = isset($_POST['contract_date']) && $_POST['contract_date'] !== '' ? $_POST['contract_date'] : null;
      $end_date = isset($_POST['end_date']) && $_POST['end_date'] !== '' ? $_POST['end_date'] : null;
      // fetch current description
      $s2 = $db->prepare("SELECT description FROM items WHERE id = ? LIMIT 1");
      if($s2){ $s2->bind_param('i',$item_id); $s2->execute(); $res2 = $s2->get_result(); $descArr = []; if($res2 && $r2=$res2->fetch_assoc()){ $descArr = @json_decode($r2['description'], true) ?? []; } $s2->close(); }
      if($host !== null) $descArr['host_name'] = $host;
      if($model !== null) $descArr['model'] = $model;
      if($brand !== null) $descArr['brand'] = $brand;
      if($mouse !== null) $descArr['mouse_sn'] = $mouse;
      if($adapter !== null) $descArr['adapter_sn'] = $adapter;
      if($department !== null) $descArr['department'] = $department;
      if($division !== null) $descArr['division'] = $division;
      if($position !== null) $descArr['position'] = $position;
      if($expiry_date !== null) $descArr['expiry_date'] = $expiry_date;
      if($license_info !== null) $descArr['license'] = $license_info;
      if($supplier !== null) $descArr['supplier'] = $supplier;
      if($receiver !== null) $descArr['receiver'] = $receiver;
      if($project_name !== null) $descArr['project_name'] = $project_name;
      if($contract_desc !== null) $descArr['project_description'] = $contract_desc;
      if($vendor !== null) $descArr['vendor'] = $vendor;
      if($contract_date !== null) $descArr['contract_date'] = $contract_date;
      if($end_date !== null) $descArr['end_date'] = $end_date;

      $descJson = json_encode($descArr);
      $s3 = $db->prepare("UPDATE items SET item_type = ?, serial_number = ?, description = ? WHERE id = ?");
      if($s3){ $s3->bind_param('sssi', $item_type, $serial, $descJson, $item_id); $s3->execute(); $affected_total += $s3->affected_rows; $s3->close(); }
    }
  }

  // Set flash message based on what was updated (helpful feedback)
  if($affected_total > 0){ set_flash('success', 'Updated ' . (int)$affected_total . ' record(s).'); }
  else { set_flash('error', 'No records were updated.'); }

  // If the caller explicitly provided a view (e.g. 'returned'), respect it first
  $viewParam = isset($_REQUEST['view']) ? trim((string)$_REQUEST['view']) : '';
  if($viewParam !== ''){
    $redir_cat = $cat;
    $redirect_view = $viewParam;
    write_admin_log(['edit_redirect_forced_by_request','requested_cat'=>$cat,'requested_view'=>$viewParam,'time'=>date('c')]);
    header('Location: dashboard.php?cat='.urlencode($redir_cat).'&view=' . $redirect_view);
    exit;
  }

  // Prefer redirecting to the view we actually updated during this request
  if(is_array($post_update_choice) && isset($post_update_choice['cat']) && isset($post_update_choice['view'])){
    $redir_cat = $post_update_choice['cat'];
    $redirect_view = $post_update_choice['view'];
    $det = ['from'=>'post_update_choice'];
  } else {
    // fallback to detection of where rows exist
    $det = detect_cat_view($db, $arr);
    if(is_array($det) && isset($det['cat']) && isset($det['view'])){
      $redir_cat = $det['cat'];
      $redirect_view = $det['view'];
    } else {
      // last-resort heuristics
      if($cat === 'software' || $cat === 'contracts'){
        $redirect_view = 'onsite';
        $redir_cat = $cat;
      } elseif($cat === 'hardware'){
        $s = strtoupper(trim((string)$status));
        if($s === 'ONSITE') $redirect_view = 'onsite';
        elseif($s === 'ISSUED') $redirect_view = 'issued';
        elseif($s === 'BORROWED') $redirect_view = 'borrowed';
        elseif($s === 'RETURNED') $redirect_view = 'returned';
        else $redirect_view = 'issued';
        $redir_cat = $cat;
      } else {
        $redirect_view = 'issued';
        $redir_cat = $cat;
      }
    }
  }

  write_admin_log(['edit_redirect','requested_cat'=>$cat,'detected'=>$det,'chosen_cat'=>$redir_cat,'chosen_view'=>$redirect_view,'affected'=>$affected_total,'time'=>date('c')]);

  header('Location: dashboard.php?cat='.urlencode($redir_cat).'&view=' . $redirect_view);
  exit;
}

if($action === 'delete' && $_SERVER['REQUEST_METHOD'] === 'POST'){
  $token = isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
  if(!verify_csrf($token)){ http_response_code(400); echo 'Invalid CSRF'; exit; }
  $ids = isset($_POST['ids']) ? trim($_POST['ids']) : '';
  if($ids === ''){ header('Location: dashboard.php?cat='.urlencode($cat).'&view=issued'); exit; }
  $arr = array_values(array_filter(array_map('intval', explode(',', $ids))));
  if(count($arr) === 0){ header('Location: dashboard.php?cat='.urlencode($cat).'&view=issued'); exit; }
  // If caller didn't provide a category, try to detect which table these ids belong to
  if(!isset($_REQUEST['cat']) || trim($_REQUEST['cat']) === ''){
    $tryId = (int)$arr[0];
    $s1 = $db->prepare("SELECT id FROM software_onsite WHERE id = ? LIMIT 1");
    if($s1){ $s1->bind_param('i', $tryId); $s1->execute(); $r1 = $s1->get_result(); if($r1 && $r1->fetch_assoc()){ $cat = 'software'; } $s1->close(); }
    if($cat !== 'software'){
      $s2 = $db->prepare("SELECT id FROM contracts_onsite WHERE id = ? LIMIT 1");
      if($s2){ $s2->bind_param('i', $tryId); $s2->execute(); $r2 = $s2->get_result(); if($r2 && $r2->fetch_assoc()){ $cat = 'contracts'; } $s2->close(); }
    }
  }

  $placeholders = implode(',', array_fill(0,count($arr),'?'));
  $types = str_repeat('i', count($arr));

  // Delete from the appropriate table depending on category
  if($cat === 'software'){
    $sql = "DELETE FROM software_onsite WHERE id IN ($placeholders)";
  } elseif($cat === 'contracts'){
    $sql = "DELETE FROM contracts_onsite WHERE id IN ($placeholders)";
  } elseif($cat === 'hardware'){
    // If the caller provided a view, prefer that table; otherwise detect which hardware table the id belongs to
    $target_table = null;
    $viewParam = isset($_REQUEST['view']) ? trim($_REQUEST['view']) : '';
    if(strtolower($viewParam) === 'borrowed') $target_table = 'hardware_borrowed';
    elseif(strtolower($viewParam) === 'onsite') $target_table = 'hardware_onsite';
    elseif(strtolower($viewParam) === 'returned') $target_table = 'hardware_returned';

    if(!$target_table){
      // try to detect by presence of id or issued_record_id in hardware tables
      $tryId = (int)$arr[0];
      foreach(['hardware_borrowed','hardware_onsite','hardware_returned'] as $t){
        $chk = $db->prepare("SELECT id FROM `" . $db->real_escape_string($t) . "` WHERE id = ? OR issued_record_id = ? LIMIT 1");
        if(!$chk) continue;
        $chk->bind_param('ii', $tryId, $tryId);
        $chk->execute();
        $rchk = $chk->get_result();
        if($rchk && $rchk->fetch_assoc()){
          $target_table = $t; $chk->close(); break;
        }
        $chk->close();
      }
    }

    $to_delete_issued = [];
    if($target_table){
      // If deleting from a hardware table, capture any linked issued_record_id values
      if(preg_match('/^hardware_/', $target_table) && !empty($arr)){
        $ph = implode(',', array_fill(0, count($arr), '?'));
        $sel_sql = "SELECT issued_record_id FROM `" . $db->real_escape_string($target_table) . "` WHERE id IN ($ph)";
        $sel_stmt = $db->prepare($sel_sql);
        if($sel_stmt){
          $types_sel = str_repeat('i', count($arr));
          $bind_sel = array_merge([$types_sel], $arr);
          $refSel = [];
          foreach($bind_sel as $k => $v) $refSel[$k] = &$bind_sel[$k];
          call_user_func_array(array($sel_stmt,'bind_param'), $refSel);
          $sel_stmt->execute(); $res_sel = $sel_stmt->get_result();
          if($res_sel){ while($r = $res_sel->fetch_assoc()){ if(!empty($r['issued_record_id'])) $to_delete_issued[] = (int)$r['issued_record_id']; } }
          $sel_stmt->close();
        }
      }
      $sql = "DELETE FROM `" . $db->real_escape_string($target_table) . "` WHERE id IN ($placeholders)";
    } else {
      // fallback to issued_records when hardware table cannot be determined
      $sql = "DELETE FROM issued_records WHERE id IN ($placeholders)";
      // Also ensure any hardware rows linked to these issued_records are removed
      // to prevent leaving orphaned hardware rows behind when user deletes from the issued view.
      $hw_ph = $placeholders;
      try{
        foreach(['hardware_returned','hardware_borrowed','hardware_onsite'] as $htt){
          $del_hw_sql = "DELETE FROM `" . $db->real_escape_string($htt) . "` WHERE issued_record_id IN ($hw_ph)";
          $del_hw_stmt = $db->prepare($del_hw_sql);
          if($del_hw_stmt){
            // bind same ids
            $types_hw = str_repeat('i', count($arr));
            $bind_hw = array_merge([$types_hw], $arr);
            $refs_hw = [];
            foreach($bind_hw as $k => $v) $refs_hw[$k] = & $bind_hw[$k];
            call_user_func_array(array($del_hw_stmt,'bind_param'), $refs_hw);
            $del_hw_stmt->execute();
            $del_hw_stmt->close();
          }
        }
      }catch(
        Throwable $ex
      ){
        // ignore hardware cleanup errors; primary delete will still proceed
      }
    }
  } else {
    // unknown category: attempt to detect hardware tables first, else delete from issued_records
    $tryId = (int)$arr[0];
    $found_table = null;
    foreach(['hardware_borrowed','hardware_onsite','hardware_returned'] as $t){
      $chk = $db->prepare("SELECT id FROM `" . $db->real_escape_string($t) . "` WHERE id = ? OR issued_record_id = ? LIMIT 1");
      if(!$chk) continue;
      $chk->bind_param('ii', $tryId, $tryId);
      $chk->execute();
      $rchk = $chk->get_result();
      if($rchk && $rchk->fetch_assoc()){ $found_table = $t; $chk->close(); break; }
      $chk->close();
    }
    if($found_table){
      $sql = "DELETE FROM `" . $db->real_escape_string($found_table) . "` WHERE id IN ($placeholders)";
    } else {
      $sql = "DELETE FROM issued_records WHERE id IN ($placeholders)";
    }
  }

  $stmt = $db->prepare($sql);
  if($stmt){
    $stmt->bind_param($types, ...$arr);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
  } else {
    $affected = 0;
  }

  // If we deleted from a hardware table and collected linked issued_record ids,
  // also remove those issued_records to keep the dataset consistent.
  if(!empty($to_delete_issued)){
    $ph2 = implode(',', array_fill(0, count($to_delete_issued), '?'));
    $types2 = str_repeat('i', count($to_delete_issued));
    $del_sql2 = "DELETE FROM issued_records WHERE id IN ($ph2)";
    $del2 = $db->prepare($del_sql2);
    if($del2){
      $bind = array_merge([$types2], $to_delete_issued);
      $refs = [];
      foreach($bind as $k => $v) $refs[$k] = &$bind[$k];
      call_user_func_array(array($del2,'bind_param'), $refs);
      $del2->execute();
      $del2->close();
    }
  }

  set_flash('success', 'Deleted ' . (int)$affected . ' record(s).');
  // preserve the caller's view when redirecting so counts reflect expected table
  $viewParam = isset($_REQUEST['view']) ? trim($_REQUEST['view']) : '';
  // Prefer explicit request `view` first (user expectation when deleting from a specific tab)
  if($viewParam !== ''){
    $redir_cat = $cat;
    $redirect_view = $viewParam;
  } else {
    // If the original request category was software/contracts prefer staying on their onsite view
    if($cat === 'software' || $cat === 'contracts'){
      $redir_cat = $cat;
      $redirect_view = 'onsite';
    } elseif(isset($target_table) && preg_match('/^hardware_/', $target_table)){
      // If we deleted from a known hardware table, derive the view from that table name
      $map_rev = ['hardware_onsite'=>'onsite','hardware_borrowed'=>'borrowed','hardware_returned'=>'returned'];
      $redir_cat = 'hardware';
      $redirect_view = isset($map_rev[$target_table]) ? $map_rev[$target_table] : 'issued';
    } else {
      // prefer detection of actual rows so deletion redirects to the table the rows belonged to
      $det = detect_cat_view($db, $arr);
      if(is_array($det) && isset($det['cat']) && isset($det['view'])){
        $redir_cat = $det['cat'];
        $redirect_view = $det['view'];
      } else {
        $redirect_view = 'issued';
        $redir_cat = $cat;
      }
    }
  }
  // NOTE: `$det` may be undefined on some code paths by design.
  // It is produced only when `detect_cat_view()` runs above; other branches don't set it.
  // Do NOT change/remove `$det` here — the logging and redirect structure depend on its presence.
  write_admin_log(['delete_redirect','requested_cat'=>$cat,'detected'=>$det,'chosen_cat'=>$redir_cat,'chosen_view'=>$redirect_view,'time'=>date('c')]);
  header('Location: dashboard.php?cat='.urlencode($redir_cat).'&view=' . $redirect_view); exit;
}

if($action === 'view'){
  // return JSON details for a single issued record id (GET)
  $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
  if($id <= 0){ http_response_code(400); echo json_encode(['error'=>'Invalid id']); exit; }
  $stmt = $db->prepare("SELECT r.id AS rid, r.item_id, i.item_type, i.serial_number, r.status, r.assignee_name, r.group_name, r.date_issued, r.date_borrowed, r.due_date, r.employee_id, r.branch, r.condition_note, r.file_path, i.description FROM issued_records r JOIN items i ON r.item_id=i.id WHERE r.id = ? LIMIT 1");
  if(!$stmt){ http_response_code(500); echo json_encode(['error'=>'DB prepare failed']); exit; }
  $stmt->bind_param('i', $id);
  $stmt->execute();
  $res = $stmt->get_result();
  $out = ['error'=>'Not found'];
  if($res && $row = $res->fetch_assoc()){
    $desc = json_decode($row['description'], true) ?: [];
    // merge description fields into top-level for convenience
    $out = [
      'id' => (int)$row['rid'],
      'item_id' => (int)$row['item_id'],
      'item_type' => $row['item_type'],
      'serial_number' => $row['serial_number'],
      'status' => $row['status'],
      'assignee_name' => $row['assignee_name'],
      'group_name' => $row['group_name'],
      'date_issued' => $row['date_issued'],
      'date_borrowed' => $row['date_borrowed'],
      'due_date' => $row['due_date'],
      'employee_id' => $row['employee_id'],
      'branch' => $row['branch'],
      'condition_note' => $row['condition_note'],
      'file_path' => $row['file_path'],
      'description' => $desc
    ];
  }
  $stmt->close();
  // If no issued_records row found, attempt to find a matching hardware row and normalize it for the view
  // Debug: log that the initial issued_records lookup returned nothing (will log final $out later)
  write_admin_log(['view_initial_lookup_failed','id'=>$id,'time'=>date('c')]);
  if(isset($out['error'])){
    // Try software_onsite first (allows dashboard software view rows to show correct details)
    $chk_sw = $db->prepare("SELECT * FROM software_onsite WHERE id = ? LIMIT 1");
    if($chk_sw){
      $chk_sw->bind_param('i', $id);
      $chk_sw->execute();
      $r_sw = $chk_sw->get_result();
      if($r_sw && ($sw = $r_sw->fetch_assoc())){
        $out = [
          'id' => (int)$sw['id'],
          'item_id' => 0,
          'item_type' => $sw['software'] ?? '',
          'serial_number' => $sw['serial_number'] ?? '',
          'status' => $sw['status'] ?? '',
          'assignee_name' => $sw['assignee_name'] ?? '',
          'group_name' => $sw['group'] ?? ($sw['group_name'] ?? ''),
          'date_issued' => $sw['date_issued'] ?? null,
          'date_borrowed' => $sw['date_borrowed'] ?? null,
          'due_date' => $sw['due_date'] ?? null,
          'employee_id' => $sw['employee_id'] ?? null,
          'branch' => $sw['branch'] ?? null,
          'condition_note' => null,
          'file_path' => $sw['file'] ?? ($sw['file_path'] ?? null),
          'description' => [],
          'software' => $sw['software'] ?? '',
          'expiry' => $sw['expiry'] ?? '',
          'license' => $sw['license'] ?? '',
          'department' => $sw['department'] ?? null,
          'division' => $sw['division'] ?? null
        ];
        $chk_sw->close();
      } else {
        $chk_sw->close();
        // Try contracts_onsite next
        $chk_ct = $db->prepare("SELECT * FROM contracts_onsite WHERE id = ? LIMIT 1");
        if($chk_ct){
          $chk_ct->bind_param('i', $id);
          $chk_ct->execute();
          $r_ct = $chk_ct->get_result();
          if($r_ct && ($ct = $r_ct->fetch_assoc())){
            $out = [
              'id' => (int)$ct['id'],
              'item_id' => 0,
              'project_name' => $ct['project_name'] ?? '',
              'description' => $ct['description'] ?? '',
              'vendor' => $ct['vendor'] ?? '',
              'group_name' => $ct['group'] ?? ($ct['group_name'] ?? ''),
              'department' => $ct['department'] ?? null,
              'division' => $ct['division'] ?? null,
              'contract_date' => $ct['contract_date'] ?? null,
              'end_date' => $ct['end_date'] ?? null,
              'file_path' => $ct['file'] ?? ($ct['file_path'] ?? null)
            ];
          }
          $chk_ct->close();
        }
      }
    }
    foreach(['hardware_borrowed','hardware_onsite','hardware_returned'] as $ht){
      $chk = $db->prepare("SELECT * FROM `" . $db->real_escape_string($ht) . "` WHERE id = ? OR issued_record_id = ? LIMIT 1");
      if(!$chk) continue;
      $chk->bind_param('ii', $id, $id);
      $chk->execute();
      $r = $chk->get_result();
      if($r && ($h = $r->fetch_assoc())){
        // try to enrich from items by serial_number
        $item_info = null;
        if(!empty($h['serial_number'])){
          $s = $db->prepare('SELECT id, item_type, description FROM items WHERE serial_number = ? LIMIT 1');
          if($s){ $s->bind_param('s', $h['serial_number']); $s->execute(); $sr = $s->get_result(); if($sr) $item_info = $sr->fetch_assoc(); $s->close(); }
        }
        $desc = [];
        if(!empty($item_info['description'])){ $tmp = @json_decode($item_info['description'], true); if(is_array($tmp)) $desc = $tmp; }
        $out = [
          'id' => $id,
          'item_id' => isset($item_info['id']) ? (int)$item_info['id'] : 0,
          'item_type' => $item_info['item_type'] ?? ($h['item'] ?? ''),
          'serial_number' => $h['serial_number'] ?? '',
          'status' => $h['status'] ?? '',
          'assignee_name' => $h['assignee'] ?? '',
          'group_name' => $h['group'] ?? '',
          'date_issued' => isset($h['date_issued']) ? $h['date_issued'] : null,
          'date_borrowed' => $h['date_borrowed'] ?? null,
          'due_date' => $h['due_date'] ?? null,
          'employee_id' => $h['employee_id'] ?? null,
          'branch' => $h['branch'] ?? null,
          'condition_note' => $h['condition'] ?? $h['condition_note'] ?? null,
          'file_path' => $h['file'] ?? $h['file_path'] ?? null,
          'description' => $desc
        ];
        $chk->close();
        break;
      }
      $chk->close();
    }
  }

  // Log the resolved output for debugging (helps trace mismatches between table row and modal)
  try{ write_admin_log(['view_called','id'=>$id,'resolved_out'=>isset($out)?$out:null,'time'=>date('c')]); }catch(Exception $e){}
  header('Content-Type: application/json'); echo json_encode($out); exit;
}

if($action === 'export'){
  // allow export via GET; basic protections
  $cat = isset($_GET['cat']) ? $_GET['cat'] : 'hardware';
  $view = isset($_GET['view']) ? $_GET['view'] : 'issued';
  $search = isset($_GET['q']) ? trim($_GET['q']) : '';
  // map view to status
  $map = ['issued'=>'ISSUED','returned'=>'RETURNED','borrowed'=>'BORROWED','onsite'=>'ONSITE'];
  $status = isset($map[$view]) ? $map[$view] : 'ISSUED';
  // find category id
  $cat_id = 0; $r = $db->query("SELECT id FROM categories WHERE slug='".$db->real_escape_string($cat)."' LIMIT 1"); if($r && $rr=$r->fetch_assoc()) $cat_id=(int)$rr['id'];

  header('Content-Type: text/csv');
  header('Content-Disposition: attachment; filename="export_'.$cat.'_'.$view.'.csv"');
  $out = fopen('php://output','w');
  // base columns
  $cols = ['id','item_type','serial_number','status','assignee_name','group_name','date_issued','date_borrowed','due_date','employee_id','branch','condition_note','file_path'];
  // add category-specific columns
  if($cat === 'software'){
    $cols = array_merge($cols, ['expiry_date','license','supplier','receiver']);
  } elseif($cat === 'contracts'){
    $cols = array_merge($cols, ['project_name','project_description','vendor','contract_date','end_date']);
  }
  fputcsv($out, $cols);
  $sql = "SELECT r.id AS rid, i.item_type, i.serial_number, r.status, r.assignee_name, r.group_name, r.date_issued, r.date_borrowed, r.due_date, r.employee_id, r.branch, r.condition_note, r.file_path, i.description FROM issued_records r JOIN items i ON r.item_id=i.id WHERE i.category_id = ? AND r.status = ?";
  $params = [$cat_id, $status];
  if($search !== ''){
    $sql .= " AND (i.serial_number LIKE ? OR i.item_type LIKE ? OR r.assignee_name LIKE ? OR r.group_name LIKE ? OR r.employee_id LIKE ? )";
    $s = '%' . $search . '%'; $params[] = $s; $params[] = $s; $params[] = $s; $params[] = $s; $params[] = $s;
  }
  $sql .= " ORDER BY r.date_issued DESC";
  $stmt = $db->prepare($sql);
  if($stmt){
    // build types string
    $types = '';
    foreach($params as $p) $types .= is_int($p)?'i':'s';
    // bind dynamically
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $res = $stmt->get_result();
    while($row = $res->fetch_assoc()){
      $desc = [];
      if(!empty($row['description'])){ $desc = json_decode($row['description'], true) ?: []; }
      $line = [$row['rid'],$row['item_type'],$row['serial_number'],$row['status'],$row['assignee_name'],$row['group_name'],$row['date_issued'],$row['date_borrowed'],$row['due_date'],$row['employee_id'],$row['branch'],$row['condition_note'],$row['file_path']];
      if($cat === 'software'){
        $line[] = isset($desc['expiry_date']) ? $desc['expiry_date'] : '';
        $line[] = isset($desc['license']) ? $desc['license'] : '';
        $line[] = isset($desc['supplier']) ? $desc['supplier'] : '';
        $line[] = isset($desc['receiver']) ? $desc['receiver'] : '';
      } elseif($cat === 'contracts'){
        $line[] = isset($desc['project_name']) ? $desc['project_name'] : '';
        $line[] = isset($desc['project_description']) ? $desc['project_description'] : '';
        $line[] = isset($desc['vendor']) ? $desc['vendor'] : '';
        $line[] = isset($desc['contract_date']) ? $desc['contract_date'] : '';
        $line[] = isset($desc['end_date']) ? $desc['end_date'] : '';
      }
      fputcsv($out, $line);
    }
    $stmt->close();
  }
  fclose($out); exit;
}

// unknown action
header('Location: dashboard.php?cat=' . urlencode($cat) . '&view=issued'); exit;
