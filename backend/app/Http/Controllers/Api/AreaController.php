<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Support\UserDataScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AreaController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = Area::with(['depots' => fn ($depots) => $this->constrainDepots($depots, $user)]);
        if (! UserDataScope::isAdmin($user) && $user->scope_level !== 'province') {
            if ($user->scope_level === 'service_centre') {
                $query->whereIn('area_id', DB::table('csc_depots')
                    ->select('area_id')
                    ->where('csc_id', UserDataScope::serviceCentreId($user)));
            } elseif ($user->scope_level === 'own_records') {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('area_id', UserDataScope::areaId($user));
            }
        }

        return response()->json($query->get());
    }

    public function show(Request $request, Area $area)
    {
        if (! UserDataScope::allowsArea($request->user(), $area->area_id)) {
            return response()->json(['message' => 'That area is outside your assigned scope.'], 404);
        }

        $area->setRelation('depots', $area->depots()
            ->where(function ($query) use ($request) {
                $this->constrainDepots($query, $request->user());
            })
            ->get());

        return response()->json($area);
    }

    private function constrainDepots($query, $user): void
    {
        if (UserDataScope::isAdmin($user) || $user->scope_level === 'province') {
            return;
        }

        if ($user->scope_level === 'service_centre') {
            $query->where('csc_id', UserDataScope::serviceCentreId($user));
        } elseif ($user->scope_level === 'own_records') {
            $query->whereRaw('1 = 0');
        } else {
            $query->where('area_id', UserDataScope::areaId($user));
        }
    }
}
