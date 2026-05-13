<?php
require_once __DIR__ . '/inc/session.php';
start_secure_session();
if(!isset($_SESSION['admin'])){ header('Location: index.php'); exit; }
require_once __DIR__ . '/inc/error_logger.php';
init_admin_error_handler();
$cfg = require __DIR__ . '/config.php';
$db = new mysqli($cfg['db_host'], $cfg['db_user'], $cfg['db_pass'], $cfg['db_name']);

// category slug (hardware, software, contracts)
$cat = isset($_GET['cat']) ? trim($_GET['cat']) : (isset($_POST['cat']) ? trim($_POST['cat']) : 'hardware');
// incoming view (issued, returned, borrowed, onsite) - used to choose sensible defaults
$view = isset($_GET['view']) ? trim($_GET['view']) : (isset($_POST['view']) ? trim($_POST['view']) : '');
// default status mapping from view
$status_default = 'ONSITE';
if($view === 'borrowed') $status_default = 'BORROWED';
elseif($view === 'returned') $status_default = 'RETURNED';
elseif($view === 'issued') $status_default = 'ISSUED';

// gather existing option values from DB where available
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

  $q = $safe_query("SELECT DISTINCT IFNULL(group_name,'') AS g FROM issued_records WHERE group_name<>'' ORDER BY g");
  if($q){ while($r = $q->fetch_assoc()) $groups[] = $r['g']; $q->free(); }

  $q = $safe_query("SELECT DISTINCT IFNULL(department,'') AS d FROM issued_records WHERE department<>'' ORDER BY d");
  if($q){ while($r = $q->fetch_assoc()) $departments[] = $r['d']; $q->free(); }

  $q = $safe_query("SELECT DISTINCT IFNULL(division,'') AS v FROM issued_records WHERE division<>'' ORDER BY v");
  if($q){ while($r = $q->fetch_assoc()) $divisions[] = $r['v']; $q->free(); }

  $q = $safe_query("SELECT DISTINCT IFNULL(position,'') AS p FROM issued_records WHERE position<>'' ORDER BY p");
  if($q){ while($r = $q->fetch_assoc()) $positions[] = $r['p']; $q->free(); }

  $q = $safe_query("SELECT DISTINCT IFNULL(branch,'') AS b FROM issued_records WHERE branch<>'' ORDER BY b");
  if($q){ while($r = $q->fetch_assoc()) $branches[] = $r['b']; $q->free(); }

  $q = $safe_query("SELECT DISTINCT IFNULL(item_type,'') AS t FROM items WHERE item_type<>'' ORDER BY t");
  if($q){ while($r = $q->fetch_assoc()) $item_types[] = $r['t']; $q->free(); }

  $q = $safe_query("SELECT DISTINCT IFNULL(serial_number,'') AS s FROM items WHERE serial_number<>'' ORDER BY s");
  if($q){ while($r = $q->fetch_assoc()) $serials[] = $r['s']; $q->free(); }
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
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Add New <?php echo ucfirst(h($cat)); ?></title>
  <link rel="stylesheet" href="assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/assets/css/style.css'); ?>">
  <link rel="stylesheet" href="assets/css/theme-futuristic.css?v=<?php echo filemtime(__DIR__ . '/assets/css/theme-futuristic.css'); ?>">
  <link rel="icon" type="image/png" href="assets/images/NegrosPowerimglogo.png">
  <link rel="shortcut icon" href="assets/images/NegrosPowerimglogo.png">
  <style>
    .form-row{display:flex;align-items:center;gap:18px;margin:12px 0}
    .form-row label{width:160px}
    .form-row .input{flex:1}
    .modal-body{max-width:820px;margin:18px auto;padding:18px;background:#fff;border-radius:6px}
    /* dark-mode: let theme control modal backgrounds when futuristic theme active */
    body.dark-mode.futuristic .modal-body{ background: linear-gradient(180deg, rgba(6,30,22,0.96), rgba(4,18,12,0.9)); color: #e9ffec; border:1px solid rgba(30,120,70,0.08) }
    /* Light-mode: ensure modal inner panels are white when using futuristic theme */
    body.futuristic:not(.dark-mode) .detail-modal-inner{ background: #ffffff !important; color: #062814 !important; border:1px solid rgba(0,0,0,0.06) !important; box-shadow:0 18px 60px rgba(0,0,0,0.06) !important }
    /* Removed local button styles to use global .btn / .btn.light classes */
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
    <?php if($cat === 'software'): ?>
      <div class="detail-modal" aria-hidden="false" style="z-index:1200;">
        <div class="detail-modal-inner" style="max-width:760px;width:90%;overflow:hidden;padding:0;">
          <div style="background:#0b6b2a;color:#062814;padding:12px 18px;display:flex;align-items:center;justify-content:space-between">
            <strong style="font-size:18px">Add New Software Data</strong>
          </div>
          <div id="modal-body-inner" class="detail-body" style="padding:18px;max-height:70vh;overflow:auto;position:relative">
            <form id="issued-add-form" method="post" action="issued_actions.php?action=add" enctype="multipart/form-data">
              <?php echo csrf_input(); ?>
              <input type="hidden" name="cat" value="software">
              
              <select name="status" id="fld-status" style="display:none">
                <option value="ONSITE"<?php echo $status_default === 'ONSITE' ? ' selected' : ''; ?>>ON-SITE</option>
                <option value="BORROWED"<?php echo $status_default === 'BORROWED' ? ' selected' : ''; ?>>BORROWED</option>
                <option value="ISSUED"<?php echo $status_default === 'ISSUED' ? ' selected' : ''; ?>>ISSUED</option>
                <option value="RETURNED"<?php echo $status_default === 'RETURNED' ? ' selected' : ''; ?>>RETURNED</option>
              </select>
              <div id="borrowed-block" style="display:none">
                <div class="form-row"><label style="width:200px">Date Borrowed:</label><div class="input"><input type="date" name="date_borrowed" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
                <div class="form-row"><label style="width:200px">Due Date:</label><div class="input"><input type="date" name="due_date" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              </div>
              <?php $flash = get_flash(); if($flash): ?>
                <div style="margin-bottom:10px;">
                  <?php if($flash['type']==='success'): ?><div style="background:#e6f7ea;border:1px solid #b7e0bf;color:#0a662a;padding:8px;border-radius:6px"><?php echo h($flash['message']); ?></div>
                  <?php else: ?><div style="background:#fff4f4;border:1px solid #f1c2c2;color:#8a1f1f;padding:8px;border-radius:6px"><?php echo h($flash['message']); ?></div><?php endif; ?>
                </div>
              <?php endif; ?>
              <div class="form-row"><label style="width:200px">Serial Number:</label><div class="input"><input name="serial_number" class="input-field" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              <div class="form-row"><label style="width:200px">Assignee Name:</label><div class="input"><input name="assignee_name" class="input-field" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              <div class="form-row"><label style="width:200px">Expiry Date:</label><div class="input"><input type="date" name="expiry_date" class="input-field" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              <div class="form-row"><label style="width:200px">License:</label><div class="input"><input name="license" class="input-field" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              <div class="form-row"><label style="width:200px">Supplier:</label><div class="input"><input name="supplier" class="input-field" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              <div class="form-row"><label style="width:200px">Receiver:</label><div class="input"><input name="receiver" class="input-field" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              <div class="form-row"><label style="width:200px">Software:</label><div class="input"><input name="item_type" type="text" class="input-field" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              <div class="form-row"><label style="width:200px">Group:</label><div class="input">
                <select id="fld-group" name="group_name" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"><option value="">-- choose group --</option><?php foreach($groups as $g): ?><option value="<?php echo h($g); ?>"><?php echo h($g); ?></option><?php endforeach; ?></select>
              </div></div>
              <div class="form-row"><label style="width:200px">Department:</label><div class="input"><select id="fld-dept" name="department" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"><option value="">SELECT A GROUP FIRST</option><?php foreach($departments as $d): ?><option value="<?php echo h($d); ?>"><?php echo h($d); ?></option><?php endforeach; ?></select></div></div>
              <div class="form-row"><label style="width:200px">Division:</label><div class="input"><select id="fld-division" name="division" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"><option value="">SELECT A DEPARTMENT FIRST</option><?php foreach($divisions as $v): ?><option value="<?php echo h($v); ?>"><?php echo h($v); ?></option><?php endforeach; ?></select></div></div>
              <div class="form-row"><label style="width:200px">Position:</label><div class="input"><input name="position" id="fld-position" type="text" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0" value="<?php echo isset($positions[0])?h($positions[0]):''; ?>"></div></div>
              <div class="form-row"><label style="width:200px">Date Issued:</label><div class="input"><input type="date" name="date_issued" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              <div class="form-row"><label style="width:200px">File:</label><div class="input"><input type="file" name="file_upload" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              <div style="text-align:right;margin-top:12px">
                <a href="dashboard.php?cat=software&view=onsite" class="btn light" style="margin-right:12px">Cancel</a>
                <button type="submit" class="btn">Submit</button>
              </div>
            </form>
            <button type="button" id="scroll-toggle" style="position:absolute;right:18px;bottom:18px;background:#28a745;color:#fff;padding:8px 12px;border-radius:6px;border:none;cursor:pointer;display:none">Scroll Down</button>
          </div>
        </div>
        </div>
      </div>
    <?php elseif($cat === 'contracts'): ?>
      <div class="detail-modal" aria-hidden="false" style="z-index:1200;">
        <div class="detail-modal-inner" style="max-width:760px;width:90%;overflow:hidden;padding:0;">
          <div style="background:#0b6b2a;color:#062814;padding:12px 18px;display:flex;align-items:center;justify-content:space-between">
            <strong style="font-size:18px">Add New Contract</strong>
          </div>
          <div id="modal-body-inner" class="detail-body" style="padding:18px;max-height:70vh;overflow:auto;position:relative">
            <form id="issued-add-form" method="post" action="issued_actions.php?action=add" enctype="multipart/form-data">
              <?php echo csrf_input(); ?>
              <input type="hidden" name="cat" value="contracts">
              
              <select name="status" id="fld-status" style="display:none">
                <option value="ONSITE"<?php echo $status_default === 'ONSITE' ? ' selected' : ''; ?>>ON-SITE</option>
                <option value="BORROWED"<?php echo $status_default === 'BORROWED' ? ' selected' : ''; ?>>BORROWED</option>
                <option value="ISSUED"<?php echo $status_default === 'ISSUED' ? ' selected' : ''; ?>>ISSUED</option>
                <option value="RETURNED"<?php echo $status_default === 'RETURNED' ? ' selected' : ''; ?>>RETURNED</option>
              </select>
              <div id="borrowed-block" style="display:none">
                <div class="form-row"><label style="width:200px">Date Borrowed:</label><div class="input"><input type="date" name="date_borrowed" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
                <div class="form-row"><label style="width:200px">Due Date:</label><div class="input"><input type="date" name="due_date" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              </div>
              <?php $flash = get_flash(); if($flash): ?>
                <div style="margin-bottom:10px;">
                  <?php if($flash['type']==='success'): ?><div style="background:#e6f7ea;border:1px solid #b7e0bf;color:#0a662a;padding:8px;border-radius:6px"><?php echo h($flash['message']); ?></div>
                  <?php else: ?><div style="background:#fff4f4;border:1px solid #f1c2c2;color:#8a1f1f;padding:8px;border-radius:6px"><?php echo h($flash['message']); ?></div><?php endif; ?>
                </div>
              <?php endif; ?>
              <div class="form-row"><label style="width:200px">Project Name:</label><div class="input"><input name="project_name" class="input-field" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              <div class="form-row"><label style="width:200px">Description:</label><div class="input"><input name="description" class="input-field" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              <div class="form-row"><label style="width:200px">Vendor:</label><div class="input"><input name="vendor" class="input-field" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              <div class="form-row"><label style="width:200px">Group:</label><div class="input">
                <select id="fld-group" name="group_name" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"><option value="">-- choose group --</option><?php foreach($groups as $g): ?><option value="<?php echo h($g); ?>"><?php echo h($g); ?></option><?php endforeach; ?></select>
              </div></div>
              <div class="form-row"><label style="width:200px">Department:</label><div class="input"><select id="fld-dept" name="department" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"><option value="">SELECT A GROUP FIRST</option><?php foreach($departments as $d): ?><option value="<?php echo h($d); ?>"><?php echo h($d); ?></option><?php endforeach; ?></select></div></div>
              <div class="form-row"><label style="width:200px">Division:</label><div class="input"><select id="fld-division" name="division" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"><option value="">SELECT A DEPARTMENT FIRST</option><?php foreach($divisions as $v): ?><option value="<?php echo h($v); ?>"><?php echo h($v); ?></option><?php endforeach; ?></select></div></div>
              <div class="form-row"><label style="width:200px">Contract Date:</label><div class="input"><input type="date" name="contract_date" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              <div class="form-row"><label style="width:200px">End Date:</label><div class="input"><input type="date" name="end_date" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              <div class="form-row"><label style="width:200px">Expiry:</label><div class="input"><input type="date" name="expiry" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              <div class="form-row"><label style="width:200px">File:</label><div class="input"><input type="file" name="file_upload" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
              <div style="text-align:right;margin-top:12px">
                <a href="dashboard.php?cat=contracts&view=onsite" class="btn light" style="margin-right:12px">Cancel</a>
                  <button type="submit" class="btn">Submit</button>
              </div>
            </form>
            <button type="button" id="scroll-toggle" style="position:absolute;right:18px;bottom:18px;background:#28a745;color:#fff;padding:8px 12px;border-radius:6px;border:none;cursor:pointer;display:none">Scroll Down</button>
          </div>
        </div>
      </div>
    <?php else: ?>
      <h2 style="background:#0b6b2a;color:#062814;padding:14px 18px;margin:0">Add New <?php echo ucfirst(htmlspecialchars($cat)); ?> Data</h2>
      <div class="modal-body">
        <form id="issued-add-form" method="post" action="issued_actions.php?action=add" enctype="multipart/form-data">
          <?php echo csrf_input(); ?>
          <input type="hidden" name="cat" value="<?php echo h($cat); ?>">
          
          <?php $flash = get_flash(); if($flash): ?>
            <div style="margin-bottom:10px;">
              <?php if($flash['type']==='success'): ?><div style="background:#e6f7ea;border:1px solid #b7e0bf;color:#0a662a;padding:8px;border-radius:6px"><?php echo h($flash['message']); ?></div>
              <?php else: ?><div style="background:#fff4f4;border:1px solid #f1c2c2;color:#8a1f1f;padding:8px;border-radius:6px"><?php echo h($flash['message']); ?></div><?php endif; ?>
            </div>
          <?php endif; ?>
          <!-- existing hardware form fields unchanged -->
          <div class="form-row"><label>Status:</label><div class="input">
            <select name="status" id="fld-status" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0">
                <option value="ONSITE"<?php echo $status_default === 'ONSITE' ? ' selected' : ''; ?>>ON-SITE</option>
                <option value="BORROWED"<?php echo $status_default === 'BORROWED' ? ' selected' : ''; ?>>BORROWED</option>
                <option value="ISSUED"<?php echo $status_default === 'ISSUED' ? ' selected' : ''; ?>>ISSUED</option>
                <option value="RETURNED"<?php echo $status_default === 'RETURNED' ? ' selected' : ''; ?>>RETURNED</option>
              </select>
          </div></div>

          <div class="form-row"><label>Item:</label><div class="input"><input name="item_type" type="text" class="input-field" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>

          <div class="form-row"><label>Serial Number:</label><div class="input"><input name="serial_number" type="text" class="input-field" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>

          <div class="form-row"><label>Host Name:</label><div class="input"><input name="host_name" class="input-field" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>

          <div class="form-row"><label>Model Number:</label><div class="input"><input name="model_number" class="input-field" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>

          <div class="form-row"><label>Brand:</label><div class="input"><input name="brand" class="input-field" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>

          <div class="form-row"><label>Assignee Name:</label><div class="input"><input name="assignee_name" class="input-field" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>

          <div class="form-row"><label>Group:</label><div class="input">
            <select id="fld-group" name="group_name" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0">
              <option value="">-- choose group --</option>
              <?php foreach($groups as $g): ?><option value="<?php echo h($g); ?>"><?php echo h($g); ?></option><?php endforeach; ?>
            </select>
          </div></div>

          <div class="form-row"><label>Department:</label><div class="input">
            <select id="fld-dept" name="department" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"><option value="">SELECT A GROUP FIRST</option>
            <?php foreach($departments as $d): ?><option value="<?php echo h($d); ?>"><?php echo h($d); ?></option><?php endforeach; ?>
            </select>
          </div></div>

          <div class="form-row"><label>Division:</label><div class="input">
            <select id="fld-division" name="division" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"><option value="">SELECT A DEPARTMENT FIRST</option>
            <?php foreach($divisions as $v): ?><option value="<?php echo h($v); ?>"><?php echo h($v); ?></option><?php endforeach; ?>
            </select>
          </div></div>

          <div class="form-row"><label>Position:</label><div class="input"><input name="position" id="fld-position" type="text" placeholder="" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0" value="<?php echo isset($positions[0])?h($positions[0]):''; ?>"></div></div>

          <div class="form-row"><label>Date Issued:</label><div class="input"><input type="date" name="date_issued" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>

          <div class="form-row"><label>Mouse (SN):</label><div class="input"><input name="mouse_sn" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
          <div class="form-row"><label>Adapter (SN):</label><div class="input"><input name="adapter_sn" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>

          <div class="form-row"><label>Condition:</label><div class="input">
            <select name="condition_note" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0">
              <option>GOOD</option>
              <option>DEFECTIVE</option>
            </select>
          </div></div>

          <div id="borrowed-block">
            <div class="form-row"><label>Date Borrowed:</label><div class="input"><input type="date" name="date_borrowed" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
            <div class="form-row"><label>Due Date:</label><div class="input"><input type="date" name="due_date" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>
          </div>

          <div class="form-row"><label>Employee Id:</label><div class="input"><input name="employee_id" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>

          <div class="form-row"><label>Branch:</label><div class="input"><select name="branch" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"><option value="">-- choose branch --</option><?php foreach($branches as $b): ?><option value="<?php echo h($b); ?>"><?php echo h($b); ?></option><?php endforeach; ?></select></div></div>

          <div class="form-row"><label>File:</label><div class="input"><input type="file" name="file_upload" style="width:100%;padding:10px;border-radius:6px;border:1px solid #cfe8d0"></div></div>

          <div style="text-align:center;margin-top:18px">
            <a href="dashboard.php?cat=<?php echo urlencode($cat); ?>&view=issued" class="btn light" style="margin-right:12px">Cancel</a>
            <button type="submit" class="btn">Submit</button>
          </div>
        </form>
      </div>
    <?php endif; ?>
  </main>

  <script src="assets/js/main.js?v=<?php echo filemtime(__DIR__ . '/assets/js/main.js'); ?>"></script>
  <script>
    (function(){
      var form = document.getElementById('issued-add-form');
      var fldStatus = document.getElementById('fld-status');
      var borrowedBlock = document.getElementById('borrowed-block');
      function updateBorrowed(){
        if(!fldStatus) return;
        // show borrowed fields for BORROWED and RETURNED statuses (returned items still need borrow/due dates)
        borrowedBlock.style.display = (fldStatus.value === 'BORROWED' || fldStatus.value === 'RETURNED') ? 'block' : 'none';
      }
      fldStatus.addEventListener('change', updateBorrowed);
      updateBorrowed();

      var fldGroup = document.getElementById('fld-group');
      var fldDept = document.getElementById('fld-dept');
      var fldDivision = document.getElementById('fld-division');
      function fetchMeta(g, prevDept, prevDivision){
        if(!g){ fldDept.innerHTML = '<option value="">SELECT A GROUP FIRST</option>'; fldDivision.innerHTML = '<option value="">SELECT A DEPARTMENT FIRST</option>'; return; }
        // NDOG has a fixed set of divisions — populate locally and skip remote call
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
          // build dept_map to allow dept->div mapping for later client filtering
          window.__dept_map = window.__dept_map || {};
          window.__dept_map['NDOG'] = ndogDivisions;
          return;
        }
        var xhr = new XMLHttpRequest(); xhr.open('GET','issued_actions.php?action=meta&group='+encodeURIComponent(g));
        xhr.onload = function(){ if(xhr.status===200){ try{ var data = JSON.parse(xhr.responseText); }catch(e){ return; }
            fldDept.innerHTML = '<option value="">-- choose department --</option>' + (data.departments||[]).map(function(d){return '<option>'+d+'</option>'}).join('');
            fldDivision.innerHTML = '<option value="">-- choose division --</option>' + (data.divisions||[]).map(function(d){return '<option>'+d+'</option>'}).join('');
            // store dept_map for client-side filtering
            window.__dept_map = data.dept_map || {};
            // restore previous selections if provided
            try{
              if(prevDept && prevDept !== ''){ fldDept.value = prevDept; if(typeof fldDept.dispatchEvent === 'function'){ fldDept.dispatchEvent(new Event('change')); } }
              if(prevDivision && prevDivision !== ''){ fldDivision.value = prevDivision; }
            }catch(e){}
        } };
        xhr.send();
      }
      if(fldGroup){ fldGroup.addEventListener('change', function(){ fetchMeta(fldGroup.value); }); }
      // on page load, if a group is already selected (e.g., prefilled), fetch departments/divisions
      (function(){
        try{
          if(fldGroup && fldGroup.value){
            var prevDept = fldDept ? fldDept.value : '';
            var prevDivision = fldDivision ? fldDivision.value : '';
            // if the placeholders are present or there is a previous value, fetch metadata
            fetchMeta(fldGroup.value, prevDept, prevDivision);
          }
        }catch(e){}
      })();
      if(fldDept){ fldDept.addEventListener('change', function(){
        var d = fldDept.value;
        var map = window.__dept_map || {};
        var options = [];
        if(map && map[d] && map[d].length){ options = map[d]; }
        // fallback: if no mapping, keep existing full division list (no-op)
        fldDivision.innerHTML = '<option value="">-- choose division --</option>' + options.map(function(x){ return '<option>'+x+'</option>'; }).join('');
        // auto-fill position as plain text: prefer "Department - Division" when both set
        if(typeof fldPosition !== 'undefined' && fldPosition){
          var div = fldDivision.value || '';
          if(d && div) fldPosition.value = d + ' - ' + div;
          else if(d) fldPosition.value = d;
          else fldPosition.value = '';
        }
      }); }

      if(fldDivision){ fldDivision.addEventListener('change', function(){
        var d = fldDept.value || '';
        var div = fldDivision.value || '';
        if(typeof fldPosition !== 'undefined' && fldPosition){
          if(d && div) fldPosition.value = d + ' - ' + div;
          else if(d) fldPosition.value = d;
          else fldPosition.value = '';
        }
      }); }

      // client-side validation
      form.addEventListener('submit', function(e){
        var errors = [];
        var status = fldStatus.value;
        var itemEl = form.querySelector('[name="item_type"]');
        var serialEl = form.querySelector('[name="serial_number"]');
        var item = itemEl ? itemEl.value.trim() : '';
        var serial = serialEl ? serialEl.value.trim() : '';
        // skip item/serial requirement for contracts (no item list)
        var currentCat = '<?php echo h($cat); ?>';
        if(currentCat !== 'contracts' && !item && !serial) errors.push('Provide Item or Serial Number');
        // Requirement for BORROWED dates disabled during testing
        // if(status === 'BORROWED'){
        //   if(!form.querySelector('[name="date_borrowed"]').value) errors.push('Date Borrowed required for BORROWED status');
        //   if(!form.querySelector('[name="due_date"]').value) errors.push('Due Date required for BORROWED status');
        // }
        if(errors.length){ e.preventDefault(); alert(errors.join('\n')); return false; }
      });

      // Scroll toggle for modal body (Scroll Down / Top)
      (function(){
        var container = document.getElementById('modal-body-inner');
        var btn = document.getElementById('scroll-toggle');
        if(!container || !btn) return;
        function updateVisibility(){ if(container.scrollHeight > container.clientHeight) btn.style.display = 'block'; else btn.style.display = 'none'; }
        // toggle behaviour: show bottom then top
        btn.dataset.state = 'down';
        btn.addEventListener('click', function(){
          if(btn.dataset.state === 'down'){
            container.scrollTo({ top: container.scrollHeight, behavior: 'smooth' });
            btn.dataset.state = 'top'; btn.textContent = 'Top';
          } else {
            container.scrollTo({ top: 0, behavior: 'smooth' });
            btn.dataset.state = 'down'; btn.textContent = 'Scroll Down';
          }
        });
        container.addEventListener('scroll', function(){
          if(container.scrollTop + container.clientHeight >= container.scrollHeight - 2){ btn.dataset.state = 'top'; btn.textContent = 'Top'; }
          else { btn.dataset.state = 'down'; btn.textContent = 'Scroll Down'; }
        });
        window.addEventListener('resize', updateVisibility);
        // initial
        updateVisibility();
      })();
    })();
  </script>
</body>
</html>
