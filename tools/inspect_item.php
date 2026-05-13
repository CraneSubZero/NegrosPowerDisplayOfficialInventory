<?php
// tools/inspect_item.php - quick DB inspector for debugging
$cfg = require __DIR__ . '/../config.php';
$db = new mysqli($cfg['db_host'],$cfg['db_user'],$cfg['db_pass'],$cfg['db_name']);
if($db->connect_error) { echo "DB connect error: " . $db->connect_error . "\n"; exit(1); }
$id = isset($argv[1]) ? (int)$argv[1] : 51;
$stmt = $db->prepare('SELECT * FROM items WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $id);
$stmt->execute();
$res = $stmt->get_result();
if($res && $row = $res->fetch_assoc()){
    echo "ITEM:\n" . json_encode($row, JSON_PRETTY_PRINT) . "\n\n";
} else {
    echo "No item found with id=$id\n";
}
$stmt->close();
// list categories
$res = $db->query('SELECT id,slug,title FROM categories');
$cats = [];
if($res){ while($r = $res->fetch_assoc()) $cats[] = $r; }
echo "CATEGORIES:\n" . json_encode($cats, JSON_PRETTY_PRINT) . "\n";

// additional diagnostics
$tables = [];
$tr = $db->query("SHOW TABLES");
if($tr){ while($t = $tr->fetch_row()) $tables[] = $t[0]; }
echo "TABLES:\n" . json_encode($tables, JSON_PRETTY_PRINT) . "\n";
$desc = [];
$dres = $db->query("DESCRIBE categories");
if($dres){ while($dr = $dres->fetch_assoc()) $desc[] = $dr; }
echo "CATEGORIES_DESCRIBE:\n" . json_encode($desc, JSON_PRETTY_PRINT) . "\n";
$countCat = $db->query("SELECT COUNT(*) AS c FROM categories");
if($countCat){ $cr = $countCat->fetch_assoc(); echo "CATEGORIES_COUNT: " . ($cr['c'] ?? 'NULL') . "\n"; }
$db->close();
?>