<?php
// tools/insert_admin.php - insert admin user (for local dev)
// Supports two modes:
//  - CLI: php tools/insert_admin.php <username> <password>
//  - Web: visit tools/insert_admin.php?username=...&password=...&token=...
// Web mode requires a one-time token created in this folder (see output).

$db_host = 'localhost';
$db_user = 'root';
$db_pass = '';
$db_name = 'negrospower2';

$token_file = __DIR__ . '/.insert_admin_token';

function ensure_token(){
    global $token_file;
    if(file_exists($token_file)){
        return trim(file_get_contents($token_file));
    }
    $token = bin2hex(random_bytes(16));
    file_put_contents($token_file, $token);
    return $token;
}

$mode = php_sapi_name() === 'cli' ? 'cli' : 'web';
$username = '';
$password = '';

if($mode === 'cli'){
    global $argv;
    if(!isset($argv[1]) || !isset($argv[2])){
        echo "Usage: php tools/insert_admin.php <username> <password>\n";
        exit(1);
    }
    $username = $argv[1];
    $password = $argv[2];
} else {
    if(!isset($_GET['username']) || !isset($_GET['password'])){
        $token = ensure_token();
        echo "Missing parameters. To insert via web, call this URL with username, password and token.\n";
        echo "One-time token saved to: $token_file\n";
        echo "Token: $token\n";
        echo "Example: tools/insert_admin.php?username=admin&password=Pass123&token=$token\n";
        exit(1);
    }
    if(!isset($_GET['token'])){
        echo "Missing token. Call the script with the token parameter.\n";
        exit(1);
    }
    $saved = file_exists($token_file) ? trim(file_get_contents($token_file)) : '';
    if(!hash_equals($saved, $_GET['token'])){
        echo "Invalid token.\n";
        exit(1);
    }
    // consume token so it cannot be reused
    @unlink($token_file);
    $username = $_GET['username'];
    $password = $_GET['password'];
}

if(!$username || !$password){
    echo "Empty username or password provided.\n";
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);

$mysqli = new mysqli($db_host, $db_user, $db_pass, $db_name);
if($mysqli->connect_error){
    echo "CONNECT_ERR: " . $mysqli->connect_error . "\n";
    exit(1);
}

// ensure table exists
$res = $mysqli->query("SHOW TABLES LIKE 'admins'");
if(!$res || $res->num_rows === 0){
    echo "NO_TABLE\n";
    exit(2);
}

$stmt = $mysqli->prepare('INSERT INTO admins (username, password) VALUES (?, ?)');
if($stmt === false){
    echo "PREPARE_ERR: " . $mysqli->error . "\n";
    exit(3);
}
$stmt->bind_param('ss', $username, $hash);
$ok = $stmt->execute();
if(!$ok){
    // if duplicate key, treat as OK
    if(stripos($stmt->error, 'Duplicate') !== false){
        echo "EXISTS\n"; exit(0);
    }
    echo "EXEC_ERR: " . $stmt->error . "\n";
    exit(4);
}
echo "INSERTED\n";
exit(0);
?>