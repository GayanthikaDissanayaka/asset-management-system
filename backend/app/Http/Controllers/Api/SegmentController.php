<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\UserDataScope;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class SegmentController extends Controller
{
    private const CODE_PATTERN = '/^[A-Z]{2}SM[0-9]{3}$/';
    private const VOLTAGES = ['33kV', '11kV', '400V'];
    private const STATUSES = ['ACTIVE', 'PLANNED', 'RETIRED'];

    /* ======================== NUMBERING RULES ========================= */

    private static function isValidCode(string $code): bool
    {
        return preg_match(self::CODE_PATTERN, $code) === 1;
    }

    private static function isMainCode(string $code): bool
    {
        return self::isValidCode($code) && substr($code, -1) === '0';
    }

    /** BDSM011 -> BDSM010. Null for a main or an invalid code. */
    private static function parentOf(string $subCode): ?string
    {
        return self::isValidCode($subCode) && substr($subCode, -1) !== '0'
            ? substr($subCode, 0, -1) . '0'
            : null;
    }

    /** The lowest free sub code (1..9) under a main, or null when all nine are used. */
    private static function nextSubCode(string $mainCode, array $existingSubs): ?string
    {
        if (! self::isMainCode($mainCode)) {
            return null;
        }

        $base = substr($mainCode, 0, -1);
        $used = array_flip($existingSubs);

        for ($digit = 1; $digit <= 9; $digit++) {
            if (! isset($used[$base . $digit])) {
                return $base . $digit;
            }
        }

        return null;
    }

    /** Ten above the highest main with this prefix, else the first free multiple of ten. */
    private static function nextMainCode(string $prefix, array $existingMains): ?string
    {
        $prefix = strtoupper($prefix);
        if (! preg_match('/^[A-Z]{2}$/', $prefix)) {
            return null;
        }

        $numbers = [];
        foreach ($existingMains as $code) {
            if (self::isMainCode($code) && substr($code, 0, 2) === $prefix) {
                $numbers[(int) substr($code, 4)] = true;
            }
        }

        $next = $numbers ? max(array_keys($numbers)) + 10 : 10;
        if ($next <= 990) {
            return sprintf('%sSM%03d', $prefix, $next);
        }

        for ($n = 10; $n <= 990; $n += 10) {
            if (! isset($numbers[$n])) {
                return sprintf('%sSM%03d', $prefix, $n);
            }
        }

        return null;
    }

    /* ============================== READS ============================= */

    /** CSCs and feeders for the Add / Edit form dropdowns. */
    public function options(Request $request)
    {
        $cscColumns = array_values(array_filter(
            ['csc_id', 'csc_code', 'csc_name', 'area_id'],
            fn ($c) => Schema::hasColumn('csc_depots', $c)
        ));

        $cscs = DB::table('csc_depots');
        UserDataScope::constrainCsc($cscs, $request->user());

        return response()->json([
            'cscs' => $cscs->select($cscColumns)->orderBy('csc_name')->get(),
            'feeders' => DB::table('feeders')
                ->whereIn('origin_csc_id', $cscs->select('csc_id'))
                ->orderBy('feeder_id')
                ->get(),
        ]);
    }

    /** Search both tables by code (partial, case-insensitive). */
    public function search(Request $request)
    {
        $v = $request->validate([
            'q'     => ['nullable', 'string', 'max:60'],
            'type'  => ['nullable', Rule::in(['all', 'MAIN', 'SUB'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $term  = trim($v['q'] ?? '');
        $type  = $v['type'] ?? 'all';
        $limit = $v['limit'] ?? 100;
        $rows  = collect();

        if ($type !== 'SUB') {
            $rows = $rows->concat($this->segmentQuery('segments', 'MAIN', $term)->limit($limit)->get());
        }
        if ($type !== 'MAIN') {
            $rows = $rows->concat($this->segmentQuery('sub_segments', 'SUB', $term)->limit($limit)->get());
        }

        return response()->json(
            $rows->map(function ($r) use ($term) {
                $r->is_exact = $term !== '' && strcasecmp($r->segment_no, $term) === 0;
                return $r;
            })
                ->sortBy([['is_exact', 'desc'], ['segment_no', 'asc']])
                ->values()
                ->take($limit)
                ->values()
        );
    }

    /** One segment by code. A main comes with its subs, a sub with its main. */
    public function show(string $code)
    {
        $main = $this->segmentQuery('segments', 'MAIN')->where('x.segment_no', $code)->first();

        if ($main) {
            $main->subs = $this->segmentQuery('sub_segments', 'SUB')
                ->where('x.parent_segment_no', $code)
                ->orderBy('x.segment_no')
                ->get();

            return response()->json($main);
        }

        $sub = $this->segmentQuery('sub_segments', 'SUB')->where('x.segment_no', $code)->first();

        if ($sub) {
            $sub->parent = $this->segmentQuery('segments', 'MAIN')
                ->where('x.segment_no', $sub->parent_segment_no)
                ->first();

            return response()->json($sub);
        }

        return response()->json(['message' => "Segment {$code} was not found."], 404);
    }

    /**
     * The next free code.
     *   ?type=sub&parent=BDSM010   -> BDSM011
     *   ?type=main&prefix=BD       -> BDSM520
     */
    public function nextCode(Request $request)
    {
        $v = $request->validate([
            'type'   => ['required', Rule::in(['main', 'sub'])],
            'parent' => ['required_if:type,sub', 'nullable', 'string', 'max:12'],
            'prefix' => ['required_if:type,main', 'nullable', 'string', 'size:2'],
        ]);

        if ($v['type'] === 'sub') {
            if (! $this->segmentQuery('segments', 'MAIN')
                ->where('x.segment_no', $v['parent'])->exists()) {
                return response()->json(['message' => 'That main segment does not exist.'], 422);
            }

            $next = self::nextSubCode(
                $v['parent'],
                DB::table('sub_segments')->where('parent_segment_no', $v['parent'])->pluck('segment_no')->all()
            );

            return $next
                ? response()->json(['segment_no' => $next])
                : response()->json(['message' => "{$v['parent']} already has nine sub-segments."], 422);
        }

        $prefix = strtoupper($v['prefix']);
        $next = self::nextMainCode(
            $prefix,
            $this->segmentQuery('segments', 'MAIN')
                ->where('x.segment_no', 'like', $prefix . 'SM%')
                ->pluck('x.segment_no')->all()
        );

        return $next
            ? response()->json(['segment_no' => $next])
            : response()->json(['message' => 'No free main code left for that prefix.'], 422);
    }

    /** Line length per area, CSC or feeder, over both tables. ?level=area|csc|feeder */
    public function lengths(Request $request)
    {
        $level = $request->validate(['level' => ['nullable', Rule::in(['area', 'csc', 'feeder'])]])['level'] ?? 'area';

        $user = $request->user();
        $scopeCscs = DB::table('csc_depots')->select('csc_id');
        UserDataScope::constrainCsc($scopeCscs, $user);
        $cscIds = UserDataScope::isAdmin($user) || $user->scope_level === 'province'
            ? []
            : $scopeCscs->pluck('csc_id')->all();
        if (! (UserDataScope::isAdmin($user) || $user->scope_level === 'province') && $cscIds === []) {
            return response()->json([]);
        }

        $cscPlaceholders = $cscIds ? implode(',', array_fill(0, count($cscIds), '?')) : '';
        $mainScope = $cscIds ? " AND s.csc_id IN ({$cscPlaceholders})" : '';
        $subScope = $cscIds ? " AND b.csc_id IN ({$cscPlaceholders})" : '';
        $areaScope = $cscIds ? " WHERE d.csc_id IN ({$cscPlaceholders})" : '';
        $bindings = array_merge($cscIds, $cscIds);

        $all = "SELECT s.segment_no, 'MAIN' AS segment_type, s.csc_id, s.also_in_cscs, s.feeder_id, s.length_km
                  FROM segments s WHERE s.status = 'ACTIVE'{$mainScope}
                UNION ALL
                SELECT b.segment_no, 'SUB', b.csc_id, b.also_in_cscs, b.feeder_id, b.length_km
                  FROM sub_segments b WHERE b.status = 'ACTIVE'{$subScope}";

        $measures = "COUNT(x.segment_no) AS segment_count,
                     SUM(x.segment_type = 'MAIN') AS main_count,
                     SUM(x.segment_type = 'SUB') AS sub_count,
                     COALESCE(SUM(x.length_km), 0) AS total_km,
                     COALESCE(SUM(CASE WHEN x.segment_type = 'MAIN' THEN x.length_km END), 0) AS main_km,
                     COALESCE(SUM(CASE WHEN x.segment_type = 'SUB' THEN x.length_km END), 0) AS sub_km";

        $sql = match ($level) {
            'csc' => "SELECT d.csc_id, d.csc_name, a.area_id, a.area_name, {$measures}
                        FROM csc_depots d JOIN areas a ON a.area_id = d.area_id
                        JOIN ({$all}) x ON x.csc_id = d.csc_id
                       GROUP BY d.csc_id, d.csc_name, a.area_id, a.area_name
                       ORDER BY total_km DESC",
            'feeder' => "SELECT x.feeder_id, {$measures}
                           FROM ({$all}) x
                          GROUP BY x.feeder_id
                          ORDER BY total_km DESC",
            default => "SELECT a.area_id, a.area_name, COUNT(DISTINCT d.csc_id) AS csc_count, {$measures}
                          FROM areas a JOIN csc_depots d ON d.area_id = a.area_id
                          LEFT JOIN ({$all}) x ON x.csc_id = d.csc_id
                          {$areaScope}
                         GROUP BY a.area_id, a.area_name
                         ORDER BY total_km DESC",
        };

        if ($level === 'area' && $cscIds) {
            $bindings = array_merge($bindings, $cscIds);
        }

        return response()->json(DB::select($sql, $bindings));
    }

    /* ============================== WRITES ============================ */

    /** Add a MAIN segment. Saved to `segments`. */
    public function storeMain(Request $request)
    {
        $data = $request->validate($this->fieldRules() + [
            'segment_no' => ['required', 'string', 'max:12', 'regex:' . self::CODE_PATTERN],
            'csc_id'     => ['required', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],
            'feeder_id'  => ['required', 'string', 'max:12', Rule::exists('feeders', 'feeder_id')],
        ]);

        $code = $data['segment_no'];

        if (! self::isMainCode($code)) {
            return $this->reject('segment_no', 'A main segment code must end in 0 (for example BDSM010). Codes ending in 1 to 9 are sub-segments.');
        }
        if ($this->codeExists($code)) {
            return $this->reject('segment_no', "Segment {$code} already exists.");
        }

        DB::table('segments')->insert($this->newRow($request, $data, $code));

        return response()->json([
            'message'      => "Main segment {$code} saved.",
            'segment_no'   => $code,
            'segment_type' => 'MAIN',
        ], 201);
    }

    /**
     * Add a SUB segment. Saved to `sub_segments`.
     * The main must exist, the code must be the main's code with the last
     * digit 1..9 (left out: the next free one), and the CSC is the main's.
     * A different feeder is allowed but flagged for review.
     */
    public function storeSub(Request $request)
    {
        $data = $request->validate($this->fieldRules() + [
            'parent_segment_no' => ['required', 'string', 'max:12', Rule::exists('segments', 'segment_no')],
            'segment_no'        => ['nullable', 'string', 'max:12', 'regex:' . self::CODE_PATTERN],
            'csc_id'            => ['nullable', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],
            'feeder_id'         => ['nullable', 'string', 'max:12', Rule::exists('feeders', 'feeder_id')],
        ]);

        $parent = $this->segmentQuery('segments', 'MAIN')
            ->where('x.segment_no', $data['parent_segment_no'])
            ->first();
        if (! $parent) {
            return response()->json([
                'message' => 'The parent segment is outside your assigned scope or does not exist.',
            ], 404);
        }

        $code = $data['segment_no'] ?? self::nextSubCode(
            $parent->segment_no,
            DB::table('sub_segments')->where('parent_segment_no', $parent->segment_no)->pluck('segment_no')->all()
        );

        if (! $code) {
            return $this->reject('parent_segment_no', "{$parent->segment_no} already has nine sub-segments.");
        }
        if (self::parentOf($code) !== $parent->segment_no) {
            $base = substr($parent->segment_no, 0, -1);
            return $this->reject('segment_no', "A sub-segment of {$parent->segment_no} must be {$base}1 to {$base}9.");
        }
        if ($this->codeExists($code)) {
            return $this->reject('segment_no', "Segment {$code} already exists.");
        }

        $cscId = $data['csc_id'] ?? $parent->csc_id;
        if ($cscId !== $parent->csc_id) {
            return $this->reject('csc_id', "A sub-segment must be in the same CSC as its main segment ({$parent->csc_id}).");
        }

        $feederId = $data['feeder_id'] ?? $parent->feeder_id;
        $review   = $feederId !== $parent->feeder_id;

        $row = $this->newRow($request, $data, $code);
        $row['csc_id']            = $cscId;
        $row['feeder_id']         = $feederId;
        $row['parent_segment_no'] = $parent->segment_no;
        $row['needs_review']      = $review ? 1 : 0;
        $row['review_note']       = $review ? "Feeder differs from main {$parent->segment_no} - please confirm" : null;

        DB::table('sub_segments')->insert($row);

        return response()->json([
            'message'           => "Sub-segment {$code} saved under {$parent->segment_no}.",
            'segment_no'        => $code,
            'parent_segment_no' => $parent->segment_no,
            'segment_type'      => 'SUB',
            'needs_review'      => $review,
        ], 201);
    }

    /**
     * Edit a segment. The segment number itself cannot be changed: it is the
     * key, and every sub-segment and map marker refers to it. To use another
     * number, add a new segment and delete the old one.
     *
     * Main: a new CSC is carried to its sub-segments, and their feeder
     * review flags are re-checked against the new feeder.
     * Sub: stays in its main's CSC; a feeder different from the main's is flagged.
     */
    public function update(Request $request, string $code)
    {
        [$table, $segment] = $this->locate($code);

        if (! $segment) {
            return response()->json(['message' => "Segment {$code} was not found."], 404);
        }

        $data = $request->validate($this->fieldRules() + [
            'csc_id'    => ['sometimes', 'required', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],
            'feeder_id' => ['sometimes', 'required', 'string', 'max:12', Rule::exists('feeders', 'feeder_id')],
        ]);

        $isMain = $table === 'segments';

        if (! $isMain && isset($data['csc_id']) && $data['csc_id'] !== $segment->csc_id) {
            return $this->reject('csc_id', "A sub-segment must stay in the CSC of its main segment ({$segment->csc_id}). Change the CSC on the main segment instead.");
        }

        $changes = array_intersect_key($data, array_flip([
            'csc_id', 'feeder_id', 'also_in_cscs', 'length_km', 'switch_nos', 'transformer_nos',
            'from_point', 'to_point', 'circuit_no', 'voltage_level', 'status', 'remarks',
        ]));
        // These three columns cannot be NULL; a blank in the form means "leave as it is".
        foreach (['circuit_no', 'voltage_level', 'status'] as $notNull) {
            if (array_key_exists($notNull, $changes) && $changes[$notNull] === null) {
                unset($changes[$notNull]);
            }
        }
        $changes['updated_by'] = $request->user()?->getKey();

        $subsUpdated = 0;

        DB::transaction(function () use ($table, $code, $segment, $changes, $isMain, &$subsUpdated) {
            if (! $isMain && array_key_exists('feeder_id', $changes)) {
                $parentFeeder = DB::table('segments')->where('segment_no', $segment->parent_segment_no)->value('feeder_id');
                $differs = $changes['feeder_id'] !== $parentFeeder;
                $changes['needs_review'] = $differs ? 1 : 0;
                $changes['review_note']  = $differs ? "Feeder differs from main {$segment->parent_segment_no} - please confirm" : null;
            }

            DB::table($table)->where('segment_no', $code)->update($changes);

            if ($isMain) {
                if (isset($changes['csc_id']) && $changes['csc_id'] !== $segment->csc_id) {
                    $subsUpdated = DB::table('sub_segments')
                        ->where('parent_segment_no', $code)
                        ->update(['csc_id' => $changes['csc_id'], 'updated_by' => $changes['updated_by']]);
                }

                if (isset($changes['feeder_id']) && $changes['feeder_id'] !== $segment->feeder_id) {
                    $feeder = $changes['feeder_id'];
                    DB::table('sub_segments')->where('parent_segment_no', $code)->where('feeder_id', '<>', $feeder)
                        ->update(['needs_review' => 1, 'review_note' => "Feeder differs from main {$code} - please confirm"]);
                    DB::table('sub_segments')->where('parent_segment_no', $code)->where('feeder_id', $feeder)
                        ->update(['needs_review' => 0, 'review_note' => null]);
                }
            }
        });

        return response()->json([
            'message'      => "Segment {$code} updated." . ($subsUpdated ? " {$subsUpdated} sub-segment(s) moved to the new CSC." : ''),
            'segment_no'   => $code,
            'segment_type' => $isMain ? 'MAIN' : 'SUB',
        ]);
    }

    /**
     * Delete a segment.
     *
     * A main that still has sub-segments is not deleted straight away: the
     * answer is 422 with sub_count and needs_confirmation, and the page asks
     * again. Repeating the request with ?with_subs=1 deletes the main, all
     * of its subs and their map markers in one transaction.
     */
    public function destroy(Request $request, string $code)
    {
        [$table, $segment] = $this->locate($code);

        if (! $segment) {
            return response()->json(['message' => "Segment {$code} was not found."], 404);
        }

        $isMain  = $table === 'segments';
        $subCodes = $isMain
            ? DB::table('sub_segments')->where('parent_segment_no', $code)->pluck('segment_no')->all()
            : [];

        if ($subCodes && ! $request->boolean('with_subs')) {
            return response()->json([
                'message'            => "Segment {$code} has " . count($subCodes) . ' sub-segment(s).',
                'sub_count'          => count($subCodes),
                'sub_codes'          => $subCodes,
                'needs_confirmation' => true,
            ], 422);
        }

        try {
            DB::transaction(function () use ($table, $code, $subCodes) {
                $codes = array_merge([$code], $subCodes);

                if (Schema::hasTable('segment_map_points') && Schema::hasColumn('segment_map_points', 'segment_no')) {
                    DB::table('segment_map_points')->whereIn('segment_no', $codes)->delete();
                }
                if ($subCodes) {
                    DB::table('sub_segments')->whereIn('segment_no', $subCodes)->delete();
                }
                DB::table($table)->where('segment_no', $code)->delete();
            });
        } catch (QueryException $e) {
            // 23000 = another table still points at this segment (assets, logs ...)
            if (($e->errorInfo[0] ?? '') === '23000') {
                return response()->json([
                    'message' => "Segment {$code} cannot be deleted because other records still refer to it.",
                ], 422);
            }
            throw $e;
        }

        return response()->json([
            'message' => count($subCodes)
                ? "Segment {$code} and its " . count($subCodes) . ' sub-segment(s) were deleted.'
                : "Segment {$code} was deleted.",
        ]);
    }

    /* ============================= HELPERS ============================ */

    /** Fields the add and edit forms share. */
    private function fieldRules(): array
    {
        return [
            'also_in_cscs'    => ['nullable', 'string', 'max:60'],
            'length_km'       => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'switch_nos'      => ['nullable', 'string', 'max:5000'],
            'transformer_nos' => ['nullable', 'string', 'max:5000'],
            'from_point'      => ['nullable', 'string', 'max:150'],
            'to_point'        => ['nullable', 'string', 'max:150'],
            'circuit_no'      => ['nullable', 'integer', 'min:1', 'max:20'],
            'voltage_level'   => ['nullable', Rule::in(self::VOLTAGES)],
            'status'          => ['nullable', Rule::in(self::STATUSES)],
            'remarks'         => ['nullable', 'string', 'max:500'],
        ];
    }

    /** The columns segments and sub_segments share, ready to insert. */
    private function newRow(Request $request, array $data, string $code): array
    {
        $userId = $request->user()?->getKey();

        return [
            'segment_no'      => $code,
            'segment_code'    => $code,
            'csc_id'          => $data['csc_id'] ?? null,
            'also_in_cscs'    => $data['also_in_cscs'] ?? null,
            'feeder_id'       => $data['feeder_id'] ?? null,
            'length_km'       => $data['length_km'] ?? null,
            'switch_nos'      => $data['switch_nos'] ?? null,
            'transformer_nos' => $data['transformer_nos'] ?? null,
            'from_point'      => $data['from_point'] ?? null,
            'to_point'        => $data['to_point'] ?? null,
            'circuit_no'      => $data['circuit_no'] ?? 1,
            'voltage_level'   => $data['voltage_level'] ?? '33kV',
            'status'          => $data['status'] ?? 'ACTIVE',
            'remarks'         => $data['remarks'] ?? null,
            'source_file'     => 'dashboard-entry',
            'created_by'      => $userId,
            'updated_by'      => $userId,
        ];
    }

    /** ['segments' | 'sub_segments', row] for a code, or [null, null]. */
    private function locate(string $code): array
    {
        $row = $this->segmentQuery('segments', 'MAIN')->where('x.segment_no', $code)->first();
        if ($row) {
            return ['segments', $row];
        }

        $row = $this->segmentQuery('sub_segments', 'SUB')->where('x.segment_no', $code)->first();

        return $row ? ['sub_segments', $row] : [null, null];
    }

    private function codeExists(string $code): bool
    {
        return DB::table('segments')->where('segment_no', $code)->exists()
            || DB::table('sub_segments')->where('segment_no', $code)->exists();
    }

    private function reject(string $field, string $message)
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }

    /**
     * Segment rows from one table with the CSC (and feeder) names.
     * Selects x.* so every column of the table comes back, and only adds the
     * name columns that exist in your csc_depots / feeders tables.
     */
    private function segmentQuery(string $table, string $type, string $term = '')
    {
        $query = DB::table("{$table} as x")
            ->join('csc_depots as d', 'd.csc_id', '=', 'x.csc_id')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->leftJoin('feeders as f', 'f.feeder_id', '=', 'x.feeder_id')
            ->select('x.*', 'd.csc_name')
            ->selectRaw('? as segment_type', [$type]);
        $user = request()->user();
        if ($user) {
            UserDataScope::constrainPlace($query, $user, 'a.area_id', 'd.csc_id');
        } else {
            $query->whereRaw('1 = 0');
        }

        foreach (['csc_code'] as $column) {
            if (Schema::hasColumn('csc_depots', $column)) {
                $query->addSelect("d.{$column}");
            }
        }
        foreach (['feeder_code', 'feeder_name'] as $column) {
            if (Schema::hasColumn('feeders', $column)) {
                $query->addSelect("f.{$column}");
            }
        }

        if ($type === 'MAIN') {
            $query->selectRaw('NULL as parent_segment_no, 0 as needs_review, NULL as review_note');
        }

        if ($term !== '') {
            $query->where('x.segment_no', 'like', '%' . $term . '%');
        }

        return $query->orderBy('x.segment_no');
    }
}