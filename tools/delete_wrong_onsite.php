<?php
// delete_wrong_onsite.php
// Usage: php delete_wrong_onsite.php <row_id>
// Deletes a row from hardware_onsite (use with caution)

$id = isset($argv[1]) ? (int)$argv[1] : 2;
$allowed_table = 'hardware_onsite';
$logfile = __DIR__ . '/../logs/debug_entry.txt';

$config = require __DIR__ . '/../config.php';
$mysqli = new mysqli($config['db_host'], $config['db_user'], $config['db_pass'], $config['db_name']);
if ($mysqli->connect_error) {
    echo "DB connect error: " . $mysqli->connect_error . "\n";
    exit(1);
}
$mysqli->set_charset('utf8mb4');

// Show row before deletion
$stmt = $mysqli->prepare("SELECT * FROM `$allowed_table` WHERE id = ? LIMIT 1");
$stmt->bind_param('i', $id);
$stmt->execute();
$result = $stmt->get_result();
$row = $result->fetch_assoc();
$stmt->close();

if (!$row) {
    echo "No row found in $allowed_table with id=$id\n";
    exit(1);
}

echo "Found row in $allowed_table id=$id. Deleting now...\n";

// Delete row
$stmt = $mysqli->prepare("DELETE FROM `$allowed_table` WHERE id = ? LIMIT 1");
$stmt->bind_param('i', $id);
$stmt->execute();
$affected = $stmt->affected_rows;
$stmt->close();

if ($affected > 0) {
    echo "Deleted $affected row(s) from $allowed_table id=$id\n";
    $log = [
        'repair' => 'deleted_wrong_onsite_row',
        'table' => $allowed_table,
        'id' => $id,
        'deleted_at' => date(DATE_ATOM),
        'by' => get_current_user()
    ];
    file_put_contents($logfile, json_encode($log) . PHP_EOL, FILE_APPEND);
} else {
    echo "No rows deleted (affected=0).\n";
}

$mysqli->close();
