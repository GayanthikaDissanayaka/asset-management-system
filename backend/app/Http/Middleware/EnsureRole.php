<?php

namespace App\Http\Middleware;

use App\Support\AuthAudit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    private const ACTIVE_ROLE_CODES = ['ADMIN', 'DRAFTSMAN', 'ES', 'CE', 'EE', 'GUEST'];

    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        $code = $user?->role?->role_code;

        if (! $user) {
            return response()->json(['message' => 'Sign in to continue.'], 401);
        }

        if (! $user->is_active) {
            AuthAudit::record('inactive_access_denied', $user, $request, [
                'path' => $request->path(),
            ]);
            return response()->json(['message' => 'This account has been deactivated.'], 403);
        }

        if (! in_array($code, self::ACTIVE_ROLE_CODES, true)) {
            return $this->deny($request, $code, $roles);
        }

        if ($code === 'ADMIN' || in_array($code, $roles, true)) {
            return $next($request);
        }

        return $this->deny($request, $code, $roles);
    }

    private function deny(Request $request, ?string $code, array $roles): Response
    {
        AuthAudit::record('role_access_denied', $request->user(), $request, [
            'path' => $request->path(),
            'role_code' => $code,
        ]);

        return response()->json([
            'message' => 'Your role does not allow this action.',
            'required_roles' => $roles,
            'your_role' => $code,
        ], 403);
    }
}
