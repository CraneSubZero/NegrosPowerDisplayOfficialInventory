<?php
// tools/move_success_from_errors.php
$base = dirname(__DIR__);
$errors = $base . '/logs/errors.log';
$success = $base . '/logs/success.log';
if (!file_exists($errors)){
    echo "errors.log not found\n"; exit;
}
$lines = file($errors, FILE_IGNORE_NEW_LINES);
if ($lines === false){ echo "failed read\n"; exit; }
$keep = [];
$moved = [];
foreach($lines as $ln){
    $trim = trim($ln);
    if ($trim === ''){ $keep[] = $ln; continue; }
    $decoded = json_decode($ln, true);
    if (is_array($decoded) && isset($decoded['ok']) && $decoded['ok'] === true){
        $moved[] = $ln;
    } else {
        $keep[] = $ln;
    }
}
if (count($moved) === 0){ echo "No success entries found in errors.log\n"; exit; }
// backup originals
file_put_contents($errors . '.bak', file_get_contents($errors));
if (file_exists($success)) file_put_contents($success . '.bak', file_get_contents($success));
// append moved to success.log
@file_put_contents($success, implode(PHP_EOL, $moved) . PHP_EOL, FILE_APPEND | LOCK_EX);
// write back errors.log with kept lines
file_put_contents($errors, implode(PHP_EOL, $keep) . (count($keep)? PHP_EOL : ''));
echo "Moved " . count($moved) . " entries to success.log\n";
echo "Backups: {$errors}.bak and {$success}.bak\n";
