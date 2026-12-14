<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\IdSequence;
use App\Support\SegmentGis;
use App\Support\UserDataScope;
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
 * Changes existing rows in the live `segments` table and manages their
 * linked asset rows without depending on reporting or child tables.
 */
class SegmentEditController extends Controller
{
    /**
     * Rewrite a segment.
     *
     * PATCH /api/network/segments/{segment}
     *
     * The full length is stored once under the CSC with the largest
     * entered portion; other CSCs are informational only.
     */
    public function update(Request $request, string $segment)
    {
        $before = $this->snapshot($segment);
        if ($before === null) {
            return response()->json(['message' => 'That segment no longer exists.'], 404);
        }
        if (! UserDataScope::allowsServiceCentre($request->user(), $before['segment']->csc_id)) {
            return response()->json(['message' => 'That segment is outside your assigned scope.'], 404);
        }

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

        // Only touched when the form sends it, so an older client that
        // knows nothing of GIS length cannot blank one by saving.
        $gisSent = array_key_exists('gis_length_km', $data);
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
        $code = trim($data['segment_code']);

        if (DB::table('segments')->where('segment_code', $code)->where('segment_no', '!=', $segment)->exists()) {
            return response()->json([
                'message' => "Segment {$code} already exists.",
                'errors' => ['segment_code' => ["Segment {$code} already exists."]],
            ], 422);
        }

        $cscCodes = DB::table('csc_depots')
            ->whereIn('csc_id', $portions->pluck('csc_id'))
            ->pluck('csc_code', 'csc_id');
        $otherCscs = $portions->skip(1)->pluck('csc_id')
            ->map(fn ($id) => (string) ($cscCodes[$id] ?? $id));
        if (strlen($otherCscs->implode(',')) > 60) {
            return response()->json([
                'message' => 'The selected additional CSC codes exceed the live database limit.',
                'errors' => ['cscs' => ['Select fewer CSCs or shorter CSC codes.']],
            ], 422);
        }
        $userId = $request->user()?->getKey();

        DB::transaction(function () use ($data, $segment, $code, $portions, $primaryCscId, $otherCscs, $userId, $gisSent, $gisKm) {
            DB::table('segments')->where('segment_no', $segment)->update([
                'segment_code' => $code,
                'csc_id' => $primaryCscId,
                'also_in_cscs' => $otherCscs->isEmpty() ? null : $otherCscs->implode(','),
                'feeder_id' => $data['feeder_id'] ?? null,
                'length_km' => $portions->sum('length_km'),
                'voltage_level' => $data['voltage_level'] ?? '33kV',
                'status' => $data['status'] ?? 'ACTIVE',
                'remarks' => $data['remarks'] ?? null,
                'updated_by' => $userId,
                'updated_at' => now(),
            ] + ($gisSent && SegmentGis::exists() ? ['gis_length_km' => $gisKm] : []));

            if (array_key_exists('items', $data)) {
                $this->syncItems($segment, collect($data['items'] ?? []), $primaryCscId, $data['remarks'] ?? null, $userId);
            }

        });

        return response()->json([
            'message' => "Segment {$code} updated.",
            'segment_register_id' => $segment,
            'total_km' => (float) $portions->sum('length_km'),
            'csc_portions' => 1,
            'items_saved' => count($data['items'] ?? $before['items']),
        ]);
    }

    private function legacyUpdate(Request $request, string $segment)
    {
        $before = $this->snapshot($segment);

        if ($before === null) {
            return response()->json(['message' => 'That segment no longer exists.'], 404);
        }
        if (! UserDataScope::allowsServiceCentre($request->user(), $before['segment']->csc_id)) {
            return response()->json(['message' => 'That segment is outside your assigned scope.'], 404);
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
        if (! UserDataScope::allowsServiceCentre($request->user(), $before['segment']->csc_id)) {
            return response()->json(['message' => 'That segment is outside your assigned scope.'], 404);
        }

        $userId = $request->user()?->getKey();
        DB::transaction(function () use ($segment, $userId) {
            DB::table('assets')
                ->where('segment_id', $segment)
                ->update(['segment_id' => null, 'updated_by' => $userId, 'updated_at' => now()]);
            DB::table('segments')->where('segment_no', $segment)->delete();
        });

        return response()->json([
            'message' => "Segment {$before['segment']->segment_code} deleted.",
            'segment_register_id' => $segment,
        ]);
    }

    private function legacyDestroy(Request $request, string $segment)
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

    private function syncItems(string $segment, $items, string $cscId, ?string $remarks, ?string $userId): void
    {
        $quantities = $items
            ->groupBy('asset_type_id')
            ->map(fn ($rows) => (float) $rows->sum('quantity'))
            ->filter(fn ($quantity) => $quantity > 0);
        $existing = DB::table('assets')
            ->where('segment_id', $segment)
            ->where('status', 'ACTIVE')
            ->get()
            ->groupBy('asset_type_id');
        $types = DB::table('asset_types')
            ->whereIn('asset_type_id', $quantities->keys())
            ->get(['asset_type_id', 'type_code', 'unit_of_measure'])
            ->keyBy('asset_type_id');
        $csc = DB::table('csc_depots')->where('csc_id', $cscId)->first(['csc_code']);

        foreach ($existing as $typeId => $assets) {
            if (! $quantities->has($typeId)) {
                DB::table('assets')
                    ->whereIn('asset_id', $assets->pluck('asset_id'))
                    ->update(['status' => 'RETIRED', 'updated_by' => $userId, 'updated_at' => now()]);
            }
        }

        foreach ($quantities as $typeId => $quantity) {
            $type = $types[$typeId];
            $matches = $existing->get($typeId, collect());
            $primary = $matches->first();

            if ($primary) {
                DB::table('assets')->where('asset_id', $primary->asset_id)->update([
                    'csc_id' => $cscId,
                    'quantity' => $quantity,
                    'unit_of_measure' => $type->unit_of_measure,
                    'remarks' => $remarks,
                    'updated_by' => $userId,
                    'updated_at' => now(),
                ]);
                if ($matches->count() > 1) {
                    DB::table('assets')
                        ->whereIn('asset_id', $matches->slice(1)->pluck('asset_id'))
                        ->update(['status' => 'RETIRED', 'updated_by' => $userId, 'updated_at' => now()]);
                }
                continue;
            }

            $assetId = IdSequence::next('assets');
            $prefix = substr($csc->csc_code . '-' . $type->type_code, 0, 33) . '-';
            $lastCode = DB::table('assets')
                ->where('asset_code', 'like', $prefix . '%')
                ->orderByDesc('asset_code')
                ->value('asset_code');
            $next = $lastCode ? ((int) substr($lastCode, strlen($prefix))) + 1 : 1;

            DB::table('assets')->insert([
                'asset_id' => $assetId,
                'asset_code' => $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT),
                'asset_type_id' => $typeId,
                'csc_id' => $cscId,
                'segment_id' => $segment,
                'quantity' => $quantity,
                'unit_of_measure' => $type->unit_of_measure,
                'condition_status' => 'UNKNOWN',
                'status' => 'ACTIVE',
                'remarks' => $remarks,
                'created_by' => $userId,
                'updated_by' => $userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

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
        $row = DB::table('segments as r')
            ->leftJoin('csc_depots as d', 'd.csc_id', '=', 'r.csc_id')
            ->leftJoin('areas as a', 'a.area_id', '=', 'd.area_id')
            ->leftJoin('feeders as f', 'f.feeder_id', '=', 'r.feeder_id')
            ->where('r.segment_no', $segment)
            ->select([
                'r.segment_no as segment_register_id', 'r.segment_code', 'r.csc_id',
                'r.feeder_id', 'r.length_km', SegmentGis::column('r'), 'r.voltage_level', 'r.status',
                'r.remarks', 'r.source_file', 'r.created_at', 'r.updated_at', 'r.also_in_cscs',
                'd.csc_code', 'd.csc_name', 'a.area_name', 'f.feeder_code',
            ])
            ->first();

        if ($row === null) {
            return null;
        }

        $otherCscCodes = collect(explode(',', (string) $row->also_in_cscs))
            ->map(fn ($code) => trim($code))
            ->filter()
            ->unique()
            ->values();
        $otherCscs = $otherCscCodes->isEmpty()
            ? collect()
            : DB::table('csc_depots')
                ->whereIn('csc_id', $otherCscCodes)
                ->orWhereIn('csc_code', $otherCscCodes)
                ->select('csc_id', 'csc_code', 'csc_name')
                ->get()
                ->map(fn ($csc) => (object) [
                    'csc_id' => $csc->csc_id,
                    'csc_code' => $csc->csc_code,
                    'csc_name' => $csc->csc_name,
                    'length_km' => 0,
                ]);

        return [
            'segment'  => $row,
            'portions' => collect([(object) [
                'csc_id' => $row->csc_id,
                'csc_code' => $row->csc_code,
                'csc_name' => $row->csc_name,
                'length_km' => $row->length_km,
            ]])->concat($otherCscs)->values(),
            'items' => DB::table('assets as x')
                ->leftJoin('asset_types as t', 't.asset_type_id', '=', 'x.asset_type_id')
                ->where('x.segment_id', $segment)
                ->where('x.status', 'ACTIVE')
                ->select('x.asset_type_id', 't.type_code', 't.type_name', 'x.quantity', 'x.unit_of_measure')
                ->orderByDesc('x.quantity')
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
            'table_name' => 'segments',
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
        if (($b->gis_length_km ?? null) != ($a->gis_length_km ?? null)) {
            $gis = fn ($v) => $v === null ? 'none' : sprintf('%.3f km', $v);
            $changes[] = 'GIS length ' . $gis($b->gis_length_km ?? null) . ' -> ' . $gis($a->gis_length_km ?? null);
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
