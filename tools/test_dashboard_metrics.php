<?php
// Run from CLI: php tools/test_dashboard_metrics.php
// This script mirrors the `dashboard_metrics` JSON output for testing without HTTP/auth.
$cfg = require __DIR__ . '/../config.php';
$db = new mysqli($cfg['db_host'], $cfg['db_user'], $cfg['db_pass'], $cfg['db_name']);
if($db->connect_error){ fwrite(STDERR, "DB connect error: " . $db->connect_error . "\n"); exit(1); }
$labels = [];
for($i=5;$i>=0;$i--){ $labels[] = date('Y-m', strtotime("-$i month")); }
$issued = [];
$sql = "SELECT DATE_FORMAT(COALESCE(date_issued, date_borrowed, due_date, created_at),'%Y-%m') AS m, COUNT(*) AS c FROM issued_records GROUP BY m ORDER BY m DESC LIMIT 12";
if($res = $db->query($sql)){
  while($r = $res->fetch_assoc()) $issued[$r['m']] = (int)$r['c'];
  $res->free();
}
$issued_data = [];
foreach($labels as $m) $issued_data[] = isset($issued[$m]) ? $issued[$m] : 0;

$tasks = [];
$sql2 = "SELECT i.category_id AS cid, COUNT(*) AS c FROM issued_records r JOIN items i ON r.item_id=i.id WHERE r.status='RETURNED' GROUP BY i.category_id";
if($res2 = $db->query($sql2)){
  while($r2 = $res2->fetch_assoc()) $tasks[(int)$r2['cid']] = (int)$r2['c'];
  $res2->free();
}

$sw_count = 0; $ct_count = 0; $hw_counts = ['ISSUED'=>0,'RETURNED'=>0,'BORROWED'=>0,'ONSITE'=>0];
// Try dedicated onsite tables
$res = $db->query("SELECT COUNT(*) AS c FROM software_onsite");
if($res && $row = $res->fetch_assoc()){ $sw_count = (int)$row['c']; $res->free(); }
$res = $db->query("SELECT COUNT(*) AS c FROM contracts_onsite");
if($res && $row = $res->fetch_assoc()){ $ct_count = (int)$row['c']; $res->free(); }
$res = $db->query("SELECT COUNT(*) AS c FROM hardware_onsite");
if($res && $row = $res->fetch_assoc()){ $hw_counts['ONSITE'] = (int)$row['c']; $res->free(); }

$out = [
  'labels' => $labels,
  'issued' => $issued_data,
  'logins' => array_fill(0, count($labels), 0),
  'actions' => array_fill(0, count($labels), 0),
  'hours' => array_fill(0, count($labels), 0),
  'categories' => [ ['label'=>'Hardware','count'=>$hw_counts['ONSITE']], ['label'=>'Software','count'=>$sw_count], ['label'=>'Contracts','count'=>$ct_count] ],
  'software_on_site' => (int)$sw_count,
  'contracts_on_site' => (int)$ct_count,
  'hardware_on_site' => (int)$hw_counts['ONSITE']
];

echo json_encode($out, JSON_PRETTY_PRINT) . "\n";

$db->close();
exit(0);
