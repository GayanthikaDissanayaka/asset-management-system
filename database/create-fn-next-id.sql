-- =====================================================================
-- fn_next_id -- the database's own key allocator
--
-- WHY IT WENT MISSING
--
-- mysqldump does NOT export stored routines unless it is asked with
-- --routines. It DOES export triggers by default. So a dump taken
-- without that flag, re-imported, rebuilds all 23 triggers that call
-- fn_next_id and none of the function they call. The database then looks
-- complete and fails only when something inserts:
--
--   SQLSTATE[42000]: 1305 FUNCTION ceb_uva_ams.fn_next_id does not exist
--
-- WHAT BROKE BECAUSE OF IT
--
-- Not the "_id_bi" triggers -- those only call the function when the key
-- is left blank, and the application always sends one. What broke is the
-- AUDIT triggers. trg_assets_ai inserts into audit_log WITHOUT an
-- audit_id, so trg_audit_log_id_bi fires, calls the missing function,
-- and the whole insert is rolled back. That is why adding an asset or a
-- transformer failed while adding a segment worked: segment_register has
-- no audit trigger.
--
-- WHAT IT DOES
--
-- The same thing as app/Support/IdSequence.php: take the row in
-- id_sequences for this table, add one to last_number, and format the
-- result as PREFIX-0000N. The two allocators share that one row, so they
-- cannot hand out the same key.
--
-- The UPDATE comes first on purpose. It takes the row's write lock, held
-- until the transaction commits, so a second caller waits there instead
-- of reading the same last_number. Reading first and writing after is
-- the race that hands two rows the same key.
--
-- HOW TO RUN
--   phpMyAdmin -> ceb_uva_ams -> Import -> this file
--   or:  mysql -u root ceb_uva_ams < database/create-fn-next-id.sql
--
-- Safe to run more than once.
-- =====================================================================

DROP FUNCTION IF EXISTS `fn_next_id`;

DELIMITER $$

CREATE FUNCTION `fn_next_id`(p_table VARCHAR(64))
    RETURNS VARCHAR(12)
    MODIFIES SQL DATA
    NOT DETERMINISTIC
    SQL SECURITY INVOKER
    COMMENT 'Next primary key for p_table, from id_sequences. Mirrors app/Support/IdSequence.php.'
BEGIN
    DECLARE v_prefix VARCHAR(8) DEFAULT NULL;
    DECLARE v_pad    TINYINT UNSIGNED DEFAULT 0;
    DECLARE v_next   INT UNSIGNED DEFAULT 0;

    -- Write first: this is what serialises two callers.
    UPDATE `id_sequences`
       SET `last_number` = `last_number` + 1
     WHERE `table_name` = p_table;

    SELECT `id_prefix`, `pad_width`, `last_number`
      INTO v_prefix, v_pad, v_next
      FROM `id_sequences`
     WHERE `table_name` = p_table;

    -- A table with no row here would otherwise return NULL and fail
    -- later as a confusing NOT NULL violation on the primary key.
    IF v_prefix IS NULL THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'No id_sequences row for this table. Add one giving its id_column, id_prefix and pad_width before inserting.';
    END IF;

    RETURN CONCAT(v_prefix, '-', LPAD(v_next, v_pad, '0'));
END$$

DELIMITER ;
