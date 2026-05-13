
<?php
// create_db.php
// Run this once (visit in browser) to create the database and an admin user.

$cfg = require __DIR__ . '/config.php';
$db_host = $cfg['db_host'];
$db_user = $cfg['db_user'];
$db_pass = $cfg['db_pass'];
$db_name = $cfg['db_name'];

$admin_user = 'admin';
$admin_pass = 'Admin@2026!'; // default admin password (you can change this below)

// Connect to MySQL server (no DB yet)
$conn = new mysqli($db_host, $db_user, $db_pass);
if ($conn->connect_error) {
    die('Connection failed: ' . $conn->connect_error);
}

// Create database
$sql = "CREATE DATABASE IF NOT EXISTS `" . $conn->real_escape_string($db_name) . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci";
if (!$conn->query($sql)) {
    die('Database creation failed: ' . $conn->error);
}

$conn->select_db($db_name);

// Create admins table
$sql = "CREATE TABLE IF NOT EXISTS `admins` (
  `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `username` VARCHAR(100) NOT NULL UNIQUE,
  `password` VARCHAR(255) NOT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

if (!$conn->query($sql)) {
    die('Table creation failed: ' . $conn->error);
}

// Insert or update admin user
$hash = password_hash($admin_pass, PASSWORD_DEFAULT);
$stmt = $conn->prepare("INSERT INTO admins (username, password) VALUES (?, ?) ON DUPLICATE KEY UPDATE password = VALUES(password)");
$stmt->bind_param('ss', $admin_user, $hash);
$stmt->execute();

echo "<h2>Setup complete</h2>";
echo "<p>Database <strong>" . htmlspecialchars($db_name) . "</strong> created (if not existed).</p>";
echo "<p>Admin user created/updated.</p>";
echo "<p><strong>Username:</strong> " . htmlspecialchars($admin_user) . "</p>";
echo "<p><strong>Password:</strong> " . htmlspecialchars($admin_pass) . "</p>";
echo "<p>Important: delete <code>create_db.php</code> after running it to keep this installation secure.</p>";

$stmt->close();
$conn->close();

?>
