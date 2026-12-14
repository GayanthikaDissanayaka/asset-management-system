<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Support\AuthAudit;
use App\Support\LoginAccess;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private const MAX_FAILED_ATTEMPTS = 5;
    private const LOCK_MINUTES = 15;
    private const ACTIVE_ROLE_CODES = ['ADMIN', 'DRAFTSMAN', 'ES', 'CE', 'EE', 'GUEST'];

    public function registrationOptions()
    {
        return response()->json([
            'areas' => DB::table('areas')
                ->select('area_id', 'area_code', 'area_name')
                ->orderBy('area_name')
                ->get(),
            'roles' => Role::query()
                ->whereIn(DB::raw('UPPER(role_code)'), array_diff(self::ACTIVE_ROLE_CODES, ['ADMIN']))
                ->orderBy('role_name')
                ->get(['role_id', 'role_code', 'role_name', 'description']),
        ]);
    }

    public function register(Request $request)
    {
        $data = $request->validate([
            'full_name' => ['required', 'string', 'min:3', 'max:120'],
            'email' => ['required', 'email', 'max:150', Rule::unique('users', 'email')],
            'phone' => ['required', 'string', 'max:25'],
            'designation' => ['nullable', 'string', 'max:100'],
            'area_id' => ['nullable', 'string', 'max:12', Rule::exists('areas', 'area_id')],
            'requested_role' => [
                'nullable',
                'string',
                Rule::in(array_diff(self::ACTIVE_ROLE_CODES, ['ADMIN'])),
            ],
            'password' => [
                'required',
                'string',
                'min:8',
                'max:255',
                'confirmed',
                'regex:/[a-z]/',
                'regex:/[A-Z]/',
                'regex:/[0-9]/',
            ],
        ]);

        $email = mb_strtolower(trim($data['email']));
        if (! LoginAccess::allows($email)) {
            return response()->json([
                'message' => 'This system is restricted to its authorized developer account.',
            ], 403);
        }

        $username = $this->usernameForEmail($email);

        $user = DB::transaction(function () use ($data, $email, $username, $request) {
            $guestRole = Role::query()
                ->whereRaw('UPPER(role_code) = ?', ['GUEST'])
                ->firstOrFail();
            $requestedRole = ! empty($data['requested_role'])
                ? Role::query()->whereRaw('UPPER(role_code) = ?', [$data['requested_role']])->firstOrFail()
                : null;

            $user = User::create([
                'role_id' => $guestRole->role_id,
                'requested_role_id' => $requestedRole?->role_id,
                'username' => $username,
                'email' => $email,
                'full_name' => trim($data['full_name']),
                'designation' => isset($data['designation']) ? trim($data['designation']) : null,
                'phone' => trim($data['phone']),
                'password_hash' => Hash::make($data['password']),
                'scope_level' => 'own_records',
                'area_id' => $data['area_id'] ?? null,
                'scope_assigned' => false,
                'must_change_password' => false,
                'is_active' => true,
                'registration_source' => 'SELF_REGISTERED',
            ]);

            AuthAudit::record('user_registration_requested', null, $request, [
                'user_id' => $user->user_id,
                'username' => $user->username,
                'requested_role' => $data['requested_role'] ?? null,
            ]);

            return $user;
        });

        return response()->json([
            'message' => 'Your account request was submitted. You can sign in to view the public summary while an administrator reviews your request.',
            'username' => $user->username,
        ], 201);
    }

    public function sendPasswordResetLink(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:150'],
        ]);
        $email = mb_strtolower(trim($data['email']));

        $mailer = config('mail.default');
        $smtpCredentialsMissing = $mailer === 'smtp'
            && (
                blank(config('mail.mailers.smtp.username'))
                || blank(config('mail.mailers.smtp.password'))
            );

        if ($mailer === 'log' || $smtpCredentialsMissing) {
            return response()->json([
                'message' => 'Password reset email delivery is not configured. Set MAIL_USERNAME and MAIL_PASSWORD for the backend.',
            ], 503);
        }

        ResetPasswordNotification::createUrlUsing(function (User $user, string $token): string {
            $query = http_build_query([
                'token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ], '', '&', PHP_QUERY_RFC3986);

            return rtrim((string) config('app.frontend_url'), '/') . '/reset-password?' . $query;
        });

        $status = Password::sendResetLink(['email' => $email]);
        if (in_array($status, [Password::RESET_LINK_SENT, Password::INVALID_USER], true)) {
            return response()->json([
                'message' => 'If an account exists for that address, a reset link is on its way.',
            ]);
        }

        if ($status === Password::RESET_THROTTLED) {
            return response()->json([
                'message' => 'Please wait before requesting another reset link.',
            ], 429);
        }

        return response()->json([
            'message' => 'Could not send the reset link. Please try again later.',
        ], 500);
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email', 'max:150'],
            'password' => [
                'required',
                'string',
                'min:10',
                'max:255',
                'confirmed',
                'regex:/[a-z]/',
                'regex:/[A-Z]/',
                'regex:/[0-9]/',
            ],
        ]);
        $data['email'] = mb_strtolower(trim($data['email']));

        $status = Password::reset($data, function (User $user, string $password) use ($request): void {
            $user->forceFill([
                'password_hash' => Hash::make($password),
                'must_change_password' => false,
                'failed_attempts' => 0,
                'locked_until' => null,
            ])->save();

            AuthAudit::record('password_reset', $user, $request);
            event(new PasswordReset($user));
        });

        if ($status === Password::PASSWORD_RESET) {
            return response()->json(['message' => 'Your password has been reset.']);
        }

        return response()->json([
            'message' => 'This reset link has expired or has already been used.',
        ], 410);
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:150'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $login = mb_strtolower(trim($data['login']));
        $user = User::whereRaw('LOWER(username) = ?', [$login])
            ->orWhereRaw('LOWER(email) = ?', [$login])
            ->first();

        if (! $user || ! LoginAccess::allows($user->email)) {
            AuthAudit::record('login_failed', $user, $request, ['login' => $login]);
            $this->fail();
        }

        if ($user->locked_until && $user->locked_until->isFuture()) {
            AuthAudit::record('login_locked', $user, $request);
            return response()->json(['message' => 'Account locked. Try again in 15 minutes.'], 423);
        }

        if (! Hash::check($data['password'], $user->password_hash)) {
            $user->failed_attempts++;
            $locked = $user->failed_attempts >= self::MAX_FAILED_ATTEMPTS;
            if ($locked) {
                $user->locked_until = now()->addMinutes(self::LOCK_MINUTES);
                $user->failed_attempts = 0;
            }
            $user->save();
            AuthAudit::record($locked ? 'account_locked' : 'login_failed', $user, $request);

            if ($locked) {
                return response()->json(['message' => 'Too many failed attempts. Try again in 15 minutes.'], 423);
            }
            $this->fail();
        }

        if (! $user->is_active) {
            AuthAudit::record('inactive_login_denied', $user, $request);
            return response()->json(['message' => 'This account has been deactivated.'], 403);
        }

        $roleCode = $user->role?->role_code;
        if (! in_array($roleCode, self::ACTIVE_ROLE_CODES, true)) {
            AuthAudit::record('legacy_role_login_denied', $user, $request, [
                'role_code' => $roleCode,
            ]);
            return response()->json([
                'message' => 'This account needs a role reassigned by an administrator before signing in.',
            ], 403);
        }

        DB::transaction(function () use ($user, $request) {
            $user->forceFill([
                'failed_attempts' => 0,
                'locked_until' => null,
                'last_login_at' => now(),
            ])->save();
            AuthAudit::record('login_succeeded', $user, $request);
        });

        Auth::guard('web')->login($user, false);
        $request->session()->regenerate();

        return response()->json([
            'user' => $this->shape($user->fresh()),
        ]);
    }

    public function me(Request $request)
    {
        return response()->json($this->shape($request->user()));
    }

    public function logout(Request $request)
    {
        $user = $request->user();
        AuthAudit::record('logout', $user, $request);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Signed out.']);
    }

    public function changePassword(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'password' => [
                'required',
                'string',
                'min:8',
                'max:255',
                'confirmed',
                'regex:/[a-z]/',
                'regex:/[A-Z]/',
                'regex:/[0-9]/',
            ],
        ]);

        if (Hash::check($data['password'], $user->password_hash)) {
            throw ValidationException::withMessages([
                'password' => ['Choose a password different from your current password.'],
            ]);
        }

        DB::transaction(function () use ($user, $data, $request) {
            $user->forceFill([
                'password_hash' => Hash::make($data['password']),
                'must_change_password' => false,
                'failed_attempts' => 0,
                'locked_until' => null,
            ])->save();

            AuthAudit::record('password_changed', $user, $request);
        });

        $request->session()->regenerate();

        return response()->json([
            'message' => 'Password updated.',
            'user' => $this->shape($user->fresh()),
        ]);
    }

    private function fail(): never
    {
        throw ValidationException::withMessages([
            'login' => ['That username/email and password combination is not recognised.'],
        ]);
    }

    private function usernameForEmail(string $email): string
    {
        $localPart = explode('@', $email, 2)[0];
        $base = strtolower(trim((string) preg_replace('/[^a-z0-9_-]+/i', '_', $localPart), '_-'));
        $base = substr($base !== '' ? $base : 'user', 0, 42);
        $username = $base;

        while (User::where('username', $username)->exists()) {
            $suffix = '_' . random_int(1000, 999999);
            $username = substr($base, 0, 50 - strlen($suffix)) . $suffix;
        }

        return $username;
    }

    private function shape(User $user): array
    {
        return [
            'id' => $user->user_id,
            'full_name' => $user->full_name,
            'username' => $user->username,
            'email' => $user->email,
            'role_id' => $user->role_id,
            'role' => $user->role?->role_code,
            'scope_level' => $user->scope_level,
            'area_id' => $user->area_id,
            'service_centre_id' => $user->service_centre_id ?: $user->csc_id,
            'must_change_password' => (bool) $user->must_change_password,
            'is_active' => (bool) $user->is_active,
            'last_login' => $user->last_login_at,
        ];
    }
}
