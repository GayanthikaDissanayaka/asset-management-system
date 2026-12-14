<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AssetRegister;
use App\Support\UserDataScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * One search box over the whole province.
 *
 * Builds a common search projection from the live operational tables;
 * no reporting view or index table is required.
 *
 * NOT A PUBLIC SEARCH ENGINE. This indexes the province operational
 * record for the staff who own it, and sits behind auth:sanctum like
 * every other read. Nothing here is crawlable; the application ships
 * with a noindex robots rule precisely so it never becomes so.
 *
 * RANKING. An engineer who types a complete SIN number wants that
 * transformer, not the four hundred records that happen to contain those
 * characters somewhere. So an exact hit on an identifier outranks a name
 * match, which outranks a prefix, which outranks an appearance anywhere
 * in the keywords. Ties break towards the smaller, more specific kinds:
 * "badulla" should surface the Badulla area and CSC above the eight
 * feeders named after them.
 */
class SearchController extends Controller
{
    /** How many of any one kind may appear in the shortlist. */
    private const PER_KIND_CAP = 5;

    /**
     * Kinds in the order they are offered, which is roughly smallest and
     * most specific first. Used as the tie-break so a search matching an
     * area and forty segments equally does not bury the area.
     */
    private const KIND_ORDER = [
        'area', 'csc', 'feeder', 'transformer', 'switchgear', 'asset', 'segment',
    ];

    public function index(Request $request)
    {
        $validated = $request->validate([
            'q'     => ['required', 'string', 'min:2', 'max:120'],
            'kind'  => ['nullable', Rule::in(self::KIND_ORDER)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $term  = trim($validated['q']);
        $limit = $validated['limit'] ?? 12;

        // A term of "%" would otherwise match every row in the index.
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], mb_strtolower($term));

        $index = $this->searchIndexQuery();
        $matches = function ($q) use ($index, $escaped, $validated, $request) {
            $query = $q->fromSub($index, 'search_index');
            UserDataScope::constrainPlace($query, $request->user(), 'area_id', 'csc_id');

            return $query
                ->whereRaw('keywords LIKE ?', ["%{$escaped}%"])
                ->when(
                    $validated['kind'] ?? null,
                    fn ($qq, $kind) => $qq->where('kind', $kind)
                );
        };

        // How many of each kind match in total, so the box can say what
        // it is not showing rather than implying the shortlist is all
        // there is.
        $counts = $matches(DB::query())
            ->select('kind')
            ->selectRaw('COUNT(*) AS total')
            ->groupBy('kind')
            ->pluck('total', 'kind');

        $score = <<<'SQL'
            CASE
                WHEN LOWER(code)  = ?                      THEN 100
                WHEN LOWER(title) = ?                      THEN 95
                WHEN LOWER(code)  LIKE CONCAT(?, '%')      THEN 80
                WHEN LOWER(title) LIKE CONCAT(?, '%')      THEN 70
                WHEN LOWER(title) LIKE CONCAT('%', ?, '%') THEN 50
                ELSE 30
            END
        SQL;

        /*
         * Deliberately over-fetched. The per-kind cap below is applied
         * after ranking, so taking only `limit` rows here would let one
         * crowded kind fill the list and leave nothing to promote in its
         * place.
         */
        $rows = $matches(DB::query())
            ->select([
                'kind', 'entity_id', 'code', 'title', 'subtitle',
                'place', 'csc_id', 'area_id', 'status',
            ])
            ->selectRaw("{$score} AS score", array_fill(0, 5, $escaped))
            ->orderByDesc('score')
            ->orderByRaw('FIELD(kind, ' . implode(', ', array_map(
                fn ($k) => DB::getPdo()->quote($k),
                self::KIND_ORDER
            )) . ')')
            ->orderByRaw('CHAR_LENGTH(title)')
            ->limit(120)
            ->get();

        $seen    = [];
        $results = [];

        foreach ($rows as $row) {
            $kind = $row->kind;
            $seen[$kind] = ($seen[$kind] ?? 0) + 1;

            // One kind may not crowd out the others. Without this,
            // "badulla" returns eight feeders and the reader never sees
            // that there is a Badulla area and a Badulla CSC.
            if ($seen[$kind] > self::PER_KIND_CAP) {
                continue;
            }

            $row->score = (int) $row->score;
            $results[]  = $row;

            if (count($results) >= $limit) {
                break;
            }
        }

        return response()->json([
            'query'   => $term,
            'total'   => (int) $counts->sum(),
            'counts'  => $counts,
            'results' => $results,
        ]);
    }

    private function searchIndexQuery()
    {
        $areas = DB::table('areas as a')
            ->join('provinces as p', 'p.province_id', '=', 'a.province_id')
            ->selectRaw("'area' AS kind")
            ->addSelect([
                'a.area_id as entity_id',
                'a.area_code as code',
                'a.area_name as title',
                'p.province_name as subtitle',
                'a.area_name as place',
            ])
            ->selectRaw('NULL AS csc_id')
            ->addSelect('a.area_id')
            ->selectRaw("'ACTIVE' AS status")
            ->selectRaw("LOWER(CONCAT_WS(' ', a.area_code, a.area_name, p.province_name)) AS keywords");

        $cscs = DB::table('csc_depots as d')
            ->join('areas as a', 'a.area_id', '=', 'd.area_id')
            ->selectRaw("'csc' AS kind")
            ->addSelect([
                'd.csc_id as entity_id',
                'd.csc_code as code',
                'd.csc_name as title',
                'a.area_name as subtitle',
                'd.csc_name as place',
                'd.csc_id',
                'd.area_id',
            ])
            ->selectRaw("'ACTIVE' AS status")
            ->selectRaw("LOWER(CONCAT_WS(' ', d.csc_code, d.csc_name, a.area_name)) AS keywords");

        $feeders = DB::table('feeders as f')
            ->leftJoin('csc_depots as d', 'd.csc_id', '=', 'f.origin_csc_id')
            ->leftJoin('areas as a', 'a.area_id', '=', 'd.area_id')
            ->selectRaw("'feeder' AS kind")
            ->addSelect([
                'f.feeder_id as entity_id',
                'f.feeder_code as code',
                'f.feeder_name as title',
                'f.voltage_level as subtitle',
                'd.csc_name as place',
                'd.csc_id',
                'd.area_id',
                'f.status',
            ])
            ->selectRaw("LOWER(CONCAT_WS(' ', f.feeder_code, f.feeder_name, f.voltage_level, d.csc_name, a.area_name)) AS keywords");

        $transformers = DB::table('transformers as tx')
            ->leftJoin('network_nodes as n', 'n.node_id', '=', 'tx.node_id')
            ->leftJoin('csc_depots as d', 'd.csc_id', '=', DB::raw('COALESCE(tx.csc_id, n.csc_id)'))
            ->leftJoin('areas as a', 'a.area_id', '=', 'd.area_id')
            ->selectRaw("'transformer' AS kind")
            ->addSelect([
                'tx.transformer_id as entity_id',
                'tx.transformer_no as code',
                'tx.substation_name as title',
                'tx.transformer_type as subtitle',
                'd.csc_name as place',
            ])
            ->selectRaw('COALESCE(tx.csc_id, n.csc_id) AS csc_id')
            ->addSelect('a.area_id', 'tx.status')
            // old_sin_no is not in every copy of the schema.
            ->selectRaw(
                "LOWER(CONCAT_WS(' ', tx.transformer_no, "
                . (Schema::hasColumn('transformers', 'old_sin_no') ? 'tx.old_sin_no, ' : '')
                // "UBB 116" is also found as UBB-116, the way the maps write it.
                . "tx.new_sin_no, REPLACE(tx.new_sin_no, ' ', '-'), tx.substation_name, tx.transformer_type, d.csc_name, a.area_name)) AS keywords"
            );

        $switchgear = DB::table('switchgear as sw')
            ->leftJoin('network_nodes as n', 'n.node_id', '=', 'sw.node_id')
            ->leftJoin('csc_depots as d', 'd.csc_id', '=', DB::raw('COALESCE(sw.csc_id, n.csc_id)'))
            ->leftJoin('areas as a', 'a.area_id', '=', 'd.area_id')
            ->selectRaw("'switchgear' AS kind")
            ->addSelect([
                'sw.switchgear_id as entity_id',
                'sw.switch_code as code',
                'sw.switch_name as title',
                'sw.nearest_substation as subtitle',
                'd.csc_name as place',
            ])
            ->selectRaw('COALESCE(sw.csc_id, n.csc_id) AS csc_id')
            ->addSelect('a.area_id', 'sw.status')
            ->selectRaw("LOWER(CONCAT_WS(' ', sw.switch_code, sw.switch_name, sw.nearest_substation, d.csc_name, a.area_name)) AS keywords");

        $assets = AssetRegister::query()
            ->whereIn('source', ['assets', 'poles', 'power_lines', 'generators'])
            ->selectRaw("'asset' AS kind")
            ->addSelect([
                'source_id as entity_id',
                'asset_code as code',
                'type_name as title',
                'category_name as subtitle',
                'csc_name as place',
                'csc_id',
                'area_id',
                'status',
            ])
            ->selectRaw("LOWER(CONCAT_WS(' ', asset_code, type_name, category_name, attached_ref, csc_name, area_name)) AS keywords");

        $segments = DB::table('segments as s')
            ->leftJoin('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->leftJoin('areas as a', 'a.area_id', '=', 'd.area_id')
            ->selectRaw("'segment' AS kind")
            ->addSelect([
                's.segment_no as entity_id',
                's.segment_code as code',
                's.segment_code as title',
                's.voltage_level as subtitle',
                'd.csc_name as place',
                's.csc_id',
                'a.area_id',
                's.status',
            ])
            ->selectRaw("LOWER(CONCAT_WS(' ', s.segment_no, s.segment_code, s.voltage_level, s.transformer_nos, s.switch_nos, d.csc_name, a.area_name)) AS keywords");

        return $areas
            ->unionAll($cscs)
            ->unionAll($feeders)
            ->unionAll($transformers)
            ->unionAll($switchgear)
            ->unionAll($assets)
            ->unionAll($segments);
    }
}
