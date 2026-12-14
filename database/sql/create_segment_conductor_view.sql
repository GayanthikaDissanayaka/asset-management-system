-- =====================================================================
-- v_segment_conductor
--
-- One row per segment: where it is, how long it is, and which conductor
-- it is built from, with the km of each type written out by name.
-- Read-only: a VIEW, no data changes.
--
-- Run it yourself in phpMyAdmin (SQL tab, database ceb_uva_ams).
-- CREATE OR REPLACE makes it safe to run again after editing.
--
-- WHY A VIEW
--   segments holds only the route length. The conductor is stored as
--   separate rows in assets (assets.segment_id = segments.segment_no),
--   one row per conductor type, carrying an asset_type_id such as
--   TYP-022 rather than a name. This view puts the two side by side.
--
-- WHAT COUNTS AS CONDUCTOR
--   ACTIVE assets rows in km whose type sits under the "MV Line" (LN_MV)
--   or "LV Line" (LN_LV) group in asset_types. Pole Line km is the
--   structure, not the conductor, and is left out.
--
-- conductor_status
--   NOT RECORDED   no conductor rows for the segment
--   COMPLETE       conductor km equals the segment length (within 5 m)
--   PARTIAL        less conductor than length
--   OVER LENGTH    more conductor than length (e.g. a double circuit)
--   NO LENGTH      conductor recorded but the segment has no length
-- =====================================================================

CREATE OR REPLACE VIEW v_segment_conductor AS
SELECT
    s.segment_no,
    s.segment_code,
    ar.area_name,
    d.csc_code,
    d.csc_name,
    f.feeder_code,
    s.voltage_level,
    s.status                                   AS segment_status,
    s.length_km,
    ROUND(COALESCE(c.conductor_km, 0), 3)      AS conductor_km,
    c.conductor_types,
    CASE
        WHEN c.segment_id IS NULL                                 THEN 'NOT RECORDED'
        WHEN s.length_km IS NULL OR s.length_km = 0               THEN 'NO LENGTH'
        WHEN ABS(s.length_km - c.conductor_km) <= 0.005           THEN 'COMPLETE'
        WHEN c.conductor_km < s.length_km                         THEN 'PARTIAL'
        ELSE 'OVER LENGTH'
    END                                        AS conductor_status
FROM segments s
JOIN csc_depots d      ON d.csc_id = s.csc_id
LEFT JOIN areas ar     ON ar.area_id = d.area_id
LEFT JOIN feeders f    ON f.feeder_id = s.feeder_id
LEFT JOIN (
    SELECT
        x.segment_id,
        SUM(x.quantity) AS conductor_km,
        GROUP_CONCAT(
            CONCAT(t.type_name, ' ', ROUND(x.quantity, 3), ' km')
            ORDER BY t.display_order
            SEPARATOR '; '
        ) AS conductor_types
    FROM assets x
    JOIN asset_types t ON t.asset_type_id = x.asset_type_id
    JOIN asset_types g ON g.asset_type_id = t.parent_type_id
                      AND g.type_code IN ('LN_MV', 'LN_LV')
    WHERE x.status = 'ACTIVE'
      AND x.segment_id IS NOT NULL
      AND x.unit_of_measure = 'km'
    GROUP BY x.segment_id
) c ON c.segment_id = s.segment_no;

-- Examples
--   Segments with no conductor recorded, by CSC:
--     SELECT csc_name, COUNT(*) segments, SUM(length_km) km
--       FROM v_segment_conductor
--      WHERE segment_status = 'ACTIVE' AND conductor_status = 'NOT RECORDED'
--      GROUP BY csc_name;
--
--   Every segment that uses Copper:
--     SELECT segment_code, csc_name, length_km, conductor_types
--       FROM v_segment_conductor
--      WHERE conductor_types LIKE '%Copper%';
