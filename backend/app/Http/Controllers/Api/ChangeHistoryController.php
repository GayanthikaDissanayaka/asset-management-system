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
 * What changed, who changed it, and what it was before.
 *
 * Reads audit_log and nothing else. It never writes -- the entries come
 * from two places:
 *
 *   TRIGGERS      assets, transformers, segments and network_nodes each
 *                 have AFTER INSERT / UPDATE / DELETE triggers that
 *                 write a row. The database does this whether the change
 *                 came from the application, from phpMyAdmin or from a
 *                 script, which is what makes the log worth trusting.
 *
 *   THE APPLICATION  SegmentEditController writes segment_register edits
 *                 and deletions itself, because that table has no
 *                 triggers and a cascade would otherwise take the
 *                 evidence with it.
 *
 * WHAT IT CANNOT TELL YOU. Who made a trigger-written change, unless the
 * connection set @app_user_id first -- the triggers read that variable
 * and Laravel does not set it, so changed_by is NULL on those rows. They
 * are shown as "not recorded" rather than hidden: a change with an
 * unknown author is still a change, and pretending otherwise would make
 * the history look tidier than it is.
 */
class ChangeHistoryController extends Controller
{
    /** Tables worth naming in the filter, in the order people look. */
    /**
     * note and ip_address are not in every copy of audit_log; where a
     * column is missing it is read as NULL so the history still opens.
     */
    private static function optionalColumns(): array
    {
        return array_map(
            fn ($c) => Schema::hasColumn('audit_log', $c) ? "l.{$c}" : DB::raw("NULL AS {$c}"),
            ['note', 'ip_address']
        );
    }

    private const TABLES = [
        'segment_register' => 'Segments',
        'segments' => 'Segments',
        'assets'           => 'Assets',
        'transformers'     => 'Transformers',
        'network_nodes'    => 'Nodes',
    ];

    /**
     * GET /api/history
     *
     * Newest first, because the question is almost always "what just
     * happened", not "what happened first".
     */
    public function index(Request $request)
    {
        $v = $request->validate([
            'table'  => ['nullable', 'string', 'max:64'],
            'action' => ['nullable', Rule::in(['INSERT', 'UPDATE', 'DELETE'])],
            'search' => ['nullable', 'string', 'max:120'],
            'page'   => ['nullable', 'integer', 'min:1'],
            'limit'  => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $page  = (int) ($v['page'] ?? 1);
        $limit = (int) ($v['limit'] ?? 50);

        $base = function () use ($v, $request) {
            $query = DB::table('audit_log as l')
                ->leftJoin('users as u', 'u.user_id', '=', 'l.changed_by');
            $user = $request->user();
            if (! UserDataScope::isAdmin($user) && $user->scope_level !== 'province') {
                $query->joinSub($this->scopedRecords($user), 'visible_records', function ($join) {
                    $join->on('visible_records.source', '=', 'l.table_name')
                        ->on('visible_records.record_id', '=', 'l.record_id');
                });
            }

            return $query
                ->when($v['table'] ?? null, fn ($q, $t) => $q->where('l.table_name', $t))
                ->when($v['action'] ?? null, fn ($q, $a) => $q->where('l.action', $a))
                ->when(trim($v['search'] ?? '') !== '', function ($q) use ($v) {
                $term = '%' . trim($v['search']) . '%';
                // record_id first: quoting a code is how anyone looks for
                // one particular thing. note carries the readable summary.
                $q->where(fn ($w) => $w->where('l.record_id', 'like', $term)
                    ->when(Schema::hasColumn('audit_log', 'note'), fn ($x) => $x->orWhere('l.note', 'like', $term))
                    ->orWhere('u.full_name', 'like', $term));
                });
        };

        $total = $base()->count();

        $rows = $base()
            ->select([
                'l.audit_id', 'l.table_name', 'l.record_id', 'l.action',
                'l.changed_at', ...self::optionalColumns(),
                'l.changed_by', 'u.full_name as changed_by_name',
            ])
            // changed_at then audit_id: several rows can share a second,
            // and a list that reorders itself between pages loses rows.
            ->orderByDesc('l.changed_at')
            ->orderByDesc('l.audit_id')
            ->forPage($page, $limit)
            ->get()
            ->map(function ($row) {
                $row->table_label = self::TABLES[$row->table_name] ?? $row->table_name;

                return $row;
            });

        return response()->json([
            'rows'       => $rows,
            'total'      => $total,
            'page'       => $page,
            'limit'      => $limit,
            'last_page'  => max(1, (int) ceil($total / $limit)),
            'tables'     => $this->tableCounts($request),
            'actions'    => ['INSERT', 'UPDATE', 'DELETE'],
        ]);
    }

    /**
     * GET /api/history/{audit}
     *
     * The before and after, decoded. Kept off the list because the
     * snapshot of a deleted segment carries its portions and conductor
     * lines, and sending fifty of those to draw a table nobody has
     * opened yet is wasted on every request.
     */
    public function show(Request $request, string $audit)
    {
        $query = DB::table('audit_log as l')
            ->leftJoin('users as u', 'u.user_id', '=', 'l.changed_by')
            ->where('l.audit_id', $audit);
        $user = $request->user();
        if (! UserDataScope::isAdmin($user) && $user->scope_level !== 'province') {
            $query->joinSub($this->scopedRecords($user), 'visible_records', function ($join) {
                $join->on('visible_records.source', '=', 'l.table_name')
                    ->on('visible_records.record_id', '=', 'l.record_id');
            });
        }

        $row = $query
            ->select([
                'l.audit_id', 'l.table_name', 'l.record_id', 'l.action',
                'l.changed_at', ...self::optionalColumns(),
                'l.old_values', 'l.new_values',
                'l.changed_by', 'u.full_name as changed_by_name',
            ])
            ->first();

        if ($row === null) {
            return response()->json(['message' => 'No such history entry.'], 404);
        }

        // Decoded here rather than in the browser: these columns are
        // json_valid()-checked on the way in, but a row loaded by an
        // older import need not be, and a broken string should show as
        // "could not be read" instead of breaking the dialog.
        $row->old_values = $this->decode($row->old_values);
        $row->new_values = $this->decode($row->new_values);
        $row->table_label = self::TABLES[$row->table_name] ?? $row->table_name;

        return response()->json($row);
    }

    private function decode(?string $json)
    {
        if ($json === null || $json === '') {
            return null;
        }

        $value = json_decode($json);

        return json_last_error() === JSON_ERROR_NONE
            ? $value
            : ['unreadable' => $json];
    }

    /** How many entries each table has, for the filter chips. */
    private function tableCounts(Request $request)
    {
        $query = DB::table('audit_log as l');
        $user = $request->user();
        if (! UserDataScope::isAdmin($user) && $user->scope_level !== 'province') {
            $query->joinSub($this->scopedRecords($user), 'visible_records', function ($join) {
                $join->on('visible_records.source', '=', 'l.table_name')
                    ->on('visible_records.record_id', '=', 'l.record_id');
            });
        }

        $counts = $query
            ->select('l.table_name')
            ->selectRaw('COUNT(*) as entries')
            ->groupBy('l.table_name')
            ->orderByDesc('entries')
            ->get();

        foreach ($counts as $row) {
            $row->label = self::TABLES[$row->table_name] ?? $row->table_name;
        }

        return $counts;
    }

    private function scopedRecords($user)
    {
        $records = AssetRegister::query()
            ->select('source')
            ->addSelect('source_id as record_id');
        UserDataScope::constrainPlace($records, $user, 'area_id', 'csc_id');

        $segments = DB::table('segments as s')
            ->join('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->selectRaw("'segments' as source")
            ->addSelect('s.segment_no as record_id');
        UserDataScope::constrainPlace($segments, $user, 'd.area_id', 'd.csc_id');

        $subSegments = DB::table('sub_segments as s')
            ->join('csc_depots as d', 'd.csc_id', '=', 's.csc_id')
            ->selectRaw("'sub_segments' as source")
            ->addSelect('s.segment_no as record_id');
        UserDataScope::constrainPlace($subSegments, $user, 'd.area_id', 'd.csc_id');

        return $records->unionAll($segments)->unionAll($subSegments);
    }
}
