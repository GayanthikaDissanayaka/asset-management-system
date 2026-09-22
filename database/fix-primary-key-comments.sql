-- =====================================================================
-- Primary key comments: drop "(auto-generated when left empty)"
--
-- Leaves every other column comment untouched. The format note stays,
-- so a key still says what it should look like:
--
--     before   Primary key (auto-generated when left empty). Format ARE-01
--     after    Primary key. Format ARE-01
--
-- Nothing about how keys work changes -- this is wording only. You could
-- always type a key yourself; leaving it blank is what asks the
-- application to allocate one. See docs/data-dictionary.md.
--
-- HOW TO RUN
--   phpMyAdmin -> ceb_uva_ams -> Import -> this file
--   or:  mysql -u root ceb_uva_ams < database/fix-primary-key-comments.sql
--
-- Then re-run database/rebuild-views.sql: a view keeps the comments its
-- base columns had on the day it was created, so the old wording lingers
-- in the views until they are recreated.
--
-- Safe to run more than once.
-- =====================================================================

ALTER TABLE `areas` MODIFY COLUMN `area_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format ARE-01';
ALTER TABLE `asset_categories` MODIFY COLUMN `category_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format CAT-01';
ALTER TABLE `asset_types` MODIFY COLUMN `asset_type_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format TYP-001';
ALTER TABLE `assets` MODIFY COLUMN `asset_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format AST-0001';
ALTER TABLE `assets_used` MODIFY COLUMN `asset_usage_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format AUS-00001';
ALTER TABLE `audit_log` MODIFY COLUMN `audit_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format AUD-00001';
ALTER TABLE `csc_aliases` MODIFY COLUMN `csc_alias_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format ALS-001';
ALTER TABLE `csc_depots` MODIFY COLUMN `csc_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format CSC-001';
ALTER TABLE `feeders` MODIFY COLUMN `feeder_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format FDR-001';
ALTER TABLE `maintenance_logs` MODIFY COLUMN `maintenance_log_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format MNT-00001';
ALTER TABLE `network_nodes` MODIFY COLUMN `node_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format NOD-0001';
ALTER TABLE `notifications` MODIFY COLUMN `notification_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format NTF-00001';
ALTER TABLE `password_resets` MODIFY COLUMN `reset_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format RST-00001';
ALTER TABLE `provinces` MODIFY COLUMN `province_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format PRV-01';
ALTER TABLE `roles` MODIFY COLUMN `role_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format ROL-01';
ALTER TABLE `segment_asset` MODIFY COLUMN `segment_asset_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format SAS-0001';
ALTER TABLE `segment_csc` MODIFY COLUMN `segment_csc_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format SCS-0001';
ALTER TABLE `segment_register` MODIFY COLUMN `segment_register_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format SRG-00001';
ALTER TABLE `segment_switchgear` MODIFY COLUMN `segment_switchgear_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format SSW-00001';
ALTER TABLE `segment_transformer` MODIFY COLUMN `segment_transformer_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format STF-00001';
ALTER TABLE `segments` MODIFY COLUMN `segment_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format SEG-0001';
ALTER TABLE `switchgear` MODIFY COLUMN `switchgear_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format SWG-00001';
ALTER TABLE `transformers` MODIFY COLUMN `transformer_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format TRF-00001';
ALTER TABLE `users` MODIFY COLUMN `user_id` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' COMMENT 'Primary key. Format USR-001';
