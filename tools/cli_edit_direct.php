<?php
// CLI helper: directly update assignee (and minimal fields) in DB for testing
if(PHP_SAPI !== 'cli') die('Run from CLI');
chdir(__DIR__ . '/..');
$cfg = require __DIR__ . '/../config.php';
$db = new mysqli($cfg['db_host'], $cfg['db_user'], $cfg['db_pass'], $cfg['db_name']);
if($db->connect_error){ echo "DB connect error: " . $db->connect_error . PHP_EOL; exit(1); }
$args = $argv; array_shift($args);
$ids = isset($args[0]) ? $args[0] : '1';
$cat = isset($args[1]) ? $args[1] : 'software';
$assignee = isset($args[2]) ? $args[2] : 'ANDY CARLO BESANA';
$arr = array_values(array_filter(array_map('intval', explode(',', $ids))));
if(count($arr)===0){ echo "No ids provided\n"; exit(1); }
echo "Category: $cat\n";
echo "IDs: " . implode(',', $arr) . "\n";
// fetch before values
if($cat === 'software'){
  $stmt = $db->prepare('SELECT id, serial_number, assignee_name FROM software_onsite WHERE id = ? LIMIT 1');
  $upd = $db->prepare('UPDATE software_onsite SET assignee_name = ? WHERE id = ?');
} elseif($cat === 'contracts'){
  $stmt = $db->prepare('SELECT id, project_name, `group`, department FROM contracts_onsite WHERE id = ? LIMIT 1');
  $upd = $db->prepare('UPDATE contracts_onsite SET `group` = ?, department = ?, division = ?, project_name = ? WHERE id = ?');
} else {
  $stmt = $db->prepare('SELECT id, assignee_name, branch, condition_note FROM issued_records WHERE id = ? LIMIT 1');
  $upd = $db->prepare('UPDATE issued_records SET assignee_name = ? WHERE id = ?');
}
foreach($arr as $id){
  $id = (int)$id;
  $stmt->bind_param('i', $id);
  $stmt->execute();
  $res = $stmt->get_result();
  $row = $res->fetch_assoc();
  echo "Before (id=$id): ";
  if($row){ echo json_encode($row) . "\n"; } else { echo "<not found>\n"; continue; }
  // normalize assignee
  $newAssignee = mb_strtoupper($assignee, 'UTF-8');
  if($cat === 'software'){
    $upd->bind_param('si', $newAssignee, $id);
  } else {
    $upd->bind_param('si', $newAssignee, $id);
  }
  $upd->execute();
  // fetch after
  $stmt->execute(); $res2 = $stmt->get_result(); $row2 = $res2->fetch_assoc();
  echo "After  (id=$id): ";
  if($row2) echo json_encode($row2) . "\n"; else echo "<not found>\n";
}
echo "Done.\n";
