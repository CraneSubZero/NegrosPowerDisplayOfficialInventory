USE negrospower2;

-- ====== ITEMS ======
-- Hardware items (avoid duplicates by serial)
INSERT INTO items (category_id, item_type, serial_number, description)
SELECT (SELECT id FROM categories WHERE slug='hardware'), 'LAPTOP', 'SN-10-ANDY', 'Laptop - Andy Carlo Besana'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM items WHERE serial_number='SN-10-ANDY');

INSERT INTO items (category_id, item_type, serial_number, description)
SELECT (SELECT id FROM categories WHERE slug='hardware'), 'LAPTOP', 'SN-11-FIN', 'Laptop - Finance placeholder'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM items WHERE serial_number='SN-11-FIN');

INSERT INTO items (category_id, item_type, serial_number, description)
SELECT (SELECT id FROM categories WHERE slug='hardware'), 'LAPTOP', 'SN-12-IRIS', 'Laptop - IRIS A. NASATAYA'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM items WHERE serial_number='SN-12-IRIS');

-- Software item (exact serial visible in screenshot)
INSERT INTO items (category_id, item_type, serial_number, description)
SELECT (SELECT id FROM categories WHERE slug='software'), 'LICENSE', '575-30362677',
'{"expiry_date":"2028-05-29","license":"575-30362677","software":"AUTOCAD","department":"NDOG","division":"TECHNICAL SERVICES"}'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM items WHERE serial_number='575-30362677');

-- Contract item (use description JSON to store project details)
INSERT INTO items (category_id, item_type, serial_number, description)
SELECT (SELECT id FROM categories WHERE slug='contracts'), 'CONTRACT', NULL,
'{"project_name":"SILAY PLDT","description":"-","vendor":"PLDT","group":"FINANCE","department":"CONTROLLERSHIP","division":"INFORMATION TECHNOLOGY","contract_date":"2024-07-15","end_date":"2025-07-15"}'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM items WHERE item_type='CONTRACT' AND description LIKE "%\"project_name\":\"SILAY PLDT\"%");

-- ====== CLEANUP: remove any existing issued_records for these items (prevents duplicates) ======
DELETE r
FROM issued_records r
JOIN items i ON r.item_id = i.id
WHERE i.serial_number IN ('SN-10-ANDY','SN-11-FIN','SN-12-IRIS','575-30362677')
   OR (i.item_type = 'CONTRACT' AND i.description LIKE '%"project_name":"SILAY PLDT"%');

-- ====== INSERT corrected issued_records matching screenshots ======
-- Hardware: SN-10 -> On-site (Andy Carlo Besana)
INSERT INTO issued_records (item_id, status, assignee_name, group_name, date_issued, date_borrowed, due_date, employee_id, branch, condition_note, file_path)
VALUES (
  (SELECT id FROM items WHERE serial_number='SN-10-ANDY' LIMIT 1),
  'ONSITE',
  'Andy Carlo Besana',
  'NDOG',
  '2025-08-04',
  NULL,
  NULL,
  NULL,
  NULL,
  NULL,
  NULL
);

-- Hardware: SN-11 -> On-site (Finance placeholder; no assignee name in screenshot)
INSERT INTO issued_records (item_id, status, assignee_name, group_name, date_issued, date_borrowed, due_date, employee_id, branch, condition_note, file_path)
VALUES (
  (SELECT id FROM items WHERE serial_number='SN-11-FIN' LIMIT 1),
  'ONSITE',
  NULL,
  'FINANCE',
  NULL,
  NULL,
  NULL,
  NULL,
  NULL,
  NULL,
  NULL
);

-- Hardware: SN-12 -> Issued to IRIS A. NASATAYA (screenshot shows date_issued 2026-01-20 and employee id/branch/condition)
INSERT INTO issued_records (item_id, status, assignee_name, group_name, date_issued, date_borrowed, due_date, employee_id, branch, condition_note, file_path)
VALUES (
  (SELECT id FROM items WHERE serial_number='SN-12-IRIS' LIMIT 1),
  'ISSUED',
  'IRIS A. NASATAYA',
  'OFFICE OF THE PRESIDENT',
  '2026-01-20',
  NULL,
  NULL,
  '04250356',
  'BACOLOD',
  'GOOD',
  NULL
);

-- Software: license item -> On-site, assignee Andy Carlo Besana, with details in item.description
INSERT INTO issued_records (item_id, status, assignee_name, group_name, date_issued, date_borrowed, due_date, employee_id, branch, condition_note, file_path)
VALUES (
  (SELECT id FROM items WHERE serial_number='575-30362677' LIMIT 1),
  'ONSITE',
  'Andy Carlo Besana',
  'NDOG',
  '2025-08-04',
  NULL,
  NULL,
  NULL,
  'HQ',
  NULL,
  NULL
);

-- Contract: SILAY PLDT -> On-site contract row (use description JSON for dates)
INSERT INTO issued_records (item_id, status, assignee_name, group_name, date_issued, date_borrowed, due_date, employee_id, branch, condition_note, file_path)
VALUES (
  (SELECT id FROM items WHERE item_type='CONTRACT' AND description LIKE '%"project_name":"SILAY PLDT"%' LIMIT 1),
  'ONSITE',
  NULL,
  'FINANCE',
  '2024-07-15',
  NULL,
  '2025-07-15',
  NULL,
  NULL,
  NULL,
  NULL
);

-- ====== Simple verification queries you can run after import ======
-- Show the inserted items
SELECT id, category_id, item_type, serial_number, description FROM items
WHERE serial_number IN ('SN-10-ANDY','SN-11-FIN','SN-12-IRIS','575-30362677')
   OR (item_type='CONTRACT' AND description LIKE '%"project_name":"SILAY PLDT"%');

-- Show the new issued_records
SELECT r.id, r.item_id, r.status, r.assignee_name, r.group_name, r.date_issued, r.employee_id, r.branch, r.condition_note
FROM issued_records r
JOIN items i ON r.item_id = i.id
WHERE i.serial_number IN ('SN-10-ANDY','SN-11-FIN','SN-12-IRIS','575-30362677')
   OR (i.item_type='CONTRACT' AND i.description LIKE '%"project_name":"SILAY PLDT"%')
ORDER BY r.date_issued DESC;
