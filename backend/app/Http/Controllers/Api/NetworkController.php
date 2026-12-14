<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AssetRegister;
use App\Support\SegmentGis;
use App\Support\UserDataScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\IdSequence;
use Illuminate\Validation\Rule;

/**
 * Line length and segment entry.
 *
 * Segment operations use the live `segments` table. Each segment has one
 * owning CSC and may list additional CSC codes in `also_in_cscs`; its full
 * length is counted once under the owning CSC.
 */
class NetworkController extends Controller
{
    /** Conductor types live in this asset category. */
    private const CONDUCTOR_CATEGORY = 'Conductor';

    /* ============================== READS ============================= */

    // Length and segment count per area
    public function lineLengthByArea(Request $request)
    {
        return response()->json(
            $this->segmentLengthRollup('area', $request->user())
                ->orderByDesc('total_km')
                ->get()
        );
    }

    // Length and segment count per CSC
    public function lineLengthByCsc(Request $request)
    {
        return response()->json(
            $this->segmentLengthRollup('csc', $request->user())
                ->orderByDesc('total_km')
                ->get()
        );
    }

    // Length and segment count per feeder
    public function lineLengthByFeeder(Request $request)
    {
        return response()->json(
            $this->segmentLengthRollup('feeder', $request->user())
                ->orderByDesc('total_km')
                ->get()
        );
    }

    /**
     * HV line length, grouped at whichever level is asked for.
     */
    public function hvLength(Request $request)
    {
        $v = $request->validate([
            'level' => [
                'nullable',
                Rule::in(['province', 'area', 'csc', 'feeder'])
            ],

            'area_id' => [
                'nullable',
                'string',
                'max:12',
                Rule::exists('areas', 'area_id')
            ],

            'province_id' => [
                'nullable',
                'string',
                'max:12',
                Rule::exists('provinces', 'province_id')
            ],

            'csc_id' => [
                'nullable',
                'string',
                'max:12',
                Rule::exists('csc_depots', 'csc_id')
            ],

            'voltage' => [
                'nullable',
                Rule::in(['33kV', '11kV', '400V'])
            ],
        ]);

        $level = $v['level'] ?? 'area';

        $base = function () use ($v, $request) {
            $query = DB::table('segments as s')
                ->join(
                'csc_depots as d',
                'd.csc_id',
                '=',
                's.csc_id'
            )
            ->join(
                'areas as a',
                'a.area_id',
                '=',
                'd.area_id'
            )
                ->leftJoin(
                'feeders as f',
                'f.feeder_id',
                '=',
                's.feeder_id'
            )
                ->where('s.status', 'ACTIVE');
            UserDataScope::constrainPlace($query, $request->user(), 'a.area_id', 'd.csc_id');

            return $query->when(
                $v['area_id'] ?? null,
                fn ($q, $id) => $q->where('a.area_id', $id)
            )
            ->when(
                $v['csc_id'] ?? null,
                fn ($q, $id) => $q->where('d.csc_id', $id)
            )
            ->when(
                $v['province_id'] ?? null,
                fn ($q, $id) => $q->where('a.province_id', $id)
            )
            ->when(
                $v['voltage'] ?? null,
                fn ($q, $volt) => $q->where('s.voltage_level', $volt)
            );
        };

        $grouping = [
            'province' => [
                [
                    'a.province_id as group_id',
                    'p.province_name as group_name',
                    'p.province_name as group_code'
                ],
                [
                    'a.province_id',
                    'p.province_name'
                ],
            ],

            'area' => [
                [
                    'a.area_id as group_id',
                    'a.area_name as group_name',
                    'a.area_code as group_code'
                ],
                [
                    'a.area_id',
                    'a.area_name',
                    'a.area_code'
                ],
            ],

            'csc' => [
                [
                    'd.csc_id as group_id',
                    'd.csc_name as group_name',
                    'd.csc_code as group_code'
                ],
                [
                    'd.csc_id',
                    'd.csc_name',
                    'd.csc_code'
                ],
            ],

            'feeder' => [
                [
                    'f.feeder_id as group_id',
                    'f.feeder_name as group_name',
                    'f.feeder_code as group_code'
                ],
                [
                    'f.feeder_id',
                    'f.feeder_name',
                    'f.feeder_code'
                ],
            ],
        ];

        [$select, $groupBy] = $grouping[$level];

        $query = $base();

        if ($level === 'province') {
            $query->join(
                'provinces as p',
                'p.province_id',
                '=',
                'a.province_id'
            );
        }

        $rows = $query
            ->selectRaw(implode(', ', $select))
            ->selectRaw('COUNT(*) as segment_count')
            ->selectRaw("SUM(CASE WHEN NULLIF(TRIM(COALESCE(s.also_in_cscs, '')), '') IS NULL THEN 0 ELSE 1 END) as crossing_count")
            ->selectRaw('COUNT(DISTINCT d.csc_id) as csc_count')
            ->selectRaw('COUNT(DISTINCT s.feeder_id) as feeder_count')
            ->selectRaw('COALESCE(SUM(s.length_km), 0) as total_km')
            ->selectRaw(
                'ROUND(COALESCE(AVG(s.length_km), 0), 3) as mean_km'
            )
            ->selectRaw(
                'COALESCE(MAX(s.length_km), 0) as longest_km'
            )
            // GIS length beside the P&E length, with how many segments it covers.
            ->addSelect(SegmentGis::sums())
            ->groupByRaw(implode(', ', $groupBy))
            ->orderByDesc('total_km')
            ->get();

        $totals = $base()
            ->selectRaw('COUNT(*) as segment_count')
            ->selectRaw(
                'COUNT(DISTINCT s.segment_no) as distinct_segments'
            )
            ->selectRaw(
                "SUM(CASE WHEN NULLIF(TRIM(COALESCE(s.also_in_cscs, '')), '') IS NULL THEN 0 ELSE 1 END) as crossing_count"
            )
            ->selectRaw(
                'COUNT(DISTINCT d.csc_id) as csc_count'
            )
            ->selectRaw(
                'COUNT(DISTINCT a.area_id) as area_count'
            )
            ->selectRaw(
                'COUNT(DISTINCT s.feeder_id) as feeder_count'
            )
            ->selectRaw(
                'COALESCE(SUM(s.length_km), 0) as total_km'
            )
            ->addSelect(SegmentGis::sums())
            ->first();

        /* How many of these segments have anything recorded on them at
           all. The By conductor tab adds up only those, which is why its
           total is far below the length tile. */
        $totals->item_segment_count = DB::table('assets as sa')
            ->where('sa.status', 'ACTIVE')
            ->whereIn('sa.segment_id', $base()->select('s.segment_no')->distinct())
            ->distinct()
            ->count('sa.segment_id');

        /*
         * Conductor quantities for the same filtered segments.
         */
        $conductors = DB::table('assets as sa')
            ->where('sa.status', 'ACTIVE')
            ->join(
                'asset_types as t',
                't.asset_type_id',
                '=',
                'sa.asset_type_id'
            )
            ->whereIn(
                'sa.segment_id',
                $base()
                    ->select('s.segment_no')
                    ->distinct()
            )
            ->select(
                't.asset_type_id',
                't.type_code',
                't.type_name',
                'sa.unit_of_measure'
            )
            ->selectRaw(
                'ROUND(SUM(sa.quantity), 3) as quantity'
            )
            ->selectRaw(
                'COUNT(DISTINCT sa.segment_id) as segment_count'
            )
            ->groupBy(
                't.asset_type_id',
                't.type_code',
                't.type_name',
                'sa.unit_of_measure'
            )
            ->orderByDesc('quantity')
            ->get();

        return response()->json([
            'level' => $level,

            'filters' => [
                'area_id' => $v['area_id'] ?? null,
                'csc_id' => $v['csc_id'] ?? null,
                'voltage' => $v['voltage'] ?? null,
            ],

            'totals' => $totals,
            'rows' => $rows,
            'conductors' => $conductors,
        ]);
    }

    /** Voltage levels actually present in the register. */
    public function voltageLevels(Request $request)
    {
        $query = DB::table('segments as s')
            ->join('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
                ->where('s.status', 'ACTIVE');
        UserDataScope::constrainPlace($query, $request->user(), 'a.area_id', 'd.csc_id');
        return response()->json(
            $query
                ->select('voltage_level')
                ->distinct()
                ->orderBy('voltage_level')
                ->pluck('voltage_level')
        );
    }

    /** Province totals per asset type. */
    public function assetTotals(Request $request)
    {
        $query = AssetRegister::query();
        UserDataScope::constrainPlace($query, $request->user(), 'area_id', 'csc_id');
        return response()->json(
            $query
                ->select([
                    'asset_type_id', 'type_code', 'type_name', 'category_id',
                    'category_name', 'unit_of_measure',
                ])
                ->selectRaw('SUM(quantity) AS total_quantity')
                ->selectRaw('COUNT(*) AS record_count')
                ->groupBy(
                    'asset_type_id', 'type_code', 'type_name', 'category_id',
                    'category_name', 'unit_of_measure'
                )
                ->orderBy('unit_of_measure')
                ->orderByDesc('total_quantity')
                ->get()
        );
    }

    /** Assets broken down by CSC. */
    public function assetsByCsc(Request $request)
    {
        $validated = $request->validate([
            'asset_type_id' => [
                'nullable',
                'string',
                'max:12',
                Rule::exists('asset_types', 'asset_type_id')
            ],

            'csc_id' => [
                'nullable',
                'string',
                'max:12',
                Rule::exists('csc_depots', 'csc_id')
            ],
        ]);

        $query = AssetRegister::query();
        UserDataScope::constrainPlace($query, $request->user(), 'area_id', 'csc_id');
        return response()->json(
            $query
                ->when(
                    $validated['asset_type_id'] ?? null,
                    fn ($q, $id) =>
                        $q->where('asset_type_id', $id)
                )
                ->when(
                    $validated['csc_id'] ?? null,
                    fn ($q, $id) =>
                        $q->where('csc_id', $id)
                )
                ->select([
                    'province_id', 'province_name', 'area_id', 'area_name',
                    'csc_id', 'csc_code', 'csc_name', 'asset_type_id',
                    'type_code', 'type_name', 'category_id', 'category_name',
                    'unit_of_measure',
                ])
                ->selectRaw('SUM(quantity) AS total_quantity')
                ->selectRaw('COUNT(*) AS record_count')
                ->groupBy(
                    'province_id', 'province_name', 'area_id', 'area_name',
                    'csc_id', 'csc_code', 'csc_name', 'asset_type_id',
                    'type_code', 'type_name', 'category_id', 'category_name',
                    'unit_of_measure'
                )
                ->orderBy('csc_name')
                ->orderByDesc('total_quantity')
                ->get()
        );
    }

    /**
     * Individual segments, newest first.
     */
    public function segments(Request $request)
    {
        $validated = $request->validate([
            'csc_id' => ['nullable', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],
            'area_id' => ['nullable', 'string', 'max:12', Rule::exists('areas', 'area_id')],
            'feeder_id' => ['nullable', 'string', 'max:12', Rule::exists('feeders', 'feeder_id')],
            'search' => ['nullable', 'string', 'max:120'],
            'source' => ['nullable', Rule::in(['all', 'entered', 'imported'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:2000'],
        ]);

        $limit = $validated['limit'] ?? 300;
        $query = DB::table('segments as s')
            ->join('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->leftJoin('feeders as f', 'f.feeder_id', '=', 's.feeder_id')
            ->when($validated['csc_id'] ?? null, fn ($q, $id) => $q->where('s.csc_id', $id))
            ->when($validated['area_id'] ?? null, fn ($q, $id) => $q->where('d.area_id', $id))
            ->when($validated['feeder_id'] ?? null, fn ($q, $id) => $q->where('s.feeder_id', $id))
            ->when(trim($validated['search'] ?? '') !== '', function ($q) use ($validated) {
                $term = '%' . trim($validated['search']) . '%';
                $q->where(fn ($w) => $w
                    ->where('s.segment_code', 'like', $term)
                    ->orWhere('s.segment_no', 'like', $term)
                    ->orWhere('d.csc_name', 'like', $term)
                    ->orWhere('d.csc_code', 'like', $term)
                    ->orWhere('f.feeder_code', 'like', $term));
            })
            ->when(($validated['source'] ?? 'all') !== 'all', function ($q) use ($validated) {
                if ($validated['source'] === 'entered') {
                    $q->whereIn('s.source_file', ['dashboard-entry', 'excel-import']);
                } else {
                    $q->where(fn ($w) => $w
                        ->whereNull('s.source_file')
                        ->orWhereNotIn('s.source_file', ['dashboard-entry', 'excel-import']));
                }
            })
            ;
        UserDataScope::constrainPlace($query, $request->user(), 'a.area_id', 'd.csc_id');

        $rows = $query->select([
                's.segment_no as segment_register_id',
                's.segment_code',
                's.length_km',
                SegmentGis::column('s'),
                's.voltage_level',
                's.status',
                's.remarks',
                's.source_file',
                's.created_at',
                's.also_in_cscs',
                'd.csc_id',
                'd.csc_code',
                'd.csc_name',
                'a.area_id',
                'a.area_name',
                'f.feeder_id',
                'f.feeder_code',
                'f.feeder_name',
            ])
            ->orderByDesc('s.created_at')
            ->limit($limit)
            ->get();

        $ids = $rows->pluck('segment_register_id');
        $items = $ids->isEmpty()
            ? collect()
            : DB::table('assets as x')
                ->join('asset_types as t', 't.asset_type_id', '=', 'x.asset_type_id')
                // The group a type sits under: LN_MV / LN_LV mark a conductor,
                // which is how the register tells conductor from Pole Line.
                ->leftJoin('asset_types as g', 'g.asset_type_id', '=', 't.parent_type_id')
                ->whereIn('x.segment_id', $ids)
                ->where('x.status', 'ACTIVE')
                ->select([
                    'x.segment_id as segment_register_id',
                    'x.asset_type_id',
                    'x.quantity',
                    'x.unit_of_measure',
                    't.type_name',
                    't.type_code',
                    'g.type_code as group_code',
                ])
                ->orderBy('t.display_order')
                ->get()
                ->groupBy('segment_register_id');
        $otherCodes = $rows->flatMap(fn ($row) => explode(',', (string) $row->also_in_cscs))
            ->map(fn ($code) => trim($code))
            ->filter()
            ->unique()
            ->values();
        $otherCscQuery = DB::table('csc_depots as d')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->where(function ($query) use ($otherCodes) {
                $query->whereIn('d.csc_id', $otherCodes)
                    ->orWhereIn('d.csc_code', $otherCodes);
            });
        UserDataScope::constrainPlace($otherCscQuery, $request->user(), 'a.area_id', 'd.csc_id');
        $otherCscIds = $otherCodes->isEmpty()
            ? collect()
            : $otherCscQuery
                ->get(['d.csc_id', 'd.csc_code', 'd.csc_name'])
                ->flatMap(fn ($csc) => [
                    $csc->csc_id => (object) [
                        'csc_id' => $csc->csc_id,
                        'csc_code' => $csc->csc_code,
                        'csc_name' => $csc->csc_name,
                    ],
                    $csc->csc_code => (object) [
                        'csc_id' => $csc->csc_id,
                        'csc_code' => $csc->csc_code,
                        'csc_name' => $csc->csc_name,
                    ],
                ]);

        $rows = $rows->map(function ($row) use ($items, $otherCscIds) {
            $otherCscs = collect(explode(',', (string) $row->also_in_cscs))
                ->map(fn ($id) => trim($id))
                ->filter()
                ->map(fn ($id) => $otherCscIds[$id] ?? null)
                ->filter()
                ->unique()
                ->values();
            unset($row->also_in_cscs);

            $row->items = $items->get($row->segment_register_id, collect())->values();
            $row->csc_portions = [[
                'csc_id' => (string) $row->csc_id,
                'csc_code' => $row->csc_code,
                'csc_name' => $row->csc_name,
                'length_km' => (float) $row->length_km,
                'area_name' => $row->area_name,
            ]];
            $row->other_cscs = $otherCscs;
            $row->csc_count = $otherCscs->count() + 1;

            return $row;
        });

        return response()->json($rows);
    }

    private function legacySegments(Request $request)
    {
        $validated = $request->validate([
            'csc_id' => [
                'nullable',
                'string',
                'max:12',
                Rule::exists('csc_depots', 'csc_id')
            ],

            'area_id' => [
                'nullable',
                'string',
                'max:12',
                Rule::exists('areas', 'area_id')
            ],

            'feeder_id' => [
                'nullable',
                'string',
                'max:12',
                Rule::exists('feeders', 'feeder_id')
            ],

            'search' => [
                'nullable',
                'string',
                'max:120'
            ],

            'source' => [
                'nullable',
                Rule::in(['all', 'entered', 'imported'])
            ],

            'limit' => [
                'nullable',
                'integer',
                'min:1',
                'max:2000'
            ],
        ]);

        $limit = $validated['limit'] ?? 300;

        $rows = DB::table('segment_register as sr')
            ->join(
                'csc_depots as d',
                'd.csc_id',
                '=',
                'sr.csc_id'
            )
            ->join(
                'areas as a',
                'a.area_id',
                '=',
                'd.area_id'
            )
            ->leftJoin(
                'feeders as f',
                'f.feeder_id',
                '=',
                'sr.feeder_id'
            )

            ->when(
                $validated['csc_id'] ?? null,
                fn ($q, $id) =>
                    $q->where('sr.csc_id', $id)
            )

            ->when(
                $validated['area_id'] ?? null,
                fn ($q, $id) =>
                    $q->where('d.area_id', $id)
            )

            ->when(
                $validated['feeder_id'] ?? null,
                fn ($q, $id) =>
                    $q->where('sr.feeder_id', $id)
            )

            ->when(
                trim($validated['search'] ?? '') !== '',
                function ($q) use ($validated) {

                    $term = '%' . trim($validated['search']) . '%';

                    $q->where(function ($w) use ($term) {

                        $w->where(
                            'sr.segment_code',
                            'like',
                            $term
                        )

                        ->orWhere(
                            'd.csc_name',
                            'like',
                            $term
                        )

                        ->orWhere(
                            'd.csc_code',
                            'like',
                            $term
                        )

                        ->orWhere(
                            'f.feeder_code',
                            'like',
                            $term
                        );
                    });
                }
            )

            ->when(
                ($validated['source'] ?? 'all') !== 'all',
                fn ($q) =>
                    ($validated['source'] === 'entered')

                        ? $q->whereIn(
                            'sr.source_file',
                            [
                                'dashboard-entry',
                                'excel-import'
                            ]
                        )

                        : $q->where(function ($w) {

                            $w->whereNull(
                                'sr.source_file'
                            )

                            ->orWhereNotIn(
                                'sr.source_file',
                                [
                                    'dashboard-entry',
                                    'excel-import'
                                ]
                            );
                        })
            )

            ->select([
                'sr.segment_register_id',
                'sr.segment_code',
                'sr.length_km',
                'sr.voltage_level',
                'sr.status',
                'sr.remarks',
                'sr.source_file',
                'sr.created_at',

                'd.csc_id',
                'd.csc_code',
                'd.csc_name',

                'a.area_id',
                'a.area_name',

                'f.feeder_id',
                'f.feeder_code',
                'f.feeder_name',
            ])

            ->orderByDesc('sr.segment_register_id')
            ->limit($limit)
            ->get();

        /*
         * Attach asset breakdown.
         */
        $breakdown = DB::table('segment_asset as sa')
            ->join(
                'asset_types as t',
                't.asset_type_id',
                '=',
                'sa.asset_type_id'
            )

            ->whereIn(
                'sa.segment_register_id',
                $rows->pluck('segment_register_id')
            )

            ->select([
                'sa.segment_register_id',
                'sa.asset_type_id',
                'sa.quantity',
                'sa.unit_of_measure',
                't.type_name',
            ])

            ->get()
            ->groupBy('segment_register_id');

        /*
         * CSC portions for crossing segments.
         */
        $portions = DB::table('segment_csc as sc')
            ->join(
                'csc_depots as d',
                'd.csc_id',
                '=',
                'sc.csc_id'
            )

            ->join(
                'areas as a',
                'a.area_id',
                '=',
                'd.area_id'
            )

            ->whereIn(
                'sc.segment_register_id',
                $rows->pluck('segment_register_id')
            )

            ->select([
                'sc.segment_register_id',
                'sc.csc_id',
                'sc.length_km',
                'd.csc_code',
                'd.csc_name',
                'a.area_name',
            ])

            ->orderByDesc('sc.length_km')
            ->get()
            ->groupBy('segment_register_id');

        $rows = $rows->map(
            function ($row) use ($breakdown, $portions) {

                $row->items = $breakdown
                    ->get(
                        $row->segment_register_id,
                        collect()
                    )
                    ->values();

                $parts = $portions
                    ->get(
                        $row->segment_register_id,
                        collect()
                    )
                    ->values();

                $row->csc_portions = $parts;

                $row->csc_count =
                    $parts->count() > 0
                        ? $parts->count()
                        : 1;

                return $row;
            }
        );

        return response()->json($rows);
    }

    /**
     * Everything the entry form needs.
     */
    public function formOptions(Request $request)
    {
        $user = $request->user();
        $areas = DB::table('areas')->where('is_active', 1);
        $cscs = DB::table('csc_depots')->where('is_active', 1);
        UserDataScope::constrainPlace($cscs, $user, 'area_id', 'csc_id');
        if (! UserDataScope::isAdmin($user) && $user->scope_level !== 'province') {
            if ($user->scope_level === 'service_centre') {
                $areas->where('area_id', DB::table('csc_depots')
                    ->select('area_id')
                    ->where('csc_id', UserDataScope::serviceCentreId($user)));
            } elseif ($user->scope_level === 'own_records') {
                $areas->whereRaw('1 = 0');
            } else {
                $areas->where('area_id', UserDataScope::areaId($user));
            }
        }
        $areaIds = (clone $areas)->select('area_id');

        return response()->json([

            'provinces' => DB::table('provinces')
                ->select(
                    'province_id',
                    'province_name'
                )
                ->when(! UserDataScope::isAdmin($user) && $user->scope_level !== 'province', function ($query) use ($areaIds) {
                    $query->whereIn('province_id', DB::table('areas')
                        ->whereIn('area_id', $areaIds)
                        ->select('province_id'));
                })
                ->orderBy('province_name')
                ->get(),

            'areas' => (clone $areas)
                ->select(
                    'area_id',
                    'province_id',
                    'area_code',
                    'area_name'
                )
                ->orderBy('area_name')
                ->get(),

            'cscs' => (clone $cscs)
                ->select(
                    'csc_id',
                    'area_id',
                    'csc_code',
                    'csc_name'
                )
                ->orderBy('csc_name')
                ->get(),

            'feeders' => DB::table('feeders')
                ->select(
                    'feeder_id',
                    'feeder_code',
                    'feeder_name',
                    'origin_csc_id',
                    'voltage_level'
                )
                ->where('status', '!=', 'RETIRED')
                ->whereIn('origin_csc_id', (clone $cscs)->select('csc_id'))
                ->orderBy('feeder_code')
                ->get(),

            /*
             * Conductor types are loaded dynamically from
             * the asset catalogue.
             */
            'conductorTypes' =>
                $this->assetTypes(self::CONDUCTOR_CATEGORY),

            /*
             * Other counted assets.
             */
            'countedTypes' =>
                $this->countedAssetTypes(),

            'voltageLevels' => [
                '33kV',
                '11kV',
                '400V'
            ],
        ]);
    }

    /* ============================= WRITE ============================= */

    /**
     * Records a segment in the live segments table.
     */
    public function storeSegment(Request $request)
    {
        $data = $request->validate([
            'cscs' => ['required', 'array', 'min:1', 'max:6'],
            'cscs.*.csc_id' => ['required', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],
            'cscs.*.length_km' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'feeder_id' => ['required', 'string', 'max:12', Rule::exists('feeders', 'feeder_id')],
            'segment_code' => ['required', 'string', 'max:30'],
            'voltage_level' => ['nullable', Rule::in(['33kV', '11kV', '400V'])],
            'status' => ['nullable', Rule::in(['ACTIVE', 'PLANNED', 'RETIRED'])],
            'remarks' => ['nullable', 'string', 'max:500'],
            'items' => ['nullable', 'array', 'max:60'],
            'items.*.asset_type_id' => ['required', 'string', 'max:12', Rule::exists('asset_types', 'asset_type_id')],
            'items.*.quantity' => ['required', 'numeric', 'min:0', 'max:1000000'],
            // Once for the whole segment, however many CSCs it crosses.
            'gis_length_km' => SegmentGis::rules(),
        ], SegmentGis::messages());

        $gisKm = SegmentGis::normalise($data['gis_length_km'] ?? null);
        if ($gisKm !== null && ! SegmentGis::exists()) {
            return response()->json(SegmentGis::unavailable(), 422);
        }

        $portions = collect($data['cscs'])
            ->groupBy('csc_id')
            ->map(fn ($rows, $id) => [
                'csc_id' => (string) $id,
                'length_km' => round($rows->sum(fn ($row) => (float) ($row['length_km'] ?? 0)), 4),
            ])
            ->sortByDesc('length_km')
            ->values();
        $primaryCscId = $portions->first()['csc_id'];
        $segmentCode = trim($data['segment_code']);

        if (DB::table('segments')->where('segment_code', $segmentCode)->exists()) {
            return response()->json([
                'message' => "Segment {$segmentCode} already exists.",
                'errors' => ['segment_code' => ["Segment {$segmentCode} already exists."]],
            ], 422);
        }

        $cscCodes = DB::table('csc_depots')
            ->whereIn('csc_id', $portions->pluck('csc_id'))
            ->pluck('csc_code', 'csc_id');
        $extraCscs = $portions->skip(1)->pluck('csc_id')->map(
            fn ($id) => (string) ($cscCodes[$id] ?? $id)
        );
        if (strlen($extraCscs->implode(',')) > 60) {
            return response()->json([
                'message' => 'The selected additional CSC codes exceed the live database limit.',
                'errors' => ['cscs' => ['Select fewer CSCs or shorter CSC codes.']],
            ], 422);
        }
        $items = collect($data['items'] ?? [])
            ->filter(fn ($item) => (float) $item['quantity'] > 0)
            ->values();
        $types = DB::table('asset_types as t')
            ->whereIn('t.asset_type_id', $items->pluck('asset_type_id'))
            ->select('t.asset_type_id', 't.type_code', 't.unit_of_measure')
            ->get()
            ->keyBy('asset_type_id');
        $placeCode = DB::table('csc_depots')->where('csc_id', $primaryCscId)->value('csc_code');
        $userId = $request->user()?->getKey();

        $segmentNo = DB::transaction(function () use ($data, $portions, $primaryCscId, $segmentCode, $extraCscs, $items, $types, $placeCode, $userId, $gisKm) {
            $segmentNo = IdSequence::next('segments');
            DB::table('segments')->insert([
                'segment_no' => $segmentNo,
                'segment_code' => $segmentCode,
                'csc_id' => $primaryCscId,
                'also_in_cscs' => $extraCscs->isEmpty() ? null : $extraCscs->implode(','),
                'feeder_id' => $data['feeder_id'] ?? null,
                'length_km' => $portions->sum('length_km'),
                'voltage_level' => $data['voltage_level'] ?? '33kV',
                'status' => $data['status'] ?? 'ACTIVE',
                'remarks' => $data['remarks'] ?? null,
                'source_file' => 'dashboard-entry',
                'created_by' => $userId,
                'created_at' => now(),
                'updated_by' => $userId,
                'updated_at' => now(),
            ] + (SegmentGis::exists() ? ['gis_length_km' => $gisKm] : []));

            foreach ($items as $item) {
                $type = $types[$item['asset_type_id']];
                $assetId = IdSequence::next('assets');
                $prefix = substr($placeCode . '-' . $type->type_code, 0, 33) . '-';
                $lastCode = DB::table('assets')
                    ->where('asset_code', 'like', $prefix . '%')
                    ->orderByDesc('asset_code')
                    ->value('asset_code');
                $next = $lastCode ? ((int) substr($lastCode, strlen($prefix))) + 1 : 1;

                DB::table('assets')->insert([
                    'asset_id' => $assetId,
                    'asset_code' => $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT),
                    'asset_type_id' => $item['asset_type_id'],
                    'csc_id' => $primaryCscId,
                    'segment_id' => $segmentNo,
                    'quantity' => $item['quantity'],
                    'unit_of_measure' => $type->unit_of_measure,
                    'condition_status' => 'UNKNOWN',
                    'status' => 'ACTIVE',
                    'remarks' => $data['remarks'] ?? null,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return $segmentNo;
        });

        return response()->json([
            'message' => "Segment {$segmentCode} saved under the owning CSC.",
            'segment_no' => $segmentNo,
            'csc_id' => $primaryCscId,
            'length_km' => (float) $portions->sum('length_km'),
            'also_in_cscs' => $extraCscs,
        ], 201);
    }

    private function legacyStoreSegment(Request $request)
    {
        $data = $request->validate([

            'cscs' => [
                'required',
                'array',
                'min:1',
                'max:6'
            ],

            'cscs.*.csc_id' => [
                'required',
                'string',
                'max:12',
                Rule::exists(
                    'csc_depots',
                    'csc_id'
                )
            ],

            'cscs.*.length_km' => [
                'nullable',
                'numeric',
                'min:0',
                'max:100000'
            ],

            'feeder_id' => [
                'nullable',
                'string',
                'max:12',
                Rule::exists(
                    'feeders',
                    'feeder_id'
                )
            ],

            'segment_code' => [
                'required',
                'string',
                'max:60'
            ],

            'voltage_level' => [
                'nullable',
                Rule::in([
                    '33kV',
                    '11kV',
                    '400V'
                ])
            ],

            'status' => [
                'nullable',
                Rule::in([
                    'ACTIVE',
                    'PLANNED',
                    'RETIRED'
                ])
            ],

            'remarks' => [
                'nullable',
                'string',
                'max:2000'
            ],

            /*
             * These are the selected conductor/countable
             * asset types from the frontend.
             */
            'items' => [
                'nullable',
                'array',
                'max:60'
            ],

            'items.*.asset_type_id' => [
                'required',
                'string',
                'max:12',
                Rule::exists(
                    'asset_types',
                    'asset_type_id'
                )
            ],

            'items.*.quantity' => [
                'required',
                'numeric',
                'min:0',
                'max:1000000'
            ],
        ]);

        $code = trim(
            $data['segment_code']
        );

        /*
         * Combine duplicate CSC entries.
         */
        $portions = collect($data['cscs'])
            ->groupBy('csc_id')
            ->map(
                fn ($rows, $cscId) => [
                    'csc_id' => (string) $cscId,

                    'length_km' => round(
                        $rows->sum(
                            fn ($r) =>
                                (float) (
                                    $r['length_km'] ?? 0
                                )
                        ),
                        4
                    ),
                ]
            )
            ->sortByDesc('length_km')
            ->values();

        $primaryCscId =
            $portions->first()['csc_id'];

        $totalKm =
            round(
                $portions->sum('length_km'),
                4
            );

        $isSplit =
            $portions->count() > 1;

        /*
         * Check duplicate segment code within the
         * owning CSC.
         */
        $clash = DB::table('segment_register')
            ->where(
                'csc_id',
                $primaryCscId
            )
            ->where(
                'segment_code',
                $code
            )
            ->exists();

        if ($clash) {

            return response()->json([
                'message' =>
                    "Segment {$code} already exists for this CSC.",

                'errors' => [
                    'segment_code' => [
                        "Segment {$code} already exists for this CSC."
                    ],
                ],
            ], 422);
        }

        /*
         * Remove zero-quantity items.
         */
        $items = collect(
            $data['items'] ?? []
        )
            ->filter(
                fn ($i) =>
                    (float) $i['quantity'] > 0
            )
            ->values();

        /*
         * Get unit from asset catalogue.
         */
        $units = DB::table('asset_types')
            ->whereIn(
                'asset_type_id',
                $items->pluck('asset_type_id')
            )
            ->pluck(
                'unit_of_measure',
                'asset_type_id'
            );

        /*
         * Save everything inside one transaction.
         */
        $registerId = DB::transaction(
            function () use (
                $data,
                $code,
                $items,
                $units,
                $portions,
                $primaryCscId,
                $totalKm,
                $isSplit
            ) {

                $registerId =
                    IdSequence::next(
                        'segment_register'
                    );

                /*
                 * Main segment record.
                 */
                DB::table('segment_register')
                    ->insert([

                        'segment_register_id' =>
                            $registerId,

                        'csc_id' =>
                            $primaryCscId,

                        'feeder_id' =>
                            $data['feeder_id'] ?? null,

                        'segment_id' =>
                            null,

                        'segment_code' =>
                            $code,

                        'length_km' =>
                            $totalKm,

                        'voltage_level' =>
                            $data['voltage_level']
                            ?? '33kV',

                        'status' =>
                            $data['status']
                            ?? 'ACTIVE',

                        'remarks' =>
                            $data['remarks']
                            ?? null,

                        'source_file' =>
                            'dashboard-entry',

                        'created_at' =>
                            now(),

                        'updated_at' =>
                            now(),
                    ]);

                /*
                 * Save CSC portions only when
                 * the segment crosses CSC boundaries.
                 */
                if ($isSplit) {

                    foreach (
                        $portions as $portion
                    ) {

                        DB::table('segment_csc')
                            ->insert([

                                'segment_csc_id' =>
                                    IdSequence::next(
                                        'segment_csc'
                                    ),

                                'segment_register_id' =>
                                    $registerId,

                                'csc_id' =>
                                    $portion['csc_id'],

                                'length_km' =>
                                    $portion['length_km'],

                                'created_at' =>
                                    now(),

                                'updated_at' =>
                                    now(),
                            ]);
                    }
                }

                /*
                 * Save selected asset/conductor types.
                 */
                foreach (
                    $items as $item
                ) {

                    DB::table('segment_asset')
                        ->insert([

                            'segment_asset_id' =>
                                IdSequence::next(
                                    'segment_asset'
                                ),

                            'segment_register_id' =>
                                $registerId,

                            'asset_type_id' =>
                                $item['asset_type_id'],

                            'quantity' =>
                                $item['quantity'],

                            /*
                             * Unit comes from asset_types,
                             * not from the frontend.
                             */
                            'unit_of_measure' =>
                                $units[
                                    $item['asset_type_id']
                                ] ?? 'nos',

                            'created_at' =>
                                now(),

                            'updated_at' =>
                                now(),
                        ]);
                }

                return $registerId;
            }
        );

        return response()->json([

            'message' =>
                $isSplit
                    ? "Segment {$code} saved across {$portions->count()} CSCs."
                    : "Segment {$code} saved.",

            'segment_register_id' =>
                $registerId,

            'total_km' =>
                $totalKm,

            'csc_portions' =>
                $portions->count(),

            'items_saved' =>
                $items->count(),
        ], 201);
    }

    /* ============================= HELPERS ============================ */

    /**
     * Get asset types belonging to a category.
     *
     * For conductor dropdown:
     *
     * asset_categories
     *       ↓
     * category_name = "Conductor"
     *       ↓
     * asset_types
     *       ↓
     * conductorTypes
     */
    private function segmentLengthRollup(string $level, $user)
    {
        $query = DB::table('segments as s')
            ->join('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->leftJoin('feeders as f', 'f.feeder_id', '=', 's.feeder_id')
            ->where('s.status', 'ACTIVE');
        UserDataScope::constrainPlace($query, $user, 'a.area_id', 'd.csc_id');

        $group = match ($level) {
            'area' => [
                'a.area_id', 'a.area_code', 'a.area_name',
            ],
            'csc' => [
                'd.csc_id', 'd.csc_code', 'd.csc_name',
                'a.area_id', 'a.area_code', 'a.area_name',
            ],
            default => [
                'f.feeder_id', 'f.feeder_code', 'f.feeder_name',
                'd.csc_id', 'd.csc_code', 'd.csc_name',
                'a.area_id', 'a.area_code', 'a.area_name',
            ],
        };

        $fields = match ($level) {
            'area' => [
                'a.area_id', 'a.area_code', 'a.area_name',
            ],
            'csc' => [
                'd.csc_id', 'd.csc_code', 'd.csc_name',
                'a.area_id', 'a.area_code', 'a.area_name',
            ],
            default => [
                'f.feeder_id', 'f.feeder_code', 'f.feeder_name',
                'd.csc_id', 'd.csc_code', 'd.csc_name',
                'a.area_id', 'a.area_code', 'a.area_name',
            ],
        };

        return $query
            ->select($fields)
            ->selectRaw('COUNT(s.segment_no) AS segment_count')
            ->selectRaw('SUM(s.length_km) AS total_km')
            ->addSelect(SegmentGis::sums())
            ->groupBy(...$group);
    }

    private function assetTypes(
        string $categoryName
    ) {

        return DB::table(
            'asset_types as t'
        )

            ->join(
                'asset_categories as c',
                'c.category_id',
                '=',
                't.category_id'
            )

            ->where(
                'c.category_name',
                $categoryName
            )

            ->select(
                't.asset_type_id',
                't.type_name',
                't.unit_of_measure',
                'c.category_name'
            )

            ->orderBy(
                't.asset_type_id'
            )

            ->get();
    }

    /**
     * Get all counted asset types.
     */
    private function countedAssetTypes()
    {
        return DB::table(
            'asset_types as t'
        )

            ->leftJoin(
                'asset_categories as c',
                'c.category_id',
                '=',
                't.category_id'
            )

            ->where(
                't.unit_of_measure',
                'nos'
            )

            ->select(
                't.asset_type_id',
                't.type_name',
                't.unit_of_measure',
                'c.category_name'
            )

            ->orderBy(
                't.asset_type_id'
            )

            ->get();
    }
}