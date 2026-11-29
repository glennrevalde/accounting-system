-- =====================================================================
--  G-SMaRT Accounting - migration: Inventory GL Variance report (v45)
--
--  What it changes
--    1. The report Inventory Reports > Inventory GL Variance, for the roles
--       that may open Inventory Valuation Summary. It lists the transactions
--       that make the inventory asset account(s) in the ledger differ from the
--       value of the stock (journal entries posted to the inventory account,
--       stock moved with nothing in it, amounts that differ).
--    2. A line in the audit trail.
--
--  No table or column is added, nothing is deleted and no amount changes.
--
--  For an EXISTING database that already has the earlier migrations.
--  New installs do not need it (tools/install.php and the bundled dumps include it).
--  Safe to run more than once. Works on MySQL 5.5.3+ and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    phpMyAdmin: click the accounting_system database > Import > choose this file > Go
--    Navicat:    right-click the accounting_system database > Execute SQL File
--    or:         mysql -u root -p accounting_system < 2027_03_04_inventory_gl_variance.sql
-- =====================================================================

SET NAMES utf8mb4;

SET @gv_mod  = (SELECT module_id FROM pages WHERE page_key = 'rpt.inv_valuation_summary' LIMIT 1);
SET @gv_sort = (SELECT COALESCE(MAX(sort_order), 3000) FROM pages WHERE page_key = 'rpt.inv_valuation_summary');

INSERT IGNORE INTO pages (page_key, module_id, name, page_type, menu_group, sort_order, show_in_menu) VALUES
  ('rpt.inv_gl_variance', @gv_mod, 'Inventory GL Variance', 'report', 'Inventory Reports', @gv_sort, 1);

INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
SELECT src.role_id, dst.id, 1, 0, 0, 0, src.can_print, 0
  FROM role_page_access src
  JOIN pages sp  ON sp.id = src.page_id AND sp.page_key = 'rpt.inv_valuation_summary'
  JOIN pages dst ON dst.page_key = 'rpt.inv_gl_variance'
 WHERE src.allowed = 1;

INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
SELECT 'system', 'Database migration', '127.0.0.1', 'SQL migration', 'admin', 'admin.page_access', 'access_change', 'page',
       'Inventory GL Variance',
       'Migration 2027_03_04: the report Inventory GL Variance for the roles that may open Inventory Valuation Summary'
  FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM audit_trail WHERE record_ref = 'Inventory GL Variance' AND username = 'system');

-- Done. Open Inventory > Reports > Inventory GL Variance (or the link on Inventory Valuation Summary).
