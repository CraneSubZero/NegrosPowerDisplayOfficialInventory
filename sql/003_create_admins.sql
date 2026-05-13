-- Creates the admins table used for login
USE negrospower2;

CREATE TABLE IF NOT EXISTS admins (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(191) NOT NULL UNIQUE,
  password VARCHAR(255) NOT NULL,
  role VARCHAR(50) NOT NULL DEFAULT 'admin',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Example: to insert an admin manually you can generate a password hash with PHP:
-- php -r "echo password_hash('YourPasswordHere', PASSWORD_DEFAULT);"
-- Then run:
-- INSERT INTO admins (username, password) VALUES ('admin', '<paste-hash-here>');
