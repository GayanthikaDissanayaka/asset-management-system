<?php

namespace App\Http\Middleware;

use App\Support\AuthAudit;
use App\Support\UserDataScope;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureScope
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Sign in to continue.'], 401);
        }

        if ($user->role?->role_code === 'GUEST') {
            return $this->deny($request, 'Guest accounts may only view the public summary.');
        }

        if (UserDataScope::isAdmin($user) || $user->scope_level === 'province') {
            return $next($request);
        }

        $placeFailure = $this->checkPlaceInputs($request->all(), $user);
        if ($placeFailure) {
            return $this->deny($request, $placeFailure);
        }

        $request->attributes->set('data_scope_user', $user);

        return $next($request);
    }

    private function checkPlaceInputs(array $values, $user): ?string
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $failure = $this->checkPlaceInputs($value, $user);
                if ($failure) {
                    return $failure;
                }
                continue;
            }
            if ($value === null || $value === '') {
                continue;
            }

            if ($key === 'area_id' && ! UserDataScope::allowsArea($user, $value)) {
                return 'The requested area is outside your assigned scope.';
            }

            if (in_array($key, ['csc_id', 'service_centre_id', 'origin_csc_id'], true)) {
                if (! UserDataScope::allowsServiceCentre($user, $value)) {
                    return 'The requested service centre is outside your assigned scope.';
                }
            }

            if ($key === 'depot_id') {
                $cscId = DB::table('csc_depots')->where('csc_id', $value)->value('csc_id');
                if (! $cscId) {
                    $cscId = DB::table('depots')->where('depot_id', $value)->value('csc_id');
                }
                if (! $cscId || ! UserDataScope::allowsServiceCentre($user, $cscId)) {
                    return 'The requested service centre is outside your assigned scope.';
                }
            }
        }

        return null;
    }

    private function deny(Request $request, string $message): Response
    {
        AuthAudit::record('scope_access_denied', $request->user(), $request, [
            'path' => $request->path(),
        ]);

        return response()->json(['message' => $message], 403);
    }
}
