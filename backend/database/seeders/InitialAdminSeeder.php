<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use App\Support\TemporaryPassword;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class InitialAdminSeeder extends Seeder
{
    public function run(): void
    {
        if (User::whereHas('role', fn ($query) => $query->where('role_code', 'ADMIN'))
            ->where('is_active', 1)
            ->exists()) {
            return;
        }

        $role = Role::where('role_code', 'ADMIN')->firstOrFail();
        $password = TemporaryPassword::generate();
        $email = env('AUTH_BOOTSTRAP_ADMIN_EMAIL', 'admin@uva.local');
        $username = env('AUTH_BOOTSTRAP_ADMIN_USERNAME', 'admin');

        if (User::where('email', $email)->orWhere('username', $username)->exists()) {
            throw new RuntimeException(
                'The bootstrap Admin email or username already exists but is not an active Admin. '
                . 'Resolve that account explicitly before seeding.'
            );
        }

        $admin = User::create([
            'role_id' => $role->role_id,
            'username' => $username,
            'email' => $email,
            'full_name' => env('AUTH_BOOTSTRAP_ADMIN_NAME', 'System Administrator'),
            'password_hash' => Hash::make($password),
            'scope_level' => 'province',
            'scope_assigned' => true,
            'must_change_password' => true,
            'is_active' => true,
            'registration_source' => 'ADMIN_CREATED',
        ]);

        $this->command?->warn('One-time bootstrap Admin credentials (displayed only now):');
        $this->command?->line('Username: ' . $admin->username);
        $this->command?->line('Email: ' . $admin->email);
        $this->command?->line('Temporary password: ' . $password);
        $this->command?->warn('Save these credentials securely. The temporary password is not stored in plain text.');
    }
}
