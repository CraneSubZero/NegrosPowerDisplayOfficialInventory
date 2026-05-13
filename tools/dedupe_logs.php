<?php
// tools/dedupe_logs.php
// Remove consecutive duplicate lines from log files passed in the array below.
$cwd = dirname(__DIR__);
$logs = [
    $cwd . '/logs/errors.log',
    $cwd . '/logs/success.log',
];
foreach ($logs as $path){
    if (!file_exists($path)) continue;
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) continue;
    $out = [];
    $prev = null;
    foreach ($lines as $ln){
        // keep blank lines as separators
        if (trim($ln) === ''){ $out[] = $ln; $prev = null; continue; }
        if ($ln === $prev) continue; // skip consecutive duplicate
        $out[] = $ln;
        $prev = $ln;
    }
    // write back only if changed
    $new = implode(PHP_EOL, $out) . (count($out) ? PHP_EOL : '');
    if ($new !== file_get_contents($path)){
        file_put_contents($path . '.bak', file_get_contents($path));
        file_put_contents($path, $new);
        echo "Deduped: {$path}\n";
    } else {
        echo "No changes: {$path}\n";
    }
}
echo "Done. Backups (if any) at *.bak\n";
