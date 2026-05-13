<?php
$cfg = require __DIR__ . '/../config.php';
$db = new mysqli($cfg['db_host'],$cfg['db_user'],$cfg['db_pass'],$cfg['db_name']);
if($db->connect_error){ echo "DB connect error: " . $db->connect_error . PHP_EOL; exit(1); }
$res = $db->query('SHOW COLUMNS FROM software_onsite');
if(!$res){ echo "Query failed: " . $db->error . PHP_EOL; exit(2); }
while($r = $res->fetch_assoc()){
    echo $r['Field'] . " — " . $r['Type'] . PHP_EOL;
}
$db->close();
