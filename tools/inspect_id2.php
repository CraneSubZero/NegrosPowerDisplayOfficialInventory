<?php
// inspect_id2.php - show DB rows for id=2 in issued_records, items, hardware_* tables
$config = require __DIR__ . '/../config.php';
$mysqli = new mysqli($config['db_host'], $config['db_user'], $config['db_pass'], $config['db_name']);
if($mysqli->connect_error){ echo "DB connect error: " . $mysqli->connect_error . "\n"; exit(1); }
$mysqli->set_charset('utf8mb4');
$id = 2;
function q($db,$sql,$types=null,$params=null){
  $stmt = $db->prepare($sql);
  if(!$stmt) return ['error'=>$db->error,'sql'=>$sql];
  if($types && $params){ $refs = []; $refs[] = $types; foreach($params as $k => $v) $refs[] = & $params[$k]; call_user_func_array([$stmt,'bind_param'],$refs); }
  $stmt->execute(); $res = $stmt->get_result(); $rows = [];
  if($res){ while($r = $res->fetch_assoc()) $rows[] = $r; }
  $stmt->close(); return $rows;
}
$out = [];
$out['issued_records'] = q($mysqli, 'SELECT * FROM issued_records WHERE id = ? LIMIT 1', 'i', [$id]);
$out['items_by_issued'] = [];
if(!empty($out['issued_records']) && isset($out['issued_records'][0]['item_id'])){
  $item_id = (int)$out['issued_records'][0]['item_id'];
  $out['items_by_issued'] = q($mysqli, 'SELECT * FROM items WHERE id = ? LIMIT 1','i',[$item_id]);
}
$hw_tables = ['hardware_borrowed','hardware_onsite','hardware_returned'];
foreach($hw_tables as $t){
  $out['hw'][$t] = q($mysqli, "SELECT * FROM `$t` WHERE id = ? OR issued_record_id = ? LIMIT 5", 'ii', [$id,$id]);
}
echo json_encode($out, JSON_PRETTY_PRINT) . "\n";
$mysqli->close();
