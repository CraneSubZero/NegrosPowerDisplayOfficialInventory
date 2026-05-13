<?php
$cfg = require __DIR__ . '/../config.php';
$db = new mysqli($cfg['db_host'],$cfg['db_user'],$cfg['db_pass'],$cfg['db_name']);
if($db->connect_error){ echo "DB connect error: " . $db->connect_error . PHP_EOL; exit(1); }
$id = isset($argv[1]) ? (int)$argv[1] : 0;
if($id<=0){ echo "Usage: php inspect_software_row.php <id>\n"; exit(2); }
$stmt = $db->prepare('SELECT * FROM software_onsite WHERE id = ? LIMIT 1');
if(!$stmt){ echo "Prepare failed: " . $db->error . PHP_EOL; exit(3); }
$stmt->bind_param('i', $id); $stmt->execute(); $res=$stmt->get_result(); if($res && $row=$res->fetch_assoc()){ echo json_encode($row, JSON_PRETTY_PRINT) . PHP_EOL; } else { echo "No row found for id={$id}\n"; }
$stmt->close();
$db->close();
