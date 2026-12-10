<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Creates the main super admin account from SUPER_ADMIN_* in .env.
 * More super admins can be added with `php artisan admin:make-super`.
 * Idempotent: safe to run on every deploy.
 *
 * php artisan db:seed --class=SuperAdminSeeder
 */
class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = strtolower(trim((string) config('loom.super_admin.email')));

        if ($email === '') {
            $this->command?->warn('SUPER_ADMIN_EMAIL is not set; no super admin created.');

            return;
        }

        $this->call(RolesAndPermissionsSeeder::class);

        $user = User::query()->where('email', $email)->first();

        if (! $user) {
            $password = (string) config('loom.super_admin.password');
            $generated = $password === '';
            $password = $generated ? Str::password(16) : $password;

            $user = User::query()->forceCreate([
                'name' => (string) config('loom.super_admin.name', 'Super Admin'),
                'email' => $email,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);

            $this->command?->info("Super admin created: {$email}");

            if ($generated) {
                $this->command?->warn("SUPER_ADMIN_PASSWORD was empty. Generated password: {$password}");
                $this->command?->warn('Log in and change it with PUT /api/v1/auth/password.');
            }
        }

        $user->syncRoles([UserRole::SuperAdmin->value]);

        // Other super admins (added with `php artisan admin:make-super`) are left alone.
        $this->command?->info("{$email} is a super admin.");
    }
}
