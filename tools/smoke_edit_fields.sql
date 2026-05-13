-- Create test data: item, issued_record, hardware_returned linked via issued_record_id
SET @cat = (SELECT id FROM categories WHERE slug='hardware' LIMIT 1);
INSERT INTO items (category_id, item_type, serial_number, description) VALUES (@cat, 'SMOKE_ITEM', 'SMOKE_SN_EDIT', '{"host_name":"","model":"","brand":"","mouse_sn":"","adapter_sn":"","department":"TESTDEPT","division":"TESTDIV","position":""}');
SET @item = LAST_INSERT_ID();
INSERT INTO issued_records (item_id, status, assignee_name, group_name, date_issued, file_path) VALUES (@item, 'RETURNED', 'SMOKE_INIT', 'SMOKE_GROUP', CURDATE(), NULL);
SET @issued = LAST_INSERT_ID();
INSERT INTO hardware_returned (`status`,`item`,`serial_number`,`assignee`,`group`,`date_returned`,`employee_id`,`branch`,`condition`,`file`,`created_at`,`issued_record_id`,`date_issued`) VALUES ('RETURNED','SMOKE_ITEM','SMOKE_SN_EDIT','SMOKE_INIT','SMOKE_GROUP',CURDATE(),'EID_SMOKE','SMOKE_BRANCH','GOOD',NULL,NOW(),@issued,CURDATE());
SET @hwid = LAST_INSERT_ID();

-- Verify initial values
SELECT 'INIT' AS stage, @item as item_id, @issued as issued_id, @hwid as hw_id;
SELECT 'hardware_row' AS src, id, assignee, `group`, branch, `condition`, issued_record_id FROM hardware_returned WHERE id=@hwid;
SELECT 'issued_row' AS src, id, assignee_name, group_name, branch, condition_note FROM issued_records WHERE id=@issued;

-- 1) Update assignee via hardware and sync to issued_records (simulate issued_actions behavior)
UPDATE hardware_returned SET assignee = 'TEST123' WHERE id = @hwid;
UPDATE issued_records SET assignee_name = 'TEST123' WHERE id = @issued;
SELECT 'AFTER_ASSIGNEE' AS stage;
SELECT id, assignee, issued_record_id FROM hardware_returned WHERE id=@hwid;
SELECT id, assignee_name FROM issued_records WHERE id=@issued;

-- 2) Update group -> sync
UPDATE hardware_returned SET `group` = 'NEWGROUP' WHERE id = @hwid;
UPDATE issued_records SET group_name = 'NEWGROUP' WHERE id = @issued;
SELECT 'AFTER_GROUP' AS stage;
SELECT id, `group` FROM hardware_returned WHERE id=@hwid;
SELECT id, group_name FROM issued_records WHERE id=@issued;

-- 3) Update branch -> sync
UPDATE hardware_returned SET branch = 'NEWBRANCH' WHERE id = @hwid;
UPDATE issued_records SET branch = 'NEWBRANCH' WHERE id = @issued;
SELECT 'AFTER_BRANCH' AS stage;
SELECT id, branch FROM hardware_returned WHERE id=@hwid;
SELECT id, branch FROM issued_records WHERE id=@issued;

-- 4) Update date_issued/date_returned -> sync to issued_records.date_issued
UPDATE hardware_returned SET date_returned = '2025-12-31' WHERE id = @hwid;
UPDATE issued_records SET date_issued = '2025-12-31' WHERE id = @issued;
SELECT 'AFTER_DATE' AS stage;
SELECT id, date_returned FROM hardware_returned WHERE id=@hwid;
SELECT id, date_issued FROM issued_records WHERE id=@issued;

-- 5) Update condition -> sync
UPDATE hardware_returned SET `condition` = 'DEFECTIVE' WHERE id = @hwid;
UPDATE issued_records SET condition_note = 'DEFECTIVE' WHERE id = @issued;
SELECT 'AFTER_COND' AS stage;
SELECT id, `condition` FROM hardware_returned WHERE id=@hwid;
SELECT id, condition_note FROM issued_records WHERE id=@issued;

-- Cleanup
DELETE FROM hardware_returned WHERE id = @hwid;
DELETE FROM issued_records WHERE id = @issued;
DELETE FROM items WHERE id = @item;
SELECT 'CLEANUP_DONE' as note;
SELECT 'hardware_returned' AS tbl, COUNT(*) FROM hardware_returned;
SELECT 'issued_records (RETURNED)' AS tbl, COUNT(*) FROM issued_records WHERE status='RETURNED';
