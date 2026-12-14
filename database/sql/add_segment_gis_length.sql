-- =====================================================================
-- segments.gis_length_km  --  the GIS length of a segment
--
-- Run it yourself in phpMyAdmin (SQL tab, database ceb_uva_ams), once.
-- Adds ONE NULLABLE column. No existing row is changed: every segment
-- already in the table keeps NULL, which the app shows as "-" (no GIS
-- length recorded), never as 0.
--
-- WHAT IT HOLDS
--   length_km      the P&E length (planning and engineering), as before
--   gis_length_km  NEW  the GIS length of the WHOLE segment, in km,
--                  up to 3 decimals. Optional.
--
--   Stored once per segment, not per CSC portion. A segment crossing CSC
--   boundaries is counted in full under its owning CSC (segments.csc_id),
--   exactly like length_km, so province, area, CSC and feeder totals
--   reconcile for both lengths. There is no per-portion length table
--   in this database (segment_csc no longer exists).
--
-- CHECKED BEFORE WRITING THIS: segments has no GIS column today, and no
-- other table holds a GIS length.
--
-- AFTER THIS, run update_segment_triggers_gis.sql so the History screen
-- records GIS length changes the way it records length changes.
-- =====================================================================

ALTER TABLE segments
    ADD COLUMN gis_length_km DECIMAL(12,3) NULL DEFAULT NULL
        COMMENT 'GIS length of the whole segment in km. NULL = not recorded. length_km is the P&E length.'
        AFTER length_km;

-- Check afterwards (read-only):
--   SHOW COLUMNS FROM segments LIKE 'gis_length_km';
--   SELECT COUNT(*) AS segments, COUNT(gis_length_km) AS with_gis FROM segments;
