<?php
require_once __DIR__ . '/inc/session.php';
start_secure_session();
if(!isset($_SESSION['admin'])){
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/inc/error_logger.php';
init_admin_error_handler();

$cfg = require __DIR__ . '/config.php';
$db_host = $cfg['db_host'];
$db_user = $cfg['db_user'];
$db_pass = $cfg['db_pass'];
$db_name = $cfg['db_name'];

$conn = new mysqli($db_host, $db_user, $db_pass, $db_name);
if($conn->connect_error){
    die('DB connection error');
}

$action = isset($_POST['action']) ? $_POST['action'] : '';

// verify CSRF token for all mutating actions
$posted = isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
if(!verify_csrf($posted)){
    header('Location: admin.php?error=' . urlencode('Invalid CSRF token')); exit;
}

// role-based authorization: only full 'admin' may perform add/delete operations
$session_role = isset($_SESSION['role']) ? $_SESSION['role'] : 'admin';
if(in_array($action, ['add','delete'], true) && $session_role !== 'admin'){
    header('Location: admin.php?error=' . urlencode('Not authorized')); exit;
}

if($action === 'add'){
    $username = isset($_POST['username']) ? trim($_POST['username']) : '';
    $password = isset($_POST['password']) ? $_POST['password'] : '';
    $confirm = isset($_POST['confirm_password']) ? $_POST['confirm_password'] : '';
    $role = isset($_POST['role']) ? trim($_POST['role']) : 'admin';
    if(!$username || !$password){
        header('Location: admin.php?error=' . urlencode('Missing username or password')); exit;
    }
    if($password !== $confirm){
        header('Location: admin.php?error=' . urlencode('Passwords do not match')); exit;
    }

    $allowed = ['admin','inventory_manager'];
    if(!in_array($role, $allowed, true)) $role = 'inventory_manager';
    $hash = password_hash($password, PASSWORD_DEFAULT);
    // Insert differently depending on whether `role` column exists in the DB
    $colChk = $conn->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'role'");
    $hasRoleCol = false;
    if($colChk){
        $colChk->bind_param('s', $db_name);
        $colChk->execute();
        $colChk->bind_result($colcnt);
        if($colChk->fetch() && $colcnt) $hasRoleCol = true;
        $colChk->close();
    }
    if($hasRoleCol){
        $stmt = $conn->prepare('INSERT INTO admins (username, password, role) VALUES (?, ?, ?)');
        $stmt->bind_param('sss', $username, $hash, $role);
    } else {
        $stmt = $conn->prepare('INSERT INTO admins (username, password) VALUES (?, ?)');
        $stmt->bind_param('ss', $username, $hash);
    }
    $ok = $stmt->execute();
    if(!$ok){
        $err = $stmt->error;
        $stmt->close();
        header('Location: admin.php?error=' . urlencode('Insert failed: ' . $err)); exit;
    }
    $stmt->close();
    header('Location: admin.php?msg=' . urlencode('Admin added')); exit;
}

if($action === 'delete'){
    $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    if(!$id){ header('Location: admin.php?error=' . urlencode('Invalid id')); exit; }

    // don't allow deleting the currently-logged-in admin by id check
    $stmt = $conn->prepare('SELECT username FROM admins WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->bind_result($usernameToDelete);
    if($stmt->fetch()){
        if($usernameToDelete === $_SESSION['admin']){
            $stmt->close();
            header('Location: admin.php?error=' . urlencode('Cannot delete the currently logged-in admin')); exit;
        }
    }
    $stmt->close();

    $stmt = $conn->prepare('DELETE FROM admins WHERE id = ?');
    $stmt->bind_param('i', $id);
    $ok = $stmt->execute();
    $stmt->close();
    if(!$ok){ header('Location: admin.php?error=' . urlencode('Delete failed')); exit; }
    header('Location: admin.php?msg=' . urlencode('Admin deleted')); exit;
}

if($action === 'change_self_pw'){
    $current = isset($_POST['current_password']) ? $_POST['current_password'] : '';
    $new = isset($_POST['new_password']) ? $_POST['new_password'] : '';
    if(!$current || !$new){ header('Location: admin.php'); exit; }

    $stmt = $conn->prepare('SELECT password FROM admins WHERE username = ? LIMIT 1');
    $stmt->bind_param('s', $_SESSION['admin']);
    $stmt->execute();
    $stmt->bind_result($hash);
    if($stmt->fetch()){
        $stmt->close();
        if(password_verify($current, $hash)){
            $newHash = password_hash($new, PASSWORD_DEFAULT);
            $upd = $conn->prepare('UPDATE admins SET password = ? WHERE username = ?');
            $upd->bind_param('ss', $newHash, $_SESSION['admin']);
            $ok = $upd->execute();
            $upd->close();
            if($ok){ header('Location: admin.php?msg=' . urlencode('Password changed')); exit; }
            header('Location: admin.php?error=' . urlencode('Update failed')); exit;
        }
    }
    $stmt->close();
    header('Location: admin.php?error=' . urlencode('Current password is incorrect')); exit;
}

header('Location: admin.php');
