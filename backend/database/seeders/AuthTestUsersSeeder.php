<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use App\Support\TemporaryPassword;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class AuthTestUsersSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Auth test accounts may only be seeded in local or testing environments.');
        }

        $area = DB::table('areas')->orderBy('area_id')->first();
        $csc = DB::table('csc_depots')->orderBy('csc_id')->first();
        if (! $area || ! $csc) {
            throw new RuntimeException('Import the five areas and seventeen service centres before seeding test accounts.');
        }

        $examples = [
            'ADMIN' => ['province', null, null],
            'CE' => ['province', null, null],
            'EE' => ['area', $area->area_id, null],
            'ES' => ['service_centre', $csc->area_id, $csc->csc_id],
            'DRAFTSMAN' => ['own_records', $area->area_id, null],
            'GUEST' => ['own_records', null, null],
        ];

        foreach ($examples as $roleCode => [$scope, $areaId, $cscId]) {
            $username = 'test_' . strtolower($roleCode);
            if (User::where('username', $username)->exists()) {
                $this->command?->warn("Skipping existing {$roleCode} test user {$username}.");
                continue;
            }

            $role = Role::where('role_code', $roleCode)->firstOrFail();
            $password = TemporaryPassword::generate();
            $user = User::create([
                'role_id' => $role->role_id,
                'username' => $username,
                'email' => $username . '@uva.test',
                'full_name' => ucfirst(strtolower($roleCode)) . ' Test User',
                'password_hash' => Hash::make($password),
                'scope_level' => $scope,
                'area_id' => $areaId,
                'csc_id' => $cscId,
                'service_centre_id' => $cscId,
                'scope_assigned' => true,
                'must_change_password' => true,
                'is_active' => true,
                'registration_source' => 'ADMIN_CREATED',
            ]);

            $this->command?->line(
                "{$roleCode}: {$user->username} / {$user->email} / temporary password: {$password}"
            );
        }

        $this->command?->warn('These one-time test credentials are not stored in plain text.');
    }
}
