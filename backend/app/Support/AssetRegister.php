<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AssetRegister
{
    public static function query()
    {
        $assets = DB::table('assets as x')
            ->leftJoin('network_nodes as n', 'n.node_id', '=', 'x.node_id')
            ->leftJoin('segments as s', 's.segment_no', '=', 'x.segment_id')
            ->leftJoin('asset_types as t', 't.asset_type_id', '=', 'x.asset_type_id')
            ->leftJoin('asset_categories as c', 'c.category_id', '=', 't.category_id')
            ->leftJoin('csc_depots as d', 'd.csc_id', '=', DB::raw('COALESCE(x.csc_id, n.csc_id, s.csc_id)'))
            ->leftJoin('areas as a', 'a.area_id', '=', 'd.area_id')
            ->leftJoin('provinces as p', 'p.province_id', '=', 'a.province_id')
            ->where('x.status', 'ACTIVE')
            ->selectRaw("'assets' AS source")
            ->addSelect([
                'x.asset_id as source_id',
                'x.asset_id',
                DB::raw('COALESCE(x.asset_code, x.asset_id) AS asset_code'),
                DB::raw("CASE WHEN x.segment_id IS NOT NULL THEN 'Segment' WHEN x.node_id IS NOT NULL THEN 'Node' ELSE 'CSC' END AS attached_to"),
                DB::raw('COALESCE(x.segment_id, x.node_id, x.csc_id) AS attached_ref'),
                'x.quantity',
                'x.unit_of_measure',
                'x.capacity_kva',
                'x.condition_status',
                'x.created_at as recorded_at',
                'x.asset_type_id',
                't.type_name',
                DB::raw('NULL AS transformer_type'),
                't.type_code',
                't.category_id',
                'c.category_name',
                'c.display_order as category_order',
                't.display_order as type_order',
                DB::raw('COALESCE(x.csc_id, n.csc_id, s.csc_id) AS csc_id'),
                'd.csc_code',
                'd.csc_name',
                'a.area_id',
                'a.area_code',
                'a.area_name',
                'p.province_id',
                'p.province_name',
                'x.status',
                'x.created_by as recorded_by',
                'x.install_date',
                'x.remarks',
            ]);

        $transformers = DB::table('transformers as tx')
            ->leftJoin('network_nodes as n', 'n.node_id', '=', 'tx.node_id')
            ->join('csc_depots as d', 'd.csc_id', '=', DB::raw('COALESCE(tx.csc_id, n.csc_id)'))
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->join('provinces as p', 'p.province_id', '=', 'a.province_id')
            ->leftJoin('asset_types as t', 't.asset_type_id', '=', 'tx.asset_type_id')
            ->leftJoin('asset_categories as c', 'c.category_id', '=', 't.category_id')
            ->where('tx.status', 'ACTIVE')
            ->selectRaw("'transformers' AS source")
            ->addSelect([
                'tx.transformer_id as source_id',
                'tx.asset_id',
                DB::raw('COALESCE(tx.transformer_no, tx.transformer_id) AS asset_code'),
                DB::raw("CASE WHEN tx.node_id IS NOT NULL THEN 'Node' ELSE 'CSC' END AS attached_to"),
                DB::raw('COALESCE(tx.node_id, tx.csc_id, n.node_id) AS attached_ref'),
                'tx.quantity',
                DB::raw("'nos' AS unit_of_measure"),
                'tx.capacity_kva',
                'tx.condition_status',
                'tx.created_at as recorded_at',
                'tx.asset_type_id',
                't.type_name',
                'tx.transformer_type',
                't.type_code',
                't.category_id',
                'c.category_name',
                'c.display_order as category_order',
                't.display_order as type_order',
                DB::raw('COALESCE(tx.csc_id, n.csc_id) AS csc_id'),
                'd.csc_code',
                'd.csc_name',
                'a.area_id',
                'a.area_code',
                'a.area_name',
                'p.province_id',
                'p.province_name',
                'tx.status',
                DB::raw('NULL AS recorded_by'),
                'tx.install_date',
                'tx.remarks',
            ]);

        $switchgear = DB::table('switchgear as sw')
            ->leftJoin('network_nodes as n', 'n.node_id', '=', 'sw.node_id')
            ->join('csc_depots as d', 'd.csc_id', '=', DB::raw('COALESCE(sw.csc_id, n.csc_id)'))
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->join('provinces as p', 'p.province_id', '=', 'a.province_id')
            ->leftJoin('asset_types as t', 't.asset_type_id', '=', 'sw.asset_type_id')
            ->leftJoin('asset_categories as c', 'c.category_id', '=', 't.category_id')
            ->where('sw.status', 'ACTIVE')
            ->selectRaw("'switchgear' AS source")
            ->addSelect([
                'sw.switchgear_id as source_id',
                'sw.asset_id',
                DB::raw('COALESCE(sw.switch_code, sw.switchgear_id) AS asset_code'),
                DB::raw("CASE WHEN sw.node_id IS NOT NULL THEN 'Node' ELSE 'CSC' END AS attached_to"),
                DB::raw('COALESCE(sw.node_id, sw.csc_id, n.node_id) AS attached_ref'),
                DB::raw('1 AS quantity'),
                DB::raw("'nos' AS unit_of_measure"),
                DB::raw('NULL AS capacity_kva'),
                DB::raw("'UNKNOWN' AS condition_status"),
                'sw.created_at as recorded_at',
                'sw.asset_type_id',
                't.type_name',
                DB::raw('NULL AS transformer_type'),
                't.type_code',
                't.category_id',
                'c.category_name',
                'c.display_order as category_order',
                't.display_order as type_order',
                DB::raw('COALESCE(sw.csc_id, n.csc_id) AS csc_id'),
                'd.csc_code',
                'd.csc_name',
                'a.area_id',
                'a.area_code',
                'a.area_name',
                'p.province_id',
                'p.province_name',
                'sw.status',
                DB::raw('NULL AS recorded_by'),
                DB::raw('NULL AS install_date'),
                'sw.remarks',
            ]);

        $poles      = self::separateTable('poles', 'pole_id', 't.unit_of_measure');
        $powerLines = self::separateTable('power_lines', 'line_id', 'x.unit_of_measure');
        $register = $assets->unionAll($transformers)->unionAll($switchgear)
            ->unionAll($poles)->unionAll($powerLines);

        if (Schema::hasTable('generators')) {
            $register->unionAll(self::separateTable('generators', 'generator_id', 't.unit_of_measure'));
        }

        return DB::query()->fromSub($register, 'asset_register');
    }

    /**
     * poles, power_lines and generators: one row per entry made through
     * Assets -> "+ Add assets", in the same shape as the assets branch.
     *
     * Rows carrying asset_id are copies of an `assets` row made when the
     * tables were created. That `assets` row is still read above, and
     * the segment screens still write there, so the copies are left out
     * here or every one of them would be counted twice.
     */
    private static function separateTable(string $table, string $idColumn, string $unitColumn)
    {
        $hasSegment = $table !== 'generators';

        return DB::table("{$table} as x")
            ->join('csc_depots as d', 'd.csc_id', '=', 'x.csc_id')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->join('provinces as p', 'p.province_id', '=', 'a.province_id')
            ->leftJoin('asset_types as t', 't.asset_type_id', '=', 'x.asset_type_id')
            ->leftJoin('asset_categories as c', 'c.category_id', '=', 't.category_id')
            ->where('x.status', 'ACTIVE')
            ->whereNull('x.asset_id')
            ->selectRaw('? AS source', [$table])
            ->addSelect([
                "x.{$idColumn} as source_id",
                'x.asset_id',
                "x.{$idColumn} as asset_code",
                DB::raw($hasSegment
                    ? "CASE WHEN x.segment_id IS NOT NULL THEN 'Segment' WHEN x.node_id IS NOT NULL THEN 'Node' ELSE 'CSC' END AS attached_to"
                    : "CASE WHEN x.node_id IS NOT NULL THEN 'Node' ELSE 'CSC' END AS attached_to"),
                DB::raw($hasSegment
                    ? 'COALESCE(x.segment_id, x.node_id, x.csc_id) AS attached_ref'
                    : 'COALESCE(x.node_id, x.csc_id) AS attached_ref'),
                'x.quantity',
                "{$unitColumn} as unit_of_measure",
                // generators hold kW, not kVA; left out rather than mixed in.
                DB::raw('NULL AS capacity_kva'),
                'x.condition_status',
                'x.created_at as recorded_at',
                'x.asset_type_id',
                't.type_name',
                DB::raw('NULL AS transformer_type'),
                't.type_code',
                't.category_id',
                'c.category_name',
                'c.display_order as category_order',
                't.display_order as type_order',
                'x.csc_id',
                'd.csc_code',
                'd.csc_name',
                'a.area_id',
                'a.area_code',
                'a.area_name',
                'p.province_id',
                'p.province_name',
                'x.status',
                'x.created_by as recorded_by',
                'x.install_date',
                'x.remarks',
            ]);
    }
}
