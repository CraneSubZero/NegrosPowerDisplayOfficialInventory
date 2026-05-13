-- Creates tables for inventory: categories, items, and issued_records
-- Run as a user that can create databases/tables

CREATE DATABASE IF NOT EXISTS negrospower2;
USE negrospower2;

-- categories (simple lookup)
CREATE TABLE IF NOT EXISTS categories (
  id INT AUTO_INCREMENT PRIMARY KEY,
  slug VARCHAR(50) NOT NULL UNIQUE,
  title VARCHAR(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- items: master inventory entries
CREATE TABLE IF NOT EXISTS items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  category_id INT NOT NULL,
  item_type VARCHAR(100) NOT NULL,
  serial_number VARCHAR(100) DEFAULT NULL,
  description TEXT DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- issued_records: one row per issuance/loan activity
CREATE TABLE IF NOT EXISTS issued_records (
  id INT AUTO_INCREMENT PRIMARY KEY,
  item_id INT NOT NULL,
  status ENUM('ISSUED','RETURNED','BORROWED','ONSITE') NOT NULL DEFAULT 'ISSUED',
  assignee_name VARCHAR(191) DEFAULT NULL,
  group_name VARCHAR(100) DEFAULT NULL,
  date_issued DATE DEFAULT NULL,
  date_borrowed DATE DEFAULT NULL,
  due_date DATE DEFAULT NULL,
  employee_id VARCHAR(100) DEFAULT NULL,
  branch VARCHAR(100) DEFAULT NULL,
  condition_note VARCHAR(200) DEFAULT NULL,
  file_path VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- basic indexes for faster filtering
CREATE INDEX idx_issued_status ON issued_records(status);
CREATE INDEX idx_issued_item ON issued_records(item_id);
CREATE INDEX idx_items_serial ON items(serial_number);

-- Populate categories if empty
INSERT INTO categories (slug, title)
SELECT 'hardware', 'Hardware' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM categories WHERE slug='hardware');
INSERT INTO categories (slug, title)
SELECT 'software', 'Software' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM categories WHERE slug='software');
INSERT INTO categories (slug, title)
SELECT 'contracts', 'Contracts' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM categories WHERE slug='contracts');
