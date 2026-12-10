<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Roles + permissions; every existing account without a role becomes a member.
        $this->call(RolesAndPermissionsSeeder::class);

        // The single super admin from SUPER_ADMIN_* in .env.
        $this->call(SuperAdminSeeder::class);
    }
}
