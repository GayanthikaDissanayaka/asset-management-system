<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GIS length of a segment: segments.gis_length_km.
 *
 * Beside length_km, which is the P&E (planning and engineering) length.
 * Stored once per segment, never per CSC portion: a segment split across
 * CSCs is counted in full under its owning CSC, exactly like length_km,
 * so province, area, CSC and feeder totals reconcile for both.
 *
 * OPTIONAL BY DESIGN. Most segments have no GIS length yet, so every
 * total says how many segments it covers. A GIS sum over a few segments
 * is never set beside a P&E sum over all of them; where the two are
 * compared, the P&E figure is taken over the same segments (gis_pe_km).
 *
 * THE COLUMN MAY NOT EXIST YET. It is added by
 * database/sql/add_segment_gis_length.sql, run by hand. Until then every
 * read returns "no GIS length" and every write refuses a GIS value, so
 * the pages keep working before and after the SQL is run.
 */
class SegmentGis
{
    /** The longest GIS length accepted for one segment, in km. */
    public const MAX_KM = 1000;

    private static ?bool $exists = null;

    public static function exists(): bool
    {
        return self::$exists ??= Schema::hasColumn('segments', 'gis_length_km');
    }

    /** Laravel rules for one GIS length value: blank, or 0..MAX_KM, 3 dp. */
    public static function rules(): array
    {
        return ['nullable', 'numeric', 'min:0', 'max:' . self::MAX_KM, 'decimal:0,3'];
    }

    /** Plain-language messages for those rules, for the given field. */
    public static function messages(string $field = 'gis_length_km'): array
    {
        return [
            "{$field}.numeric" => 'GIS length must be a number of kilometres.',
            "{$field}.min"     => 'GIS length cannot be negative.',
            "{$field}.max"     => 'GIS length cannot be more than ' . number_format(self::MAX_KM) . ' km for one segment.',
            "{$field}.decimal" => 'GIS length can have at most 3 decimal places (metres).',
        ];
    }

    /**
     * The aggregate columns every length rollup adds:
     *
     *   gis_km             sum of GIS length over the segments that have one
     *   gis_segment_count  how many segments in the group have one
     *   gis_pe_km          P&E length of those same segments, the only
     *                      fair figure to compare gis_km with
     */
    public static function sums(string $alias = 's'): array
    {
        if (! self::exists()) {
            return [
                DB::raw('NULL AS gis_km'),
                DB::raw('0 AS gis_segment_count'),
                DB::raw('0 AS gis_pe_km'),
            ];
        }

        return [
            DB::raw("SUM({$alias}.gis_length_km) AS gis_km"),
            DB::raw("COUNT({$alias}.gis_length_km) AS gis_segment_count"),
            DB::raw("SUM(CASE WHEN {$alias}.gis_length_km IS NULL THEN 0 ELSE {$alias}.length_km END) AS gis_pe_km"),
        ];
    }

    /** The per-segment column, or NULL where the column does not exist. */
    public static function column(string $alias = 's')
    {
        return self::exists()
            ? "{$alias}.gis_length_km"
            : DB::raw('NULL AS gis_length_km');
    }

    /** The 422 body for a GIS value sent before the column exists. */
    public static function unavailable(string $field = 'gis_length_km'): array
    {
        $message = 'GIS length cannot be saved yet: the database has no column for it. '
            . 'Run database/sql/add_segment_gis_length.sql, or leave GIS length blank.';

        return ['message' => $message, 'errors' => [$field => [$message]]];
    }

    /** A value as stored: null for blank, otherwise rounded to metres. */
    public static function normalise($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return round((float) $value, 3);
    }
}
