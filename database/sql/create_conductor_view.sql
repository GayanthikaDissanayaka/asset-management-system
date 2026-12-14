-- =====================================================================
-- v_conductor_by_csc
--
-- Kilometres of each line conductor type held by each CSC.
-- One row per CSC x conductor type. Read-only: a VIEW, no data changes.
--
-- Run it yourself in phpMyAdmin (SQL tab, database ceb_uva_ams).
-- CREATE OR REPLACE makes it safe to run again after editing.
--
-- WHAT COUNTS AS A CONDUCTOR TYPE
--   An asset type whose parent is the "MV Line" (LN_MV) or "LV Line"
--   (LN_LV) group in asset_types: Copper, Weasel, Raccoon, Lynx and Zebra
--   under MV Line; Fly and ABC under LV Line. line_code / line_name say
--   which. Filter on line_code = 'LN_MV' for MV only.
--
-- WHERE THE KILOMETRES COME FROM, COUNTED ONCE
--   assets       ACTIVE rows. Segment conductors (new segment, segment
--                edit and segment import) and older Add Assets entries.
--   power_lines  ACTIVE rows WITHOUT asset_id only. Rows WITH asset_id
--                are copies of an assets row made when the table was
--                created; that assets row is already counted above.
--   This is the same rule AssetRegister (backend/app/Support) applies,
--   so the view agrees with the Reports page and the Assets page.
--
-- PLACE
--   assets rows on a segment often have no csc_id of their own; the CSC
--   is then the node's or the segment's, as in AssetRegister. A row
--   whose CSC cannot be found is kept, with NULL CSC and area, so the
--   view's total still matches.
--
-- UNITS
--   km only. A type measured in anything else is left out rather than
--   added to kilometres.
-- =====================================================================

CREATE OR REPLACE VIEW v_conductor_by_csc AS
SELECT
    ar.area_id,
    ar.area_code,
    ar.area_name,
    d.csc_id,
    d.csc_code,
    d.csc_name,
    g.type_code                     AS line_code,
    g.type_name                     AS line_name,
    t.asset_type_id                 AS conductor_type_id,
    t.type_code                     AS conductor_code,
    t.type_name                     AS conductor_name,
    ROUND(SUM(h.quantity), 3)       AS km,
    COUNT(*)                        AS records,
    COUNT(DISTINCT h.segment_id)    AS segments
FROM (
    SELECT
        x.asset_type_id,
        COALESCE(x.csc_id, n.csc_id, s.csc_id) AS csc_id,
        x.segment_id,
        x.quantity,
        x.unit_of_measure
    FROM assets x
    LEFT JOIN network_nodes n ON n.node_id = x.node_id
    LEFT JOIN segments s      ON s.segment_no = x.segment_id
    WHERE x.status = 'ACTIVE'

    UNION ALL

    SELECT
        p.asset_type_id,
        p.csc_id,
        p.segment_id,
        p.quantity,
        p.unit_of_measure
    FROM power_lines p
    WHERE p.status = 'ACTIVE'
      AND p.asset_id IS NULL
) h
JOIN asset_types t ON t.asset_type_id = h.asset_type_id
JOIN asset_types g ON g.asset_type_id = t.parent_type_id
                  AND g.type_code IN ('LN_MV', 'LN_LV')
LEFT JOIN csc_depots d ON d.csc_id = h.csc_id
LEFT JOIN areas ar     ON ar.area_id = d.area_id
WHERE h.unit_of_measure = 'km'
GROUP BY
    ar.area_id, ar.area_code, ar.area_name,
    d.csc_id, d.csc_code, d.csc_name,
    g.type_code, g.type_name,
    t.asset_type_id, t.type_code, t.type_name;

-- Example: MV conductor km per area and type.
--   SELECT area_name, conductor_name, SUM(km) AS km
--     FROM v_conductor_by_csc
--    WHERE line_code = 'LN_MV'
--    GROUP BY area_name, conductor_name;
