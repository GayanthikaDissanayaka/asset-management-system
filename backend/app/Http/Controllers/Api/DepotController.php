<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Depot;
use App\Support\UserDataScope;
use Illuminate\Http\Request;

class DepotController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = Depot::with('area');
        if (! UserDataScope::isAdmin($user) && $user->scope_level !== 'province') {
            if ($user->scope_level === 'service_centre') {
                $query->where('csc_id', UserDataScope::serviceCentreId($user));
            } elseif ($user->scope_level === 'own_records') {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('area_id', UserDataScope::areaId($user));
            }
        }

        return response()->json($query->get());
    }

    public function show(Request $request, Depot $depot)
    {
        if (! UserDataScope::allowsServiceCentre($request->user(), $depot->csc_id)) {
            return response()->json(['message' => 'That service centre is outside your assigned scope.'], 404);
        }

        return response()->json($depot->load(['area', 'feeders', 'assets']));
    }
}
