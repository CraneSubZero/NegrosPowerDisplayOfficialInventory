<?php
$cfg = require __DIR__ . '/../config.php';
$db = new mysqli($cfg['db_host'],$cfg['db_user'],$cfg['db_pass'],$cfg['db_name']);
if($db->connect_error){ echo "DB connect error: " . $db->connect_error . PHP_EOL; exit(1); }
$id = isset($argv[1]) ? (int)$argv[1] : 7;
$assignee = isset($argv[2]) ? $argv[2] : 'WILLIAM BERBENZANA';
$serial = isset($argv[3]) ? $argv[3] : '123';
$stmt = $db->prepare('UPDATE software_onsite SET serial_number = ?, assignee_name = ? WHERE id = ?');
if(!$stmt){ echo "Prepare failed: " . $db->error . PHP_EOL; exit(2); }
$stmt->bind_param('ssi', $serial, $assignee, $id);
$ok = $stmt->execute();
if($ok){ echo "execute ok, affected=" . $stmt->affected_rows . PHP_EOL; } else { echo "execute failed: " . $stmt->error . PHP_EOL; }
$stmt->close();
// show row
$stmt2 = $db->prepare('SELECT id, serial_number, assignee_name FROM software_onsite WHERE id = ?'); $stmt2->bind_param('i',$id); $stmt2->execute(); $res=$stmt2->get_result(); if($res && $row=$res->fetch_assoc()){ echo json_encode($row, JSON_PRETTY_PRINT) . PHP_EOL; }
$db->close();
