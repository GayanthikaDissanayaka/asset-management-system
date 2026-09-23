-- =====================================================================
-- Drop csc_aliases
--
-- The table held ten spellings that source workbooks use for a CSC --
-- "Hali Ela" for Haliela, "Bibile" for Bibila. They now live in the
-- ALIASES list in app/Support/PlaceResolver.php, which is the only thing
-- that ever read them, so imports match exactly as before.
--
-- NOTHING ELSE IN THE DATABASE DEPENDS ON IT. No foreign key references
-- it, no view reads it, and no row in any other table points at one of
-- its ten rows. Dropping it changes no stored data.
--
-- The ten rows, for the record:
--
--   ALS-001  Mahiyanagana    -> MAH-CSC01  Mahiyanganaya
--   ALS-002  Mahiyangana     -> MAH-CSC01  Mahiyanganaya
--   ALS-003  Kandeketiya     -> MAH-CSC03  Kandaketiya
--   ALS-004  Hali Ela        -> BDL-CSC02  Haliela
--   ALS-005  Hali-Ela        -> BDL-CSC02  Haliela
--   ALS-006  Diyatalawa      -> DIY-CSC01  Diyathalawa
--   ALS-007  Uvaparanagama   -> DIY-CSC04  Uva-paranagama
--   ALS-008  Bibile          -> MON-CSC03  Bibila
--   ALS-009  Tanamalvilla    -> WEL-CSC03  Thanamalwila
--   ALS-010  Badulla Town    -> BDL-CSC01  Badulla
--
-- HOW TO RUN
--   phpMyAdmin -> ceb_uva_ams -> Import -> this file
--   or:  mysql -u root ceb_uva_ams < database/drop-csc-aliases.sql
--
-- Safe to run more than once.
-- =====================================================================

DROP TABLE IF EXISTS `csc_aliases`;

-- The key allocator keeps one row per table that has a generated key.
-- Leaving this behind would offer ALS-011 for a table that is gone.
DELETE FROM `id_sequences` WHERE `table_name` = 'csc_aliases';
