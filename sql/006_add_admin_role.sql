-- Add role column to admins table
USE negrospower2;

ALTER TABLE admins
  ADD COLUMN role VARCHAR(50) NOT NULL DEFAULT 'admin';

-- After running this migration, existing admin accounts will have role 'admin'.
-- To make an existing user an inventory manager, run:
-- UPDATE admins SET role = 'inventory_manager' WHERE username = 'someuser';
