<?php
// inc/error_logger.php
// Simple error/exception logger for admin pages.

function init_admin_error_handler($logFile = null){
    if (!$logFile) $logFile = __DIR__ . '/../logs/errors.log';
    if (!is_dir(dirname($logFile))) @mkdir(dirname($logFile), 0755, true);

    set_error_handler(function($severity, $message, $file, $line) use ($logFile){
        $entry = [
            'type' => 'error',
            'severity' => $severity,
            'message' => $message,
            'file' => $file,
            'line' => $line,
            'time' => date('c'),
            'uri' => $_SERVER['REQUEST_URI'] ?? null,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        ];
        error_log(json_encode($entry) . PHP_EOL, 3, $logFile);
        // Only treat fatal-level errors as unrecoverable for users.
        $fatalLevels = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
        if (in_array($severity, $fatalLevels, true)){
            if (!headers_sent()) http_response_code(500);
            echo "<div style=\"max-width:900px;margin:40px auto;padding:20px;background:#fff;border-radius:8px;border:1px solid #e5e5e5;\">";
            echo "<h2>Something went wrong</h2><p>An internal error occurred. Administrators have been notified.</p>";
            echo "</div>";
            exit;
        }
        // Non-fatal warnings/notices: log and continue without terminating the request.
        return true;
    });

    set_exception_handler(function($ex) use ($logFile){
        $entry = [
            'type' => 'exception',
            'message' => $ex->getMessage(),
            'file' => $ex->getFile(),
            'line' => $ex->getLine(),
            'trace' => $ex->getTraceAsString(),
            'time' => date('c'),
            'uri' => $_SERVER['REQUEST_URI'] ?? null,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        ];
        error_log(json_encode($entry) . PHP_EOL, 3, $logFile);
        http_response_code(500);
        echo "<div style=\"max-width:900px;margin:40px auto;padding:20px;background:#fff;border-radius:8px;border:1px solid #e5e5e5;\">";
        echo "<h2>Something went wrong</h2><p>An internal error occurred. Administrators have been notified.</p>";
        echo "</div>";
        exit;
    });

    // Ensure fatal errors are also logged on shutdown
    register_shutdown_function(function() use ($logFile){
        $err = error_get_last();
        if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])){
            $entry = [
                'type' => 'shutdown',
                'message' => $err['message'],
                'file' => $err['file'],
                'line' => $err['line'],
                'time' => date('c'),
                'uri' => $_SERVER['REQUEST_URI'] ?? null,
                'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            ];
            error_log(json_encode($entry) . PHP_EOL, 3, $logFile);
            // Friendly message
            if (!headers_sent()) http_response_code(500);
            echo "<div style=\"max-width:900px;margin:40px auto;padding:20px;background:#fff;border-radius:8px;border:1px solid #e5e5e5;\">";
            echo "<h2>Something went wrong</h2><p>An internal error occurred. Administrators have been notified.</p>";
            echo "</div>";
        }
    });
}
