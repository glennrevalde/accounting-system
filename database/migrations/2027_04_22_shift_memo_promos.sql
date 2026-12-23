-- =====================================================================
--  G-SMaRT Accounting - migration: Shift memo, FB POS promos and the
--  Cashier Opening and Closing Date/Time Report (v53)
--
--  What it changes
--    1. pos_shifts: memo, an optional note typed when a shift is opened
--       (shown in the shift list with "Display memo").
--    2. A new table pos_promos: the promos of the FB POS ("buy 25 of an item,
--       get 1 free"), set up on Point of Sale > Setup > Promos.
--    3. transaction_lines: promo_id, the promo a free item was given by
--       (the line is sold at zero and printed as "Promo Free Item").
--    4. Two new pages under Point of Sale:
--         Promos (Setup)        for the roles that may open FB POS Menu & Groups,
--                               with the same rights
--         Cashier Opening and Closing Date/Time Report (Reports)
--                               for the roles that may open the X- and
--                               Z-Reading Summary
--    5. A line in the audit trail.
--
--  Nothing is deleted and no amount changes. No promo applies until one is
--  set up.
--
--  For an EXISTING database that already has the earlier migrations.
--  New installs do not need it (tools/install.php and the bundled dumps include it).
--  Safe to run more than once. Works on MySQL 5.5.3+ and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    phpMyAdmin: click the accounting_system database > Import > choose this file > Go
--    Navicat:    right-click the accounting_system database > Execute SQL File
--    or:         mysql -u root -p accounting_system < 2027_04_22_shift_memo_promos.sql
-- =====================================================================

SET NAMES utf8mb4;

-- 1. the memo of a shift
SET @sql = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE pos_shifts ADD COLUMN memo VARCHAR(255) NULL AFTER opening_float',
  'SELECT ''pos_shifts: memo already exists''')
  FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'pos_shifts' AND column_name = 'memo');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 2. the promos of the FB POS
CREATE TABLE IF NOT EXISTS pos_promos (
  id            INT UNSIGNED  NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(80)   NOT NULL,
  buy_qty       DECIMAL(15,4) NOT NULL DEFAULT 1,       -- how many of an item the customer buys
  free_qty      DECIMAL(15,4) NOT NULL DEFAULT 1,       -- how many are given free for each buy_qty
  applies_to    VARCHAR(10)   NOT NULL DEFAULT 'item',  -- item, category or all (every item on the FB POS)
  item_id       INT UNSIGNED  NULL,                     -- applies_to = item
  category_id   INT UNSIGNED  NULL,                     -- applies_to = category
  free_item_id  INT UNSIGNED  NULL,                     -- the item given free; empty = the same item
  date_from     DATE          NULL,
  date_to       DATE          NULL,
  is_active     TINYINT(1)    NOT NULL DEFAULT 1,
  sort_order    INT           NOT NULL DEFAULT 0,
  created_by    INT UNSIGNED  NULL,
  created_at    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME      NULL,
  KEY ix_promo_active (is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. the promo a free item came from
SET @sql = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE transaction_lines ADD COLUMN promo_id INT UNSIGNED NULL AFTER group_role, ADD KEY ix_tl_promo (promo_id)',
  'SELECT ''transaction_lines: promo_id already exists''')
  FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'transaction_lines' AND column_name = 'promo_id');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 4. the two pages
SET @pm_pos  = (SELECT module_id FROM pages WHERE page_key = 'pos.fb_menu' LIMIT 1);
SET @pm_pos  = COALESCE(@pm_pos, (SELECT id FROM modules WHERE code = 'pos' LIMIT 1));
SET @pm_sort = (SELECT COALESCE(MAX(sort_order), 1500) FROM pages WHERE page_key = 'pos.fb_menu');
SET @st_sort = (SELECT COALESCE(MAX(sort_order), 700) FROM pages WHERE page_key = 'rpt.pos_readings');

INSERT IGNORE INTO pages (page_key, module_id, name, page_type, menu_group, sort_order, show_in_menu) VALUES
  ('pos.promos',          @pm_pos, 'Promos', 'setup', 'Setup', @pm_sort + 1, 1),
  ('rpt.pos_shift_times', @pm_pos, 'Cashier Opening and Closing Date/Time Report', 'report', 'Reports', @st_sort, 1);

INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
SELECT src.role_id, dst.id, 1, src.can_create, src.can_edit, src.can_delete, src.can_print, 0
  FROM role_page_access src
  JOIN pages sp  ON sp.id = src.page_id AND sp.page_key = 'pos.fb_menu'
  JOIN pages dst ON dst.page_key = 'pos.promos'
 WHERE src.allowed = 1;

INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
SELECT src.role_id, dst.id, 1, 0, 0, 0, src.can_print, 0
  FROM role_page_access src
  JOIN pages sp  ON sp.id = src.page_id AND sp.page_key = 'rpt.pos_readings'
  JOIN pages dst ON dst.page_key = 'rpt.pos_shift_times'
 WHERE src.allowed = 1;

-- 5. the audit trail
INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
SELECT 'system', 'Database migration', '127.0.0.1', 'SQL migration', 'admin', 'admin.page_access', 'access_change', 'page',
       'Promos and Cashier Opening and Closing Date/Time Report',
       'Migration 2027_04_22: pos_shifts.memo, the table pos_promos, transaction_lines.promo_id, the page Promos for the roles of FB POS Menu & Groups and the Cashier Opening and Closing Date/Time Report for the roles of the X- and Z-Reading Summary'
  FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM audit_trail WHERE record_ref = 'Promos and Cashier Opening and Closing Date/Time Report' AND username = 'system');

-- Done. Set up promos on Point of Sale > Setup > Promos.
