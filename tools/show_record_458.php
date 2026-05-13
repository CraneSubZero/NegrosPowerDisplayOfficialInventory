<?php
// tools/show_record_458.php
$cfg = require __DIR__ . '/../config.php';
$mysqli = new mysqli($cfg['db_host'], $cfg['db_user'], $cfg['db_pass'], $cfg['db_name']);
if ($mysqli->connect_errno) {
    fwrite(STDERR, "Connect failed: " . $mysqli->connect_error . "\n");
    exit(1);
}
$id = 458;
$q = "SELECT id, file_path, file, assignee_name, item_description FROM issued_records WHERE id = " . intval($id) . " LIMIT 1";
$r = $mysqli->query($q);
if ($r && $r->num_rows) {
    $row = $r->fetch_assoc();
    echo "issued_records: " . json_encode($row) . "\n";
} else {
    echo "No issued_records row with id=$id\n";
}
// Also check hardware_*/software_*/contracts tables for file fields matching this id if present
$tables = ['hardware_onsite','hardware_borrowed','hardware_returned','software_onsite','contracts_onsite'];
foreach ($tables as $t) {
    $q2 = "SELECT * FROM `" . $mysqli->real_escape_string($t) . "` WHERE id = " . intval($id) . " LIMIT 1";
    $r2 = $mysqli->query($q2);
    if ($r2 && $r2->num_rows) {
        echo "$t: " . json_encode($r2->fetch_assoc()) . "\n";
    }
}
$mysqli->close();
