<?php
$cfg = require __DIR__ . '/../config.php';
$db = new mysqli($cfg['db_host'], $cfg['db_user'], $cfg['db_pass'], $cfg['db_name']);
if($db->connect_error){ echo "DB connect failed: " . $db->connect_error . "\n"; exit(1); }
$id = isset($argv[1]) ? (int)$argv[1] : 1;
$cat = '';
$stmt = $db->prepare("SELECT id FROM software_onsite WHERE id = ? LIMIT 1");
if($stmt){ $stmt->bind_param('i',$id); $stmt->execute(); $res = $stmt->get_result(); if($res && $res->fetch_assoc()){ $cat = 'software'; } $stmt->close(); }
if($cat !== 'software'){
  $stmt2 = $db->prepare("SELECT id FROM contracts_onsite WHERE id = ? LIMIT 1");
  if($stmt2){ $stmt2->bind_param('i',$id); $stmt2->execute(); $res2 = $stmt2->get_result(); if($res2 && $res2->fetch_assoc()){ $cat = 'contracts'; } $stmt2->close(); }
}
if($cat === ''){
  echo "No match in onsite tables for id=$id.\n";
} else {
  echo "Detected category for id=$id: $cat\n";
}
$db->close();
?>