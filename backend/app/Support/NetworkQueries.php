<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class NetworkQueries
{
    public static function lineLengthByArea(?User $user = null)
    {
        $query = DB::table('segments as s')
            ->join('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->where('s.status', 'ACTIVE');
        self::scope($query, $user, 'a.area_id', 'd.csc_id');

        return $query
            ->select('a.area_id', 'a.area_code', 'a.area_name')
            ->selectRaw('COUNT(s.segment_no) AS segment_count')
            ->selectRaw('COUNT(DISTINCT d.csc_id) AS csc_count')
            ->selectRaw("SUM(CASE WHEN NULLIF(TRIM(COALESCE(s.also_in_cscs, '')), '') IS NULL THEN 0 ELSE 1 END) AS crossing_count")
            ->selectRaw('COUNT(DISTINCT s.feeder_id) AS feeder_count')
            ->selectRaw('SUM(s.length_km) AS total_km')
            ->addSelect(SegmentGis::sums())
            ->groupBy('a.area_id', 'a.area_code', 'a.area_name');
    }

    public static function lineLengthByCsc(?User $user = null)
    {
        $query = DB::table('segments as s')
            ->join('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->where('s.status', 'ACTIVE');
        self::scope($query, $user, 'a.area_id', 'd.csc_id');

        return $query
            ->select('d.csc_id', 'd.csc_code', 'd.csc_name', 'a.area_id', 'a.area_code', 'a.area_name')
            ->selectRaw('COUNT(s.segment_no) AS segment_count')
            ->selectRaw("SUM(CASE WHEN NULLIF(TRIM(COALESCE(s.also_in_cscs, '')), '') IS NULL THEN 0 ELSE 1 END) AS crossing_count")
            ->selectRaw('COALESCE(MAX(s.length_km), 0) AS longest_km')
            ->selectRaw('SUM(s.length_km) AS total_km')
            ->addSelect(SegmentGis::sums())
            ->groupBy('d.csc_id', 'd.csc_code', 'd.csc_name', 'a.area_id', 'a.area_code', 'a.area_name');
    }

    public static function lineLengthByFeeder(?User $user = null)
    {
        $query = DB::table('segments as s')
            ->join('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->join('feeders as f', 'f.feeder_id', '=', 's.feeder_id')
            ->where('s.status', 'ACTIVE');
        self::scope($query, $user, 'a.area_id', 'd.csc_id');

        return $query
            ->select('f.feeder_id', 'f.feeder_code', 'f.feeder_name', 'd.csc_id', 'd.csc_code', 'd.csc_name', 'a.area_id', 'a.area_name')
            ->selectRaw('COUNT(s.segment_no) AS segment_count')
            ->selectRaw("SUM(CASE WHEN NULLIF(TRIM(COALESCE(s.also_in_cscs, '')), '') IS NULL THEN 0 ELSE 1 END) AS crossing_count")
            ->selectRaw('COALESCE(MAX(s.length_km), 0) AS longest_km')
            ->selectRaw('SUM(s.length_km) AS total_km')
            ->addSelect(SegmentGis::sums())
            ->groupBy('f.feeder_id', 'f.feeder_code', 'f.feeder_name', 'd.csc_id', 'd.csc_code', 'd.csc_name', 'a.area_id', 'a.area_name');
    }

    public static function assetTotals(?User $user = null)
    {
        $query = AssetRegister::query();
        self::scope($query, $user);

        return $query
            ->select(['asset_type_id', 'type_code', 'type_name', 'category_id', 'category_name', 'unit_of_measure'])
            ->selectRaw('SUM(quantity) AS total_quantity')
            ->selectRaw('COUNT(*) AS placements')
            ->selectRaw('COUNT(DISTINCT csc_id) AS csc_count')
            ->selectRaw('COUNT(DISTINCT area_id) AS area_count')
            ->groupBy('asset_type_id', 'type_code', 'type_name', 'category_id', 'category_name', 'unit_of_measure');
    }

    public static function assetByCsc(?User $user = null)
    {
        $query = AssetRegister::query();
        self::scope($query, $user);

        return $query
            ->select([
                'province_id', 'province_name', 'area_id', 'area_name',
                'csc_id', 'csc_code', 'csc_name', 'category_id',
                'category_name', 'asset_type_id', 'type_code', 'type_name',
                'unit_of_measure',
            ])
            ->selectRaw('SUM(quantity) AS total_quantity')
            ->selectRaw('COUNT(*) AS placements')
            ->selectRaw('COUNT(DISTINCT area_id) AS area_count')
            ->selectRaw('COUNT(DISTINCT csc_id) AS csc_count')
            ->groupBy(
                'province_id', 'province_name', 'area_id', 'area_name',
                'csc_id', 'csc_code', 'csc_name', 'category_id',
                'category_name', 'asset_type_id', 'type_code', 'type_name',
                'unit_of_measure'
            );
    }

    public static function assetsUsedByCsc(?User $user = null)
    {
        return self::assetByCsc($user);
    }

    public static function assetRegister(?User $user = null)
    {
        $query = AssetRegister::query();
        self::scope($query, $user);

        return $query;
    }

    public static function assetsUsed(?User $user = null)
    {
        $query = AssetRegister::query();
        self::scope($query, $user);

        return $query
            ->leftJoin('users as u', 'u.user_id', '=', 'asset_register.recorded_by')
            ->select([
                'asset_register.source_id',
                'asset_register.recorded_at',
                'asset_register.install_date as used_on',
                'asset_register.category_name',
                'asset_register.type_name',
                'asset_register.quantity',
                'asset_register.unit_of_measure',
                'asset_register.condition_status',
                'asset_register.csc_code',
                'asset_register.csc_name',
                'asset_register.area_name',
                'asset_register.province_name',
                'asset_register.remarks as used_for',
                'u.full_name as recorded_by_name',
            ])
            ->selectRaw('asset_register.source_id AS asset_usage_id')
            ->selectRaw('NULL AS batch_ref');
    }

    public static function transformerTotalsByArea(?User $user = null)
    {
        return self::transformerInventory($user)
            ->select(['area_id', 'area_code', 'area_name'])
            ->selectRaw('COUNT(*) AS transformer_records')
            ->selectRaw('SUM(quantity) AS transformer_units')
            ->selectRaw('SUM(COALESCE(capacity_kva, 0) * quantity) AS installed_kva')
            ->groupBy('area_id', 'area_code', 'area_name');
    }

    public static function transformerTotalsByCsc(?User $user = null)
    {
        return self::transformerInventory($user)
            ->select(['csc_id', 'csc_code', 'csc_name', 'area_id', 'area_name'])
            ->selectRaw('COUNT(*) AS transformer_records')
            ->selectRaw('SUM(quantity) AS transformer_units')
            ->selectRaw('SUM(COALESCE(capacity_kva, 0) * quantity) AS installed_kva')
            ->groupBy('csc_id', 'csc_code', 'csc_name', 'area_id', 'area_name');
    }

    private static function transformerInventory(?User $user = null)
    {
        $query = AssetRegister::query()
            ->whereIn('source', ['assets', 'transformers'])
            ->where('category_name', 'Transformer');
        return self::scope($query, $user);
    }

    private static function scope($query, ?User $user, string $areaColumn = 'area_id', string $cscColumn = 'csc_id')
    {
        return $user
            ? UserDataScope::constrainPlace($query, $user, $areaColumn, $cscColumn)
            : $query;
    }
}
