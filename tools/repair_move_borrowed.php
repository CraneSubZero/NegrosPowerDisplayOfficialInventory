<?php
// repair_move_borrowed.php
// Usage: php repair_move_borrowed.php <orig_id>
// Moves a misapplied hardware update (logged in logs/debug_entry.txt) into hardware_borrowed.

$orig_id = isset($argv[1]) ? (int)$argv[1] : 2;
$expected_table = 'hardware_borrowed';
$logfile = __DIR__ . '/../logs/debug_entry.txt';

if (!file_exists($logfile)) {
    echo "Log file not found: $logfile\n";
    exit(1);
}

// Load DB config
$config = require __DIR__ . '/../config.php';
$mysqli = new mysqli($config['db_host'], $config['db_user'], $config['db_pass'], $config['db_name']);
if ($mysqli->connect_error) {
    echo "DB connect error: " . $mysqli->connect_error . "\n";
    exit(1);
}
$mysqli->set_charset('utf8mb4');

// Ensure issued_record_id column exists on hardware tables
$hw_tables = ['hardware_onsite','hardware_borrowed','hardware_returned'];
foreach ($hw_tables as $t) {
    $res = $mysqli->query("SHOW COLUMNS FROM `$t` LIKE 'issued_record_id'");
    if ($res && $res->num_rows === 0) {
        $sql = "ALTER TABLE `$t` ADD COLUMN issued_record_id INT DEFAULT NULL, ADD INDEX (issued_record_id)";
        $mysqli->query($sql);
    }
}

// Read log lines and find latest hardware_update for orig_id
$lines = file($logfile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
if (!$lines) {
    echo "No log lines found.\n";
    exit(1);
}

$found = null;
for ($i = count($lines) - 1; $i >= 0; $i--) {
    $line = trim($lines[$i]);
    if ($line === '') continue;
    $json = json_decode($line, true);
    if (!$json) continue;
    // Expect an object where numeric key 0 is the action name OR an assoc with '0' element as action
    $action = isset($json[0]) ? $json[0] : (isset($json['action']) ? $json['action'] : null);
    if ($action === 'hardware_update' && isset($json['orig_id']) && (int)$json['orig_id'] === $orig_id) {
        $found = $json;
        break;
    }
}

if (!$found) {
    echo "No hardware_update entry found in logs for orig_id=$orig_id\n";
    exit(1);
}

$vals = isset($found['vals']) ? $found['vals'] : [];
$wrong_table = isset($found['table']) ? $found['table'] : null;
$wrong_row_id = isset($found['id']) ? (int)$found['id'] : null;

echo "Found hardware_update: table={$wrong_table}, id={$wrong_row_id}\n";

// Determine issued_records id. We'll assume the user-edited orig_id corresponds to issued_records.id
$issued_id = $orig_id;
$stmt = $mysqli->prepare('SELECT id FROM issued_records WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $issued_id);
$stmt->execute();
$stmt->store_result();
if ($stmt->num_rows === 0) {
    echo "Warning: issued_records id={$issued_id} not found. Proceeding anyway, will set issued_record_id={$issued_id}.\n";
}
$stmt->close();

// Map vals keys to hardware_borrowed columns
$cols = [
    'status','item','serial_number','assignee','group','due_date','date_borrowed','employee_id','branch','condition','file'
];
$insertCols = [];
$insertVals = [];
$types = '';
$params = [];
foreach ($cols as $c) {
    if (array_key_exists($c, $vals)) {
        $insertCols[] = "`$c`";
        $insertVals[] = $vals[$c];
        $types .= 's';
        $params[] = $vals[$c];
    }
}
// always set issued_record_id
$insertCols[] = 'issued_record_id';
$insertVals[] = $issued_id;
$types .= 'i';
$params[] = $issued_id;

// Check if hardware_borrowed already has a row with issued_record_id
$select = $mysqli->prepare("SELECT id FROM `$expected_table` WHERE issued_record_id = ? LIMIT 1");
$select->bind_param('i', $issued_id);
$select->execute();
$select->store_result();
$existing_id = null;
if ($select->num_rows > 0) {
    $select->bind_result($existing_id);
    $select->fetch();
}
$select->close();

if ($existing_id) {
    // Build UPDATE
    $updatePairs = [];
    $updateParams = [];
    $updateTypes = '';
    foreach ($insertCols as $idx => $col) {
        if ($col === 'issued_record_id') continue; // keep it
        $updatePairs[] = "$col = ?";
        $updateParams[] = $insertVals[$idx];
        $updateTypes .= 's';
    }
    $updateTypes .= 'i';
    $updateParams[] = $issued_id; // WHERE issued_record_id = ?

    $sql = "UPDATE `$expected_table` SET " . implode(', ', $updatePairs) . " WHERE issued_record_id = ? LIMIT 1";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param($updateTypes, ...$updateParams);
    $stmt->execute();
    echo "Updated existing $expected_table id=$existing_id, affected={$stmt->affected_rows}\n";
    $stmt->close();
} else {
    // Insert new row
    $cols_sql = implode(', ', $insertCols);
    $placeholders = implode(', ', array_fill(0, count($insertCols), '?'));
    $sql = "INSERT INTO `$expected_table` ($cols_sql, created_at) VALUES ($placeholders, NOW())";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $new_id = $stmt->insert_id;
    echo "Inserted new row into $expected_table id=$new_id, affected={$stmt->affected_rows}\n";
    $stmt->close();
}

// Optionally clear issued_record_id on wrong row to avoid duplicate association
if ($wrong_table && $wrong_row_id) {
    $sql = "UPDATE `$wrong_table` SET issued_record_id = NULL WHERE id = ? LIMIT 1";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param('i', $wrong_row_id);
    $stmt->execute();
    echo "Cleared issued_record_id on $wrong_table id=$wrong_row_id, affected={$stmt->affected_rows}\n";
    $stmt->close();
}

// Add a short log entry to debug_entry.txt about the repair
$repairLog = [
    'repair' => 'move_to_borrowed',
    'orig_id' => $orig_id,
    'from_table' => $wrong_table,
    'from_row_id' => $wrong_row_id,
    'to_table' => $expected_table,
    'issued_record_id' => $issued_id,
    'time' => date(DATE_ATOM)
];
file_put_contents($logfile, json_encode($repairLog) . PHP_EOL, FILE_APPEND);

$mysqli->close();
echo "Done.\n";
