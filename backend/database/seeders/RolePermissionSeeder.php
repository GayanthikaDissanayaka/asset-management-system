<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RolePermissionSeeder extends Seeder
{
    private const PERMISSIONS = [
        'ADMIN' => ['*'],
        'CE' => [
            'dashboard.view',
            'records.read',
            'records.create',
            'records.update',
            'network.approve',
            'reports.read',
            'reports.export',
            'history.read',
        ],
        'EE' => [
            'dashboard.view',
            'records.read',
            'records.create',
            'records.update',
            'reports.read',
            'reports.export',
        ],
        'ES' => [
            'dashboard.view',
            'records.read',
            'records.create',
            'records.update',
        ],
        'DRAFTSMAN' => [
            'dashboard.view',
            'drawings.read',
            'drawings.create',
            'drawings.update',
            'drawings.submit',
        ],
        'GUEST' => ['public.summary'],
    ];

    public function run(): void
    {
        $roles = [
            'ADMIN' => ['Administrator', 'Full access to all areas, modules and settings.'],
            'CE' => ['Chief Engineer', 'Read, create, edit, approve and export within the assigned province or area.'],
            'EE' => ['Electrical Engineer', 'Read, create, edit and export within the assigned area.'],
            'ES' => ['Electrical Superintendent', 'Read and edit operational records within the assigned area or service centre.'],
            'DRAFTSMAN' => ['Draftsman', 'Create and edit own drawings and drafts within the assigned scope; submit for review.'],
            'GUEST' => ['Guest', 'Read-only public summary.'],
        ];

        foreach ($roles as $code => [$name, $description]) {
            $role = Role::updateOrCreate(
                ['role_code' => $code],
                ['role_code' => $code, 'role_name' => $name, 'description' => $description]
            );

            DB::table('role_permissions')->where('role_id', $role->role_id)->delete();
            foreach (self::PERMISSIONS[$code] as $permission) {
                DB::table('role_permissions')->updateOrInsert(
                    ['role_id' => $role->role_id, 'permission' => $permission],
                    ['created_at' => now(), 'updated_at' => now()]
                );
            }
        }
    }
}
