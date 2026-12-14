-- =====================================================================
-- power_lines: line kind and voltage beside the conductor
--
-- Run it yourself in phpMyAdmin (SQL tab, database ceb_uva_ams), once.
-- Adds two NULLABLE columns. No existing row is changed: every row
-- already in power_lines keeps NULL in both.
--
-- WHY
--   Add assets -> Powerline -> Pole Line / Tower Line -> Voltage ->
--   Conductor records three facts for one length of line:
--
--     asset_type_id   the conductor (Weasel, Fly ...), as before; for a
--                     voltage with no conductors in the catalogue (HV),
--                     the voltage group itself (HV Line)
--     line_type_id    NEW  the line kind: Pole Line or Tower Line
--     voltage_class   NEW  MV, LV or HV
--
--   asset_type_id stays the conductor so every existing conductor figure
--   (Assets page, Reports, the conductor charts, v_conductor_by_csc,
--   v_segment_conductor) keeps working unchanged. The line kind has a
--   column of its own so it never overwrites the conductor.
--
--   voltage_class is MV / LV / HV, not 33kV / 11kV / 400V, so it is not
--   called voltage_level: segments.voltage_level holds the kV figure.
--
-- Until this has run, the app refuses Pole Line / Tower Line saves with
-- a message pointing here, rather than dropping the line kind.
-- =====================================================================

ALTER TABLE power_lines
    ADD COLUMN line_type_id varchar(12) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL
        COMMENT 'FK to asset_types.asset_type_id: the line kind, Pole Line or Tower Line. NULL on rows recorded before it existed.'
        AFTER asset_type_id,
    ADD COLUMN voltage_class enum('LV','MV','HV') NULL DEFAULT NULL
        COMMENT 'MV, LV or HV, chosen with the line kind. NULL on rows recorded before it existed.'
        AFTER line_type_id,
    ADD KEY ix_power_lines_line_type (line_type_id),
    ADD KEY ix_power_lines_voltage_class (voltage_class),
    ADD CONSTRAINT fk_power_lines_line_type
        FOREIGN KEY (line_type_id) REFERENCES asset_types (asset_type_id)
        ON UPDATE CASCADE;

-- Check afterwards (read-only):
--   SHOW COLUMNS FROM power_lines LIKE 'line_type_id';
--   SHOW COLUMNS FROM power_lines LIKE 'voltage_class';
--
-- Km by line kind, voltage and conductor, once records exist:
--   SELECT k.type_name AS line_kind, p.voltage_class, t.type_name AS conductor,
--          ROUND(SUM(p.quantity), 3) AS km
--     FROM power_lines p
--     JOIN asset_types t ON t.asset_type_id = p.asset_type_id
--     LEFT JOIN asset_types k ON k.asset_type_id = p.line_type_id
--    WHERE p.status = 'ACTIVE' AND p.asset_id IS NULL AND p.unit_of_measure = 'km'
--    GROUP BY k.type_name, p.voltage_class, t.type_name;
