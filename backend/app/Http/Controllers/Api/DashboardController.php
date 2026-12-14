<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AssetRegister;
use App\Support\UserDataScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DashboardController extends Controller
{

    public function bootstrap(Request $request)
    {
        $user = $request->user();
        return response()->json([
            'area_totals'    => $this->transformerAreaTotalsQuery($user)->get(),
            'capacity_mix'   => $this->transformerCapacityMixQuery($user)->get(),
            'depot_summary'  => $this->transformerDepotTotalsQuery($user)->get(),
            'length_by_area' => $this->segmentLengthByAreaQuery($user)->orderByDesc('total_km')->get(),
            'length_by_csc'  => $this->segmentLengthByCscQuery($user)->orderByDesc('total_km')->get(),
        ]);
    }

    // Full asset breakdown by depot
    public function depotAssetSummary(Request $request)
    {
        return response()->json(
            $this->transformerDepotTotalsQuery($request->user())->get()
        );
    }

    // Total assets by CSC/depot
    public function depotTotals(Request $request)
    {
        $query = AssetRegister::query();
        UserDataScope::constrainPlace($query, $request->user(), 'area_id', 'csc_id');
        return response()->json(
            $query
                ->select([
                    'province_id', 'province_name', 'area_id', 'area_code',
                    'area_name', 'csc_id', 'csc_code', 'csc_name',
                    'category_id', 'category_name', 'asset_type_id', 'type_name',
                    'unit_of_measure',
                ])
                ->selectRaw('SUM(quantity) AS total_quantity')
                ->selectRaw('COUNT(*) AS record_count')
                ->groupBy(
                    'province_id', 'province_name', 'area_id', 'area_code',
                    'area_name', 'csc_id', 'csc_code', 'csc_name',
                    'category_id', 'category_name', 'asset_type_id', 'type_name',
                    'unit_of_measure'
                )
                ->get()
        );
    }

    // Total assets by area
    public function areaTotals(Request $request)
    {
        $query = AssetRegister::query();
        UserDataScope::constrainPlace($query, $request->user(), 'area_id', 'csc_id');
        return response()->json(
            $query
                ->select([
                    'province_id', 'province_name', 'area_id', 'area_code',
                    'area_name', 'category_id', 'category_name', 'asset_type_id',
                    'type_name', 'unit_of_measure',
                ])
                ->selectRaw('SUM(quantity) AS total_quantity')
                ->groupBy(
                    'province_id', 'province_name', 'area_id', 'area_code',
                    'area_name', 'category_id', 'category_name', 'asset_type_id',
                    'type_name', 'unit_of_measure'
                )
                ->get()
        );
    }

    // Province-wide total
    public function provinceTotal(Request $request)
    {
        $query = AssetRegister::query();
        UserDataScope::constrainPlace($query, $request->user(), 'area_id', 'csc_id');
        return response()->json(
            $query
                ->select([
                    'province_id', 'province_name', 'category_id', 'category_name',
                    'asset_type_id', 'type_name', 'unit_of_measure',
                ])
                ->selectRaw('SUM(quantity) AS total_quantity')
                ->groupBy(
                    'province_id', 'province_name', 'category_id', 'category_name',
                    'asset_type_id', 'type_name', 'unit_of_measure'
                )
                ->get()
        );
    }

    /*
     * Transformer roll-ups.
     *
     * Transformer roll-ups read directly from the live transformer
     * register and include active records across the province.
     *
     * Asset totals mix units of measure — `nos` and `km` sit
     * in the same total_quantity column — so their totals must never be
     * summed across rows without filtering on unit_of_measure first.
     */

    // Transformer records and installed kVA per area
    public function transformerAreaTotals(Request $request)
    {
        return response()->json(
            $this->transformerAreaTotalsQuery($request->user())->get()
        );
    }

    // Transformer records and installed kVA per depot
    public function transformerDepotTotals(Request $request)
    {
        return response()->json(
            $this->transformerDepotTotalsQuery($request->user())->get()
        );
    }

    // Records and kVA broken down by capacity rating and transformer type
    public function transformerCapacityMix(Request $request)
    {
        return response()->json(
            $this->transformerCapacityMixQuery($request->user())->get()
        );
    }

    /**
     * The four headline figures on the public welcome page.
     *
     * Public, so counts only -- nothing that names a place or a unit.
     * Transformers are counted exactly as the dashboard's transformer
     * roll-ups count them (active records placed in a CSC), so the welcome
     * page and the dashboard cannot show two different totals.
     */
    public function publicStats()
    {
        return response()->json([
            'csc_count'         => DB::table('csc_depots')->where('is_active', 1)->count(),
            'area_count'        => DB::table('areas')->where('is_active', 1)->count(),
            'transformer_count' => (int) $this->transformerInventoryQuery(null)->count(),
            'asset_type_count'  => DB::table('asset_types')->where('is_active', 1)->count(),
        ]);
    }

    private function transformerInventoryQuery($user)
    {
        $query = AssetRegister::query()
            ->whereIn('source', ['assets', 'transformers'])
            ->where('category_name', 'Transformer');
        return $user
            ? UserDataScope::constrainPlace($query, $user, 'area_id', 'csc_id')
            : $query;
    }

    private function transformerDepotTotalsQuery($user)
    {
        $transformers = $this->transformerInventoryQuery($user)
            ->select('csc_id')
            ->selectRaw('COUNT(*) AS transformer_records')
            ->selectRaw('SUM(quantity) AS transformer_units')
            ->selectRaw('SUM(COALESCE(capacity_kva, 0) * quantity) AS installed_kva')
            ->groupBy('csc_id');

        $query = DB::table('csc_depots as d')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->join('provinces as p', 'p.province_id', '=', 'a.province_id')
            ->leftJoinSub($transformers, 'tx', 'tx.csc_id', '=', 'd.csc_id');
        UserDataScope::constrainPlace($query, $user, 'a.area_id', 'd.csc_id');

        return $query
            ->select([
                'p.province_id',
                'p.province_name',
                'a.area_id',
                'a.area_code',
                'a.area_name',
                'd.csc_id',
                'd.csc_code',
                'd.csc_name',
            ])
            ->selectRaw('COALESCE(tx.transformer_records, 0) AS transformer_records')
            ->selectRaw('COALESCE(tx.transformer_units, 0) AS transformer_units')
            ->selectRaw('COALESCE(tx.installed_kva, 0) AS installed_kva');
    }

    private function transformerAreaTotalsQuery($user)
    {
        return $this->transformerInventoryQuery($user)
            ->select([
                'province_id',
                'province_name',
                'area_id',
                'area_code',
                'area_name',
            ])
            ->selectRaw('COUNT(*) AS transformer_records')
            ->selectRaw('SUM(quantity) AS transformer_units')
            ->selectRaw('SUM(COALESCE(capacity_kva, 0) * quantity) AS installed_kva')
            ->groupBy(
                'province_id',
                'province_name',
                'area_id',
                'area_code',
                'area_name'
            );
    }

    private function transformerCapacityMixQuery($user)
    {
        return $this->transformerInventoryQuery($user)
            ->select([
                'province_id',
                'area_id',
                'area_name',
                'csc_id',
                'csc_name',
                'capacity_kva',
                'transformer_type',
                'type_name',
            ])
            ->selectRaw('COUNT(*) AS transformer_records')
            ->selectRaw('SUM(COALESCE(capacity_kva, 0) * quantity) AS installed_kva')
            ->groupBy(
                'province_id',
                'area_id',
                'area_name',
                'csc_id',
                'csc_name',
                'capacity_kva',
                'transformer_type',
                'type_name'
            );
    }

    private function segmentLengthByAreaQuery($user)
    {
        $query = DB::table('segments as s')
            ->join('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->where('s.status', 'ACTIVE')
            ;
        UserDataScope::constrainPlace($query, $user, 'a.area_id', 'd.csc_id');

        return $query
            ->select([
                'a.area_id',
                'a.area_code',
                'a.area_name',
            ])
            ->selectRaw('COUNT(s.segment_no) AS segment_count')
            ->selectRaw('SUM(s.length_km) AS total_km')
            ->groupBy('a.area_id', 'a.area_code', 'a.area_name');
    }

    private function segmentLengthByCscQuery($user)
    {
        $query = DB::table('segments as s')
            ->join('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->join('provinces as p', 'p.province_id', '=', 'a.province_id')
            ->where('s.status', 'ACTIVE')
            ;
        UserDataScope::constrainPlace($query, $user, 'a.area_id', 'd.csc_id');

        return $query
            ->select([
                'p.province_id',
                'a.area_id',
                'a.area_code',
                'a.area_name',
                'd.csc_id',
                'd.csc_code',
                'd.csc_name',
            ])
            ->selectRaw('COUNT(s.segment_no) AS segment_count')
            ->selectRaw('SUM(s.length_km) AS total_km')
            ->groupBy(
                'p.province_id',
                'a.area_id',
                'a.area_code',
                'a.area_name',
                'd.csc_id',
                'd.csc_code',
                'd.csc_name'
            );
    }

    // Line-length information
    public function depotLineLengths(Request $request)
    {
        $query = AssetRegister::query();
        UserDataScope::constrainPlace($query, $request->user(), 'area_id', 'csc_id');
        return response()->json(
            $query->get()
        );
    }

    // Last activity for assets
    public function assetLastActivity(Request $request)
    {
        $records = AssetRegister::query()->select('source', 'source_id');
        UserDataScope::constrainPlace($records, $request->user(), 'area_id', 'csc_id');
        $noteColumn = Schema::hasColumn('audit_log', 'note')
            ? 'l.note'
            : DB::raw('NULL AS note');

        return response()->json(DB::table('audit_log as l')
            ->joinSub($records, 'scoped_records', function ($join) {
                $join->on('scoped_records.source', '=', 'l.table_name')
                    ->on('scoped_records.source_id', '=', 'l.record_id');
            })
            ->leftJoin('users as u', 'u.user_id', '=', 'l.changed_by')
            ->orderByDesc('l.changed_at')
            ->limit(100)
            ->get([
                'l.audit_id', 'l.table_name', 'l.record_id', 'l.action',
                'l.changed_at', $noteColumn, 'l.changed_by',
                'u.full_name as changed_by_name',
            ]));
    }
}