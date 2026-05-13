-- Keep only the ISSUED record for IRIS A. NASATAYA (G1ZJG14)
USE negrospower2;

-- Delete all issued_records except the one matching the screenshot
DELETE FROM issued_records
WHERE NOT (
  status = 'ISSUED'
  AND assignee_name = 'IRIS A. NASATAYA'
  AND item_id = (SELECT id FROM items WHERE serial_number = 'G1ZJG14' LIMIT 1)
);

-- If the record does not exist, insert it
INSERT INTO items (category_id, item_type, serial_number, description)
SELECT (SELECT id FROM categories WHERE slug='hardware'), 'LAPTOP', 'G1ZJG14', 'Laptop - IRIS A. NASATAYA'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM items WHERE serial_number='G1ZJG14');

INSERT INTO issued_records (item_id, status, assignee_name, group_name, date_issued, employee_id, branch, condition_note, file_path)
SELECT i.id, 'ISSUED', 'IRIS A. NASATAYA', 'OFFICE OF THE PRESIDENT', '2026-01-20', '04250356', 'BACOLOD', 'GOOD', 'uploads/iris_nasataya_file.pdf'
FROM items i
WHERE i.serial_number = 'G1ZJG14'
  AND NOT EXISTS (
    SELECT 1 FROM issued_records r WHERE r.item_id = i.id AND r.status = 'ISSUED' AND r.assignee_name = 'IRIS A. NASATAYA'
  );

-- Optional: update file_path if you want the 'View File' link to work
-- UPDATE issued_records SET file_path = 'uploads/iris_nasataya_file.pdf' WHERE item_id = (SELECT id FROM items WHERE serial_number = 'G1ZJG14' LIMIT 1);

-- Verification
SELECT * FROM issued_records;
