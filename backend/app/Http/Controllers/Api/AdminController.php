<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Support\AuthAudit;
use App\Support\TemporaryPassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminController extends Controller
{
    /** Roles an administrator may grant. */
    private const GRANTABLE_ROLES = [
        'ADMIN', 'DRAFTSMAN', 'ES', 'CE', 'EE', 'GUEST',
    ];

    /** Accounts waiting for a decision, oldest first. */
    public function pendingUsers()
    {
        /* The same rows as the v_pending_users view, read from the base
           tables: not every copy of the database has the view, and
           without it the Approvals dialog could not open at all. */
        return response()->json(
            DB::table('users as u')
                ->join('roles as r', 'r.role_id', '=', 'u.role_id')
                ->leftJoin('roles as rq', 'rq.role_id', '=', 'u.requested_role_id')
                ->leftJoin('areas as a', 'a.area_id', '=', 'u.area_id')
                ->leftJoin('csc_depots as d', 'd.csc_id', '=', 'u.csc_id')
                ->where('u.registration_source', 'SELF_REGISTERED')
                ->where('u.scope_assigned', 0)
                ->where('u.is_active', 1)
                ->orderBy('u.created_at')
                ->get([
                    'u.user_id', 'u.username', 'u.employee_no', 'u.full_name', 'u.designation',
                    'u.email', 'u.phone', 'u.created_at',
                    'r.role_code', 'r.role_name',
                    'rq.role_code as requested_role_code', 'rq.role_name as requested_role_name',
                    'a.area_id', 'a.area_name', 'd.csc_id', 'd.csc_code', 'd.csc_name',
                ])
        );
    }

    /**
     * Everyone with an account, so an administrator can see who holds
     * what and change it later, not only at sign-up.
     */
    public function users()
    {
        return response()->json(
            DB::table('users as u')
                ->join('roles as r', 'r.role_id', '=', 'u.role_id')
                ->leftJoin('areas as a', 'a.area_id', '=', 'u.area_id')
                ->leftJoin('csc_depots as d', 'd.csc_id', '=', 'u.csc_id')
                ->whereNull('u.deleted_at')
                ->select([
                    'u.user_id', 'u.username', 'u.full_name', 'u.designation',
                    'u.email', 'u.phone', 'u.is_active', 'u.scope_assigned',
                    'u.registration_source', 'u.last_login_at', 'u.created_at',
                    'u.scope_level', 'u.must_change_password',
                    'r.role_code', 'r.role_name',
                    'a.area_id', 'a.area_name',
                    'd.csc_id', 'd.csc_name',
                    DB::raw('COALESCE(u.service_centre_id, u.csc_id) AS service_centre_id'),
                ])
                ->orderByDesc('u.created_at')
                ->get()
        );
    }

    /** The roles that can be granted, for the approval picker. */
    public function grantableRoles()
    {
        return response()->json(
            DB::table('roles')
                ->select('role_id', 'role_code', 'role_name', 'description')
                ->whereIn('role_code', self::GRANTABLE_ROLES)
                ->orderBy('role_id')
                ->get()
        );
    }

    /**
     * Grants a role and the scope it applies to.
     *
     * A Depot Engineer without a CSC, or an Area Engineer without an
     * area, would hold a role that points at nothing, so the scope those
     * roles need is required rather than optional.
     */
    public function approve(Request $request, string $userId)
    {
        $data = $request->validate([
            'role_code' => ['required', Rule::in(self::GRANTABLE_ROLES)],
            'scope_level' => ['nullable', Rule::in(['province', 'area', 'service_centre', 'own_records'])],
            'area_id'   => ['nullable', 'string', 'max:12', Rule::exists('areas', 'area_id')],
            'service_centre_id' => ['nullable', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],
        ]);

        $user = User::find($userId);

        if (! $user) {
            return response()->json(['message' => 'No such user.'], 404);
        }

        if ($user->user_id === $request->user()->user_id) {
            return response()->json([
                'message' => 'You cannot change your own role. Ask another administrator.',
            ], 422);
        }

        $roleCode = $data['role_code'];
        $scope = $data['scope_level'] ?? match ($roleCode) {
            'ADMIN', 'CE' => empty($data['area_id']) ? 'province' : 'area',
            'EE' => 'area',
            'ES' => empty($data['service_centre_id']) ? 'area' : 'service_centre',
            'DRAFTSMAN', 'GUEST' => 'own_records',
        };
        [$scope, $areaId, $cscId] = $this->validatedAssignment([
            'role_code' => $roleCode,
            'scope_level' => $scope,
            'area_id' => $data['area_id'] ?? null,
            'service_centre_id' => $data['service_centre_id'] ?? null,
        ]);
        $role = Role::where('role_code', $roleCode)->firstOrFail();

        DB::transaction(function () use ($user, $role, $roleCode, $scope, $areaId, $cscId, $request) {
            $this->assertAdminSafeguards($user, $roleCode, true);
            $user->forceFill([
                'role_id' => $role->role_id,
                'requested_role_id' => null,
                'scope_level' => $scope,
                'area_id' => $areaId,
                'csc_id' => $cscId,
                'service_centre_id' => $cscId,
                'scope_assigned' => true,
                'is_active' => true,
            ])->save();
            $this->revokeSessions($user);
            AuthAudit::record('user_role_or_scope_changed', $request->user(), $request, [
                'user_id' => $user->user_id,
                'role_code' => $roleCode,
                'scope_level' => $scope,
                'area_id' => $areaId,
                'service_centre_id' => $cscId,
            ]);
        });

        // The request is decided; stop prompting every administrator about it.
        \App\Support\AdminNotifier::requestResolved($user->user_id, 'approved');

        /*
         * Existing tokens carry no role of their own — the role is read
         * from the user on every request — so the change takes effect on
         * their next call without forcing a new sign-in.
         */
        return response()->json([
            'message' => "{$user->full_name} is now {$role->role_name}.",
            'user'    => [
                'id'        => $user->user_id,
                'full_name' => $user->full_name,
                'role'      => $role->role_code,
                'area_id'   => $areaId,
                'csc_id'    => $cscId,
            ],
        ]);
    }

    /**
     * Turns a request down.
     *
     * The account is deactivated rather than deleted: the record of who
     * asked, and when, is worth keeping, and login already refuses an
     * inactive account.
     */
    public function decline(Request $request, string $userId)
    {
        $user = User::find($userId);

        if (! $user) {
            return response()->json(['message' => 'No such user.'], 404);
        }

        if ($user->user_id === $request->user()->user_id) {
            return response()->json([
                'message' => 'You cannot deactivate your own account.',
            ], 422);
        }

        DB::transaction(function () use ($user, $request) {
            $this->assertAdminSafeguards($user, 'DELETED', false);
            $user->forceFill(['is_active' => false])->save();
            $this->revokeSessions($user);
            AuthAudit::record('user_deactivated', $request->user(), $request, [
                'user_id' => $user->user_id,
            ]);
        });

        \App\Support\AdminNotifier::requestResolved($user->user_id, 'declined');

        return response()->json([
            'message' => "{$user->full_name}'s access has been withdrawn.",
        ]);
    }

    public function createUsers(Request $request)
    {
        $rows = $request->input('users', [$request->only([
            'full_name', 'username', 'email', 'role_code', 'scope_level', 'area_id', 'service_centre_id',
        ])]);
        $data = Validator::make(['users' => $rows], [
            'users' => ['required', 'array', 'min:1', 'max:100'],
            'users.*.full_name' => ['required', 'string', 'min:2', 'max:120'],
            'users.*.username' => ['required', 'string', 'min:3', 'max:50', 'alpha_dash', 'distinct', Rule::unique('users', 'username')],
            'users.*.email' => ['nullable', 'email', 'max:150', 'distinct', Rule::unique('users', 'email')],
            'users.*.role_code' => ['required', Rule::in(self::GRANTABLE_ROLES)],
            'users.*.scope_level' => ['required', Rule::in(['province', 'area', 'service_centre', 'own_records'])],
            'users.*.area_id' => ['nullable', 'string', 'max:12', Rule::exists('areas', 'area_id')],
            'users.*.service_centre_id' => ['nullable', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],
        ])->validate()['users'];

        $usernames = array_map(fn ($row) => strtolower(trim($row['username'])), $rows);
        $emails = array_map(fn ($row) => strtolower(trim($row['email'] ?? '')), $rows);
        if (
            count(array_unique($usernames)) !== count($rows)
            || count(array_unique(array_filter($emails))) !== count(array_filter($emails))
        ) {
            throw ValidationException::withMessages([
                'users' => ['Each user must have a different username and email.'],
            ]);
        }

        $credentials = DB::transaction(function () use ($rows, $request) {
            $created = [];
            foreach ($rows as $row) {
                $role = Role::where('role_code', $row['role_code'])->firstOrFail();
                [$scope, $areaId, $cscId] = $this->validatedAssignment($row, false);
                $temporaryPassword = TemporaryPassword::generate();
                $user = User::create([
                    'role_id' => $role->role_id,
                    'full_name' => trim($row['full_name']),
                    'username' => strtolower(trim($row['username'])),
                    'email' => isset($row['email']) ? strtolower(trim($row['email'])) : null,
                    'password_hash' => Hash::make($temporaryPassword),
                    'scope_level' => $scope,
                    'area_id' => $areaId,
                    'csc_id' => $cscId,
                    'service_centre_id' => $cscId,
                    'scope_assigned' => true,
                    'must_change_password' => true,
                    'is_active' => true,
                    'registration_source' => 'ADMIN_CREATED',
                ]);

                AuthAudit::record('user_created', $request->user(), $request, [
                    'user_id' => $user->user_id,
                    'role_code' => $row['role_code'],
                    'scope_level' => $scope,
                    'area_id' => $areaId,
                    'service_centre_id' => $cscId,
                ]);

                $created[] = [
                    'name' => $user->full_name,
                    'username' => $user->username,
                    'email' => $user->email,
                    'temporary_password' => $temporaryPassword,
                ];
            }

            return $created;
        });

        return response()->json([
            'message' => count($credentials) . ' user(s) created. Temporary passwords are shown only once.',
            'credentials' => $credentials,
        ], 201);
    }

    public function updateUser(Request $request, string $userId)
    {
        $user = User::find($userId);
        if (! $user) {
            return response()->json(['message' => 'No such user.'], 404);
        }

        $data = $request->validate([
            'full_name' => ['sometimes', 'required', 'string', 'min:2', 'max:120'],
            'username' => ['sometimes', 'required', 'string', 'min:3', 'max:50', 'alpha_dash', Rule::unique('users', 'username')->ignore($user->user_id, 'user_id')],
            'email' => ['sometimes', 'nullable', 'email', 'max:150', Rule::unique('users', 'email')->ignore($user->user_id, 'user_id')],
            'role_code' => ['sometimes', 'required', Rule::in(self::GRANTABLE_ROLES)],
            'scope_level' => ['sometimes', 'required', Rule::in(['province', 'area', 'service_centre', 'own_records'])],
            'area_id' => ['sometimes', 'nullable', 'string', 'max:12', Rule::exists('areas', 'area_id')],
            'service_centre_id' => ['sometimes', 'nullable', 'string', 'max:12', Rule::exists('csc_depots', 'csc_id')],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $roleCode = $data['role_code'] ?? $user->role?->role_code;
        $active = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $user->is_active;
        $hasScopeChange = collect(['role_code', 'scope_level', 'area_id', 'service_centre_id'])
            ->contains(fn ($key) => array_key_exists($key, $data));
        $assignment = $hasScopeChange
            ? $this->validatedAssignment(array_merge([
                'role_code' => $roleCode,
                'scope_level' => $data['scope_level'] ?? $user->scope_level,
                'area_id' => $data['area_id'] ?? $user->area_id,
                'service_centre_id' => $data['service_centre_id'] ?? $user->service_centre_id ?? $user->csc_id,
            ], $data))
            : [$user->scope_level, $user->area_id, $user->service_centre_id ?: $user->csc_id];

        if (
            $user->user_id === $request->user()->user_id
            && (! $active || $roleCode !== 'ADMIN')
        ) {
            return response()->json(['message' => 'You cannot deactivate, delete, or demote your own account.'], 422);
        }

        DB::transaction(function () use ($user, $data, $roleCode, $active, $assignment, $request) {
            $this->assertAdminSafeguards($user, $roleCode, $active);
            $role = Role::where('role_code', $roleCode)->firstOrFail();
            $before = [
                'full_name' => $user->full_name,
                'username' => $user->username,
                'email' => $user->email,
                'role_code' => $user->role?->role_code,
                'scope_level' => $user->scope_level,
                'area_id' => $user->area_id,
                'service_centre_id' => $user->service_centre_id ?: $user->csc_id,
                'is_active' => (bool) $user->is_active,
            ];

            $user->fill(array_intersect_key($data, array_flip(['full_name', 'username', 'email'])));
            $user->forceFill([
                'role_id' => $role->role_id,
                'scope_level' => $assignment[0],
                'area_id' => $assignment[1],
                'csc_id' => $assignment[2],
                'service_centre_id' => $assignment[2],
                'scope_assigned' => true,
                'is_active' => $active,
            ])->save();

            if ($before['role_code'] !== $roleCode || $before['scope_level'] !== $assignment[0]
                || $before['area_id'] !== $assignment[1] || $before['service_centre_id'] !== $assignment[2]) {
                AuthAudit::record('user_role_or_scope_changed', $request->user(), $request, [
                    'user_id' => $user->user_id,
                    'before' => $before,
                    'after' => [
                        'role_code' => $roleCode,
                        'scope_level' => $assignment[0],
                        'area_id' => $assignment[1],
                        'service_centre_id' => $assignment[2],
                    ],
                ]);
                $this->revokeSessions($user);
            }

            if (
                $before['full_name'] !== $user->full_name
                || $before['username'] !== $user->username
                || $before['email'] !== $user->email
            ) {
                AuthAudit::record('user_profile_updated', $request->user(), $request, [
                    'user_id' => $user->user_id,
                    'before' => [
                        'full_name' => $before['full_name'],
                        'username' => $before['username'],
                        'email' => $before['email'],
                    ],
                    'after' => [
                        'full_name' => $user->full_name,
                        'username' => $user->username,
                        'email' => $user->email,
                    ],
                ]);
            }

            if ($before['is_active'] !== $active) {
                AuthAudit::record($active ? 'user_activated' : 'user_deactivated', $request->user(), $request, [
                    'user_id' => $user->user_id,
                ]);
                if (! $active) {
                    $this->revokeSessions($user);
                }
            }
        });

        return response()->json(['message' => "{$user->full_name}'s account was updated."]);
    }

    public function resetUserPassword(Request $request, string $userId)
    {
        $user = User::find($userId);
        if (! $user) {
            return response()->json(['message' => 'No such user.'], 404);
        }

        $temporaryPassword = TemporaryPassword::generate();
        DB::transaction(function () use ($user, $temporaryPassword, $request) {
            $user->forceFill([
                'password_hash' => Hash::make($temporaryPassword),
                'must_change_password' => true,
                'failed_attempts' => 0,
                'locked_until' => null,
            ])->save();
            $this->revokeSessions($user);
            AuthAudit::record('admin_password_reset', $request->user(), $request, [
                'user_id' => $user->user_id,
            ]);
        });

        return response()->json([
            'message' => 'Temporary password generated. It is shown only once.',
            'credential' => [
                'name' => $user->full_name,
                'username' => $user->username,
                'email' => $user->email,
                'temporary_password' => $temporaryPassword,
            ],
        ]);
    }

    public function deleteUser(Request $request, string $userId)
    {
        $user = User::find($userId);
        if (! $user) {
            return response()->json(['message' => 'No such user.'], 404);
        }
        if ($user->user_id === $request->user()->user_id) {
            return response()->json(['message' => 'You cannot delete your own account.'], 422);
        }

        DB::transaction(function () use ($user, $request) {
            $this->assertAdminSafeguards($user, 'DELETED', false);
            $this->revokeSessions($user);
            $user->forceFill(['is_active' => false])->save();
            $user->delete();
            AuthAudit::record('user_deleted', $request->user(), $request, [
                'user_id' => $user->user_id,
            ]);
        });

        return response()->json(['message' => 'User account deleted.']);
    }

    public function auditLog(Request $request)
    {
        $optionalColumns = array_map(
            fn ($column) => Schema::hasColumn('audit_log', $column)
                ? "l.{$column}"
                : DB::raw("NULL AS {$column}"),
            ['note', 'ip_address']
        );

        $rows = DB::table('audit_log as l')
            ->leftJoin('users as u', 'u.user_id', '=', 'l.changed_by')
            ->where(function ($query) {
                $query->where('l.table_name', 'auth_events')
                    ->orWhereIn('l.table_name', ['users', 'roles']);
            })
            ->orderByDesc('l.changed_at')
            ->paginate(min(max((int) $request->query('per_page', 50), 1), 100), [
                'l.audit_id', 'l.table_name', 'l.record_id', 'l.action',
                'l.changed_by', 'l.changed_at', 'l.new_values', ...$optionalColumns,
                'u.username as actor_username', 'u.full_name as actor_name',
            ]);

        return response()->json($rows);
    }

    private function validatedAssignment(array $data, bool $requirePlace = true): array
    {
        $roleCode = $data['role_code'];
        $scope = $data['scope_level'];
        $allowed = [
            'ADMIN' => ['province'],
            'CE' => ['province', 'area'],
            'EE' => ['area'],
            'ES' => ['area', 'service_centre'],
            'DRAFTSMAN' => ['area', 'own_records'],
            'GUEST' => ['own_records'],
        ];

        if (! in_array($scope, $allowed[$roleCode] ?? [], true)) {
            throw ValidationException::withMessages([
                'scope_level' => ["The {$roleCode} role cannot be assigned {$scope} scope."],
            ]);
        }

        $areaId = $data['area_id'] ?? null;
        $cscId = $data['service_centre_id'] ?? null;

        if (
            $requirePlace
            && in_array($scope, ['area', 'service_centre'], true)
            && ! $areaId
            && ! $cscId
        ) {
            throw ValidationException::withMessages([
                'area_id' => ['Choose the area or service centre for this account.'],
            ]);
        }
        if ($requirePlace && $scope === 'service_centre' && ! $cscId) {
            throw ValidationException::withMessages([
                'service_centre_id' => ['Choose a service centre for this account.'],
            ]);
        }

        if ($cscId) {
            $cscArea = DB::table('csc_depots')->where('csc_id', $cscId)->value('area_id');
            if (! $cscArea || ($areaId && (string) $areaId !== (string) $cscArea)) {
                throw ValidationException::withMessages([
                    'service_centre_id' => ['The chosen service centre does not belong to the selected area.'],
                ]);
            }
            $areaId = $cscArea;
        }

        if ($scope === 'province' || $scope === 'own_records') {
            if ($scope === 'province') {
                $areaId = null;
                $cscId = null;
            } elseif (! $areaId) {
                $cscId = null;
            }
        }

        if ($scope === 'area') {
            $cscId = null;
        }

        return [$scope, $areaId, $cscId];
    }

    private function assertAdminSafeguards(User $user, string $newRoleCode, bool $newActive): void
    {
        if ($user->role?->role_code !== 'ADMIN' || ! $user->is_active) {
            return;
        }
        if ($newRoleCode === 'ADMIN' && $newActive) {
            return;
        }

        DB::table('roles')->where('role_code', 'ADMIN')->lockForUpdate()->first();
        $activeAdmins = DB::table('users as u')
            ->join('roles as r', 'r.role_id', '=', 'u.role_id')
            ->where('r.role_code', 'ADMIN')
            ->where('u.is_active', 1)
            ->whereNull('u.deleted_at')
            ->lockForUpdate()
            ->count();

        if ($activeAdmins <= 1) {
            throw ValidationException::withMessages([
                'user' => ['The system must always have at least one active Admin.'],
            ]);
        }
    }

    private function revokeSessions(User $user): void
    {
        $user->tokens()->delete();
        if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
            DB::table('sessions')->where('user_id', $user->user_id)->delete();
        }
    }
}
