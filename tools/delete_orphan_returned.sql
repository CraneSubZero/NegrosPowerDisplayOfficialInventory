-- List orphaned issued_records with status='RETURNED' (not referenced in any hardware_* table)
SELECT 'ORPHAN_IDS' AS note;
SELECT id FROM issued_records r
WHERE status = 'RETURNED'
  AND NOT EXISTS (SELECT 1 FROM hardware_returned hr WHERE hr.id = r.id OR hr.issued_record_id = r.id)
  AND NOT EXISTS (SELECT 1 FROM hardware_borrowed hb WHERE hb.id = r.id OR hb.issued_record_id = r.id)
  AND NOT EXISTS (SELECT 1 FROM hardware_onsite ho WHERE ho.id = r.id OR ho.issued_record_id = r.id);

SELECT 'BEFORE' AS note;
SELECT 'hardware_returned' AS tbl, COUNT(*) FROM hardware_returned;
SELECT 'issued_records (RETURNED)' AS tbl, COUNT(*) FROM issued_records WHERE status='RETURNED';

-- Delete those orphan rows (use derived table wrapper to satisfy MySQL DELETE restrictions)
DELETE FROM issued_records WHERE id IN (
  SELECT id FROM (
    SELECT id FROM issued_records r
    WHERE status = 'RETURNED'
      AND NOT EXISTS (SELECT 1 FROM hardware_returned hr WHERE hr.id = r.id OR hr.issued_record_id = r.id)
      AND NOT EXISTS (SELECT 1 FROM hardware_borrowed hb WHERE hb.id = r.id OR hb.issued_record_id = r.id)
      AND NOT EXISTS (SELECT 1 FROM hardware_onsite ho WHERE ho.id = r.id OR ho.issued_record_id = r.id)
  ) AS x
);

SELECT 'AFTER' AS note;
SELECT 'hardware_returned' AS tbl, COUNT(*) FROM hardware_returned;
SELECT 'issued_records (RETURNED)' AS tbl, COUNT(*) FROM issued_records WHERE status='RETURNED';
