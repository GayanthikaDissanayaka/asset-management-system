<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AssetRegister;
use App\Support\UserDataScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Support\IdSequence;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The asset explorer.
 *
 * AssetRegister composes rows from the live assets, transformers,
 * switchgear, poles, power_lines and generators tables so all explorer
 * roll-ups use the same source.
 *
 * UNITS. asset_types measures poles in `nos` and conductor in `km`, and
 * both arrive in the same quantity column. Every total here is reported
 * per unit_of_measure and never as one number, because a count of poles
 * added to a length of line is not a quantity of anything.
 */
class AssetExplorerController extends Controller
{
    /**
     * Categories with a table of their own: category_code => [table, key].
     * Their triggers refuse a type from any other category.
     */
    private const SEPARATE_TABLES = [
        'POLE'       => ['poles', 'pole_id'],
        'POWER_LINE' => ['power_lines', 'line_id'],
        'GENERATORS' => ['generators', 'generator_id'],
    ];

    /*
     * A Pole Line or Tower Line entry from Add assets carries three facts.
     * The conductor (or, for a voltage with no conductors, the voltage
     * group itself) is the record's asset_type_id, as before, so every
     * conductor figure keeps working. The line kind and the voltage go
     * beside it in power_lines.line_type_id and voltage_class
     * (database/sql/add_power_line_kind_voltage.sql). Mirrored in
     * AddAssetsDialog.jsx.
     */
    private const LINE_KIND_CODES = ['LN_POLE', 'LN_TOWER'];

    private const VOLTAGE_GROUPS = ['MV' => 'LN_MV', 'LV' => 'LN_LV', 'HV' => 'LN_HV'];

    /* ============================== READS ============================= */

    /**
     * The headline figures for whatever is currently filtered.
     *
     * Records and quantities are different questions and both are asked:
     * one `assets` row can carry forty poles, so 14 pole records are 186
     * poles.
     */
    public function summary(Request $request)
    {
        $filters = $this->filters($request);

        $byUnit = $this->scoped($filters, $request->user())
            ->select('unit_of_measure')
            ->selectRaw('COUNT(*) AS records')
            ->selectRaw('SUM(quantity) AS quantity')
            ->groupBy('unit_of_measure')
            ->orderBy('unit_of_measure')
            ->get();

        $spread = $this->scoped($filters, $request->user())
            ->selectRaw('COUNT(*) AS records')
            ->selectRaw('COUNT(DISTINCT csc_id)      AS csc_count')
            ->selectRaw('COUNT(DISTINCT area_id)     AS area_count')
            ->selectRaw('COUNT(DISTINCT category_id) AS category_count')
            ->selectRaw('COUNT(DISTINCT asset_type_id) AS type_count')
            ->first();

        // Named separately because they are what the province is asked
        // about most, and because both are whole registers of their own.
        $registers = $this->scoped($filters, $request->user())
            ->where('category_name', 'Switchgear')
            ->select('category_name')
            ->selectRaw('SUM(quantity) AS quantity')
            ->groupBy('category_name')
            ->pluck('quantity', 'category_name');

        $transformerRecords = $this->scoped($filters, $request->user())
            ->whereIn('source', ['assets', 'transformers'])
            ->where('category_name', 'Transformer')
            ->count();

        return response()->json([
            'records'        => (int) ($spread->records ?? 0),
            'csc_count'      => (int) ($spread->csc_count ?? 0),
            'area_count'     => (int) ($spread->area_count ?? 0),
            'category_count' => (int) ($spread->category_count ?? 0),
            'type_count'     => (int) ($spread->type_count ?? 0),
            'by_unit'        => $byUnit,
            'counted_units'  => (float) ($byUnit->firstWhere('unit_of_measure', 'nos')->quantity ?? 0),
            'line_km'        => (float) ($byUnit->firstWhere('unit_of_measure', 'km')->quantity ?? 0),
            'transformers'   => (int) $transformerRecords,
            'switchgear'     => (float) ($registers['Switchgear'] ?? 0),
        ]);
    }

    /**
     * Categories, each carrying the types inside it.
     *
     * This is the drill-down in one payload: the page draws a card per
     * category, and opening one reveals its types without a second
     * request. Two round trips would let the card and its contents be
     * filtered differently for a moment, and show a category whose types
     * did not add up to it.
     *
     * A category with nothing in it is still returned, so the list is a
     * catalogue of what can be recorded rather than only what has been.
     */
    public function catalog(Request $request)
    {
        $filters = $this->filters($request);

        $rows = $this->scoped($filters, $request->user())
            ->select([
                'category_id', 'category_name', 'category_order',
                'asset_type_id', 'type_code', 'type_name', 'type_order',
                'unit_of_measure',
            ])
            ->selectRaw('COUNT(*) AS records')
            ->selectRaw('SUM(quantity) AS quantity')
            ->selectRaw('COUNT(DISTINCT csc_id) AS csc_count')
            ->selectRaw('COUNT(DISTINCT area_id) AS area_count')
            ->groupBy(
                'category_id', 'category_name', 'category_order',
                'asset_type_id', 'type_code', 'type_name', 'type_order',
                'unit_of_measure'
            )
            ->get();

        /*
         * The per-category distinct counts, asked of the database rather
         * than folded up from the type rows above.
         *
         * A category spread over ten CSCs through several types is in
         * ten CSCs, but no single type need be in more than three, so
         * taking the largest type's figure would report three. Only the
         * database can answer a COUNT(DISTINCT) across the group.
         */
        $perCategory = $this->scoped($filters, $request->user())
            ->select('category_id')
            ->selectRaw('COUNT(DISTINCT csc_id) AS csc_count')
            ->selectRaw('COUNT(DISTINCT area_id) AS area_count')
            ->selectRaw('COUNT(DISTINCT asset_type_id) AS type_count')
            ->groupBy('category_id')
            ->get()
            ->keyBy('category_id');

        // Types that exist in the catalogue but hold nothing under the
        // current filters, so a CSC with no reclosers says "0 reclosers"
        // instead of leaving the reader to notice the absence.
        $empty = DB::table('asset_types as t')
            ->join('asset_categories as c', 'c.category_id', '=', 't.category_id')
            ->where('t.is_active', 1)
            ->whereNotIn('t.asset_type_id', $rows->pluck('asset_type_id')->filter()->all() ?: [0])
            ->select([
                'c.category_id', 'c.category_name',
                'c.display_order as category_order',
                't.asset_type_id', 't.type_code', 't.type_name',
                't.display_order as type_order', 't.unit_of_measure',
            ])
            ->selectRaw('0 AS records')
            ->selectRaw('0 AS quantity')
            ->selectRaw('0 AS csc_count')
            ->selectRaw('0 AS area_count')
            ->get();

        $categories = $rows->concat($empty)
            ->groupBy('category_id')
            ->map(function ($types, $categoryId) use ($perCategory) {
                $first = $types->first();
                $agg   = $perCategory[$categoryId] ?? null;

                return [
                    'category_id'   => (string) $categoryId,
                    'category_name' => $first->category_name,
                    'order'         => (int) $first->category_order,
                    'records'       => (int) $types->sum('records'),
                    'csc_count'     => (int) ($agg->csc_count ?? 0),
                    'area_count'    => (int) ($agg->area_count ?? 0),

                    // Every type the catalogue defines for this category,
                    // including the ones holding nothing — the card is a
                    // list of what can be recorded, not only what has been.
                    'type_count'    => $types->count(),

                    // Per unit, never one number. A category can hold two
                    // units at once: Power Line is km, but the same card
                    // must not imply its km and a neighbour's nos add up.
                    'by_unit' => $types
                        ->groupBy('unit_of_measure')
                        ->map(fn ($g, $unit) => [
                            'unit_of_measure' => $unit,
                            'quantity'        => (float) $g->sum('quantity'),
                            'records'         => (int) $g->sum('records'),
                        ])
                        ->values(),

                    'types' => $types
                        ->sortBy([['type_order', 'asc'], ['type_name', 'asc']])
                        ->map(fn ($t) => [
                            'asset_type_id'   => (string) $t->asset_type_id,
                            'type_code'       => $t->type_code,
                            'type_name'       => $t->type_name,
                            'unit_of_measure' => $t->unit_of_measure,
                            'records'         => (int) $t->records,
                            'quantity'        => (float) $t->quantity,
                            'csc_count'       => (int) $t->csc_count,
                            'area_count'      => (int) $t->area_count,
                        ])
                        ->values(),
                ];
            })
            ->sortBy([['order', 'asc'], ['category_name', 'asc']])
            ->values();

        return response()->json($categories);
    }

    /**
     * The same assets grouped by place, at whichever level is asked for.
     *
     * province / area / csc. The totals reconcile across all three
     * because every level groups the same filtered view -- an asset
     * belongs to exactly one CSC, so unlike line length there is no
     * share to apportion.
     */
    public function breakdown(Request $request)
    {
        $validated = $request->validate([
            'level' => ['nullable', Rule::in(['province', 'area', 'csc'])],
        ]);

        $level = $validated['level'] ?? 'csc';

        [$idColumn, $nameColumn, $codeColumn] = match ($level) {
            'province' => ['province_id', 'province_name', 'province_name'],
            'area'     => ['area_id', 'area_name', 'area_code'],
            default    => ['csc_id', 'csc_name', 'csc_code'],
        };

        $filters = $this->filters($request);

        /*
         * Two queries, because the two questions group differently.
         *
         * Quantities must be split by unit, or poles and kilometres end
         * up in one column. Distinct counts must NOT be, because a place
         * holding 22 counted types and 3 measured types holds 25 types,
         * and taking the larger of the two sub-totals would report 22.
         * The same trap applies to any COUNT(DISTINCT) folded up in PHP.
         */
        $perPlace = $this->scoped($filters, $request->user())
            ->select([
                "{$idColumn} as group_id",
                "{$nameColumn} as group_name",
                "{$codeColumn} as group_code",
            ])
            ->selectRaw('COUNT(*) AS records')
            ->selectRaw('COUNT(DISTINCT asset_type_id) AS type_count')
            ->groupBy('group_id', 'group_name', 'group_code')
            ->get()
            ->keyBy('group_id');

        $perUnit = $this->scoped($filters, $request->user())
            ->select(["{$idColumn} as group_id", 'unit_of_measure'])
            ->selectRaw('SUM(quantity) AS quantity')
            ->groupBy('group_id', 'unit_of_measure')
            ->get()
            ->groupBy('group_id');

        $places = $perPlace
            ->map(function ($place, $groupId) use ($perUnit) {
                $units = $perUnit[$groupId] ?? collect();

                return [
                    'group_id'    => (string) $groupId,
                    'group_name'  => $place->group_name,
                    'group_code'  => $place->group_code,
                    'records'     => (int) $place->records,
                    'type_count'  => (int) $place->type_count,
                    'counted_qty' => (float) $units->where('unit_of_measure', 'nos')->sum('quantity'),
                    'line_km'     => (float) $units->where('unit_of_measure', 'km')->sum('quantity'),
                ];
            })
            ->sortByDesc('records')
            ->values();

        return response()->json([
            'level' => $level,
            'rows'  => $places,
        ]);
    }

    /**
     * Individual asset records -- "view all assets".
     *
     * Paged, because the unfiltered answer is over three thousand rows
     * and sending them all would make the browser do the filtering the
     * database has already done.
     */
    public function records(Request $request)
    {
        $validated = $request->validate([
            'page'  => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'sort'  => ['nullable', Rule::in(['recorded_at', 'quantity', 'asset_code', 'type_name', 'csc_name'])],
            'dir'   => ['nullable', Rule::in(['asc', 'desc'])],
        ]);

        $filters = $this->filters($request);
        $limit   = $validated['limit'] ?? 50;
        $page    = $validated['page'] ?? 1;
        $sort    = $validated['sort'] ?? 'recorded_at';
        $dir     = $validated['dir'] ?? 'desc';

        $total = $this->scoped($filters, $request->user())->count();

        $rows = $this->scoped($filters, $request->user())
            ->select([
                'source', 'source_id', 'asset_code', 'attached_to', 'attached_ref',
                'quantity', 'unit_of_measure', 'capacity_kva', 'condition_status',
                'recorded_at', 'asset_type_id', 'type_name', 'category_id',
                'category_name', 'csc_id', 'csc_code', 'csc_name',
                'area_id', 'area_name', 'province_name',
            ])
            ->orderBy($sort, $dir)
            // A stable tiebreak, or two records sharing a timestamp can
            // swap places between pages and one of them is never seen.
            ->orderBy('source')
            ->orderBy('source_id')
            ->forPage($page, $limit)
            ->get();

        return response()->json([
            'rows'      => $rows,
            'total'     => $total,
            'page'      => $page,
            'limit'     => $limit,
            'last_page' => max(1, (int) ceil($total / $limit)),
        ]);
    }

    /** Everything the filters and the add form need to draw themselves. */
    public function options(Request $request)
    {
        $user = $request->user();
        $areas = DB::table('areas')
            ->where('is_active', 1);
        $cscs = DB::table('csc_depots')
            ->where('is_active', 1);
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
        UserDataScope::constrainPlace($cscs, $user, 'area_id', 'csc_id');

        return response()->json([
            'provinces' => DB::table('provinces')
                ->select('province_id', 'province_name')
                ->when(! UserDataScope::isAdmin($user) && $user->scope_level !== 'province', function ($query) use ($user) {
                    if ($user->scope_level === 'service_centre') {
                        $query->whereIn('province_id', DB::table('areas as a')
                            ->join('csc_depots as d', 'd.area_id', '=', 'a.area_id')
                            ->where('d.csc_id', UserDataScope::serviceCentreId($user))
                            ->select('a.province_id'));
                    } else {
                        $query->whereIn('province_id', DB::table('areas')
                            ->where('area_id', UserDataScope::areaId($user))
                            ->select('province_id'));
                    }
                })
                ->orderBy('province_name')
                ->get(),

            'areas' => (clone $areas)
                ->select('area_id', 'province_id', 'area_code', 'area_name')
                ->orderBy('area_name')
                ->get(),

            'cscs' => (clone $cscs)
                ->select('csc_id', 'area_id', 'csc_code', 'csc_name')
                ->orderBy('csc_name')
                ->get(),

            'categories' => DB::table('asset_categories')
                ->select('category_id', 'category_code', 'category_name')
                ->where('is_active', 1)
                ->orderBy('display_order')
                ->get(),

            // parent_type_id is the catalogue tree the Add assets dialog
            // follows (MV Line -> Weasel ...). Sent only where the column
            // exists, so an older database still loads the page.
            'types' => DB::table('asset_types as t')
                ->join('asset_categories as c', 'c.category_id', '=', 't.category_id')
                ->where('t.is_active', 1)
                ->select(array_merge([
                    't.asset_type_id', 't.category_id', 't.type_code', 't.type_name',
                    't.unit_of_measure', 't.allow_decimal', 't.rated_kva', 'c.category_name',
                ], Schema::hasColumn('asset_types', 'parent_type_id') ? ['t.parent_type_id'] : []))
                ->orderBy('c.display_order')
                ->orderBy('t.display_order')
                ->get(),

            'conditions' => ['NEW', 'GOOD', 'FAIR', 'POOR', 'FAULTY', 'UNKNOWN'],
        ]);
    }

    /**
     * The asset catalogue, straight from `asset_categories` and
     * `asset_types`.
     *
     * The other reads start from what has been recorded and describe the
     * classification as a side effect, so a type nobody has entered
     * simply does not appear. This one starts from the two reference
     * tables, so every category and every type the database defines is
     * listed whether or not anything has been recorded against it, and
     * the holdings are joined on.
     *
     * That is the difference between "here is what we have" and "here is
     * everything we can record, and how much of each we have" — the
     * second is what tells a reader that the province holds no Zebra
     * conductor at all, rather than leaving them to notice a gap.
     */
    public function typeCatalogue(Request $request)
    {
        $filters = $this->filters($request);

        // What is actually held, per type, under the current filters.
        $held = $this->scoped($filters, $request->user())
            ->select('asset_type_id')
            ->selectRaw('COUNT(*) AS records')
            ->selectRaw('SUM(quantity) AS quantity')
            ->selectRaw('COUNT(DISTINCT csc_id) AS csc_count')
            ->selectRaw('COUNT(DISTINCT area_id) AS area_count')
            ->groupBy('asset_type_id')
            ->get()
            ->keyBy('asset_type_id');

        $rows = DB::table('asset_types as t')
            ->join('asset_categories as c', 'c.category_id', '=', 't.category_id')
            ->select([
                't.asset_type_id', 't.type_code', 't.type_name',
                't.unit_of_measure', 't.is_line_asset', 't.rated_kva',
                't.allow_decimal', 't.is_active',
                't.display_order as type_order',
                'c.category_id', 'c.category_code', 'c.category_name',
                'c.display_order as category_order',
            ])
            ->orderBy('c.display_order')
            ->orderBy('c.category_id')
            ->orderBy('t.display_order')
            ->orderBy('t.asset_type_id')
            ->get()
            ->map(function ($t) use ($held) {
                $h = $held[$t->asset_type_id] ?? null;

                return [
                    'asset_type_id'   => (string) $t->asset_type_id,
                    'type_code'       => $t->type_code,
                    'type_name'       => $t->type_name,
                    'unit_of_measure' => $t->unit_of_measure,
                    'is_line_asset'   => (bool) $t->is_line_asset,
                    'allow_decimal'   => (bool) $t->allow_decimal,
                    'rated_kva'       => $t->rated_kva !== null ? (int) $t->rated_kva : null,
                    'is_active'       => (bool) $t->is_active,
                    'category_id'     => (string) $t->category_id,
                    'category_code'   => $t->category_code,
                    'category_name'   => $t->category_name,

                    'records'    => (int) ($h->records ?? 0),
                    'quantity'   => (float) ($h->quantity ?? 0),
                    'csc_count'  => (int) ($h->csc_count ?? 0),
                    'area_count' => (int) ($h->area_count ?? 0),
                ];
            });

        return response()->json([
            'rows' => $rows->values(),

            'category_count' => $rows->pluck('category_id')->unique()->count(),
            'type_count'     => $rows->count(),

            // Per unit, never one number: `nos` and `km` do not add.
            'totals' => $rows
                ->groupBy('unit_of_measure')
                ->map(fn ($g, $unit) => [
                    'unit_of_measure' => $unit,
                    'types'           => $g->count(),
                    'records'         => (int) $g->sum('records'),
                    'quantity'        => (float) $g->sum('quantity'),
                ])
                ->values(),
        ]);
    }

    /**
     * The live database has no usage-history table, so this legacy
     * endpoint returns current holdings rather than historical entries.
     */
    public function used(Request $request)
    {
        $validated = $request->validate([
            'csc_id'        => ['nullable', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],
            'area_id'       => ['nullable', 'string', 'max:12', Rule::exists('areas', 'area_id')],
            'asset_type_id' => ['nullable', 'string', 'max:12', Rule::exists('asset_types', 'asset_type_id')],
            'limit'         => ['nullable', 'integer', 'min:1', 'max:500'],
            'page'          => ['nullable', 'integer', 'min:1'],
        ]);

        $base = fn () => UserDataScope::constrainPlace(
            AssetRegister::query(),
            $request->user(),
            'area_id',
            'csc_id'
        )
            ->when($validated['csc_id'] ?? null, fn ($q, $v) => $q->where('csc_id', $v))
            ->when($validated['area_id'] ?? null, fn ($q, $v) => $q->where('area_id', $v))
            ->when($validated['asset_type_id'] ?? null, fn ($q, $v) => $q->where('asset_type_id', $v));

        $limit = $validated['limit'] ?? 50;
        $page  = $validated['page'] ?? 1;

        return response()->json([
            'rows' => $base()
                ->orderByDesc('recorded_at')
                ->orderByDesc('source_id')
                ->forPage($page, $limit)
                ->get(),

            'total' => $base()->count(),

            // Per unit, never one number.
            'totals' => $base()
                ->select('unit_of_measure')
                ->selectRaw('COUNT(*) AS entries')
                ->selectRaw('SUM(quantity) AS quantity')
                ->groupBy('unit_of_measure')
                ->get(),

            'page'  => $page,
            'limit' => $limit,
        ]);
    }

    /* ========================== CUSTOM REPORT ========================= */

    /**
     * What a custom report can be grouped by, in the order the columns
     * appear.
     *
     * `group` is every column the choice selects, and so must be grouped
     * on under ONLY_FULL_GROUP_BY; `raw` is a computed column, grouped on
     * by its alias; `order` is how its rows sort. Unit of measure is not
     * offered because it is always grouped on, for the reason at the top
     * of this class.
     *
     * Capacity is the rating recorded on the row, falling back to the
     * type's nameplate rating (asset_types.rated_kva), so a substation
     * entered without one still lands under its type's kVA.
     */
    private const REPORT_GROUPS = [
        'area'      => ['label' => 'Area', 'show' => 'area_name', 'group' => ['area_id', 'area_name'], 'order' => ['area_name']],
        'csc'       => ['label' => 'CSC', 'show' => 'csc_name', 'group' => ['csc_id', 'csc_name'], 'order' => ['csc_name']],
        'category'  => ['label' => 'Category', 'show' => 'category_name', 'group' => ['category_id', 'category_name', 'category_order'], 'order' => ['category_order']],
        'type'      => ['label' => 'Asset type', 'show' => 'type_name', 'group' => ['asset_type_id', 'type_name', 'category_order', 'type_order'], 'order' => ['category_order', 'type_order']],
        'capacity'  => [
            'label' => 'Capacity', 'show' => 'capacity', 'group' => [],
            'raw'   => 'COALESCE(capacity_kva, (SELECT t.rated_kva FROM asset_types t WHERE t.asset_type_id = asset_register.asset_type_id)) AS capacity',
            'order' => ['capacity IS NULL', 'capacity'],
        ],
        'condition' => ['label' => 'Condition', 'show' => 'condition_status', 'group' => ['condition_status'], 'order' => ['condition_status']],
        'month'     => ['label' => 'Month recorded', 'show' => 'month', 'group' => [], 'raw' => "DATE_FORMAT(recorded_at, '%Y-%m') AS month", 'order' => ['month']],
    ];

    /** Grouped results are small; this only stops a runaway combination. */
    private const REPORT_ROW_LIMIT = 5000;

    /**
     * Category names as the Reports page shows them, keyed by
     * asset_categories.category_name. Display only: the catalogue and
     * every other page keep the stored name. Mirrored in
     * frontend/src/pages/Reports/CustomReport.jsx (CATEGORY_NAMES).
     */
    private const REPORT_CATEGORY_NAMES = [
        'Substation' => 'Capacity',
    ];

    /**
     * A report built from whatever the reader asks for.
     *
     * The same filters as every other read here, so "poles in Badulla
     * CSC" on the Reports page is the number the Assets page shows for
     * that filter. On top of them: a recorded-between date range, and a
     * choice of what to break the answer down by. With no breakdown the
     * answer is one line per unit.
     *
     * `?format=xlsx` returns the same rows as a workbook, so the table on
     * screen and the file downloaded can never disagree.
     */
    public function report(Request $request)
    {
        $filters = $this->filters($request);

        $extra = $request->validate([
            'group_by'  => ['nullable', 'string', 'max:80'],
            'date_from' => ['nullable', 'date'],
            'date_to'   => ['nullable', 'date', 'after_or_equal:date_from'],
            'format'    => ['nullable', Rule::in(['json', 'xlsx'])],
        ]);

        $asked   = array_filter(explode(',', $extra['group_by'] ?? ''));
        $unknown = array_diff($asked, array_keys(self::REPORT_GROUPS));
        if ($unknown) {
            throw ValidationException::withMessages([
                'group_by' => 'Cannot group by: ' . implode(', ', $unknown) . '.',
            ]);
        }

        // Canonical order, whatever order they were ticked in.
        $groups = array_values(array_intersect(array_keys(self::REPORT_GROUPS), $asked));
        $raw    = array_filter($groups, fn ($g) => isset(self::REPORT_GROUPS[$g]['raw']));

        $plain = ['unit_of_measure'];
        foreach ($groups as $g) {
            $plain = array_merge($plain, self::REPORT_GROUPS[$g]['group']);
        }
        $plain = array_values(array_unique($plain));

        $query = $this->scoped($filters, $request->user())
            ->when($extra['date_from'] ?? null, fn ($q, $v) => $q->whereDate('recorded_at', '>=', $v))
            ->when($extra['date_to'] ?? null, fn ($q, $v) => $q->whereDate('recorded_at', '<=', $v))
            ->select($plain);

        foreach ($raw as $g) {
            $query->selectRaw(self::REPORT_GROUPS[$g]['raw']);
        }

        $query->selectRaw('COUNT(*) AS records')
            ->selectRaw('SUM(quantity) AS quantity')
            ->groupBy(array_merge($plain, array_map(fn ($g) => self::REPORT_GROUPS[$g]['show'], $raw)));

        // Raw because capacity sorts its unrated rows last.
        foreach ($groups as $g) {
            foreach (self::REPORT_GROUPS[$g]['order'] as $column) {
                $query->orderByRaw($column);
            }
        }
        $query->orderBy('unit_of_measure');

        $fetched   = $query->limit(self::REPORT_ROW_LIMIT + 1)->get();
        $truncated = $fetched->count() > self::REPORT_ROW_LIMIT;

        $rows = $fetched->take(self::REPORT_ROW_LIMIT)
            ->map(function ($r) use ($groups) {
                $row = [];
                foreach ($groups as $g) {
                    $show = self::REPORT_GROUPS[$g]['show'];
                    $row[$show] = match (true) {
                        $g === 'capacity' => $r->capacity === null ? 'No rating' : ((float) $r->capacity) . ' kVA',
                        $g === 'category' && $r->category_name !== null
                            => self::REPORT_CATEGORY_NAMES[$r->category_name] ?? $r->category_name,
                        $r->{$show} !== null => $r->{$show},
                        in_array($g, ['category', 'type'], true) => 'Unclassified',
                        default => '—',
                    };
                }

                $row['unit_of_measure'] = $r->unit_of_measure;
                $row['records']         = (int) $r->records;
                $row['quantity']        = (float) $r->quantity;

                return $row;
            })
            ->values();

        $columns = collect($groups)
            ->map(fn ($g) => ['key' => self::REPORT_GROUPS[$g]['show'], 'label' => self::REPORT_GROUPS[$g]['label']])
            ->push(['key' => 'unit_of_measure', 'label' => 'Unit'])
            ->push(['key' => 'records', 'label' => 'Records'])
            ->push(['key' => 'quantity', 'label' => 'Quantity'])
            ->values();

        // Per unit, never one number: `nos` and `km` do not add.
        $totals = $rows
            ->groupBy('unit_of_measure')
            ->map(fn ($g, $unit) => [
                'unit_of_measure' => $unit,
                'records'         => (int) $g->sum('records'),
                'quantity'        => (float) $g->sum('quantity'),
            ])
            ->values();

        $criteria = $this->describeReport($filters, $extra);

        if (($extra['format'] ?? 'json') === 'xlsx') {
            return $this->reportWorkbook($columns->all(), $rows->all(), $totals->all(), $criteria);
        }

        return response()->json([
            'columns'   => $columns,
            'rows'      => $rows,
            'totals'    => $totals,
            'criteria'  => $criteria,
            'truncated' => $truncated,
        ]);
    }

    /** The filters as words, for the heading of the report and its file. */
    private function describeReport(array $f, array $extra): array
    {
        $place = 'Whole province';

        if ($f['csc_id'] ?? null) {
            $d = DB::table('csc_depots as d')
                ->join('areas as a', 'a.area_id', '=', 'd.area_id')
                ->where('d.csc_id', $f['csc_id'])
                ->first(['d.csc_name', 'a.area_name']);
            $place = "{$d->csc_name} CSC · {$d->area_name} area";
        } elseif ($f['area_id'] ?? null) {
            $place = DB::table('areas')->where('area_id', $f['area_id'])->value('area_name') . ' area';
        } elseif ($f['province_id'] ?? null) {
            $place = DB::table('provinces')->where('province_id', $f['province_id'])->value('province_name') . ' Province';
        }

        $facts = [['label' => 'Place', 'value' => $place]];

        if (($f['category_id'] ?? null) !== null) {
            $name = DB::table('asset_categories')->where('category_id', $f['category_id'])->value('category_name');
            $facts[] = [
                'label' => 'Category',
                'value' => $name === null ? 'Unclassified' : (self::REPORT_CATEGORY_NAMES[$name] ?? $name),
            ];
        }
        if ($f['asset_type_id'] ?? null) {
            $facts[] = ['label' => 'Asset type', 'value' => DB::table('asset_types')->where('asset_type_id', $f['asset_type_id'])->value('type_name')];
        }
        if ($f['condition'] ?? null) {
            $facts[] = ['label' => 'Condition', 'value' => $f['condition']];
        }
        if (trim($f['search'] ?? '') !== '') {
            $facts[] = ['label' => 'Matching', 'value' => trim($f['search'])];
        }

        $from = $extra['date_from'] ?? null;
        $to   = $extra['date_to'] ?? null;
        if ($from || $to) {
            $facts[] = [
                'label' => 'Recorded',
                'value' => $from && $to ? "{$from} to {$to}" : ($from ? "from {$from}" : "up to {$to}"),
            ];
        }

        return $facts;
    }

    private function reportWorkbook(array $columns, array $rows, array $totals, array $criteria): StreamedResponse
    {
        $book  = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Report');

        $sheet->setCellValue('A1', 'CEB Uva Province — asset report');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $line = 2;
        foreach ($criteria as $fact) {
            $sheet->setCellValue("A{$line}", $fact['label']);
            $sheet->setCellValue("B{$line}", $fact['value']);
            $sheet->getStyle("A{$line}")->getFont()->setBold(true);
            $line++;
        }
        $sheet->setCellValue("A{$line}", 'Built');
        $sheet->setCellValue("B{$line}", now()->format('Y-m-d H:i'));
        $sheet->getStyle("A{$line}")->getFont()->setBold(true);

        $header = $line + 2;
        $sheet->fromArray(array_column($columns, 'label'), null, "A{$header}");

        $last  = $sheet->getCell([count($columns), $header])->getColumn();
        $style = $sheet->getStyle("A{$header}:{$last}{$header}");
        $style->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF6B002C');

        $keys = array_column($columns, 'key');
        $next = $header + 1;
        if ($rows) {
            $sheet->fromArray(
                array_map(fn ($r) => array_map(fn ($k) => $r[$k], $keys), $rows),
                null,
                "A{$next}"
            );
            $next += count($rows);
        } else {
            $sheet->setCellValue("A{$next}", 'Nothing matches these filters.');
            $next++;
        }

        // One total line per unit, under Unit / Records / Quantity.
        $span = count($columns) - 3;
        foreach ($totals as $t) {
            $sheet->fromArray(
                array_merge(array_fill(0, $span, ''), [$t['unit_of_measure'], $t['records'], $t['quantity']]),
                null,
                "A{$next}"
            );
            if ($span > 0) {
                $sheet->setCellValue("A{$next}", 'Total');
            }
            $sheet->getStyle("A{$next}:{$last}{$next}")->getFont()->setBold(true);
            $next++;
        }

        $sheet->freezePane('A' . ($header + 1));
        foreach (range('A', $sheet->getHighestColumn()) as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $writer = new Xlsx($book);

        return response()->streamDownload(function () use ($writer, $book) {
            $writer->save('php://output');
            $book->disconnectWorksheets();
        }, 'uva-asset-report-' . now()->format('Y-m-d') . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /* ========================== TRANSFORMERS ========================== */

    /**
     * Find a transformer by name or by number.
     *
     * "Name or ID" covers five different things in this data, and an
     * engineer holding a paper record does not know which one they have:
     * the numeric id, the old SIN, the new SIN, the works number, or the
     * substation name. All five are matched.
     *
     * An exact hit on any identifier is returned first, so typing a
     * complete SIN number lands on that transformer rather than on
     * whatever else happens to contain those characters.
     */
    public function searchTransformers(Request $request)
    {
        $validated = $request->validate([
            'q'     => ['required', 'string', 'min:1', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $term = trim($validated['q']);
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $term) . '%';

        // old_sin_no is not in every copy of the schema; search it only where it exists.
        $hasOldSin = Schema::hasColumn('transformers', 'old_sin_no');

        $rows = $this->transformerDetailsQuery($request->user())
            ->where(function ($q) use ($like, $term, $hasOldSin) {
                $q->where('new_sin_no', 'like', $like)
                  ->when($hasOldSin, fn ($w) => $w->orWhere('old_sin_no', 'like', $like))
                  ->orWhere('transformer_no', 'like', $like)
                  ->orWhere('substation_name', 'like', $like);

                if (ctype_digit($term)) {
                    $q->orWhere('transformer_id', (string) $term);
                }
            })
            ->select([
                'transformer_id', 'new_sin_no', 'transformer_no',
                'substation_name', 'transformer_type', 'type_name', 'capacity_kva',
                'condition_status', 'status', 'csc_id', 'csc_name', 'csc_code',
                'area_name', 'province_name',
            ])
            // Exact identifier matches first, then substation name, then
            // the rest of the partial matches.
            ->orderByRaw(
                '(' . ($hasOldSin ? 'old_sin_no = ? OR ' : '') . 'new_sin_no = ? OR transformer_no = ? OR transformer_id = ?) DESC',
                array_merge($hasOldSin ? [$term] : [], [$term, $term, $term])
            )
            ->orderByRaw('(substation_name = ?) DESC', [$term])
            ->orderBy('substation_name')
            ->limit($validated['limit'] ?? 25)
            ->get();

        return response()->json([
            'query' => $term,
            'count' => $rows->count(),
            'rows'  => $rows,
        ]);
    }

    /**
     * The transformers in a place, with their serial numbers.
     *
     * For the dashboard's Transformers tile: clicking it lists the units
     * behind the number. Active transformers only, paged, narrowed by the
     * same province / area / CSC as the rest of the dashboard.
     */
    public function listTransformers(Request $request)
    {
        $v = $request->validate([
            'province_id' => ['nullable', 'string', 'max:12', Rule::exists('provinces', 'province_id')],
            'area_id'     => ['nullable', 'string', 'max:12', Rule::exists('areas', 'area_id')],
            'csc_id'      => ['nullable', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],
            'search'      => ['nullable', 'string', 'max:120'],
            'page'        => ['nullable', 'integer', 'min:1'],
            'limit'       => ['nullable', 'integer', 'min:1', 'max:200'],
            'include_retired' => ['nullable', 'boolean'],
        ]);
        $this->assertPlaceScope($v, $request->user());

        $base = function () use ($request, $v) {
            $transformers = $this->transformerDetailsQuery($request->user())
                ->when(
                    ! ($v['include_retired'] ?? false),
                    fn ($q) => $q->where('status', 'ACTIVE')
                )
                ->select([
                    'transformer_id',
                    'new_sin_no',
                    'transformer_no',
                    'manufacturer',
                    'substation_name',
                    'transformer_type',
                    'type_name',
                    'asset_type_id',
                    'capacity_kva',
                    'condition_status',
                    'status',
                    'install_date',
                    'remarks',
                    'csc_id',
                    'csc_name',
                    'area_id',
                    'area_name',
                    'province_id',
                ])
                ->selectRaw("'transformers' AS record_source")
                ->addSelect('transformer_id AS record_id');
            if (Schema::hasColumn('transformers', 'old_sin_no')) {
                $transformers->addSelect('old_sin_no');
            } else {
                $transformers->selectRaw('NULL AS old_sin_no');
            }

            $assets = AssetRegister::query()
                ->where('source', 'assets')
                ->where('category_name', 'Transformer');
            UserDataScope::constrainPlace($assets, $request->user(), 'area_id', 'csc_id');
            $assets->select([
                DB::raw('NULL AS transformer_id'),
                DB::raw('NULL AS new_sin_no'),
                'asset_code AS transformer_no',
                DB::raw('NULL AS manufacturer'),
                DB::raw('NULL AS substation_name'),
                DB::raw('NULL AS transformer_type'),
                'type_name',
                'asset_type_id',
                'capacity_kva',
                'condition_status',
                'status',
                'install_date',
                'remarks',
                'csc_id',
                'csc_name',
                'area_id',
                'area_name',
                'province_id',
                'source AS record_source',
                'source_id AS record_id',
                DB::raw('NULL AS old_sin_no'),
            ]);

            return DB::query()->fromSub($transformers->unionAll($assets), 'transformer_records')
                ->when($v['province_id'] ?? null, fn ($q, $id) => $q->where('province_id', $id))
                ->when($v['area_id'] ?? null, fn ($q, $id) => $q->where('area_id', $id))
                ->when($v['csc_id'] ?? null, fn ($q, $id) => $q->where('csc_id', $id))
                ->when(trim($v['search'] ?? '') !== '', function ($q) use ($v) {
                    $search = trim($v['search']);
                    $term = '%' . $search . '%';
                    $q->where(function ($w) use ($term, $search) {
                        $w->where('new_sin_no', 'like', $term)
                            ->orWhere('old_sin_no', 'like', $term)
                            ->orWhereRaw("REPLACE(new_sin_no, ' ', '-') LIKE ?", [$term])
                            ->orWhere('transformer_no', 'like', $term)
                            ->orWhere('substation_name', 'like', $term)
                            ->orWhere('manufacturer', 'like', $term)
                            ->orWhere('type_name', 'like', $term)
                            ->orWhere('csc_name', 'like', $term)
                            ->orWhere('area_name', 'like', $term);
                        if (ctype_digit($search)) {
                            $w->orWhere('transformer_id', $search);
                        }
                    });
                });
        };

        $limit = $v['limit'] ?? 50;
        $page  = $v['page'] ?? 1;
        $total = $base()->count();

        return response()->json([
            'total'     => $total,
            'page'      => $page,
            'limit'     => $limit,
            'last_page' => max(1, (int) ceil($total / $limit)),
            'rows'      => $base()
                ->orderBy('csc_name')
                ->orderBy('substation_name')
                ->orderBy('transformer_no')
                ->orderBy('record_source')
                ->orderBy('record_id')
                ->forPage($page, $limit)
                ->get([
                    'transformer_id', 'new_sin_no', 'transformer_no',
                    'manufacturer', 'substation_name', 'transformer_type', 'type_name',
                    'asset_type_id', 'capacity_kva', 'condition_status', 'status',
                    'install_date', 'remarks', 'csc_id', 'csc_name', 'area_name',
                    'record_source', 'record_id', 'old_sin_no',
                ]),
        ]);
    }

    /**
     * One transformer in full, with the segments that name it and what
     * else its CSC holds.
     */
    public function showTransformer(Request $request, string $transformer)
    {
        $row = $this->transformerDetailsQuery($request->user())
            ->where('transformer_id', $transformer)
            ->first();

        if (! $row) {
            return response()->json([
                'message' => "No transformer with id {$transformer}.",
            ], 404);
        }

        // The register segments that name this unit. transformer_ref is
        // kept beside the id because some links were matched by
        // reference text and never resolved to a row.
        $references = collect([$row->old_sin_no ?? null, $row->new_sin_no, $row->transformer_no])
            ->filter()
            ->unique()
            ->values();

        $segmentsQuery = DB::table('segments as s')
            ->join('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->leftJoin('feeders as f', 'f.feeder_id', '=', 's.feeder_id')
            ->where(function ($query) use ($references) {
                foreach ($references as $reference) {
                    $query->orWhere('s.transformer_nos', 'like', '%' . $reference . '%');
                }
            });
        UserDataScope::constrainPlace($segmentsQuery, $request->user(), 'a.area_id', 'd.csc_id');

        $segments = $references->isEmpty()
            ? collect()
            : $segmentsQuery
                ->select([
                    's.segment_no as segment_register_id', 's.segment_code', 's.length_km',
                    's.voltage_level', 's.status',
                    'f.feeder_code', 'f.feeder_name',
                    's.transformer_nos as transformer_ref',
                ])
                ->orderBy('s.segment_code')
                ->get();

        // What the transformer sits among, so the detail answers "where
        // is it" with a place rather than only a name.
        $neighbourhood = AssetRegister::query()
            ->where('csc_id', $row->csc_id)
            ->select('category_name', 'unit_of_measure')
            ->selectRaw('COUNT(*) AS records')
            ->selectRaw('SUM(quantity) AS quantity')
            ->groupBy('category_name', 'unit_of_measure')
            ->orderByDesc('records')
            ->get();

        return response()->json([
            'transformer'  => $row,
            'segments'     => $segments,
            'csc_holdings' => $neighbourhood,
        ]);
    }

    /* ============================== WRITE ============================= */

    /**
     * Records assets against a place, and reports what that place now
     * holds.
     *
     * The summary is the point of the endpoint, not a courtesy. Somebody
     * entering forty poles for Welimada wants to know what Welimada has
     * after the entry, and going back to a list to work that out is how
     * the same forty poles get entered twice.
     *
     * Each line is written to its category's own table (SEPARATE_TABLES
     * below), or to `assets` for a category without one, carrying csc_id.
     * AssetRegister reads all of them, so the entry appears in every
     * total on this page, in the CSC breakdown, and in the exported
     * report, immediately.
     *
     * Switchgear is refused here: each switch is one unit with its own
     * code, recorded through POST /network/switchgear.
     *
     * Transactional. A half-saved batch would report a place total that
     * never existed.
     *
     * WHERE THIS DATA COMES FROM AND WHERE IT LANDS
     *
     *   Screen    Assets -> "+ Add assets"
     *   File      frontend/src/pages/Assets/AddAssetsDialog.jsx
     *   Route     POST /api/network/assets/records
     *
     *   poles / power_lines / generators   by the type's category
     *   assets             any other category (Gantry, substations)
     *
     *                      CURRENT STATE, edited later. One row per line
     *                      of the form. The columns below are the assets
     *                      ones; the separate tables take the same values
     *                      where they have the column.
     *     asset_code       <- GENERATED {csc_code}-{type_code}-{n}, assets only
     *     asset_type_id    <- the line's Asset type dropdown
     *     csc_id           <- the CSC dropdown (one for the whole form)
     *     quantity         <- the line's Quantity box
     *     unit_of_measure  <- THE ASSET-TYPE CATALOGUE, never the request
     *     capacity_kva     <- the line's kVA box, where the type has one
     *     condition_status <- the line's Condition dropdown, else UNKNOWN
     *     install_date     <- the form footer, shared by every line
     *     remarks          <- the form footer, shared by every line
     *     status           <- fixed ACTIVE
     *     created_by       <- the signed-in user
     *     updated_by       <- the signed-in user
     *     node_id          <- NULL: this route records holdings, not
     *     segment_id       <- NULL: where a thing physically sits
     *
     * No usage-history table exists in the live schema, so this writes
     * current holdings only.
     *
     * The full map for every write in the application is in
     * docs/data-flow.md.
     */
    public function storeRecords(Request $request)
    {
        $data = $request->validate([
            'csc_id' => ['required', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],

            'items'                   => ['required', 'array', 'min:1', 'max:40'],
            'items.*.asset_type_id'   => ['required', 'string', 'max:12', Rule::exists('asset_types', 'asset_type_id')],
            'items.*.quantity'        => ['required', 'numeric', 'min:0.001', 'max:100000'],
            'items.*.capacity_kva'    => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'items.*.condition_status' => ['nullable', Rule::in(['NEW', 'GOOD', 'FAIR', 'POOR', 'FAULTY', 'UNKNOWN'])],
            // GPS position (boundary meters): X longitude, Y latitude, both or
            // neither, inside Sri Lanka. Mirrored in AddAssetsDialog.jsx.
            'items.*.x_coord' => ['nullable', 'numeric', 'between:79.4,82.0', 'required_with:items.*.y_coord'],
            'items.*.y_coord' => ['nullable', 'numeric', 'between:5.8,10.0', 'required_with:items.*.x_coord'],
            // Pole Line / Tower Line: the line kind and the voltage, together.
            'items.*.line_type_id'  => ['nullable', 'string', 'max:12', Rule::exists('asset_types', 'asset_type_id'), 'required_with:items.*.voltage_class'],
            'items.*.voltage_class' => ['nullable', Rule::in(array_keys(self::VOLTAGE_GROUPS)), 'required_with:items.*.line_type_id'],

            'install_date' => ['nullable', 'date'],
            'remarks'      => ['nullable', 'string', 'max:500'],
        ]);

        $csc = DB::table('csc_depots as d')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->join('provinces as p', 'p.province_id', '=', 'a.province_id')
            ->where('d.csc_id', $data['csc_id'])
            ->select([
                'd.csc_id', 'd.csc_code', 'd.csc_name',
                'a.area_id', 'a.area_name', 'p.province_name',
            ])
            ->first();

        /*
         * Collapse repeated lines before writing. Two lines of RC poles
         * in one submission is one holding of RC poles, and keeping them
         * apart would make the place read as having two pole records.
         *
         * Condition and capacity are part of the grouping key, not
         * something merged away: 40 NEW poles and 5 POOR poles are two
         * different holdings, and folding them into 45 NEW would invent
         * a condition for five poles nobody claimed. Position likewise:
         * two meters at two places are two records, and Weasel on a pole
         * line is not Weasel on a tower line.
         */
        $items = collect($data['items'])
            ->groupBy(fn ($item) => implode('|', [
                $item['asset_type_id'],
                $item['condition_status'] ?? 'UNKNOWN',
                $item['capacity_kva'] ?? '',
                $item['x_coord'] ?? '',
                $item['y_coord'] ?? '',
                $item['line_type_id'] ?? '',
                $item['voltage_class'] ?? '',
            ]))
            ->map(fn ($group) => [
                'asset_type_id'    => (string) $group->first()['asset_type_id'],
                'quantity'         => (float) $group->sum('quantity'),
                'capacity_kva'     => $group->first()['capacity_kva'] ?? null,
                'condition_status' => $group->first()['condition_status'] ?? 'UNKNOWN',
                'x_coord'          => $group->first()['x_coord'] ?? null,
                'y_coord'          => $group->first()['y_coord'] ?? null,
                'line_type_id'     => $group->first()['line_type_id'] ?? null,
                'voltage_class'    => $group->first()['voltage_class'] ?? null,
            ])
            ->values();

        $types = DB::table('asset_types as t')
            ->leftJoin('asset_categories as c', 'c.category_id', '=', 't.category_id')
            ->whereIn('t.asset_type_id', $items->pluck('asset_type_id'))
            ->select([
                't.asset_type_id', 't.type_code', 't.type_name', 't.parent_type_id',
                't.unit_of_measure', 't.allow_decimal',
                'c.category_code', 'c.category_name',
            ])
            ->get()
            ->keyBy('asset_type_id');

        // Only read when some line carries a line kind.
        $lineItems = $items->whereNotNull('line_type_id');
        $lineKinds = $lineItems->isEmpty() ? collect() : DB::table('asset_types')
            ->whereIn('asset_type_id', $lineItems->pluck('line_type_id'))
            ->pluck('type_code', 'asset_type_id');
        $voltageGroups = $lineItems->isEmpty() ? collect() : DB::table('asset_types')
            ->whereIn('type_code', array_values(self::VOLTAGE_GROUPS))
            ->pluck('asset_type_id', 'type_code');
        $groupsWithConductors = $voltageGroups->isEmpty() ? collect() : DB::table('asset_types')
            ->whereIn('parent_type_id', $voltageGroups->values())
            ->where('is_active', 1)
            ->distinct()
            ->pluck('parent_type_id');

        if ($lineItems->isNotEmpty()
            && ! (Schema::hasColumn('power_lines', 'line_type_id') && Schema::hasColumn('power_lines', 'voltage_class'))) {
            return response()->json([
                'message' => 'Pole Line and Tower Line need two new columns in power_lines. '
                    . 'Run database/sql/add_power_line_kind_voltage.sql in phpMyAdmin first.',
            ], 422);
        }

        // A count of poles is a whole number. Accepting 3.5 reclosers
        // would put a quantity in the register that cannot be verified
        // against anything in the field.
        foreach ($items as $item) {
            $type = $types[$item['asset_type_id']];
            if ($type->category_code === 'SWITCHGEAR') {
                return response()->json([
                    'message' => "{$type->type_name} is switchgear, which is recorded one unit at a time with its switch code.",
                ], 422);
            }
            if (! $type->allow_decimal && fmod($item['quantity'], 1.0) !== 0.0) {
                return response()->json([
                    'message' => "{$type->type_name} is counted in whole {$type->unit_of_measure}; "
                        . "{$item['quantity']} is not a whole number.",
                ], 422);
            }
            // Only power_lines has x_coord / y_coord. Refused rather than
            // dropped, so a position typed in is never silently lost.
            $target = self::SEPARATE_TABLES[$type->category_code][0] ?? 'assets';
            if ($item['x_coord'] !== null && $target !== 'power_lines') {
                return response()->json([
                    'message' => "A position cannot be recorded for {$type->type_name}; it is saved to {$target}, which has no X/Y columns.",
                ], 422);
            }

            // Line kind, voltage and conductor must describe one line.
            if ($item['line_type_id'] !== null) {
                $voltage = $item['voltage_class'];
                $groupId = $voltageGroups[self::VOLTAGE_GROUPS[$voltage]] ?? null;
                $isGroup = (string) $type->asset_type_id === (string) $groupId;

                $problem = match (true) {
                    ! in_array($lineKinds[$item['line_type_id']] ?? null, self::LINE_KIND_CODES, true)
                        => 'The line kind must be Pole Line or Tower Line.',
                    $target !== 'power_lines'
                        => "{$type->type_name} is not a power line type.",
                    $groupId === null
                        => "There is no {$voltage} line group in the asset catalogue.",
                    $isGroup && $groupsWithConductors->contains($groupId)
                        => "Choose the conductor for the {$voltage} line.",
                    ! $isGroup && (string) $type->parent_type_id !== (string) $groupId
                        => "{$type->type_name} is not a {$voltage} conductor.",
                    default => null,
                };

                if ($problem !== null) {
                    return response()->json(['message' => $problem], 422);
                }
            }
        }

        $userId = $request->user()?->getKey();

        $saved = DB::transaction(function () use ($items, $types, $csc, $data, $userId) {
            $written = [];

            foreach ($items as $item) {
                $type = $types[$item['asset_type_id']];

                $common = [
                    'asset_type_id'    => $item['asset_type_id'],
                    'csc_id'           => $csc->csc_id,
                    'quantity'         => $item['quantity'],
                    'install_date'     => $data['install_date'] ?? null,
                    'condition_status' => $item['condition_status'],
                    'status'           => 'ACTIVE',
                    'remarks'          => $data['remarks'] ?? null,
                    'created_by'       => $userId,
                    'updated_by'       => $userId,
                ];

                if ($target = self::SEPARATE_TABLES[$type->category_code] ?? null) {
                    [$table, $idColumn] = $target;
                    $recordId = IdSequence::next($table);

                    $row = [$idColumn => $recordId] + $common;
                    if ($table === 'power_lines') {
                        $row['unit_of_measure'] = $type->unit_of_measure;
                        $row['x_coord'] = $item['x_coord'];
                        $row['y_coord'] = $item['y_coord'];
                        if ($item['line_type_id'] !== null) {
                            $row['line_type_id']  = $item['line_type_id'];
                            $row['voltage_class'] = $item['voltage_class'];
                        }
                    }

                    DB::table($table)->insert($row);

                    // assets is audited by its own trigger; these tables
                    // are not, so the History screen is told here.
                    DB::table('audit_log')->insert([
                        'table_name' => $table,
                        'record_id'  => $recordId,
                        'action'     => 'INSERT',
                        'changed_by' => $userId,
                        'new_values' => json_encode($row),
                    ]);
                } else {
                    $table    = 'assets';
                    $recordId = IdSequence::next('assets');

                    DB::table('assets')->insert([
                        'asset_id'        => $recordId,
                        'asset_code'      => $this->nextAssetCode($csc->csc_code, $type->type_code),
                        'node_id'         => null,
                        'segment_id'      => null,
                        'unit_of_measure' => $type->unit_of_measure,
                        'capacity_kva'    => $item['capacity_kva'],
                    ] + $common);
                }

                $written[] = [
                    'record_id'       => $recordId,
                    'table'           => $table,
                    'asset_type_id'   => (string) $item['asset_type_id'],
                    'type_name'       => $type->type_name,
                    'category_name'   => $type->category_name ?? 'Unclassified',
                    'quantity'        => (float) $item['quantity'],
                    'unit_of_measure' => $type->unit_of_measure,
                ];
            }

            return $written;
        });

        return response()->json([
            // "Records", not "types" — one type recorded in two
            // conditions is two records, and saying "2 asset types"
            // would misdescribe what was written.
            'message' => count($saved) === 1
                ? "Saved to {$csc->csc_name} CSC."
                : count($saved) . " records saved to {$csc->csc_name} CSC.",

            'place' => [
                'csc_id'        => (string) $csc->csc_id,
                'csc_code'      => $csc->csc_code,
                'csc_name'      => $csc->csc_name,
                'area_id'       => (string) $csc->area_id,
                'area_name'     => $csc->area_name,
                'province_name' => $csc->province_name,
            ],

            // What this entry added.
            'added'        => $saved,
            'added_totals' => collect($saved)
                ->groupBy('unit_of_measure')
                ->map(fn ($g, $unit) => [
                    'unit_of_measure' => $unit,
                    'quantity'        => (float) $g->sum('quantity'),
                ])
                ->values(),

            // What the place holds now, which is the figure worth
            // checking before entering anything else.
            'place_totals'     => $this->placeTotals($csc->csc_id),
            'place_categories' => $this->placeCategories($csc->csc_id),

        ], 201);
    }

    /* ============================= HELPERS ============================ */

    /** Reads the filter parameters every endpoint above understands. */
    private function filters(Request $request): array
    {
        $filters = $request->validate([
            'province_id'   => ['nullable', 'string', 'max:12', Rule::exists('provinces', 'province_id')],
            'area_id'       => ['nullable', 'string', 'max:12', Rule::exists('areas', 'area_id')],
            'csc_id'        => ['nullable', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],
            'category_id'   => ['nullable', 'string', 'max:12'],
            'asset_type_id' => ['nullable', 'string', 'max:12', Rule::exists('asset_types', 'asset_type_id')],
            'condition'     => ['nullable', Rule::in(['NEW', 'GOOD', 'FAIR', 'POOR', 'FAULTY', 'UNKNOWN'])],
            'source'        => ['nullable', Rule::in(['assets', 'transformers', 'switchgear', 'poles', 'power_lines', 'generators'])],
            'search'        => ['nullable', 'string', 'max:120'],
        ]);

        $this->assertPlaceScope($filters, $request->user());

        return $filters;
    }

    private function assertPlaceScope(array $filters, User $user): void
    {
        if (
            ($filters['province_id'] ?? null)
            && ! UserDataScope::allowsProvince($user, $filters['province_id'])
        ) {
            abort(404);
        }
        if (
            ($filters['area_id'] ?? null)
            && ! UserDataScope::allowsArea($user, $filters['area_id'])
        ) {
            abort(404);
        }
        if (
            ($filters['csc_id'] ?? null)
            && ! UserDataScope::allowsServiceCentre($user, $filters['csc_id'])
        ) {
            abort(404);
        }
    }

    /**
     * AssetRegister, narrowed.
     *
     * Every endpoint starts here, so a filter added once applies to the
     * tiles, the cards, the breakdown and the list together. A page
     * where the total and the table answered different questions would
     * be worse than one with no filters at all.
     */
    private function scoped(array $f, $user)
    {
        return UserDataScope::constrainPlace(AssetRegister::query(), $user, 'area_id', 'csc_id')
            ->when($f['province_id'] ?? null, fn ($q, $v) => $q->where('province_id', $v))
            ->when($f['area_id'] ?? null, fn ($q, $v) => $q->where('area_id', $v))
            ->when($f['csc_id'] ?? null, fn ($q, $v) => $q->where('csc_id', $v))
            ->when($f['asset_type_id'] ?? null, fn ($q, $v) => $q->where('asset_type_id', $v))
            ->when($f['condition'] ?? null, fn ($q, $v) => $q->where('condition_status', $v))
            ->when($f['source'] ?? null, fn ($q, $v) => $q->where('source', $v))
            // category_id 0 is the Unclassified bucket, so this tests for
            // null rather than truthiness -- `when` would skip a zero.
            ->when(
                ($f['category_id'] ?? null) !== null,
                fn ($q) => $q->where('category_id', (string) $f['category_id'])
            )
            ->when(
                trim($f['search'] ?? '') !== '',
                function ($q) use ($f) {
                    $term = '%' . trim($f['search']) . '%';
                    $q->where(function ($w) use ($term) {
                        $w->where('asset_code', 'like', $term)
                          ->orWhere('attached_ref', 'like', $term)
                          ->orWhere('type_name', 'like', $term)
                          ->orWhere('csc_name', 'like', $term)
                          ->orWhere('csc_code', 'like', $term);
                    });
                }
            );
    }

    /** Per-unit totals held by one CSC. */
    private function placeTotals(string $cscId)
    {
        return AssetRegister::query()
            ->where('csc_id', $cscId)
            ->select('unit_of_measure')
            ->selectRaw('COUNT(*) AS records')
            ->selectRaw('SUM(quantity) AS quantity')
            ->groupBy('unit_of_measure')
            ->orderBy('unit_of_measure')
            ->get();
    }

    /** Category breakdown for one CSC. */
    private function placeCategories(string $cscId)
    {
        return AssetRegister::query()
            ->where('csc_id', $cscId)
            ->select('category_id', 'category_name', 'unit_of_measure')
            ->selectRaw('COUNT(*) AS records')
            ->selectRaw('SUM(quantity) AS quantity')
            ->groupBy('category_id', 'category_name', 'unit_of_measure')
            ->orderByDesc('records')
            ->get();
    }

    private function transformerDetailsQuery(User $user)
    {
        $details = DB::table('transformers as tx')
            ->leftJoin('network_nodes as n', 'n.node_id', '=', 'tx.node_id')
            ->join('csc_depots as d', 'd.csc_id', '=', DB::raw('COALESCE(tx.csc_id, n.csc_id)'))
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->join('provinces as p', 'p.province_id', '=', 'a.province_id')
            ->leftJoin('asset_types as t', 't.asset_type_id', '=', 'tx.asset_type_id')
            ->leftJoin('asset_categories as c', 'c.category_id', '=', 't.category_id')
            ->select([
                'tx.transformer_id',
                'tx.new_sin_no',
                'tx.substation_name',
                'tx.transformer_type',
                'tx.capacity_kva',
                'tx.transformer_no',
                'tx.manufacturer',
                'tx.fly_length_km',
                'tx.combined_fly_length_km',
                'tx.free_wayleave_km',
                'tx.wayleave_distance_km',
                'tx.total_distance_km',
                'tx.quantity',
                'tx.condition_status',
                'tx.status',
                'tx.install_date',
                'tx.latitude',
                'tx.longitude',
                'tx.remarks',
                'tx.source_file',
                'tx.created_at',
                'tx.updated_at',
                'tx.asset_type_id',
                't.type_code',
                't.type_name',
                'c.category_name',
                DB::raw('COALESCE(tx.csc_id, n.csc_id) AS csc_id'),
                'd.csc_code',
                'd.csc_name',
                'a.area_id',
                'a.area_code',
                'a.area_name',
                'p.province_id',
                'p.province_name',
            ])
            ->selectRaw('0 AS segment_links')
            // old_sin_no is not in every copy of the schema; expose it where it exists.
            ->when(Schema::hasColumn('transformers', 'old_sin_no'), fn ($q) => $q->addSelect('tx.old_sin_no'));

        return UserDataScope::constrainPlace(
            DB::query()->fromSub($details, 'transformer_details'),
            $user
        );
    }

    /**
     * A free asset_code for a new record.
     *
     * asset_code is unique across the table, so the sequence is taken
     * from what already exists under this prefix rather than from a
     * count, which would collide the moment a record was retired.
     */
    private function nextAssetCode(string $cscCode, string $typeCode): string
    {
        $prefix = substr("{$cscCode}-{$typeCode}", 0, 33) . '-';

        $last = DB::table('assets')
            ->where('asset_code', 'like', $prefix . '%')
            ->orderByDesc('asset_code')
            ->value('asset_code');

        $next = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }
}
