<?php
// tools/find_uploaded_files.php
// Usage: php tools/find_uploaded_files.php
$cfg = require __DIR__ . '/../config.php';
$mysqli = new mysqli($cfg['db_host'], $cfg['db_user'], $cfg['db_pass'], $cfg['db_name']);
if ($mysqli->connect_errno) {
    fwrite(STDERR, "Connect failed: " . $mysqli->connect_error . "\n");
    exit(1);
}
$filenames = [
    '1771557139_08c42d4bfa0a_esignature-removebg-preview.png',
    '1771557105_caa37ad31387_esignature-removebg-preview.png',
    'esignature',
];
$placeholders = "'file','file_path'";
$sql = "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . $mysqli->real_escape_string($cfg['db_name']) . "' AND COLUMN_NAME IN (" . $placeholders . ")";
$res = $mysqli->query($sql);
$tables = [];
while ($row = $res->fetch_assoc()) {
    $tables[$row['TABLE_NAME']][] = $row['COLUMN_NAME'];
}
if (empty($tables)) {
    echo "No tables with file/file_path columns found.\n";
    exit(0);
}
foreach ($tables as $table => $cols) {
    foreach ($cols as $col) {
        echo "CHECKING: " . $table . " (" . $col . ")\n";
        foreach ($filenames as $fname) {
            $safe = $mysqli->real_escape_string($fname);
            $q = "SELECT * FROM `" . $mysqli->real_escape_string($table) . "` WHERE `" . $col . "` LIKE '%" . $safe . "%' LIMIT 100";
            $r = $mysqli->query($q);
            if ($r && $r->num_rows > 0) {
                while ($row = $r->fetch_assoc()) {
                    echo "FOUND\t" . $table . "\t" . $col . "\t" . json_encode($row) . "\n";
                }
            }
        }
    }
}
$mysqli->close();
