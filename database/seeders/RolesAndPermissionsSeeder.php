<?php

namespace Database\Seeders;

use App\Enums\Permission as PermissionName;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Idempotent: safe to run on every deploy.
 *
 * php artisan db:seed --class=RolesAndPermissionsSeeder
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $guard = 'web';

        foreach (PermissionName::values() as $name) {
            Permission::findOrCreate($name, $guard);
        }

        // super_admin is granted everything through Gate::before, but it also
        // holds every permission explicitly so the API reports them accurately.
        Role::findOrCreate(UserRole::SuperAdmin->value, $guard)
            ->syncPermissions(PermissionName::values());

        Role::findOrCreate(UserRole::Admin->value, $guard)
            ->syncPermissions(PermissionName::forAdmin());

        Role::findOrCreate(UserRole::Member->value, $guard)
            ->syncPermissions([]);

        // Accounts that registered before roles existed become members.
        User::query()
            ->whereDoesntHave('roles')
            ->each(fn (User $user) => $user->assignRole(UserRole::Member->value));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
