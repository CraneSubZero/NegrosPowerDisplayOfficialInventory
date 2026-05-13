<?php
// tools/find_458_and_files.php
// Usage: php find_458_and_files.php
$cfg = require __DIR__ . '/../config.php';
$mysqli = new mysqli($cfg['db_host'], $cfg['db_user'], $cfg['db_pass'], $cfg['db_name']);
if ($mysqli->connect_errno) {
    fwrite(STDERR, "Connect failed: " . $mysqli->connect_error . "\n");
    exit(1);
}

$id = 458;
$terms = [
    '1771557139_08c42d4bfa0a_esignature-removebg-preview.png',
    '1771557105_caa37ad31387_esignature-removebg-preview.png',
    'esignature',
    '1771557'
];

$tables = [
    'issued_records', 'hardware_onsite', 'hardware_borrowed', 'hardware_returned',
    'software_onsite', 'contracts_onsite', 'items'
];

echo "Checking tables for id={$id} and recent filenames...\n";
foreach ($tables as $t) {
    echo "\n-- Table: $t\n";
    // get columns
    $cols = [];
    $res = $mysqli->query("SHOW COLUMNS FROM `" . $mysqli->real_escape_string($t) . "`");
    if (! $res) {
        echo "  (couldn't read columns: " . $mysqli->error . ")\n";
        continue;
    }
    while ($c = $res->fetch_assoc()) {
        $cols[] = $c;
    }
    // build WHERE clauses: id checks + any text-like column LIKE terms
    $w = [];
    $idCols = ['id','item_id','orig_id'];
    foreach ($idCols as $ic) {
        foreach ($cols as $col) {
            if (strcasecmp($col['Field'], $ic) === 0) {
                $w[] = "`" . $mysqli->real_escape_string($col['Field']) . "` = " . intval($id);
            }
        }
    }
    // text-like columns
    $textCols = [];
    foreach ($cols as $col) {
        $type = strtolower($col['Type']);
        if (strpos($type,'char') !== false || strpos($type,'text') !== false || strpos($type,'blob') !== false) {
            $textCols[] = $col['Field'];
        }
    }
    $likeClauses = [];
    foreach ($terms as $term) {
        foreach ($textCols as $tc) {
            $likeClauses[] = "`" . $mysqli->real_escape_string($tc) . "` LIKE '%" . $mysqli->real_escape_string($term) . "%'";
        }
    }
    if (count($likeClauses)) {
        $w[] = '(' . implode(' OR ', $likeClauses) . ')';
    }
    if (! count($w)) {
        echo "  (no suitable columns to search)\n";
        continue;
    }
    $query = "SELECT * FROM `" . $mysqli->real_escape_string($t) . "` WHERE " . implode(' OR ', $w) . " LIMIT 20";
    $qres = $mysqli->query($query);
    if (! $qres) {
        echo "  query failed: " . $mysqli->error . "\n";
        continue;
    }
    if ($qres->num_rows) {
        while ($r = $qres->fetch_assoc()) {
            echo "  MATCH: " . json_encode($r) . "\n";
        }
    } else {
        echo "  (no rows)\n";
    }
}

$mysqli->close();

echo "\nDone.\n";

?>
