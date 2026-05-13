<?php
// tools/broad_find_uploaded.php
// Scans all tables/columns of text-like types for given substrings.
$cfg = require __DIR__ . '/../config.php';
$mysqli = new mysqli($cfg['db_host'], $cfg['db_user'], $cfg['db_pass'], $cfg['db_name']);
if ($mysqli->connect_errno) {
    fwrite(STDERR, "Connect failed: " . $mysqli->connect_error . "\n");
    exit(1);
}
$terms = [
    '1771557139_08c42d4bfa0a',
    '1771557105_caa37ad31387',
    'esignature',
    '1771557',
];
$types = [
    'char','varchar','text','mediumtext','longtext','tinytext'
];
// Find candidate columns
$in_types = "'" . implode("','", $types) . "'";
$sql = "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='" . $mysqli->real_escape_string($cfg['db_name']) . "' AND DATA_TYPE IN (" . $in_types . ")";
$res = $mysqli->query($sql);
if (!$res) {
    fwrite(STDERR, "Failed to query information_schema: " . $mysqli->error . "\n");
    exit(1);
}
$cols = [];
while ($r = $res->fetch_assoc()) {
    $cols[] = $r;
}
if (empty($cols)) {
    echo "No text-like columns found.\n";
    exit(0);
}
$found = 0;
foreach ($cols as $c) {
    $table = $c['TABLE_NAME'];
    $col = $c['COLUMN_NAME'];
    echo "Scanning $table.$col...\n";
    foreach ($terms as $t) {
        $safe = $mysqli->real_escape_string($t);
        $q = "SELECT * FROM `" . $mysqli->real_escape_string($table) . "` WHERE `" . $col . "` LIKE '%" . $safe . "%' LIMIT 50";
        $r2 = $mysqli->query($q);
        if ($r2 && $r2->num_rows > 0) {
            while ($row = $r2->fetch_assoc()) {
                echo "FOUND\t" . $table . "\t" . $col . "\t" . $t . "\t" . json_encode($row) . "\n";
                $found++;
            }
        }
    }
}
if ($found === 0) {
    echo "No matches found for terms.\n";
} else {
    echo "Total matches: $found\n";
}
$mysqli->close();
