-- =====================================================================
--  G-SMaRT Accounting - migration: Financial Statement Line Titles (v49)
--
--  What it changes
--    1. The page Financial > Setup > Financial Statement Line Titles, for
--       the roles that may open Module Default Accounts (with the same
--       rights: those who may edit that page may rename the titles). The
--       headings, totals and result lines of the Income Statement, Balance
--       Sheet and Statement of Cash Flows (and their by-class, comparative
--       and budget versions) can then be given the company's own words.
--    2. A line in the audit trail.
--
--  No table or column is added, nothing is deleted and no amount changes.
--  The titles are kept in the settings table (setting fs_line_titles),
--  which is only written when a title is renamed; until then every
--  statement prints its standard titles.
--
--  For an EXISTING database that already has the earlier migrations.
--  New installs do not need it (tools/install.php and the bundled dumps include it).
--  Safe to run more than once. Works on MySQL 5.5.3+ and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    phpMyAdmin: click the accounting_system database > Import > choose this file > Go
--    Navicat:    right-click the accounting_system database > Execute SQL File
--    or:         mysql -u root -p accounting_system < 2027_03_25_fs_line_titles.sql
-- =====================================================================

SET NAMES utf8mb4;

SET @ft_mod  = (SELECT module_id FROM pages WHERE page_key = 'coa.default_accounts' LIMIT 1);
SET @ft_sort = (SELECT COALESCE(MAX(sort_order), 150) + 1 FROM pages WHERE page_key IN ('coa.default_accounts', 'coa.lists'));

INSERT IGNORE INTO pages (page_key, module_id, name, page_type, menu_group, sort_order, show_in_menu) VALUES
  ('coa.fs_titles', @ft_mod, 'Financial Statement Line Titles', 'setup', 'Setup', @ft_sort, 1);

INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
SELECT src.role_id, dst.id, 1, 0, src.can_edit, 0, src.can_print, 0
  FROM role_page_access src
  JOIN pages sp  ON sp.id = src.page_id AND sp.page_key = 'coa.default_accounts'
  JOIN pages dst ON dst.page_key = 'coa.fs_titles'
 WHERE src.allowed = 1;

INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
SELECT 'system', 'Database migration', '127.0.0.1', 'SQL migration', 'admin', 'admin.page_access', 'access_change', 'page',
       'Financial Statement Line Titles',
       'Migration 2027_03_25: the page Financial Statement Line Titles for the roles that may open Module Default Accounts'
  FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM audit_trail WHERE record_ref = 'Financial Statement Line Titles' AND username = 'system');

-- Done. Open Financial > Setup > Financial Statement Line Titles (or Line titles on a financial statement).
