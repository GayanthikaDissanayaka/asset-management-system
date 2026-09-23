<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\IdSequence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Changing and removing segments that are already in the register.
 *
 * Its own file, not another method on NetworkController, because it
 * writes: every data-storing feature here gets its own controller so the
 * question "what can change this table?" has a short answer.
 *
 * WHAT MAKES THIS DIFFERENT FROM ADDING ONE
 *
 * A segment is not one row. It is a register row, the per-CSC portions
 * that make area totals reconcile, and the conductor lines that say what
 * it is built from. Editing has to keep those three in step, and
 * deleting takes all of them:
 *
 *     segment_register     the row itself
 *       segment_csc        ON DELETE CASCADE
 *       segment_asset      ON DELETE CASCADE
 *       segment_switchgear ON DELETE CASCADE
 *       segment_transformer ON DELETE CASCADE
 *
 * The database removes the children on its own. That is convenient and
 * it is also why a delete has to be recorded properly: once the cascade
 * has run, nothing anywhere else remembers that 100 km of Raccoon was
 * ever on that route.
 *
 * SO EVERY CHANGE IS WRITTEN TO audit_log FIRST-CLASS
 *
 *     table_name   'segment_register'
 *     record_id    SRG-01328
 *     action       UPDATE or DELETE
 *     old_values   the WHOLE segment as it stood: register row, portions
 *                  and conductor lines
 *     new_values   the same shape after the edit; NULL for a delete
 *     changed_by   the signed-in user
 *     note         a one-line summary, so the history reads without
 *                  anyone having to open the JSON
 *
 * The snapshot is deliberately the whole segment rather than a diff. A
 * diff tells you what moved; a snapshot tells you what was lost, which
 * is the question anyone asks about a deletion.
 *
 * Adding a segment is NOT recorded here -- segment_register has no
 * INSERT trigger and NetworkController::storeSegment does not write one.
 * The row's own created_at and source_file already say when it arrived
 * and where from.
 */
class SegmentEditController extends Controller
{
    /**
     * Rewrite a segment.
     *
     * PATCH /api/network/segments/{segment}
     *
     *   segment_register  csc_id       <- DERIVED: the largest portion
     *                     length_km    <- DERIVED: the sum of the portions
     *                     segment_code, feeder_id, voltage_level,
     *                     status, remarks  <- the form
     *   segment_csc       replaced wholesale, and only when the segment
     *                     crosses a boundary
     *   segment_asset     replaced wholesale; unit_of_measure comes from
     *                     the asset-type catalogue, never the request
     *
     * The children are replaced rather than merged. Merging would need
     * the browser to send stable child ids and to be trusted with them;
     * replacing inside a transaction cannot leave a half-edited segment.
     */
    public function update(Request $request, string $segment)
    {
        $before = $this->snapshot($segment);

        if ($before === null) {
            return response()->json(['message' => 'That segment no longer exists.'], 404);
        }

        $data = $request->validate([
            'cscs'             => ['required', 'array', 'min:1', 'max:6'],
            'cscs.*.csc_id'    => ['required', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],
            'cscs.*.length_km' => ['nullable', 'numeric', 'min:0', 'max:100000'],

            'feeder_id'     => ['nullable', 'string', 'max:12', Rule::exists('feeders', 'feeder_id')],
            'segment_code'  => ['required', 'string', 'max:60'],
            'voltage_level' => ['nullable', Rule::in(['33kV', '11kV', '400V'])],
            'status'        => ['nullable', Rule::in(['ACTIVE', 'PLANNED', 'RETIRED'])],
            'remarks'       => ['nullable', 'string', 'max:2000'],

            'items'                 => ['nullable', 'array', 'max:60'],
            'items.*.asset_type_id' => ['required', 'string', 'max:12', Rule::exists('asset_types', 'asset_type_id')],
            'items.*.quantity'      => ['required', 'numeric', 'min:0', 'max:1000000'],
        ]);

        $code = trim($data['segment_code']);

        $portions = collect($data['cscs'])
            ->groupBy('csc_id')
            ->map(fn ($rows, $cscId) => [
                'csc_id'    => (string) $cscId,
                'length_km' => round($rows->sum(fn ($r) => (float) ($r['length_km'] ?? 0)), 4),
            ])
            ->sortByDesc('length_km')
            ->values();

        $primaryCscId = $portions->first()['csc_id'];
        $totalKm      = round($portions->sum('length_km'), 4);
        $isSplit      = $portions->count() > 1;

        /*
         * Same uniqueness rule as adding: a code must be unique within
         * its owning CSC, not across the province. Excluding this
         * segment matters -- without it, saving a segment without
         * renaming it would clash with itself.
         */
        $clash = DB::table('segment_register')
            ->where('csc_id', $primaryCscId)
            ->where('segment_code', $code)
            ->where('segment_register_id', '!=', $segment)
            ->exists();

        if ($clash) {
            return response()->json([
                'message' => "Segment {$code} already exists for this CSC.",
                'errors'  => ['segment_code' => ["Segment {$code} already exists for this CSC."]],
            ], 422);
        }

        $items = collect($data['items'] ?? [])
            ->filter(fn ($i) => (float) $i['quantity'] > 0)
            ->values();

        $units = DB::table('asset_types')
            ->whereIn('asset_type_id', $items->pluck('asset_type_id'))
            ->pluck('unit_of_measure', 'asset_type_id');

        $userId = $request->user()?->user_id;

        DB::transaction(function () use (
            $segment, $data, $code, $items, $units, $portions,
            $primaryCscId, $totalKm, $isSplit, $before, $userId, $request
        ) {
            DB::table('segment_register')
                ->where('segment_register_id', $segment)
                ->update([
                    'csc_id'        => $primaryCscId,
                    'feeder_id'     => $data['feeder_id'] ?? null,
                    'segment_code'  => $code,
                    'length_km'     => $totalKm,
                    'voltage_level' => $data['voltage_level'] ?? '33kV',
                    'status'        => $data['status'] ?? 'ACTIVE',
                    'remarks'       => $data['remarks'] ?? null,
                    'updated_at'    => now(),
                ]);

            DB::table('segment_csc')->where('segment_register_id', $segment)->delete();

            // Only a crossing segment gets portion rows:
            // v_segment_csc_share falls back to the register row when
            // there are none, so one portion would be counted twice.
            if ($isSplit) {
                foreach ($portions as $portion) {
                    DB::table('segment_csc')->insert([
                        'segment_csc_id'      => IdSequence::next('segment_csc'),
                        'segment_register_id' => $segment,
                        'csc_id'     => $portion['csc_id'],
                        'length_km'  => $portion['length_km'],
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            DB::table('segment_asset')->where('segment_register_id', $segment)->delete();

            foreach ($items as $item) {
                DB::table('segment_asset')->insert([
                    'segment_asset_id'    => IdSequence::next('segment_asset'),
                    'segment_register_id' => $segment,
                    'asset_type_id'   => $item['asset_type_id'],
                    'quantity'        => $item['quantity'],
                    'unit_of_measure' => $units[$item['asset_type_id']] ?? 'nos',
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ]);
            }

            $after = $this->snapshot($segment);

            $this->record(
                $segment,
                'UPDATE',
                $before,
                $after,
                $this->describeEdit($before, $after),
                $userId,
                $request->ip()
            );
        });

        return response()->json([
            'message' => $isSplit
                ? "Segment {$code} updated across {$portions->count()} CSCs."
                : "Segment {$code} updated.",
            'segment_register_id' => $segment,
            'total_km'     => $totalKm,
            'csc_portions' => $portions->count(),
            'items_saved'  => $items->count(),
        ]);
    }

    /**
     * Remove a segment and everything hanging off it.
     *
     * DELETE /api/network/segments/{segment}
     *
     * The snapshot is taken and the audit row written INSIDE the same
     * transaction as the delete. Outside it, a crash between the two
     * would leave either a segment nobody can account for or a history
     * entry for a segment that is still there.
     */
    public function destroy(Request $request, string $segment)
    {
        $before = $this->snapshot($segment);

        if ($before === null) {
            return response()->json(['message' => 'That segment no longer exists.'], 404);
        }

        $userId = $request->user()?->user_id;

        DB::transaction(function () use ($segment, $before, $userId, $request) {
            $this->record(
                $segment,
                'DELETE',
                $before,
                null,
                $this->describeDelete($before),
                $userId,
                $request->ip()
            );

            // segment_csc, segment_asset, segment_switchgear and
            // segment_transformer go with it: every one of those foreign
            // keys is ON DELETE CASCADE.
            DB::table('segment_register')->where('segment_register_id', $segment)->delete();
        });

        $code = $before['segment']->segment_code;

        return response()->json([
            'message' => "Segment {$code} deleted. It is in the history if you need to see what it held.",
            'segment_register_id' => $segment,
        ]);
    }

    /* ============================= HELPERS ============================ */

    /**
     * A whole segment, as one value: the register row with its place
     * names resolved, its CSC portions and its conductor lines.
     *
     * The names are resolved rather than left as ids because this is
     * read back after the row is gone. 'CSC-008' means nothing to
     * someone reading a deletion six months later; 'Bandarawela' does.
     */
    private function snapshot(string $segment): ?array
    {
        $row = DB::table('segment_register as r')
            ->leftJoin('csc_depots as d', 'd.csc_id', '=', 'r.csc_id')
            ->leftJoin('areas as a', 'a.area_id', '=', 'd.area_id')
            ->leftJoin('feeders as f', 'f.feeder_id', '=', 'r.feeder_id')
            ->where('r.segment_register_id', $segment)
            ->select([
                'r.segment_register_id', 'r.segment_code', 'r.csc_id',
                'r.feeder_id', 'r.length_km', 'r.voltage_level', 'r.status',
                'r.remarks', 'r.source_file', 'r.created_at', 'r.updated_at',
                'd.csc_code', 'd.csc_name', 'a.area_name', 'f.feeder_code',
            ])
            ->first();

        if ($row === null) {
            return null;
        }

        return [
            'segment'  => $row,
            'portions' => DB::table('segment_csc as sc')
                ->leftJoin('csc_depots as d', 'd.csc_id', '=', 'sc.csc_id')
                ->where('sc.segment_register_id', $segment)
                ->select('sc.csc_id', 'd.csc_code', 'd.csc_name', 'sc.length_km')
                ->orderByDesc('sc.length_km')
                ->get(),
            'items' => DB::table('segment_asset as sa')
                ->leftJoin('asset_types as t', 't.asset_type_id', '=', 'sa.asset_type_id')
                ->where('sa.segment_register_id', $segment)
                ->select('sa.asset_type_id', 't.type_code', 't.type_name', 'sa.quantity', 'sa.unit_of_measure')
                ->orderByDesc('sa.quantity')
                ->get(),
        ];
    }

    /** One row in audit_log, the table the History screen reads. */
    private function record(
        string $segment,
        string $action,
        ?array $old,
        ?array $new,
        string $note,
        ?string $userId,
        ?string $ip
    ): void {
        DB::table('audit_log')->insert([
            'audit_id'   => IdSequence::next('audit_log'),
            'table_name' => 'segment_register',
            'record_id'  => $segment,
            'action'     => $action,
            'changed_by' => $userId,
            'changed_at' => now(),
            'old_values' => $old === null ? null : json_encode($old),
            'new_values' => $new === null ? null : json_encode($new),
            'ip_address' => $ip,
            'note'       => $note,
        ]);
    }

    /** "aaa341: length 150.000 -> 120.000 km, conductor lines 3 -> 2". */
    private function describeEdit(array $before, array $after): string
    {
        $b = $before['segment'];
        $a = $after['segment'];
        $changes = [];

        if ($b->segment_code !== $a->segment_code) {
            $changes[] = "code {$b->segment_code} -> {$a->segment_code}";
        }
        if ((float) $b->length_km !== (float) $a->length_km) {
            $changes[] = sprintf('length %.3f -> %.3f km', $b->length_km, $a->length_km);
        }
        if ($b->csc_id !== $a->csc_id) {
            $changes[] = "CSC {$b->csc_name} -> {$a->csc_name}";
        }
        if ($b->feeder_id !== $a->feeder_id) {
            $changes[] = 'feeder ' . ($b->feeder_code ?? 'none') . ' -> ' . ($a->feeder_code ?? 'none');
        }
        if ($b->voltage_level !== $a->voltage_level) {
            $changes[] = "voltage {$b->voltage_level} -> {$a->voltage_level}";
        }
        if ($b->status !== $a->status) {
            $changes[] = "status {$b->status} -> {$a->status}";
        }
        if ($before['items']->count() !== $after['items']->count()) {
            $changes[] = 'conductor lines ' . $before['items']->count() . ' -> ' . $after['items']->count();
        }
        if ($before['portions']->count() !== $after['portions']->count()) {
            $changes[] = 'CSC portions ' . $before['portions']->count() . ' -> ' . $after['portions']->count();
        }

        return $a->segment_code . ': ' . ($changes ? implode(', ', $changes) : 'edited, no field changed');
    }

    /** "aaa341 at Bandarawela, 150.000 km, 3 conductor lines, 2 CSC portions". */
    private function describeDelete(array $before): string
    {
        $s = $before['segment'];

        return sprintf(
            '%s at %s, %.3f km, %d conductor line%s, %d CSC portion%s',
            $s->segment_code,
            $s->csc_name ?? 'unknown CSC',
            $s->length_km,
            $before['items']->count(),
            $before['items']->count() === 1 ? '' : 's',
            $before['portions']->count(),
            $before['portions']->count() === 1 ? '' : 's'
        );
    }
}
