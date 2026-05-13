USE negrospower2;

-- Add a couple of additional hardware items for different status samples
INSERT INTO items (category_id, item_type, serial_number, description)
VALUES
((SELECT id FROM categories WHERE slug='hardware'), 'MONITOR', 'MNTR-001', '24in Monitor - returned sample'),
((SELECT id FROM categories WHERE slug='hardware'), 'KEYBOARD', 'KB-102', 'Mechanical Keyboard - borrowed sample'),
((SELECT id FROM categories WHERE slug='hardware'), 'PRINTER', 'PRN-77', 'Printer - onsite sample');

-- Insert sample issued_records with RETURNED, BORROWED, and ONSITE statuses
INSERT INTO issued_records (item_id, status, assignee_name, group_name, date_issued, date_borrowed, due_date, employee_id, branch, condition_note)
VALUES
((SELECT id FROM items WHERE serial_number='MNTR-001' LIMIT 1), 'RETURNED', 'ALICE M', 'CESRA', '2024-10-01', '2024-09-01', NULL, 'E010', 'MURCIA', 'Good'),
((SELECT id FROM items WHERE serial_number='KB-102' LIMIT 1), 'BORROWED', 'BOB K', 'NDOG', NULL, '2025-01-15', '2025-02-15', 'E011', 'SILAY', 'Good'),
((SELECT id FROM items WHERE serial_number='PRN-77' LIMIT 1), 'ONSITE', 'IT DEP', 'OFFICE OF THE PRESIDENT', NULL, NULL, NULL, NULL, 'HQ', 'Located at HQ');

-- Verify entries
SELECT r.id, i.item_type, i.serial_number, r.status, r.assignee_name, r.group_name FROM issued_records r JOIN items i ON r.item_id=i.id WHERE r.status IN ('RETURNED','BORROWED','ONSITE') ORDER BY r.created_at DESC;
