-- =====================================================================
-- segments audit triggers: also record gis_length_km
--
-- Run it yourself in phpMyAdmin AFTER add_segment_gis_length.sql.
-- Changes no data. It replaces the three triggers that write segment
-- changes to audit_log (the History screen), adding gis_length_km beside
-- length_km so a GIS length change is logged the same way a length change
-- is. Every column they recorded before is still recorded.
--
-- BEFORE RUNNING, compare with what is live:
--     SHOW CREATE TRIGGER trg_segments_ai;
--     SHOW CREATE TRIGGER trg_segments_au;
--     SHOW CREATE TRIGGER trg_segments_ad;
--   The bodies below are copied from the 8 October backup
--   (database/backups/local-before-reimport-20261008-1530.sql) with only
--   gis_length_km added. If the live ones differ, keep the live body and
--   add the gis_length_km pairs to it instead.
--
-- Only the segments triggers are touched. The transformers, assets and
-- network_nodes triggers are not.
--
-- SQL MODE. A trigger keeps the sql_mode it was created under. The
-- originals were created under 'NO_AUTO_VALUE_ON_ZERO' (it shows in the
-- sql_mode column of SHOW CREATE TRIGGER), and their INSERT into
-- audit_log leaves audit_id to the database. Created under the server's
-- default STRICT mode instead, that same INSERT fails and takes every
-- segment save down with it -- found by running this file against a test
-- copy. So this file creates them under the original mode, then puts
-- your session's mode back.
-- =====================================================================

SET @saved_sql_mode = @@SESSION.sql_mode;
SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO';

DROP TRIGGER IF EXISTS trg_segments_ai;
DROP TRIGGER IF EXISTS trg_segments_au;
DROP TRIGGER IF EXISTS trg_segments_ad;

DELIMITER $$

CREATE TRIGGER trg_segments_ai AFTER INSERT ON segments FOR EACH ROW BEGIN
    INSERT INTO audit_log (table_name, record_id, action, changed_by, new_values)
    VALUES ('segments', NEW.segment_no, 'INSERT', @app_user_id,
            JSON_OBJECT('segment_code', NEW.segment_code, 'feeder_id', NEW.feeder_id,
                        'csc_id', NEW.csc_id, 'from_node_id', NEW.from_node_id,
                        'to_node_id', NEW.to_node_id, 'length_km', NEW.length_km,
                        'gis_length_km', NEW.gis_length_km,
                        'status', NEW.status));
END$$

CREATE TRIGGER trg_segments_au AFTER UPDATE ON segments FOR EACH ROW BEGIN
    INSERT INTO audit_log (table_name, record_id, action, changed_by, old_values, new_values)
    VALUES ('segments', NEW.segment_no, 'UPDATE', @app_user_id,
            JSON_OBJECT('segment_code', OLD.segment_code, 'csc_id', OLD.csc_id,
                        'from_node_id', OLD.from_node_id, 'to_node_id', OLD.to_node_id,
                        'length_km', OLD.length_km, 'gis_length_km', OLD.gis_length_km,
                        'status', OLD.status),
            JSON_OBJECT('segment_code', NEW.segment_code, 'csc_id', NEW.csc_id,
                        'from_node_id', NEW.from_node_id, 'to_node_id', NEW.to_node_id,
                        'length_km', NEW.length_km, 'gis_length_km', NEW.gis_length_km,
                        'status', NEW.status));
END$$

CREATE TRIGGER trg_segments_ad AFTER DELETE ON segments FOR EACH ROW BEGIN
    INSERT INTO audit_log (table_name, record_id, action, changed_by, old_values)
    VALUES ('segments', OLD.segment_no, 'DELETE', @app_user_id,
            JSON_OBJECT('segment_code', OLD.segment_code, 'csc_id', OLD.csc_id,
                        'from_node_id', OLD.from_node_id, 'to_node_id', OLD.to_node_id,
                        'length_km', OLD.length_km, 'gis_length_km', OLD.gis_length_km));
END$$

DELIMITER ;

SET SESSION sql_mode = @saved_sql_mode;

-- Check afterwards: the sql_mode column should read NO_AUTO_VALUE_ON_ZERO
-- for all three, as before.
--   SELECT trigger_name, sql_mode FROM information_schema.triggers
--    WHERE event_object_table = 'segments';
