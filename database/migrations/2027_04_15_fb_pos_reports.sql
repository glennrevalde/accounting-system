-- =====================================================================
--  G-SMaRT Accounting - migration: FB POS in the POS reports (v52)
--
--  What it changes
--    1. transactions: pos_screen, the register a counter transaction was
--       entered on: 'register' (POS Register) or 'fb' (FB POS). The POS
--       reports count both, and can show one of them (Register drop-down).
--    2. Existing counter transactions are marked:
--         - a POS sale or a charge at the counter on which every item is
--           ticked "Show on the FB POS" (an item group by the group itself)
--           is marked FB POS;
--         - a POS return takes the mark of the sale it returns;
--         - every other counter transaction is marked POS Register.
--       Before this update the system did not record which screen a sale
--       was entered on, so this is the best that can be told from the
--       items. From now on every sale is marked by the screen it is
--       entered on.
--    3. The report Point of Sale > Reports > FB POS Sales by Item & Item
--       Group, for the roles that may open POS Sales by Item Group.
--    4. A line in the audit trail.
--
--  Nothing is deleted and no amount, quantity or posting changes.
--
--  For an EXISTING database that already has the earlier migrations
--  (the FB POS one, 2026_12_24_fb_pos.sql, included).
--  New installs do not need it (tools/install.php and the bundled dumps include it).
--  Safe to run more than once. Works on MySQL 5.5.3+ and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    phpMyAdmin: click the accounting_system database > Import > choose this file > Go
--    Navicat:    right-click the accounting_system database > Execute SQL File
--    or:         mysql -u root -p accounting_system < 2027_04_15_fb_pos_reports.sql
-- =====================================================================

SET NAMES utf8mb4;

-- 1. the register of a counter transaction
SET @sql = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE transactions ADD COLUMN pos_screen VARCHAR(10) NULL AFTER terminal_id',
  'SELECT ''transactions: pos_screen already exists''')
  FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'transactions' AND column_name = 'pos_screen');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 2. the counter transactions recorded before this update
--    (only those not marked yet, so running the script again changes nothing)
UPDATE transactions t
   SET t.pos_screen = 'fb'
 WHERE t.pos_screen IS NULL
   AND t.terminal_id IS NOT NULL
   AND t.txn_type IN ('pos_sale', 'invoice')
   AND EXISTS (SELECT 1 FROM transaction_lines l
                WHERE l.txn_id = t.id AND (l.item_id IS NOT NULL OR l.group_item_id IS NOT NULL))
   AND NOT EXISTS (SELECT 1 FROM transaction_lines l
                     LEFT JOIN items i ON i.id = COALESCE(l.group_item_id, l.item_id)
                    WHERE l.txn_id = t.id AND (l.item_id IS NOT NULL OR l.group_item_id IS NOT NULL)
                      AND COALESCE(i.fb_pos, 0) <> 1);

UPDATE transactions r
  JOIN transactions s ON s.id = r.source_txn_id
   SET r.pos_screen = 'fb'
 WHERE r.pos_screen IS NULL AND r.txn_type = 'pos_return' AND s.pos_screen = 'fb';

UPDATE transactions
   SET pos_screen = 'register'
 WHERE pos_screen IS NULL AND terminal_id IS NOT NULL
   AND txn_type IN ('pos_sale', 'pos_return', 'invoice', 'payment');

-- 3. the report FB POS Sales by Item & Item Group, next to POS Sales by Item Group
SET @fbr_mod  = (SELECT module_id FROM pages WHERE page_key = 'rpt.pos_sales_item_group' LIMIT 1);
SET @fbr_mod  = COALESCE(@fbr_mod, (SELECT id FROM modules WHERE code = 'pos' LIMIT 1));
SET @fbr_sort = (SELECT COALESCE(MAX(sort_order), 700) FROM pages WHERE page_key = 'rpt.pos_sales_item_group');

INSERT IGNORE INTO pages (page_key, module_id, name, page_type, menu_group, sort_order, show_in_menu) VALUES
  ('rpt.pos_fb_sales_item_group', @fbr_mod, 'FB POS Sales by Item & Item Group', 'report', 'Reports', @fbr_sort, 1);

INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
SELECT src.role_id, dst.id, 1, 0, 0, 0, src.can_print, 0
  FROM role_page_access src
  JOIN pages sp  ON sp.id = src.page_id AND sp.page_key = 'rpt.pos_sales_item_group'
  JOIN pages dst ON dst.page_key = 'rpt.pos_fb_sales_item_group'
 WHERE src.allowed = 1;

-- 4. the audit trail
INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
SELECT 'system', 'Database migration', '127.0.0.1', 'SQL migration', 'admin', 'admin.page_access', 'access_change', 'page',
       'FB POS Sales by Item & Item Group',
       'Migration 2027_04_15: transactions.pos_screen (POS Register or FB POS) with the counter transactions marked, and the report FB POS Sales by Item & Item Group for the roles that may open POS Sales by Item Group'
  FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM audit_trail WHERE record_ref = 'FB POS Sales by Item & Item Group' AND username = 'system');

-- Done. Open Point of Sale > Reports > FB POS Sales by Item & Item Group, or choose a Register on any POS report.
