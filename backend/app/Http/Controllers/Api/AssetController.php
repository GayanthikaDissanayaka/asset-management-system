<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Support\AuthAudit;
use App\Support\UserDataScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AssetController extends Controller
{
    public function index(Request $request)
    {
        $query = $this->scopedAssets($request->user())->with('assetType');

        if ($request->filled('asset_type_id')) {
            $query->where('asset_type_id', $request->asset_type_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('condition_status')) {
            $query->where('condition_status', $request->condition_status);
        }

        return response()->json(
            $query->paginate(50)
        );
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'asset_code'              => 'required|string|max:100',
            'asset_type_id'           => 'required|string|max:12|exists:asset_types,asset_type_id',
            'csc_id'                  => 'nullable|string|max:12|exists:csc_depots,csc_id',
            'node_id'                 => 'nullable|string|max:12|exists:network_nodes,node_id',
            'segment_id'              => 'nullable|string|max:12|exists:segments,segment_id',
            'oriented_to_segment_id'  => 'nullable|string|max:12|exists:segments,segment_id',
            'quantity'                => 'required|numeric|min:0',
            'unit_of_measure'         => 'nullable|string|max:20',
            'capacity_kva'             => 'nullable|numeric',
            'material'                 => 'nullable|string|max:100',
            'install_date'             => 'nullable|date',
            'condition_status'        => 'nullable|string|max:50',
            'status'                   => 'nullable|string|max:50',
            'remarks'                  => 'nullable|string',
        ]);

        $this->validateAssignedLocations($request, $validated);
        $validated['created_by'] = $request->user()->user_id;
        $asset = Asset::create($validated);

        return response()->json($asset, 201);
    }

    public function show(Request $request, Asset $asset)
    {
        if (! $this->scopedAssets($request->user())->whereKey($asset->getKey())->exists()) {
            return response()->json(['message' => 'That asset is outside your assigned scope.'], 404);
        }

        return response()->json(
            $asset->load([
                'assetType',
                'maintenanceLogs'
            ])
        );
    }

    public function update(Request $request, Asset $asset)
    {
        if (! $this->scopedAssets($request->user())->whereKey($asset->getKey())->exists()) {
            return response()->json(['message' => 'That asset is outside your assigned scope.'], 404);
        }

        $validated = $request->validate([
            'asset_code'              => 'sometimes|string|max:100',
            'asset_type_id'           => 'sometimes|string|max:12|exists:asset_types,asset_type_id',
            'csc_id'                  => 'nullable|string|max:12|exists:csc_depots,csc_id',
            'node_id'                 => 'nullable|string|max:12|exists:network_nodes,node_id',
            'segment_id'              => 'nullable|string|max:12|exists:segments,segment_id',
            'oriented_to_segment_id'  => 'nullable|string|max:12|exists:segments,segment_id',
            'quantity'                => 'sometimes|numeric|min:0',
            'unit_of_measure'         => 'nullable|string|max:20',
            'capacity_kva'             => 'nullable|numeric',
            'material'                 => 'nullable|string|max:100',
            'install_date'             => 'nullable|date',
            'condition_status'        => 'nullable|string|max:50',
            'status'                   => 'nullable|string|max:50',
            'remarks'                  => 'nullable|string',
        ]);

        $this->validateAssignedLocations($request, array_merge(
            $asset->only(['csc_id', 'node_id', 'segment_id', 'oriented_to_segment_id']),
            $validated
        ));
        $validated['updated_by'] = $request->user()->user_id;
        $asset->update($validated);

        return response()->json($asset);
    }

    public function destroy(Request $request, Asset $asset)
    {
        if (! $this->scopedAssets($request->user())->whereKey($asset->getKey())->exists()) {
            return response()->json(['message' => 'That asset is outside your assigned scope.'], 404);
        }

        $asset->delete();

        return response()->json(null, 204);
    }

    private function scopedAssets($user)
    {
        $query = Asset::query();
        if (UserDataScope::isAdmin($user) || $user->scope_level === 'province') {
            return $query;
        }

        $cscIds = DB::table('csc_depots')->select('csc_id');
        UserDataScope::constrainCsc($cscIds, $user);
        $segmentIds = DB::table('segments')
            ->whereIn('csc_id', $cscIds)
            ->select('segment_id');
        $nodeIds = DB::table('network_nodes')
            ->whereIn('csc_id', $cscIds)
            ->select('node_id');

        return $query->where(function ($place) use ($cscIds, $segmentIds, $nodeIds) {
            $place->whereIn('csc_id', $cscIds)
                ->orWhereIn('node_id', $nodeIds)
                ->orWhereIn('segment_id', $segmentIds)
                ->orWhereIn('oriented_to_segment_id', $segmentIds);
        });
    }

    private function validateAssignedLocations(Request $request, array $data): void
    {
        $user = $request->user();
        if (UserDataScope::isAdmin($user) || $user->scope_level === 'province') {
            return;
        }

        $cscIds = [];
        if (! empty($data['csc_id'])) {
            $cscIds[] = (string) $data['csc_id'];
        }
        foreach (['node_id' => 'network_nodes', 'segment_id' => 'segments', 'oriented_to_segment_id' => 'segments'] as $field => $table) {
            if (! empty($data[$field])) {
                $cscId = DB::table($table)->where(
                    $table === 'network_nodes' ? 'node_id' : 'segment_id',
                    $data[$field]
                )->value('csc_id');
                if (! $cscId) {
                    abort(422, 'The selected asset location has no assigned service centre.');
                }
                $cscIds[] = (string) $cscId;
            }
        }

        if ($cscIds === [] || collect($cscIds)->contains(
            fn ($cscId) => ! UserDataScope::allowsServiceCentre($user, $cscId)
        )) {
            AuthAudit::record('scope_access_denied', $user, $request, [
                'path' => $request->path(),
            ]);
            abort(403, 'The asset must be assigned to a service centre inside your scope.');
        }
    }
}