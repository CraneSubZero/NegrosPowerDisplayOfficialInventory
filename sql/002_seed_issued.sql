USE negrospower2;

-- Insert example items (matching the screenshot: laptops etc)
INSERT INTO items (category_id, item_type, serial_number, description)
VALUES
((SELECT id FROM categories WHERE slug='hardware'), 'LAPTOP', 'JPLJG14', 'Laptop - issued to John J.'),
((SELECT id FROM categories WHERE slug='hardware'), 'LAPTOP', 'G3ZJG14', 'Laptop - issued to Jelene R.'),
((SELECT id FROM categories WHERE slug='hardware'), 'LAPTOP', '6GMXT44', 'Laptop - issued to Ma. Trixie'),
((SELECT id FROM categories WHERE slug='hardware'), 'LAPTOP', '4XLJ614', 'Laptop - issued to Dwight P.'),
((SELECT id FROM categories WHERE slug='hardware'), 'LAPTOP', 'BTGXT44', 'Laptop - issued to Adrian J.'),
((SELECT id FROM categories WHERE slug='software'), 'LICENSE', NULL, 'On-site software license');

-- Insert issued records (sample rows)
INSERT INTO issued_records (item_id, status, assignee_name, group_name, date_issued, date_borrowed, due_date, employee_id, branch, condition_note)
VALUES
((SELECT id FROM items WHERE serial_number='JPLJG14' LIMIT 1), 'ISSUED', 'JOHN JAPH', 'CESRA', '2025-05-05', NULL, NULL, 'E001', 'Main', 'Good'),
((SELECT id FROM items WHERE serial_number='G3ZJG14' LIMIT 1), 'ISSUED', 'JELENE RO', 'CUSTO', '2025-04-02', NULL, NULL, 'E002', 'Main', 'Good'),
((SELECT id FROM items WHERE serial_number='6GMXT44' LIMIT 1), 'ISSUED', 'MA. TRIXIE', 'NDOG', '2025-03-10', NULL, NULL, 'E003', 'Main', 'Good'),
((SELECT id FROM items WHERE serial_number='4XLJ614' LIMIT 1), 'ISSUED', 'DWIGHT PA', 'NDOG', '2024-07-16', NULL, NULL, 'E004', 'Main', 'Good'),
((SELECT id FROM items WHERE serial_number='BTGXT44' LIMIT 1), 'ISSUED', 'ADRIAN JOI', 'FINANC', '2024-11-08', NULL, NULL, 'E005', 'Main', 'Good'),
((SELECT id FROM items WHERE item_type='LICENSE' LIMIT 1), 'ONSITE', 'IT DEP', NULL, '2024-01-01', NULL, NULL, NULL, 'HQ', 'License active');

-- Simple query to verify issued items (useful for testing)
SELECT i.id AS item_id, i.item_type, i.serial_number, r.status, r.assignee_name, r.group_name, r.date_issued
FROM issued_records r
JOIN items i ON r.item_id = i.id
ORDER BY r.date_issued DESC;
