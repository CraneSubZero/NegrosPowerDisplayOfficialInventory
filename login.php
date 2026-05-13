<?php
require_once __DIR__ . '/inc/session.php';
start_secure_session();

// initialize app error handler for clearer logging on this page
require_once __DIR__ . '/inc/error_logger.php';
init_admin_error_handler();

// use central config
$cfg = require __DIR__ . '/config.php';
$db_host = $cfg['db_host'];
$db_user = $cfg['db_user'];
$db_pass = $cfg['db_pass'];
$db_name = $cfg['db_name'];

function redirect_with_error($msg = ''){
    $loc = 'index.php';
    if($msg) $loc .= '?error=' . urlencode($msg);
    header('Location: ' . $loc);
    exit;
}

if($_SERVER['REQUEST_METHOD'] !== 'POST'){
    // Log unexpected method and redirect silently
    error_log(json_encode([
        "type" => "auth",
        "message" => "login endpoint used with non-POST method",
        "method" => $_SERVER['REQUEST_METHOD'] ?? '',
        "ip" => $_SERVER['REMOTE_ADDR'] ?? '',
        "time" => date('c'),
        "file" => __FILE__
    ]) . PHP_EOL, 3, __DIR__ . '/logs/errors.log');
    redirect_with_error();
}

// Verify CSRF token
$posted_token = isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
if(!verify_csrf($posted_token)){
    // Log CSRF failures for investigation, but don't expose details to user
    error_log(json_encode([
        "type" => "csrf",
        "message" => "CSRF verification failed on login",
        "method" => $_SERVER['REQUEST_METHOD'] ?? '',
        "ip" => $_SERVER['REMOTE_ADDR'] ?? '',
        "posted_csrf_present" => ($posted_token !== ''),
        "time" => date('c'),
        "file" => __FILE__
    ]) . PHP_EOL, 3, __DIR__ . '/logs/errors.log');
    // On CSRF failure, avoid showing details to the user
    redirect_with_error();
}

$username = isset($_POST['username']) ? trim($_POST['username']) : '';
$password = isset($_POST['password']) ? $_POST['password'] : '';

if(!$username || !$password){
    redirect_with_error('Missing credentials');
}

// Simple rate-limiting and account lockout using a JSON file in logs/
$locks_file = __DIR__ . '/logs/login_locks.json';
$locks = [];
if(file_exists($locks_file)){
    $j = @file_get_contents($locks_file);
    $locks = $j ? @json_decode($j, true) ?? [] : [];
}
if(!is_array($locks)) $locks = [];

// Determine client IP (respect X-Forwarded-For when behind a proxy)
$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
if(!empty($_SERVER['HTTP_X_FORWARDED_FOR'])){
    $xff = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
    $first = trim($xff[0]);
    if($first !== '') $ip = $first;
}

// Ensure structure for ip locks
if(empty($locks['ip']) || !is_array($locks['ip'])) $locks['ip'] = [];

// per-username lock check
if(!empty($locks[$username]['locked_until']) && $locks[$username]['locked_until'] > time()){
    redirect_with_error('Account temporarily locked. Try again later.');
}

// per-IP lock check (block IP-wide abuse)
if(!empty($locks['ip'][$ip]['locked_until']) && $locks['ip'][$ip]['locked_until'] > time()){
    redirect_with_error('Account temporarily locked. Try again later.');
}

$conn = new mysqli($db_host, $db_user, $db_pass, $db_name);
if($conn->connect_error){
    redirect_with_error('DB connection error');
}

// Fetch password only (role column may not exist yet in older DBs)
$stmt = $conn->prepare('SELECT password FROM admins WHERE username = ? LIMIT 1');
if($stmt === false){
    error_log(json_encode(["type"=>"db","message"=>$conn->error,"time"=>date('c'),"file"=>__FILE__]) . PHP_EOL, 3, __DIR__ . '/logs/errors.log');
    redirect_with_error('Internal server error');
}
$stmt->bind_param('s', $username);
$stmt->execute();
$stmt->store_result();
if($stmt->num_rows === 0){
    $stmt->close();
    $conn->close();
    redirect_with_error('Invalid username or password');
}
$stmt->bind_result($hash);
$stmt->fetch();
$stmt->close();

if(password_verify($password, $hash)){
    // regenerate session id on successful login
    session_regenerate_id(true);
    $_SESSION['admin'] = $username;
    // attempt to read role column if it exists; default to 'admin'
    $_SESSION['role'] = 'admin';
    $colChk = $conn->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'role'");
    if($colChk){
        $colChk->bind_param('s', $db_name);
        $colChk->execute();
        $colChk->bind_result($colcnt);
        if($colChk->fetch() && $colcnt){
            $colChk->close();
            $rstmt = $conn->prepare('SELECT role FROM admins WHERE username = ? LIMIT 1');
            if($rstmt){
                $rstmt->bind_param('s', $username);
                $rstmt->execute();
                $rstmt->bind_result($dbrole);
                if($rstmt->fetch() && !empty($dbrole)) $_SESSION['role'] = $dbrole;
                $rstmt->close();
            }
        } else {
            if($colChk) $colChk->close();
        }
    }
    // clear lock entry for this username
    if(isset($locks[$username])){ unset($locks[$username]); }
    // clear ip-level record for this client
    if(isset($locks['ip'][$ip])){ unset($locks['ip'][$ip]); }
    // persist changes
    @file_put_contents($locks_file, json_encode($locks), LOCK_EX);
    set_flash('success','Account logged in successfully.');
    header('Location: dashboard.php');
    exit;
} else {
    // record failed attempt for username
    $now = time();
    $rec = isset($locks[$username]) && is_array($locks[$username]) ? $locks[$username] : ['fails'=>[], 'locked_until'=>0];
    // keep recent failures only (window 15 minutes)
    $rec['fails'] = array_values(array_filter(array_merge($rec['fails'], [$now]), function($t) use ($now){ return ($now - $t) <= 900; }));
    // if 5 or more failures within window, lock account for 15 minutes
    if(count($rec['fails']) >= 5){ $rec['locked_until'] = $now + 900; $rec['fails'] = []; }
    $locks[$username] = $rec;

    // Update IP-level record
    $ipRec = isset($locks['ip'][$ip]) && is_array($locks['ip'][$ip]) ? $locks['ip'][$ip] : ['fails'=>[], 'locked_until'=>0];
    // keep recent failures only (window 1 hour)
    $ipRec['fails'] = array_values(array_filter(array_merge($ipRec['fails'], [$now]), function($t) use ($now){ return ($now - $t) <= 3600; }));
    // progressive IP lock thresholds: 10 fails -> 15min, 20 fails -> 1hr
    if(count($ipRec['fails']) >= 20){ $ipRec['locked_until'] = $now + 3600; $ipRec['fails'] = []; }
    else if(count($ipRec['fails']) >= 10){ $ipRec['locked_until'] = $now + 900; $ipRec['fails'] = []; }
    $locks['ip'][$ip] = $ipRec;

    // persist locks atomically
    @file_put_contents($locks_file, json_encode($locks), LOCK_EX);

    // Add a small delay proportional to recent failures to slow automated attempts
    $totalFails = max(count($rec['fails']), count($ipRec['fails']));
    $delayMs = min(2000, 150 * $totalFails + rand(0,150));
    if($delayMs > 0){ usleep($delayMs * 1000); }

    $conn->close();
    redirect_with_error('Invalid username or password');
}

?>
