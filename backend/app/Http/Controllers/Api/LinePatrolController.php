<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AssetRegister;
use App\Support\UserDataScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class LinePatrolController extends Controller
{
    private const SOURCES = ['assets', 'transformers', 'switchgear'];
    private const CONDITIONS = ['NEW', 'GOOD', 'FAIR', 'POOR', 'FAULTY', 'UNKNOWN'];

    public function assets(Request $request, string $segmentKey)
    {
        $segment = $this->segment($segmentKey);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
        ]);
        $references = $this->assetReferences($segment);
        $search = trim($filters['search'] ?? '');

        $rowsQuery = AssetRegister::query()
            ->whereIn('source', self::SOURCES)
            ->whereIn('attached_ref', $references)
            ->when($search !== '', function ($query) use ($search) {
                $term = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $search) . '%';
                $query->where(function ($where) use ($term) {
                    $where->where('asset_code', 'like', $term)
                        ->orWhere('type_name', 'like', $term)
                        ->orWhere('category_name', 'like', $term)
                        ->orWhere('attached_ref', 'like', $term);
                });
            })
            ;
        UserDataScope::constrainPlace($rowsQuery, $request->user(), 'area_id', 'csc_id');
        $rows = $rowsQuery->select([
                'source', 'source_id', 'asset_id', 'asset_code',
                'type_name', 'category_name', 'quantity', 'unit_of_measure',
                'capacity_kva', 'condition_status', 'attached_to', 'attached_ref',
                'install_date', 'remarks', 'csc_id', 'csc_name',
            ])
            ->orderBy('asset_code')
            ->limit(300)
            ->get();

        $positions = DB::table('line_patrol_asset_positions')
            ->where('segment_key', $segmentKey)
            ->whereIn('asset_source', self::SOURCES)
            ->get()
            ->keyBy(fn ($position) => $position->asset_source . ':' . $position->asset_source_id);

        return response()->json($rows->map(function ($asset) use ($positions) {
            $position = $positions->get($asset->source . ':' . $asset->source_id);
            $asset->map_position = $position ? [
                'map_image_id' => (int) $position->map_image_id,
                'page_no' => (int) $position->page_no,
                'x_pct' => (float) $position->x_pct,
                'y_pct' => (float) $position->y_pct,
            ] : null;

            return $asset;
        }));
    }

    public function patrols(Request $request, string $segmentKey)
    {
        $this->segment($segmentKey);
        $data = $request->validate([
            'source' => ['required', Rule::in(self::SOURCES)],
            'source_id' => ['required', 'string', 'max:12'],
        ]);

        $this->asset($segmentKey, $data['source'], $data['source_id']);

        $rows = DB::table('line_patrol_records as patrol')
            ->join('users as user', 'user.user_id', '=', 'patrol.performed_by')
            ->where('patrol.segment_key', $segmentKey)
            ->where('patrol.asset_source', $data['source'])
            ->where('patrol.asset_source_id', $data['source_id'])
            ->orderByDesc('patrol.performed_at')
            ->limit(50)
            ->get([
                'patrol.id',
                'patrol.condition_status',
                'patrol.patrol_date',
                'patrol.remarks',
                'patrol.performed_at',
                'user.full_name as performed_by',
            ]);

        return response()->json($rows);
    }

    public function savePosition(Request $request, string $segmentKey)
    {
        $this->segment($segmentKey);
        $data = $request->validate([
            'source' => ['required', Rule::in(self::SOURCES)],
            'source_id' => ['required', 'string', 'max:12'],
            'map_image_id' => ['required', 'integer', 'exists:segment_map_images,map_image_id'],
            'page_no' => ['required', 'integer', 'min:1', 'max:500'],
            'x_pct' => ['required', 'numeric', 'between:0,100'],
            'y_pct' => ['required', 'numeric', 'between:0,100'],
        ]);

        $this->asset($segmentKey, $data['source'], $data['source_id']);

        $now = now();
        DB::table('line_patrol_asset_positions')->updateOrInsert(
            [
                'segment_key' => $segmentKey,
                'asset_source' => $data['source'],
                'asset_source_id' => $data['source_id'],
            ],
            [
                'map_image_id' => $data['map_image_id'],
                'page_no' => $data['page_no'],
                'x_pct' => $data['x_pct'],
                'y_pct' => $data['y_pct'],
                'marked_by' => $request->user()->getAuthIdentifier(),
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );

        return response()->json(['message' => 'Asset map position saved.']);
    }

    public function deletePosition(string $segmentKey, string $source, string $sourceId)
    {
        $this->segment($segmentKey);
        abort_unless(in_array($source, self::SOURCES, true), 404);

        DB::table('line_patrol_asset_positions')
            ->where('segment_key', $segmentKey)
            ->where('asset_source', $source)
            ->where('asset_source_id', $sourceId)
            ->delete();

        return response()->noContent();
    }

    public function record(Request $request, string $segmentKey)
    {
        $this->segment($segmentKey);
        $data = $request->validate([
            'source' => ['required', Rule::in(self::SOURCES)],
            'source_id' => ['required', 'string', 'max:12'],
            'condition_status' => ['required', Rule::in(self::CONDITIONS)],
            'patrol_date' => ['required', 'date', 'before_or_equal:today'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->asset($segmentKey, $data['source'], $data['source_id']);
        $hasPosition = DB::table('line_patrol_asset_positions')
            ->where('segment_key', $segmentKey)
            ->where('asset_source', $data['source'])
            ->where('asset_source_id', $data['source_id'])
            ->exists();

        if (! $hasPosition) {
            return response()->json([
                'message' => 'Mark this asset on the diagram before recording the patrol.',
            ], 422);
        }

        $id = DB::table('line_patrol_records')->insertGetId([
            'segment_key' => $segmentKey,
            'asset_source' => $data['source'],
            'asset_source_id' => $data['source_id'],
            'condition_status' => $data['condition_status'],
            'patrol_date' => $data['patrol_date'],
            'remarks' => $data['remarks'] ?? null,
            'performed_by' => $request->user()->getAuthIdentifier(),
            'performed_at' => now(),
        ]);

        return response()->json(
            DB::table('line_patrol_records as patrol')
                ->join('users as user', 'user.user_id', '=', 'patrol.performed_by')
                ->where('patrol.id', $id)
                ->first([
                    'patrol.id',
                    'patrol.condition_status',
                    'patrol.patrol_date',
                    'patrol.remarks',
                    'patrol.performed_at',
                    'user.full_name as performed_by',
                ]),
            201
        );
    }

    /* ============================ FIND ON MAP ========================== */

    /** How many of one kind the search box lists. */
    private const SEARCH_PER_KIND = 6;

    // The "Search switches" box lists only switches, so it can show more.
    private const SEARCH_SWITCHES_ONLY = 25;

    /**
     * One box for whatever reference a patroller is holding: a
     * transformer number or SIN, a switch number, a feeder, or a
     * segment code.
     *
     * An exact code comes first, then codes starting with the term, then
     * anything containing it, so typing a full UBB-113 lands on that
     * transformer and not on the ones whose names contain "113".
     *
     * kind=switchgear is the "Search switches" box: switches only, also
     * matched on the nearest substation.
     */
    public function search(Request $request)
    {
        $input = $request->validate([
            'q'    => ['required', 'string', 'min:2', 'max:60'],
            'kind' => ['nullable', Rule::in(['switchgear'])],
        ]);
        $q    = trim($input['q']);
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $q) . '%';
        $rank = fn ($column) => ["CASE WHEN {$column} = ? THEN 0 WHEN {$column} LIKE ? THEN 1 ELSE 2 END", [$q, "{$q}%"]];

        if (($input['kind'] ?? null) === 'switchgear') {
            return response()->json([
                'query'   => $q,
                'results' => $this->searchSwitches($like, $rank, self::SEARCH_SWITCHES_ONLY, true)->values(),
            ]);
        }

        // SINs are stored as "UBB 116", "UBB116" and "UBB-116"; compare
        // them without the separators.
        $bare = self::bare($q);

        $transformers = DB::table('transformers as t')
            ->leftJoin('csc_depots as d', 'd.csc_id', '=', 't.csc_id')
            ->where('t.status', '<>', 'RETIRED')
            ->where(fn ($w) => $w->where('t.transformer_no', 'like', $like)
                ->orWhereRaw(self::BARE_SIN . ' LIKE ?', ['%' . addcslashes($bare, '%_\\') . '%'])
                ->orWhere('t.substation_name', 'like', $like)
                ->orWhere('t.transformer_id', 'like', $like))
            ->orderByRaw(
                'CASE WHEN ' . self::BARE_SIN . ' = ? THEN 0 WHEN ' . self::BARE_SIN . ' LIKE ? THEN 1 ELSE 2 END',
                [$bare, addcslashes($bare, '%_\\') . '%']
            )
            ->orderBy('t.new_sin_no')
            ->limit(self::SEARCH_PER_KIND)
            ->get([
                DB::raw("'transformer' AS kind"), 't.transformer_id as id',
                't.new_sin_no', 't.transformer_no',
                't.substation_name as title',
                DB::raw("CONCAT(COALESCE(FLOOR(t.capacity_kva), '?'), ' kVA') AS subtitle"),
                'd.csc_name',
            ])
            ->map(function ($t) {
                // The SIN first: it is what the map and the segment lists write.
                $t->code = self::sinLabel($t->new_sin_no) ?? $t->transformer_no ?? $t->id;
                unset($t->new_sin_no, $t->transformer_no);

                return $t;
            });

        $switches = $this->searchSwitches($like, $rank, self::SEARCH_PER_KIND, false);

        $feeders = DB::table('feeders as f')
            ->leftJoin('csc_depots as d', 'd.csc_id', '=', 'f.origin_csc_id')
            ->where('f.status', '<>', 'RETIRED')
            ->where(fn ($w) => $w->where('f.feeder_code', 'like', $like)
                ->orWhere('f.feeder_name', 'like', $like))
            ->orderByRaw(...$rank('f.feeder_code'))
            ->orderBy('f.feeder_name')
            ->limit(self::SEARCH_PER_KIND)
            ->get([
                DB::raw("'feeder' AS kind"), 'f.feeder_id as id', 'f.feeder_code as code',
                'f.feeder_name as title', 'f.voltage_level as subtitle', 'd.csc_name',
            ]);

        $segments = DB::table('segments as s')
            ->leftJoin('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->where('s.status', '<>', 'RETIRED')
            ->where(fn ($w) => $w->where('s.segment_code', 'like', $like)
                ->orWhere('s.segment_no', 'like', $like))
            ->orderByRaw(...$rank('s.segment_code'))
            ->orderBy('s.segment_code')
            ->limit(self::SEARCH_PER_KIND)
            ->get([
                DB::raw("'segment' AS kind"), 's.segment_no as id', 's.segment_code as code',
                DB::raw("CONCAT(COALESCE(s.length_km, '?'), ' km') AS title"),
                's.voltage_level as subtitle', 'd.csc_name',
            ]);

        return response()->json([
            'query'   => $q,
            'results' => $transformers->concat($switches)->concat($feeders)->concat($segments)->values(),
        ]);
    }

    /**
     * Switches matching the term, exact code first. $bySubstation adds
     * the nearest substation to what is matched -- the switches-only box
     * does; the combined box keeps matching code, name and id as before.
     */
    private function searchSwitches(string $like, callable $rank, int $limit, bool $bySubstation)
    {
        return DB::table('switchgear as s')
            ->leftJoin('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->where('s.status', '<>', 'RETIRED')
            ->where(fn ($w) => $w->where('s.switch_code', 'like', $like)
                ->orWhere('s.switch_name', 'like', $like)
                ->orWhere('s.switchgear_id', 'like', $like)
                ->when($bySubstation, fn ($x) => $x->orWhere('s.nearest_substation', 'like', $like)))
            ->orderByRaw(...$rank('s.switch_code'))
            ->orderBy('s.switch_code')
            ->limit($limit)
            ->get([
                DB::raw("'switchgear' AS kind"), 's.switchgear_id as id',
                DB::raw('COALESCE(s.switch_code, s.switchgear_id) AS code'),
                's.switch_name as title', 's.nearest_substation as subtitle', 'd.csc_name',
            ]);
    }

    /**
     * Everything the pop-up shows for one search result, and the
     * segments it can be opened on.
     *
     * Transformers and switches carry no node in this register, so the
     * link to a segment is the segment's own list of what it serves
     * (segments.transformer_nos / switch_nos, "UBB-113, UBB-115").
     */
    public function lookup(string $kind, string $id)
    {
        if ($kind === 'transformer') {
            $item = DB::table('transformers as t')
                ->leftJoin('csc_depots as d', 'd.csc_id', '=', 't.csc_id')
                ->leftJoin('areas as a', 'a.area_id', '=', 'd.area_id')
                ->where('t.transformer_id', $id)
                ->first([
                    't.transformer_id', 't.transformer_no', 't.new_sin_no', 't.substation_name',
                    't.transformer_type', 't.capacity_kva', 't.manufacturer', 't.condition_status',
                    't.status', 't.install_date', 't.remarks', 'd.csc_name', 'a.area_name',
                ]);
            abort_if(! $item, 404, 'Transformer not found.');

            // The SIN is what the map and the segment lists write: UBB-116.
            $label = self::sinLabel($item->new_sin_no);

            return response()->json([
                'kind'     => $kind,
                'item'     => $item,
                'label'    => $label,
                'segments' => $this->segmentsServing('transformer_nos', $label),
            ]);
        }

        if ($kind === 'switchgear') {
            $item = DB::table('switchgear as s')
                ->leftJoin('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
                ->leftJoin('areas as a', 'a.area_id', '=', 'd.area_id')
                ->leftJoin('asset_types as ty', 'ty.asset_type_id', '=', 's.asset_type_id')
                ->where('s.switchgear_id', $id)
                ->first([
                    's.switchgear_id', 's.switch_code', 's.switch_name', 's.nearest_substation',
                    'ty.type_name', 's.status', 's.remarks', 'd.csc_name', 'a.area_name',
                ]);
            abort_if(! $item, 404, 'Switch not found.');

            return response()->json([
                'kind'     => $kind,
                'item'     => $item,
                'label'    => $item->switch_code,
                'segments' => $this->segmentsServing('switch_nos', $item->switch_code),
                // Where the switch has been marked on a sheet, per segment.
                'positions' => DB::table('line_patrol_asset_positions')
                    ->where('asset_source', 'switchgear')
                    ->where('asset_source_id', $id)
                    ->get(['segment_key', 'map_image_id', 'page_no', 'x_pct', 'y_pct']),
            ]);
        }

        if ($kind === 'feeder') {
            $item = DB::table('feeders as f')
                ->leftJoin('csc_depots as d', 'd.csc_id', '=', 'f.origin_csc_id')
                ->where('f.feeder_id', $id)
                ->first([
                    'f.feeder_id', 'f.feeder_code', 'f.feeder_name', 'f.source_name',
                    'f.voltage_level', 'f.status', 'f.remarks', 'd.csc_name',
                ]);
            abort_if(! $item, 404, 'Feeder not found.');

            $segments = $this->segmentRows()->where('s.feeder_id', $id)->orderBy('s.segment_code')->get();

            return response()->json([
                'kind'     => $kind,
                'item'     => $item,
                'label'    => null,
                'totals'   => [
                    'segments'  => $segments->count(),
                    'length_km' => round((float) $segments->sum('length_km'), 3),
                ],
                'segments' => $segments,
            ]);
        }

        if ($kind === 'segment') {
            $item = $this->segmentRows()
                ->addSelect(['s.transformer_nos', 's.switch_nos', 's.from_point', 's.to_point', 's.remarks'])
                ->where('s.segment_no', $id)
                ->first();
            abort_if(! $item, 404, 'Segment not found.');

            return response()->json([
                'kind'     => $kind,
                'item'     => $item,
                'label'    => null,
                'segments' => [$item],
            ]);
        }

        abort(404, 'Unknown kind.');
    }

    private const BARE_SIN = "REPLACE(REPLACE(t.new_sin_no, ' ', ''), '-', '')";

    /** A code without spaces or hyphens: "UBB 116" and "UBB-116" -> "UBB116". */
    private static function bare(string $code): string
    {
        return str_replace([' ', '-'], '', strtoupper($code));
    }

    /** A SIN as the map writes it: "UBB 116" -> "UBB-116". */
    private static function sinLabel(?string $sin): ?string
    {
        if ($sin === null || trim($sin) === '') {
            return null;
        }

        return preg_match('/^([A-Z]+)[\s-]*(\d+)$/i', trim($sin), $m)
            ? strtoupper($m[1]) . '-' . $m[2]
            : trim($sin);
    }

    /** Segments with the feeder and CSC the pop-up names them by. */
    private function segmentRows()
    {
        $query = DB::table('segments as s')
            ->leftJoin('feeders as f', 'f.feeder_id', '=', 's.feeder_id')
            ->leftJoin('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->where('s.status', '<>', 'RETIRED')
            ;
        $user = request()->user();
        if ($user) {
            UserDataScope::constrainPlace($query, $user, 'd.area_id', 'd.csc_id');
        } else {
            $query->whereRaw('1 = 0');
        }

        return $query
            ->select([
                's.segment_no', 's.segment_code', 's.feeder_id', 's.csc_id', 's.length_km', 's.voltage_level',
                'f.feeder_code', 'f.feeder_name', 'd.csc_name',
            ]);
    }

    /** The segments whose comma-separated list names this code. */
    private function segmentsServing(string $column, ?string $code)
    {
        if (! $code) {
            return collect();
        }

        return $this->segmentRows()
            ->whereRaw("FIND_IN_SET(?, REPLACE(REPLACE(s.{$column}, ' ', ''), '-', ''))", [self::bare($code)])
            ->orderBy('s.segment_code')
            ->get();
    }

    private function segment(string $key): object
    {
        $column = Schema::hasColumn('segments', 'segment_no')
            ? 'segment_no'
            : (Schema::hasColumn('segments', 'segment_code') ? 'segment_code' : 'segment_id');

        $query = DB::table('segments as segment')->where("segment.{$column}", $key);
        $user = request()->user();
        if ($user) {
            UserDataScope::constrainCsc($query, $user, 'segment.csc_id');
        } else {
            $query->whereRaw('1 = 0');
        }
        $columns = [];
        foreach (['segment_no', 'segment_code', 'segment_id', 'csc_id', 'feeder_id'] as $name) {
            if (Schema::hasColumn('segments', $name)) {
                $columns[] = "segment.{$name}";
            }
        }
        foreach (['from_node_id', 'to_node_id', 'from_node', 'to_node'] as $name) {
            if (Schema::hasColumn('segments', $name)) {
                $columns[] = "segment.{$name}";
            }
        }

        $segment = $query->first($columns);
        abort_if(! $segment, 404, 'Segment not found.');

        return $segment;
    }

    private function assetReferences(object $segment): array
    {
        $references = [];
        foreach (['segment_no', 'segment_code', 'segment_id'] as $field) {
            if (! empty($segment->{$field})) {
                $references[] = (string) $segment->{$field};
            }
        }
        foreach (['from_node_id', 'to_node_id', 'from_node', 'to_node'] as $field) {
            if (! empty($segment->{$field})) {
                $references[] = (string) $segment->{$field};
            }
        }

        return array_values(array_unique($references));
    }

    private function asset(string $segmentKey, string $source, string $sourceId): object
    {
        $segment = $this->segment($segmentKey);
        $query = AssetRegister::query()
            ->where('source', $source)
            ->where('source_id', $sourceId)
            ->whereIn('attached_ref', $this->assetReferences($segment));
        $user = request()->user();
        if ($user) {
            UserDataScope::constrainPlace($query, $user, 'area_id', 'csc_id');
        } else {
            $query->whereRaw('1 = 0');
        }
        $asset = $query->first([
                'source', 'source_id', 'asset_id', 'asset_code',
                'type_name', 'category_name', 'quantity', 'unit_of_measure',
                'capacity_kva', 'condition_status', 'attached_to',
                'attached_ref', 'install_date', 'remarks', 'csc_id', 'csc_name',
            ]);

        abort_if(! $asset, 404, 'Asset is not attached to this segment.');

        return $asset;
    }
}
