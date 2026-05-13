<?php
// inc/session.php
// Secure session start and CSRF utilities

// enable runtime error reporting when config debug is enabled
if (file_exists(__DIR__ . '/../config.php')) {
    $cfg = require __DIR__ . '/../config.php';
    if (!empty($cfg['debug'])) {
        ini_set('display_errors', '1');
        ini_set('display_startup_errors', '1');
        error_reporting(E_ALL);
    } else {
        ini_set('display_errors', '0');
        error_reporting(0);
    }
}

if (session_status() == PHP_SESSION_NONE) {
    // nothing here; user should call start_secure_session()
}

// Detect local/private requests where automatic HTTPS enforcement should be skipped
function np_is_local_request(){
    $host = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? '');
    $addr = $_SERVER['REMOTE_ADDR'] ?? '';
    if(!$host) return false;
    // localhost names
    if(stripos($host,'localhost') !== false) return true;
    if($addr === '127.0.0.1' || $addr === '::1') return true;
    // common private network prefixes in host (simple heuristic)
    if(preg_match('/^(?:10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[0-1])\.)/', $host)) return true;
    return false;
}

function start_secure_session(){
    // Configure cookie params before starting session
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    // Enforce HTTPS site-wide unless running on localhost/private network for development
    $skip_enforce = np_is_local_request();
    if(!$secure && !$skip_enforce){
        // attempt a 301 redirect to the HTTPS version of the current URL
        $host = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? '');
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $target = 'https://' . $host . $uri;
        if(!headers_sent()){
            header('Location: ' . $target, true, 301);
            exit;
        }
    }
    $httponly = true;
    // Only attempt to change cookie params when a session is not already active
    if (session_status() !== PHP_SESSION_ACTIVE) {
        // Use SameSite if available (PHP 7.3+ supports array).
        if (PHP_VERSION_ID >= 70300) {
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'domain' => '',
                'secure' => $secure,
                'httponly' => $httponly,
                'samesite' => 'Strict'
            ]);
        } else {
            // Fallback: set cookie params then attempt to set SameSite via header
            session_set_cookie_params(0, '/; samesite=Strict', '', $secure, $httponly);
        }
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }

    // Regenerate occasionally to reduce fixation risk
    if (empty($_SESSION['__init_ts']) || (time() - $_SESSION['__init_ts']) > 1800) {
        session_regenerate_id(true);
        $_SESSION['__init_ts'] = time();
    }

    // When we're on HTTPS, emit HSTS for browsers to remember the site is secure
    if($secure && !headers_sent()){
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains; preload');
    }

    // Add additional security headers (CSP kept slightly permissive to avoid
    // breaking existing inline styles/scripts used by the app). Adjust as you
    // harden the site (move to nonces/hashes) during deployment.
    if(!headers_sent()){
        // Content Security Policy: conservative baseline
        header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline' https:; img-src 'self' data: https:; font-src 'self' data: https:; connect-src 'self' https:; frame-ancestors 'none'; form-action 'self'; base-uri 'self';");
        // Clickjacking protection
        header('X-Frame-Options: DENY');
        // Prevent MIME sniffing
        header('X-Content-Type-Options: nosniff');
        // Referrer policy
        header('Referrer-Policy: strict-origin-when-cross-origin');
        // Permissions policy (feature control)
        header("Permissions-Policy: geolocation=(), microphone=(), camera=()");
    }

    // AFK / inactivity timeout for logged-in users (seconds)
    $afk_timeout = 300; // 5 minutes
    if (!empty($_SESSION['admin'])) {
        if (empty($_SESSION['last_activity'])) {
            $_SESSION['last_activity'] = time();
        } else {
            $inactive = time() - $_SESSION['last_activity'];
            if ($inactive > $afk_timeout) {
                // Determine current script and suppress flash on add/edit pages
                $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
                $suppress_flash = preg_match('/\b(add|edit)\b/i', $script);

                // Prepare a short-lived cookie to carry flash message after session destroy
                $cookie_val = null;
                if (!$suppress_flash) {
                    $flash = ['type' => 'error', 'message' => 'Session expired due to inactivity. Please log in again.'];
                    $cookie_val = base64_encode(json_encode($flash));
                }

                $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

                // Destroy session similar to logout
                $_SESSION = [];
                if (ini_get('session.use_cookies')) {
                    $params = session_get_cookie_params();
                    if (!headers_sent()) {
                        setcookie(session_name(), '', time() - 42000,
                            $params['path'], $params['domain'],
                            $params['secure'], $params['httponly']
                        );
                    } else {
                        // If headers already sent, attempt to clear cookie via JS fallback later
                    }
                }
                session_destroy();
                // If headers are not sent yet, set the flash cookie (unless suppressed) and redirect using header
                if (!headers_sent()) {
                    if (!$suppress_flash && $cookie_val !== null) {
                        setcookie('np_flash', $cookie_val, time() + 60, '/', '', $secure, true);
                    }
                    header('Location: index.php');
                    exit;
                }

                // Headers already sent: emit a small JS/html fallback to set the cookie (unless suppressed) and redirect
                if (!$suppress_flash && $cookie_val !== null) {
                    $js_val = rawurlencode($cookie_val);
                    echo "<script>document.cookie='np_flash=" . $js_val . ";path=/;max-age=60';window.location.href='index.php';</script>";
                } else {
                    echo "<script>window.location.href='index.php';</script>";
                }
                echo "<noscript><meta http-equiv=\"refresh\" content=\"0;url=index.php\"></noscript>";
                exit;
            } else {
                // update last activity timestamp
                $_SESSION['last_activity'] = time();
            }
        }
    }
}

function csrf_token(){
    if (session_status() !== PHP_SESSION_ACTIVE) start_secure_session();
    if (empty($_SESSION['csrf_token'])){
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_input(){
    $t = htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8');
    return "<input type=\"hidden\" name=\"csrf_token\" value=\"$t\">";
}

function verify_csrf($token){
    if (session_status() !== PHP_SESSION_ACTIVE) start_secure_session();
    if (empty($token) || empty($_SESSION['csrf_token'])) return false;
    return hash_equals($_SESSION['csrf_token'], $token);
}

// simple flash messaging helpers
function set_flash($type, $message){
    if (session_status() !== PHP_SESSION_ACTIVE) start_secure_session();
    $_SESSION['__flash'] = ['type'=>$type,'message'=>$message];
}

function get_flash(){
    if (session_status() !== PHP_SESSION_ACTIVE) start_secure_session();
    if(!empty($_SESSION['__flash'])){ $f = $_SESSION['__flash']; unset($_SESSION['__flash']); return $f; }
    // If there is no session flash, check for a short-lived cookie carrying flash data
    if (!empty($_COOKIE['np_flash'])) {
        $raw = $_COOKIE['np_flash'];
        // clear cookie immediately
        setcookie('np_flash', '', time() - 3600, '/');
        $decoded = json_decode(base64_decode($raw), true);
        if (is_array($decoded) && isset($decoded['type']) && isset($decoded['message'])) {
            return $decoded;
        }
    }
    return null;
}

// Safe escaping helper shared across templates.
// Coerces null to empty string, encodes arrays as JSON, and ensures
// `htmlspecialchars` is always called with a string and proper flags.
function esc($val){
    if (is_array($val)) {
        return htmlspecialchars(json_encode($val), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
    return htmlspecialchars((string)($val ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Backwards-compatible alias used throughout the codebase.
function h($v){ return esc($v); }
