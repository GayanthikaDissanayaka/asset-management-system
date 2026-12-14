<?php

namespace App\Http\Middleware;

use App\Support\AuthAudit;
use App\Support\LoginAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountReady
{
    private const PASSWORD_SETUP_PATHS = [
        'api/auth/me',
        'api/auth/logout',
        'api/auth/change-password',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        if (! LoginAccess::allows($user->email)) {
            AuthAudit::record('disallowed_account_access', $user, $request, [
                'path' => $request->path(),
            ]);
            return response()->json(['message' => 'Sign-in is not enabled for this account.'], 403);
        }

        if (! $user->is_active) {
            AuthAudit::record('inactive_access_denied', $user, $request, [
                'path' => $request->path(),
            ]);
            return response()->json(['message' => 'This account has been deactivated.'], 403);
        }

        if (
            $user->must_change_password
            && ! in_array($request->path(), self::PASSWORD_SETUP_PATHS, true)
        ) {
            return response()->json([
                'message' => 'Change your temporary password before continuing.',
                'must_change_password' => true,
            ], 428);
        }

        return $next($request);
    }
}
