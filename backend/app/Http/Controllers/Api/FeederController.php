<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Feeder;
use App\Support\IdSequence;
use App\Support\UserDataScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FeederController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $cscs = DB::table('csc_depots')->select('csc_id');
        UserDataScope::constrainCsc($cscs, $user);
        $query = Feeder::with('depot');
        if (! UserDataScope::isAdmin($user) && $user->scope_level !== 'province') {
            $query->whereIn('origin_csc_id', $cscs);
        }

        return response()->json($query->get());
    }

    public function show(Request $request, Feeder $feeder)
    {
        if (! $this->canManageFeeder($request, $feeder->origin_csc_id)) {
            return response()->json(['message' => 'That feeder is outside your assigned scope.'], 404);
        }

        return response()->json($feeder->load(['depot', 'assets', 'lineSegments']));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'feeder_code' => ['required', 'string', 'max:30', Rule::unique('feeders', 'feeder_code')],
            'feeder_name' => ['required', 'string', 'max:120'],
            'origin_csc_id' => ['nullable', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],
            'source_name' => ['nullable', 'string', 'max:120'],
            'external_source' => ['nullable', 'string', 'max:80'],
            'voltage_level' => ['required', Rule::in(['33kV', '11kV', '400V'])],
            'status' => ['required', Rule::in(['ACTIVE', 'PLANNED', 'RETIRED'])],
            'remarks' => ['nullable', 'string', 'max:255'],
        ]);
        if (! UserDataScope::isAdmin($request->user())
            && (! $data['origin_csc_id'] || ! UserDataScope::allowsServiceCentre($request->user(), $data['origin_csc_id']))) {
            return response()->json(['message' => 'Choose a service centre inside your assigned scope.'], 403);
        }

        $id = null;
        DB::transaction(function () use ($request, $data, &$id) {
            $id = IdSequence::next('feeders');
            DB::table('feeders')->insert([
                'feeder_id' => $id,
                ...$this->attributes($data),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $created = (array) DB::table('feeders')->where('feeder_id', $id)->first();
            $this->recordAudit($request, $id, null, $created, 'Feeder added from dashboard.', 'INSERT');
        });

        return response()->json([
            'message' => "Feeder {$data['feeder_code']} added.",
            'feeder_id' => $id,
        ], 201);
    }

    public function update(Request $request, string $feeder)
    {
        $before = DB::table('feeders')->where('feeder_id', $feeder)->first();
        if (! $before) {
            return response()->json(['message' => 'That feeder no longer exists.'], 404);
        }
        if (! $this->canManageFeeder($request, $before->origin_csc_id)) {
            return response()->json(['message' => 'That feeder is outside your assigned scope.'], 404);
        }

        $data = $request->validate([
            'feeder_code' => [
                'required', 'string', 'max:30',
                Rule::unique('feeders', 'feeder_code')->ignore($feeder, 'feeder_id'),
            ],
            'feeder_name' => ['required', 'string', 'max:120'],
            'origin_csc_id' => ['nullable', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],
            'source_name' => ['nullable', 'string', 'max:120'],
            'external_source' => ['nullable', 'string', 'max:80'],
            'voltage_level' => ['required', Rule::in(['33kV', '11kV', '400V'])],
            'status' => ['required', Rule::in(['ACTIVE', 'PLANNED', 'RETIRED'])],
            'remarks' => ['nullable', 'string', 'max:255'],
        ]);
        if (! UserDataScope::isAdmin($request->user())
            && (! $data['origin_csc_id'] || ! UserDataScope::allowsServiceCentre($request->user(), $data['origin_csc_id']))) {
            return response()->json(['message' => 'Choose a service centre inside your assigned scope.'], 403);
        }

        $after = $this->attributes($data) + ['updated_at' => now()];
        DB::transaction(function () use ($request, $feeder, $before, $after) {
            DB::table('feeders')->where('feeder_id', $feeder)->update($after);
            $this->recordAudit($request, $feeder, (array) $before, $after, 'Feeder updated from dashboard.', 'UPDATE');
        });

        return response()->json(['message' => "Feeder {$data['feeder_code']} updated."]);
    }

    public function retire(Request $request, string $feeder)
    {
        $before = DB::table('feeders')->where('feeder_id', $feeder)->first();
        if (! $before) {
            return response()->json(['message' => 'That feeder no longer exists.'], 404);
        }
        if (! $this->canManageFeeder($request, $before->origin_csc_id)) {
            return response()->json(['message' => 'That feeder is outside your assigned scope.'], 404);
        }
        if ($before->status === 'RETIRED') {
            return response()->json(['message' => "Feeder {$before->feeder_code} is already retired."]);
        }

        $after = ['status' => 'RETIRED', 'updated_at' => now()];
        DB::transaction(function () use ($request, $feeder, $before, $after) {
            DB::table('feeders')->where('feeder_id', $feeder)->update($after);
            $this->recordAudit($request, $feeder, (array) $before, $after, 'Feeder retired from dashboard.', 'UPDATE');
        });

        return response()->json(['message' => "Feeder {$before->feeder_code} retired."]);
    }

    private function attributes(array $data): array
    {
        return [
            'feeder_code' => trim($data['feeder_code']),
            'feeder_name' => trim($data['feeder_name']),
            'origin_csc_id' => $data['origin_csc_id'] ?? null,
            'source_name' => trim($data['source_name'] ?? '') ?: null,
            'external_source' => trim($data['external_source'] ?? '') ?: null,
            'voltage_level' => $data['voltage_level'],
            'status' => $data['status'],
            'remarks' => trim($data['remarks'] ?? '') ?: null,
        ];
    }

    private function canManageFeeder(Request $request, ?string $cscId): bool
    {
        $user = $request->user();

        return UserDataScope::isAdmin($user)
            || ($cscId !== null && UserDataScope::allowsServiceCentre($user, $cscId));
    }

    private function recordAudit(
        Request $request,
        string $feeder,
        ?array $before,
        ?array $after,
        string $note,
        string $action
    ): void
    {
        DB::table('audit_log')->insert([
            'audit_id' => IdSequence::next('audit_log'),
            'table_name' => 'feeders',
            'record_id' => $feeder,
            'action' => $action,
            'changed_by' => $request->user()?->getKey(),
            'changed_at' => now(),
            'old_values' => $before === null ? null : json_encode($before),
            'new_values' => $after === null ? null : json_encode($after),
            'ip_address' => $request->ip(),
            'note' => $note,
        ]);
    }
}
