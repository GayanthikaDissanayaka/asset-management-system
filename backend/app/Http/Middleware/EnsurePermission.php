<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsurePermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        $roleCode = $user?->role?->role_code;

        if (! $user || ! $roleCode) {
            return response()->json(['message' => 'Sign in to continue.'], 401);
        }

        $allowed = $roleCode === 'ADMIN'
            || DB::table('role_permissions as rp')
                ->join('roles as r', 'r.role_id', '=', 'rp.role_id')
                ->where('r.role_code', $roleCode)
                ->whereIn('rp.permission', ['*', $permission])
                ->exists();

        if (! $allowed) {
            \App\Support\AuthAudit::record('permission_denied', $user, $request, [
                'permission' => $permission,
                'path' => $request->path(),
            ]);

            return response()->json([
                'message' => 'Your role does not allow this action.',
                'required_permission' => $permission,
            ], 403);
        }

        return $next($request);
    }
}
