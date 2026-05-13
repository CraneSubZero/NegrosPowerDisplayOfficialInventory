<?php
$config = require __DIR__ . '/../config.php';
$mysqli = new mysqli($config['db_host'], $config['db_user'], $config['db_pass'], $config['db_name']);
if($mysqli->connect_error){ echo "DB connect error: " . $mysqli->connect_error . "\n"; exit(1); }
$tables = ['hardware_onsite','hardware_borrowed','hardware_returned'];
foreach($tables as $t){
  $res = $mysqli->query("SHOW COLUMNS FROM `$t` LIKE 'date_issued'");
  if($res && $res->num_rows === 0){
    $sql = "ALTER TABLE `$t` ADD COLUMN date_issued DATE DEFAULT NULL";
    if($mysqli->query($sql)) echo "Added date_issued to $t\n"; else echo "Failed to add to $t: " . $mysqli->error . "\n";
  } else {
    echo "$t already has date_issued\n";
  }
}
$mysqli->close();
