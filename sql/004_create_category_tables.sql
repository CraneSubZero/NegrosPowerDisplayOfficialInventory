-- Create tables for each category/subcategory as requested


-- Matches: Status, Item, Serial Number, Assignee, Group, Date Returned, Date Borrowed, Employee ID, Branch, Condition, File
CREATE TABLE IF NOT EXISTS hardware_returned (
  id INT AUTO_INCREMENT PRIMARY KEY,
  status VARCHAR(20) DEFAULT 'RETURNED',
  item VARCHAR(100) DEFAULT NULL,
  serial_number VARCHAR(100) DEFAULT NULL,
  assignee VARCHAR(191) DEFAULT NULL,
  `group` VARCHAR(100) DEFAULT NULL,
  date_returned DATE DEFAULT NULL,
  date_borrowed DATE DEFAULT NULL,
  employee_id VARCHAR(100) DEFAULT NULL,
  branch VARCHAR(100) DEFAULT NULL,
  `condition` VARCHAR(100) DEFAULT NULL,
  file VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- Matches: Status, Item, Serial Number, Assignee, Group, Due Date, Date Borrowed, Employee ID, Branch, Condition, File
CREATE TABLE IF NOT EXISTS hardware_borrowed (
  id INT AUTO_INCREMENT PRIMARY KEY,
  status VARCHAR(20) DEFAULT 'BORROWED',
  item VARCHAR(100) DEFAULT NULL,
  serial_number VARCHAR(100) DEFAULT NULL,
  assignee VARCHAR(191) DEFAULT NULL,
  `group` VARCHAR(100) DEFAULT NULL,
  due_date DATE DEFAULT NULL,
  date_borrowed DATE DEFAULT NULL,
  employee_id VARCHAR(100) DEFAULT NULL,
  branch VARCHAR(100) DEFAULT NULL,
  `condition` VARCHAR(100) DEFAULT NULL,
  file VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- Matches: Status, Item, Serial Number, Assignee, Group, Last Seen, Employee ID, Branch, Condition, File
CREATE TABLE IF NOT EXISTS hardware_onsite (
  id INT AUTO_INCREMENT PRIMARY KEY,
  status VARCHAR(20) DEFAULT 'ONSITE',
  item VARCHAR(100) DEFAULT NULL,
  serial_number VARCHAR(100) DEFAULT NULL,
  assignee VARCHAR(191) DEFAULT NULL,
  `group` VARCHAR(100) DEFAULT NULL,
  last_seen DATE DEFAULT NULL,
  employee_id VARCHAR(100) DEFAULT NULL,
  branch VARCHAR(100) DEFAULT NULL,
  `condition` VARCHAR(100) DEFAULT NULL,
  file VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- Matches: Serial Number, Assignee Name, Expiry, License, Software, Group, Department, Division, Date Issued, File
CREATE TABLE IF NOT EXISTS software_onsite (
  id INT AUTO_INCREMENT PRIMARY KEY,
  serial_number VARCHAR(100) DEFAULT NULL,
  assignee_name VARCHAR(191) DEFAULT NULL,
  expiry DATE DEFAULT NULL,
  license VARCHAR(100) DEFAULT NULL,
  software VARCHAR(100) DEFAULT NULL,
  `group` VARCHAR(100) DEFAULT NULL,
  department VARCHAR(100) DEFAULT NULL,
  division VARCHAR(100) DEFAULT NULL,
  date_issued DATE DEFAULT NULL,
  file VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- Matches: Project Name, Description, Vendor, Group, Department, Division, Contract Date, End Date, File
CREATE TABLE IF NOT EXISTS contracts_onsite (
  id INT AUTO_INCREMENT PRIMARY KEY,
  project_name VARCHAR(191) DEFAULT NULL,
  description VARCHAR(255) DEFAULT NULL,
  vendor VARCHAR(100) DEFAULT NULL,
  `group` VARCHAR(100) DEFAULT NULL,
  department VARCHAR(100) DEFAULT NULL,
  division VARCHAR(100) DEFAULT NULL,
  contract_date DATE DEFAULT NULL,
  end_date DATE DEFAULT NULL,
  file VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
