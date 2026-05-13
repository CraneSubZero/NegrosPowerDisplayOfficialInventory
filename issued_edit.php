<?php
require_once __DIR__ . '/inc/session.php';
start_secure_session();
if(!isset($_SESSION['admin'])){ header('Location: index.php'); exit; }
require_once __DIR__ . '/inc/error_logger.php';
init_admin_error_handler();
$cfg = require __DIR__ . '/config.php';
$db = new mysqli($cfg['db_host'], $cfg['db_user'], $cfg['db_pass'], $cfg['db_name']);
$groups = [];
$departments = [];
$divisions = [];
$positions = [];
$branches = [];
$item_types = [];
if($db && !$db->connect_error){
  // helper to safely run queries that might reference missing columns/tables
  $safe_query = function($sql) use ($db){
    try{
      return $db->query($sql);
    }catch(\Throwable $e){
      return false;
    }
  };

  $q = $safe_query("SELECT DISTINCT IFNULL(group_name,'') AS g FROM issued_records WHERE group_name<>'' ORDER BY g"); if($q){ while($r=$q->fetch_assoc()) $groups[]=$r['g']; $q->free(); }
  $q = $safe_query("SELECT DISTINCT IFNULL(department,'') AS d FROM issued_records WHERE department<>'' ORDER BY d"); if($q){ while($r=$q->fetch_assoc()) $departments[]=$r['d']; $q->free(); }
  $q = $safe_query("SELECT DISTINCT IFNULL(division,'') AS v FROM issued_records WHERE division<>'' ORDER BY v"); if($q){ while($r=$q->fetch_assoc()) $divisions[]=$r['v']; $q->free(); }
  $q = $safe_query("SELECT DISTINCT IFNULL(position,'') AS p FROM issued_records WHERE position<>'' ORDER BY p"); if($q){ while($r=$q->fetch_assoc()) $positions[]=$r['p']; $q->free(); }
  $q = $safe_query("SELECT DISTINCT IFNULL(branch,'') AS b FROM issued_records WHERE branch<>'' ORDER BY b"); if($q){ while($r=$q->fetch_assoc()) $branches[]=$r['b']; $q->free(); }
  $q = $safe_query("SELECT DISTINCT IFNULL(item_type,'') AS t FROM items WHERE item_type<>'' ORDER BY t"); if($q){ while($r=$q->fetch_assoc()) $item_types[]=$r['t']; $q->free(); }
  $q = $safe_query("SELECT DISTINCT IFNULL(serial_number,'') AS s FROM items WHERE serial_number<>'' ORDER BY s"); if($q){ while($r=$q->fetch_assoc()) $serials[]=$r['s']; $q->free(); }
}

// ensure branch select includes known branches
$defaultBranches = ['BACOLOD','MURCIA','SILAY','TALISAY','BAGO'];
foreach($defaultBranches as $dbn){ if(!in_array($dbn, $branches)) $branches[] = $dbn; }

// ensure known groups are present so the select always shows expected options
$defaultGroups = ['CESRA','NDOG','CUSTOMER CARE','FINANCE','OFFICE OF THE PRESIDENT'];
foreach($defaultGroups as $dg){ if(!in_array($dg,$groups)) $groups[] = $dg; }

// Remove erroneous/truncated values from lists (e.g. 'CUSTO', 'FINANC')
$bad = ['CUSTO','FINANC'];
$cleanFilter = function($v) use ($bad){ return !in_array(strtoupper(trim($v)), $bad); };
$groups = array_values(array_filter($groups, $cleanFilter));
$departments = array_values(array_filter($departments, $cleanFilter));
$divisions = array_values(array_filter($divisions, $cleanFilter));

// accept either id=123 or ids=1,2,3
$cat = isset($_GET['cat']) ? trim($_GET['cat']) : (isset($_POST['cat']) ? trim($_POST['cat']) : 'hardware');

// If the user opened the edit page without a `cat` parameter, attempt to detect
// the correct category for a single id so the form shows the right fields.
$provided_cat = isset($_GET['cat']) || isset($_POST['cat']);

$ids_param = isset($_GET['id']) ? trim($_GET['id']) : (isset($_GET['ids']) ? trim($_GET['ids']) : '');
if($ids_param === ''){ header('Location: dashboard.php?cat=' . urlencode($cat) . '&view=issued'); exit; }
$ids_arr = array_values(array_filter(array_map('intval', explode(',', $ids_param))));
if(count($ids_arr) === 0){ header('Location: dashboard.php?cat=' . urlencode($cat) . '&view=issued'); exit; }

$single = (count($ids_arr) === 1);
$record = null; $item = null;
// If no explicit category was provided and we have a single id, try to detect
// whether the record belongs to software_onsite or contracts_onsite so the
// edit form can show/hide the appropriate fields even when `cat` wasn't in
// the URL (users sometimes open issued_edit.php?id=123 directly).
if($single && !$provided_cat && $db && !$db->connect_error){
  $tryId = (int)$ids_arr[0];
  $stmt = $db->prepare("SELECT id FROM software_onsite WHERE id = ? LIMIT 1");
  if($stmt){ $stmt->bind_param('i',$tryId); $stmt->execute(); $res = $stmt->get_result(); if($res && $res->fetch_assoc()){ $cat = 'software'; } $stmt->close(); }
  if($cat !== 'software'){
    $stmt2 = $db->prepare("SELECT id FROM contracts_onsite WHERE id = ? LIMIT 1");
    if($stmt2){ $stmt2->bind_param('i',$tryId); $stmt2->execute(); $res2 = $stmt2->get_result(); if($res2 && $res2->fetch_assoc()){ $cat = 'contracts'; } $stmt2->close(); }
  }
}
if($single && $db && !$db->connect_error){
  // support editing records stored in different tables depending on category
  if($cat === 'software'){
    $stmt = $db->prepare("SELECT * FROM software_onsite WHERE id = ? LIMIT 1");
    if($stmt){ $stmt->bind_param('i',$ids_arr[0]); $stmt->execute(); $res = $stmt->get_result(); if($res) $row = $res->fetch_assoc(); $stmt->close(); }
    if(!empty($row)){
      $record = $row;
      	  // set item and try to enrich from master items table by serial_number
      	  $item = ['id'=>$row['id'],'item_type'=>$row['software'] ?? ($row['item_type'] ?? ''),'serial_number'=>$row['serial_number'] ?? ''];
      	  if(!empty($item['serial_number'])){
      	    $sstmt = $db->prepare("SELECT id, item_type, description FROM items WHERE serial_number = ? LIMIT 1");
      	    if($sstmt){
      	      $sstmt->bind_param('s', $item['serial_number']);
      	      $sstmt->execute(); $sr = $sstmt->get_result();
      	      if($sr && ($ir = $sr->fetch_assoc())){
      	        if(!empty($ir['item_type'])) $item['item_type'] = $ir['item_type'];
      	        $item['id'] = $ir['id'];
      	        if(!empty($ir['description']) && is_string($ir['description'])){
      	          $dec = json_decode($ir['description'], true);
      	          if(is_array($dec)){
      	            // merge decoded description into record for prefill
      	            foreach($dec as $dk => $dv){ if($dv !== null && ($record[$dk] ?? '') === '') $record[$dk] = $dv; }
      	          }
      	        }
      	      }
      	      $sstmt->close();
      	    }
      	  }
    }
  } elseif($cat === 'contracts'){
    $stmt = $db->prepare("SELECT * FROM contracts_onsite WHERE id = ? LIMIT 1");
    if($stmt){ $stmt->bind_param('i',$ids_arr[0]); $stmt->execute(); $res = $stmt->get_result(); if($res) $row = $res->fetch_assoc(); $stmt->close(); }
    if(!empty($row)){
      $record = $row;
      	  $item = ['id'=>$row['id'],'item_type'=>$row['project_name'] ?? ($row['item_type'] ?? ''),'serial_number'=>''];
      	  // Try to find a matching items row storing contract metadata in description JSON
      	  if(!empty($row['project_name'])){
      	    $like = '%"project_name":"' . $db->real_escape_string($row['project_name']) . '%';
      	    $sstmt = $db->prepare("SELECT id, item_type, description FROM items WHERE description LIKE ? LIMIT 1");
      	    if($sstmt){
      	      $sstmt->bind_param('s', $like);
      	      $sstmt->execute(); $sr = $sstmt->get_result();
      	      if($sr && ($ir = $sr->fetch_assoc())){
      	        if(!empty($ir['item_type'])) $item['item_type'] = $ir['item_type'];
      	        $item['id'] = $ir['id'];
      	        if(!empty($ir['description']) && is_string($ir['description'])){
      	          $dec = json_decode($ir['description'], true);
      	          if(is_array($dec)){
      	            foreach($dec as $dk => $dv){ if($dv !== null && ($record[$dk] ?? '') === '') $record[$dk] = $dv; }
      	          }
      	        }
      	      }
      	      $sstmt->close();
      	    }
      	  }
    }
  } elseif($cat === 'hardware'){
      // try dedicated hardware tables (onsite, borrowed, returned)
      // Prefer to honor the caller's `view` when available so editing from
      // the Returned/Borrowed lists opens the correct record type instead
      // of falling back to hardware_onsite first.
      $map = ['onsite'=>'hardware_onsite','borrowed'=>'hardware_borrowed','returned'=>'hardware_returned'];
      $preferred = '';
      if(isset($_GET['view']) && isset($map[$_GET['view']])) $preferred = $map[$_GET['view']];
      if(isset($_POST['view']) && !$preferred && isset($map[$_POST['view']])) $preferred = $map[$_POST['view']];
      $tables = [];
      if($preferred) $tables[] = $preferred;
      foreach(['hardware_onsite','hardware_borrowed','hardware_returned'] as $t){ if($t !== $preferred) $tables[] = $t; }

      $found = false;
      foreach($tables as $tbl){
        $stmt = $db->prepare("SELECT * FROM `" . $db->real_escape_string($tbl) . "` WHERE id = ? LIMIT 1");
        if(!$stmt) continue;
        $stmt->bind_param('i', $ids_arr[0]);
        $stmt->execute();
        $res = $stmt->get_result();
        if($res && $row = $res->fetch_assoc()){
          $found = true;
          // Normalize columns from dedicated hardware tables so the edit form
          // can use the same keys as issued_records-based rows.
          $norm = [];
          // assignee / group
          $norm['assignee_name'] = $row['assignee'] ?? $row['assignee_name'] ?? '';
          $norm['group_name'] = $row['group'] ?? $row['group_name'] ?? '';
          // department / division / position
          $norm['department'] = $row['department'] ?? $row['dept'] ?? '';
          $norm['division'] = $row['division'] ?? '';
          $norm['position'] = $row['position'] ?? '';
          // item and serial
          $norm['item'] = $row['item'] ?? $row['item_type'] ?? '';
          $norm['serial_number'] = $row['serial_number'] ?? '';
          // branch, employee id, adapter/mouse SN
          $norm['branch'] = $row['branch'] ?? '';
          $norm['employee_id'] = $row['employee_id'] ?? '';
          $norm['adapter_sn'] = $row['adapter_sn'] ?? '';
          $norm['mouse_sn'] = $row['mouse_sn'] ?? '';
          // condition / file
          $norm['condition_note'] = $row['condition'] ?? $row['condition_note'] ?? '';
          $norm['file_path'] = $row['file'] ?? $row['file_path'] ?? '';
          // Map dates consistently for the form
          if($tbl === 'hardware_onsite'){
            $norm['status'] = $row['status'] ?? 'ONSITE';
            $norm['date_issued'] = $row['last_seen'] ?? ($row['date_issued'] ?? '');
            $norm['date_borrowed'] = $row['date_borrowed'] ?? '';
            $norm['due_date'] = $row['due_date'] ?? '';
          } elseif($tbl === 'hardware_borrowed'){
            $norm['status'] = $row['status'] ?? 'BORROWED';
            // Do not auto-fill date_issued for borrowed rows; leave empty so the user sets it explicitly
            $norm['date_issued'] = $row['date_issued'] ?? '';
            $norm['date_borrowed'] = $row['date_borrowed'] ?? '';
            $norm['due_date'] = $row['due_date'] ?? '';
          } else {
            $norm['status'] = $row['status'] ?? 'RETURNED';
            // returned table often stores date_returned; expose as date_issued for compatibility
            $norm['date_issued'] = $row['date_returned'] ?? ''; 
            $norm['date_borrowed'] = $row['date_borrowed'] ?? '';
            $norm['due_date'] = $row['due_date'] ?? '';
          }

          // Preserve any raw description fields already present
          $norm['description'] = $row['description'] ?? '';

          // Assign normalized record and item info
          // If the dedicated hardware row lacks descriptive metadata, try to pull
          // JSON description from the master `items` table using serial_number
          if(!empty($norm['serial_number'])){
            $sstmt = $db->prepare("SELECT id, description, item_type FROM items WHERE serial_number = ? LIMIT 1");
            if($sstmt){
              $sstmt->bind_param('s', $norm['serial_number']);
              $sstmt->execute(); $sr = $sstmt->get_result();
              if($sr && ($ir = $sr->fetch_assoc())){
                // prefer item_type from items table if available
                if(!empty($ir['item_type']) && empty($norm['item'])) $norm['item'] = $ir['item_type'];
                // decode description JSON and merge missing keys
                if(!empty($ir['description']) && is_string($ir['description'])){
                  $dec = json_decode($ir['description'], true);
                  if(is_array($dec)){
                    foreach($dec as $dk => $dv){ if($dv !== null && ($norm[$dk] ?? '') === '') $norm[$dk] = $dv; }
                  }
                }
                // set $item to point to the actual items.id when available
                $item = ['id'=>$ir['id'],'item_type'=>$norm['item'] ?? '','serial_number'=>$norm['serial_number'] ?? ''];
              }
              $sstmt->close();
            }
          }

          $record = $norm;
          if(empty($item)) $item = ['id'=>$row['id'],'item_type'=>$norm['item'] ?? '','serial_number'=>$norm['serial_number'] ?? ''];
          $stmt->close();
          break;
        }
        $stmt->close();
      }
  } else {
    $stmt = $db->prepare("SELECT r.*, i.id AS item_id, i.item_type, i.serial_number, i.description FROM issued_records r JOIN items i ON r.item_id=i.id WHERE r.id = ? LIMIT 1");
    if($stmt){ $stmt->bind_param('i',$ids_arr[0]); $stmt->execute(); $res = $stmt->get_result(); if($res) $record = $res->fetch_assoc(); $stmt->close(); }
    if($record && !empty($record['item_id'])){
      $item = ['id'=>$record['item_id'],'item_type'=>$record['item_type'],'serial_number'=>$record['serial_number']];
      $desc = @json_decode($record['description'], true);
      if(is_array($desc)) $item = array_merge($item, $desc);
    }
  }
}

// Fallback: if we have a single id but couldn't locate a record in the
// category-specific tables above, try a tolerant lookup that treats the
// supplied id as either an issued_records.id OR an items.id so the edit
// form still loads when the dashboard row value contains an item id.
if($single && $db && !$db->connect_error && empty($record)){
  $tryId = (int)$ids_arr[0];
  $stmt = $db->prepare("SELECT r.*, i.id AS item_id, i.item_type, i.serial_number, i.description FROM issued_records r JOIN items i ON r.item_id=i.id WHERE r.id = ? OR i.id = ? LIMIT 1");
  if($stmt){
    $stmt->bind_param('ii', $tryId, $tryId);
    $stmt->execute();
    $res = $stmt->get_result();
    if($res && $row = $res->fetch_assoc()){
      $record = $row;
      $item = ['id'=>$row['item_id'],'item_type'=>$row['item_type'] ?? '','serial_number'=>$row['serial_number'] ?? ''];
      $desc = @json_decode($row['description'], true);
      if(is_array($desc)) $item = array_merge($item, $desc);
    }
    $stmt->close();
  }
}

// decode JSON description (if present) to expose any extra keys like mouse_sn
$desc = [];
if(!empty($record['description'])){
  $tmp = @json_decode($record['description'], true);
  if(is_array($tmp)) $desc = $tmp;
}
// If certain metadata (department/division/position) was stored inside the
// item's description or merged into $item earlier, prefer those values when
// the normalized $record lacks them so the edit form shows the actual values
// seen in the view modal.
if(!empty($item) && is_array($item)){
  if(empty($record['department']) && !empty($item['department'])) $record['department'] = $item['department'];
  if(empty($record['division']) && !empty($item['division'])) $record['division'] = $item['division'];
  if(empty($record['position']) && !empty($item['position'])) $record['position'] = $item['position'];
  // also prefer values present in the description JSON
  if(empty($record['department']) && !empty($desc['department'])) $record['department'] = $desc['department'];
  if(empty($record['division']) && !empty($desc['division'])) $record['division'] = $desc['division'];
  if(empty($record['position']) && !empty($desc['position'])) $record['position'] = $desc['position'];
}

// Ensure current record values are present in option lists so they appear selected
if(!empty($record)){
  // group can be stored as group_name or group
  $curGroup = $record['group_name'] ?? ($record['group'] ?? '');
  $curDept = $record['department'] ?? '';
  $curDiv = $record['division'] ?? '';
  if($curGroup !== '' && !in_array($curGroup, $groups, true)){
    array_unshift($groups, $curGroup);
  }
  if($curDept !== '' && !in_array($curDept, $departments, true)){
    array_unshift($departments, $curDept);
  }
  if($curDiv !== '' && !in_array($curDiv, $divisions, true)){
    array_unshift($divisions, $curDiv);
  }
}
// determine back/return view (preserve caller's view like returned/borrowed/onsite)
$back_view = isset($_GET['view']) ? trim($_GET['view']) : (isset($_POST['view']) ? trim($_POST['view']) : 'issued');

// Normalize stored dates for HTML date inputs (expects YYYY-MM-DD).
function date_for_input($d){
  if(empty($d)) return '';
  // already ISO
  if(preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return $d;
  // convert DD/MM/YYYY or D/M/YYYY
  if(preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $d, $m)){
    $dd = str_pad($m[1],2,'0',STR_PAD_LEFT);
    $mm = str_pad($m[2],2,'0',STR_PAD_LEFT);
    return $m[3] . '-' . $mm . '-' . $dd;
  }
  // try strtotime fallback
  $ts = strtotime($d);
  if($ts !== false) return date('Y-m-d', $ts);
  return '';
}
// Debug: record snapshot when rendering the edit form to assist troubleshooting
try{
  if(!is_dir(__DIR__ . '/logs')) @mkdir(__DIR__ . '/logs', 0755, true);
  @file_put_contents(__DIR__ . '/logs/debug_entry.txt', json_encode(['type'=>'issued_edit_render','ids'=> (isset($ids_arr)?$ids_arr:null),'cat'=>$cat,'record'=> (isset($record)?$record:null),'item'=> (isset($item)?$item:null),'time'=>date('c')]) . PHP_EOL, FILE_APPEND | LOCK_EX);
}catch(Exception $ex){}

// Build preferred prefill values: prefer explicit record values, then item row, then decoded description
$pref_item_type = $record['item_type'] ?? ($record['item'] ?? ($item['item_type'] ?? ($item['item'] ?? '')));
$pref_serial_number = $record['serial_number'] ?? ($item['serial_number'] ?? '');
$pref_host_name = $record['host_name'] ?? ($item['host_name'] ?? ($desc['host_name'] ?? ''));
$pref_model_number = $record['model'] ?? ($record['model_number'] ?? ($item['model'] ?? ($desc['model'] ?? '')));
$pref_brand = $record['brand'] ?? ($item['brand'] ?? ($desc['brand'] ?? ''));
$pref_mouse_sn = $record['mouse_sn'] ?? ($item['mouse_sn'] ?? ($desc['mouse_sn'] ?? ''));
$pref_adapter_sn = $record['adapter_sn'] ?? ($item['adapter_sn'] ?? ($desc['adapter_sn'] ?? ''));
$pref_position = $record['position'] ?? ($item['position'] ?? ($desc['position'] ?? ''));
$pref_date_issued = date_for_input($record['date_issued'] ?? ($item['date_issued'] ?? ($desc['date_issued'] ?? ($record['date_returned'] ?? ''))));
$pref_employee_id = $record['employee_id'] ?? ($item['employee_id'] ?? ($desc['employee_id'] ?? ''));
$pref_branch = $record['branch'] ?? ($item['branch'] ?? ($desc['branch'] ?? ''));

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Edit Issued</title>
  <link rel="stylesheet" href="assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/assets/css/style.css'); ?>">
  <link rel="stylesheet" href="assets/css/theme-futuristic.css?v=<?php echo filemtime(__DIR__ . '/assets/css/theme-futuristic.css'); ?>">
  <link rel="icon" type="image/png" href="assets/images/NegrosPowerimglogo.png">
  <link rel="shortcut icon" href="assets/images/NegrosPowerimglogo.png">
  <style>
    .form-row{display:flex;align-items:center;gap:18px;margin:12px 0}
    .form-row label{width:160px}
    .form-row .input{flex:1}
    .modal-body{max-width:820px;margin:18px auto;padding:18px;background:#fff;border-radius:6px}
    body.dark-mode.futuristic .modal-body{ background: linear-gradient(180deg, rgba(6,30,22,0.96), rgba(4,18,12,0.9)); color: #e9ffec; border:1px solid rgba(30,120,70,0.08) }
    /* Use global .btn / .btn.light classes for buttons */
  </style>
  </head>
  <body class="dashboard-body futuristic">
    <?php include __DIR__ . '/inc/sidebar.php'; ?>

    <header class="dash-topbar">
      <div style="display:flex;align-items:center;gap:12px;width:100%;max-width:1000px;">
        <div class="brand-center" style="flex:1">
          <img src="assets/images/NegrosPowerimglong.png" alt="Negros Power" class="brand-logo">
        </div>
      </div>
    </header>

    <main class="dash-main">
      <h2 style="background:#0b6b2a;color:#062814;padding:14px 18px;margin:0">Edit Issued Record<?php echo $single ? '' : 's'; ?></h2>
    <div class="modal-body">
      <form id="issued-edit-form" method="post" action="issued_actions.php?action=edit" enctype="multipart/form-data">
        <?php echo csrf_input(); ?>
        <input type="hidden" name="cat" value="<?php echo h($cat); ?>">
        <input type="hidden" name="view" value="<?php echo h($back_view); ?>">
        <input type="hidden" name="ids" value="<?php echo h(implode(',', $ids_arr)); ?>">
        <?php $flash = get_flash(); if($flash): ?>
          <div style="margin-bottom:10px;">
            <?php if($flash['type']==='success'): ?><div style="background:#e6f7ea;border:1px solid #b7e0bf;color:#0a662a;padding:8px;border-radius:6px"><?php echo htmlspecialchars($flash['message']); ?></div>
            <?php else: ?><div style="background:#fff4f4;border:1px solid #f1c2c2;color:#8a1f1f;padding:8px;border-radius:6px"><?php echo htmlspecialchars($flash['message']); ?></div><?php endif; ?>
          </div>
        <?php endif; ?>

        <?php if($single && $item): ?>
        <div class="form-row"><label>Item:</label><div class="input">
          <?php if($cat === 'software'): ?>
            <input name="item_type" type="text" value="<?php echo h($pref_item_type); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0">
          <?php else: ?>
            <input name="item_type" list="item-list" value="<?php echo h($pref_item_type); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0">
            <?php include __DIR__ . '/inc/item_datalists.php'; ?>
          <?php endif; ?>
        </div></div>
        <?php if($cat !== 'contracts'): ?>
        <div class="form-row"><label>Serial Number:</label><div class="input">
          <?php if($cat === 'software'): ?>
            <input name="serial_number" type="text" value="<?php echo h($pref_serial_number); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0">
          <?php else: ?>
            <input name="serial_number" list="serial-list" value="<?php echo h($pref_serial_number); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0">
          <?php endif; ?>
        </div></div>
        <?php if($cat !== 'software' && $cat !== 'contracts'): ?>
        <div class="form-row"><label>Host Name:</label><div class="input"><input name="host_name" value="<?php echo h($pref_host_name); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
        <div class="form-row"><label>Model Number:</label><div class="input"><input name="model_number" value="<?php echo h($pref_model_number); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
        <div class="form-row"><label>Brand:</label><div class="input"><input name="brand" value="<?php echo h($pref_brand); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
        <?php endif; ?>
        <?php endif; ?>

        <?php if($cat === 'contracts'): ?>
          <div class="form-row"><label>Project Name:</label><div class="input"><input name="project_name" value="<?php echo h($record['project_name'] ?? ''); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
          <div class="form-row"><label>Description:</label><div class="input"><input name="description" value="<?php echo h($record['description'] ?? ''); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
          <div class="form-row"><label>Vendor:</label><div class="input"><input name="vendor" value="<?php echo h($record['vendor'] ?? ($record['supplier'] ?? '')); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
        <?php endif; ?>
        <?php endif; ?>

        <div class="form-row"><label>Status:</label><div class="input"><select name="status" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0">
          <?php $cur = $record['status'] ?? ''; foreach(['ONSITE','BORROWED','ISSUED','RETURNED'] as $s): ?><option value="<?php echo $s; ?>" <?php echo ($cur===$s)?'selected':''; ?>><?php echo $s; ?></option><?php endforeach; ?></select></div></div>

        <?php if($cat !== 'contracts'): ?>
        <div class="form-row"><label>Assignee Name:</label><div class="input"><input name="assignee_name" value="<?php echo h($record['assignee_name'] ?? ''); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
        <?php endif; ?>
        <div class="form-row"><label>Group:</label><div class="input">
          <?php $selGroup = $record['group_name'] ?? ($record['group'] ?? ''); ?>
          <select id="fld-group" name="group_name" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0">
            <option value="">-- choose group --</option>
            <?php foreach($groups as $g): ?>
              <option value="<?php echo h($g); ?>" <?php echo (($selGroup===$g)?'selected':''); ?>><?php echo h($g); ?></option>
            <?php endforeach; ?>
          </select>
        </div></div>

        <div class="form-row"><label>Department:</label><div class="input">
          <select id="fld-dept" name="department" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0">
            <option value="">-- choose department --</option>
            <?php foreach($departments as $d): ?>
              <option value="<?php echo h($d); ?>" <?php echo ((($record['department'] ?? '')===$d)?'selected':''); ?>><?php echo h($d); ?></option>
            <?php endforeach; ?>
          </select>
        </div></div>

        <div class="form-row"><label>Division:</label><div class="input">
          <select id="fld-division" name="division" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0">
            <option value="">-- choose division --</option>
            <?php foreach($divisions as $v): ?>
              <option value="<?php echo h($v); ?>" <?php echo ((($record['division'] ?? '')===$v)?'selected':''); ?>><?php echo h($v); ?></option>
            <?php endforeach; ?>
          </select>
        </div></div>

        <?php if($cat !== 'contracts'): ?>
        <div class="form-row"><label>Position:</label><div class="input"><input name="position" id="fld-position" value="<?php echo h($pref_position); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>

        <div class="form-row"><label>Date Issued:</label><div class="input"><input type="date" name="date_issued" value="<?php echo h($pref_date_issued); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
        <?php if($cat === 'software'): ?>
        <div class="form-row"><label>Expiry Date:</label><div class="input"><input type="date" name="expiry_date" value="<?php echo h(date_for_input($record['expiry'] ?? $record['expiry_date'] ?? '')); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
        <?php endif; ?>
        <?php endif; ?>

        <div id="borrowed-block">
          <div class="form-row"><label>Date Borrowed:</label><div class="input"><input type="date" name="date_borrowed" value="<?php echo h(date_for_input($record['date_borrowed'] ?? '')); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
          <div class="form-row"><label>Due Date:</label><div class="input"><input type="date" name="due_date" value="<?php echo h(date_for_input($record['due_date'] ?? '')); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
        </div>

        <?php // Employee ID removed from edit form per UI request — value retained server-side ?>


        <?php if($cat !== 'software' && $cat !== 'contracts'): ?>
        <div class="form-row"><label>Employee ID:</label><div class="input"><input name="employee_id" value="<?php echo h($pref_employee_id); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>

        <div class="form-row"><label>Mouse (SN):</label><div class="input"><input name="mouse_sn" value="<?php echo h($pref_mouse_sn); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>

        <div class="form-row"><label>Adapter (SN):</label><div class="input"><input name="adapter_sn" value="<?php echo h($pref_adapter_sn); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>

        <div class="form-row"><label>Branch:</label><div class="input">
          <select name="branch" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0">
            <option value="">-- choose branch --</option>
            <?php foreach($branches as $b): ?>
                <option value="<?php echo h($b); ?>" <?php echo ((($pref_branch)===$b)?'selected':''); ?>><?php echo h($b); ?></option>
              <?php endforeach; ?>
          </select>
        </div></div>

        <div class="form-row"><label>Condition:</label><div class="input"><select name="condition_note" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"><option value="">--</option><option value="GOOD" <?php echo (($record['condition_note'] ?? '')==='GOOD')?'selected':''; ?>>GOOD</option><option value="DEFECTIVE" <?php echo (($record['condition_note'] ?? '')==='DEFECTIVE')?'selected':''; ?>>DEFECTIVE</option></select></div></div>
        <?php endif; ?>

        <div class="form-row"><label>File:</label><div class="input">
          <?php $curFile = $record['file_path'] ?? ($record['file'] ?? ''); ?>
          <?php if(!empty($curFile)): ?>
            <div style="margin-bottom:8px">Current: <a href="view_file.php?file=<?php echo urlencode($curFile); ?>" target="_blank">View File</a></div>
          <?php endif; ?>
          <input type="file" id="file_upload" name="file_upload" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0">
          <input type="hidden" name="existing_file" value="<?php echo h($curFile); ?>">
          <input type="hidden" name="change_file" value="0">
        </div></div>

        <?php if($cat === 'contracts'): ?>
          <div class="form-row"><label>Contract Date:</label><div class="input"><input type="date" name="contract_date" value="<?php echo h(date_for_input($record['contract_date'] ?? $record['date_issued'] ?? $record['start_date'] ?? '')); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
          <div class="form-row"><label>End Date:</label><div class="input"><input type="date" name="end_date" value="<?php echo h(date_for_input($record['end_date'] ?? $record['due_date'] ?? $record['expiry'] ?? $record['expiry_date'] ?? '')); ?>" style="width:100%;padding:8px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
        <?php endif; ?>

        <script>
          (function(){
            var fldGroup = document.getElementById('fld-group');
            var fldDept = document.getElementById('fld-dept');
            var fldDivision = document.getElementById('fld-division');
            var fldPosition = document.getElementById('fld-position');
            var fldStatus = document.querySelector('[name="status"]');
            var borrowedBlock = document.getElementById('borrowed-block');

            function updateBorrowed(){ if(!fldStatus) return; borrowedBlock.style.display = (fldStatus.value === 'BORROWED' || fldStatus.value === 'RETURNED') ? 'block' : 'none'; }

            function fetchMeta(g, presetDept, presetDiv){
              if(!g){ fldDept.innerHTML = '<option value="">-- choose department --</option>'; fldDivision.innerHTML = '<option value="">-- choose division --</option>'; window.__dept_map = {}; return; }
              var ng = (''+g).trim().toUpperCase();
              if(ng === 'NDOG'){
                var ndogDepartments = ['NDOG'];
                var ndogDivisions = [
                  'HEALTH AND SAFETY',
                  'LINE CONSTRUCTION, MAINTENANCE AND METERING OPERATIONS',
                  'POWER SYSTEMS PLANNING AND DESIGN DIVISION',
                  'PROJECT DEVELOPMENT AND MANAGEMENT',
                  'SITIO ELECTRIFICATION PROGRAM',
                  'SYSTEM LOSS REDUCTION PROGRAM',
                  'SYSTEM OPERATIONS',
                  'TECHNICAL SERVICES'
                ];
                fldDept.innerHTML = '<option value="">-- choose department --</option>' + ndogDepartments.map(function(d){ return '<option>'+d+'</option>'; }).join('');
                fldDivision.innerHTML = '<option value="">-- choose division --</option>' + ndogDivisions.map(function(d){ return '<option>'+d+'</option>'; }).join('');
                window.__dept_map = window.__dept_map || {};
                window.__dept_map['NDOG'] = ndogDivisions;
                if(presetDept) fldDept.value = presetDept;
                if(presetDiv) fldDivision.value = presetDiv;
                return;
              }
              var xhr = new XMLHttpRequest();
              xhr.open('GET','issued_actions.php?action=meta&group='+encodeURIComponent(g));
              xhr.onload = function(){ if(xhr.status===200){ try{ var data = JSON.parse(xhr.responseText); }catch(e){ return; }
                  fldDept.innerHTML = '<option value="">-- choose department --</option>' + (data.departments||[]).map(function(d){ return '<option>'+d+'</option>'; }).join('');
                  fldDivision.innerHTML = '<option value="">-- choose division --</option>' + (data.divisions||[]).map(function(d){ return '<option>'+d+'</option>'; }).join('');
                  window.__dept_map = data.dept_map || {};
                  if(presetDept) fldDept.value = presetDept;
                  if(presetDiv) fldDivision.value = presetDiv;
              } };
              xhr.send();
            }

            if(fldGroup){
              fldGroup.addEventListener('change', function(){ fetchMeta(fldGroup.value); });
              <?php if(!empty($record['group_name'])): ?>
                fetchMeta(<?php echo json_encode($record['group_name']); ?>, <?php echo json_encode($record['department'] ?? ''); ?>, <?php echo json_encode($record['division'] ?? ''); ?>);
              <?php endif; ?>
            }

            if(fldDept){ fldDept.addEventListener('change', function(){
              var d = fldDept.value;
              var map = window.__dept_map || {};
              var options = [];
              if(map && map[d] && map[d].length){ options = map[d]; }
              fldDivision.innerHTML = '<option value="">-- choose division --</option>' + options.map(function(x){ return '<option>'+x+'</option>'; }).join('');
              if(fldPosition){ var div = fldDivision.value || ''; if(d && div) fldPosition.value = d + ' - ' + div; else if(d) fldPosition.value = d; else fldPosition.value = ''; }
            }); }

            if(fldDivision){ fldDivision.addEventListener('change', function(){
              var d = fldDept.value || '';
              var div = fldDivision.value || '';
              if(fldPosition){ if(d && div) fldPosition.value = d + ' - ' + div; else if(d) fldPosition.value = d; else fldPosition.value = ''; }
            }); }

            if(fldStatus){ fldStatus.addEventListener('change', updateBorrowed); updateBorrowed(); }

            // client-side validation for edit form
            var form = document.getElementById('issued-edit-form');
            if(form){
              var fileInput = form.querySelector('[name="file_upload"]');
              var changeFileFld = form.querySelector('[name="change_file"]');
              if(fileInput){
                fileInput.addEventListener('change', function(e){
                  if(!fileInput.value) return;
                  var ok = confirm('Do you want to change the file attached?');
                  if(!ok){ try{ fileInput.value = ''; }catch(ex){} if(changeFileFld) changeFileFld.value = '0'; return; }
                  if(changeFileFld) changeFileFld.value = '1';
                });
              }
              form.addEventListener('submit', function(e){
                var errors = [];
                var currentCat = '<?php echo h($cat); ?>';
                var item = form.querySelector('[name="item_type"]');
                var serial = form.querySelector('[name="serial_number"]');
                if(currentCat !== 'contracts' && item && serial){ if(!item.value.trim() && !serial.value.trim()) errors.push('Provide Item or Serial Number'); }
                // Do not require borrow dates for BORROWED during testing; keep requirement for RETURNED
                if(fldStatus && fldStatus.value === 'RETURNED'){
                  if(!form.querySelector('[name="date_borrowed"]').value) errors.push('Date Borrowed required for RETURNED status');
                  if(!form.querySelector('[name="due_date"]').value) errors.push('Due Date required for RETURNED status');
                }
                if(errors.length){ e.preventDefault(); alert(errors.join('\n')); return false; }
              });
            }
          })();
        </script>

        <div style="text-align:center;margin-top:18px">
           <a href="dashboard.php?cat=<?php echo urlencode($cat); ?>&view=<?php echo urlencode($back_view); ?>" class="btn light" style="margin-right:12px">Cancel</a>
           <button type="submit" class="btn">Save</button>
        </div>
      </form>
    </div>
  </main>
  <script src="assets/js/main.js?v=<?php echo filemtime(__DIR__ . '/assets/js/main.js'); ?>"></script>
  </body>
</html>
