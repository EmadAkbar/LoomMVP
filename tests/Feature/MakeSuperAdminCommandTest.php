<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MakeSuperAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_promotes_comma_separated_emails_and_keeps_existing_super_admins(): void
    {
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $existing = User::factory()->create()->assignRole(UserRole::SuperAdmin->value);
        $a = User::factory()->create(['email' => 'a@example.com'])->assignRole(UserRole::Member->value);
        $b = User::factory()->create(['email' => 'b@example.com'])->assignRole(UserRole::Admin->value);

        $this->artisan('admin:make-super', ['emails' => ' A@example.com , b@example.com,,a@example.com'])
            ->expectsOutput('a@example.com: is now a super admin.')
            ->expectsOutput('b@example.com: is now a super admin.')
            ->assertSuccessful();

        $this->assertSame(['super_admin'], $a->fresh()->getRoleNames()->all());
        $this->assertSame(['super_admin'], $b->fresh()->getRoleNames()->all());
        $this->assertTrue($existing->fresh()->isSuperAdmin());
        $this->assertSame(2, AuditLog::query()->where('action', 'user.made_super_admin')->count());

        // Running it again changes nothing.
        $this->artisan('admin:make-super', ['emails' => 'a@example.com'])
            ->expectsOutput('a@example.com: already a super admin.')
            ->assertSuccessful();

        // Seeding no longer demotes the extra super admins.
        config(['loom.super_admin' => ['email' => 'boss@example.com', 'name' => 'Boss', 'password' => 'secret-pass-1']]);
        $this->seed(\Database\Seeders\SuperAdminSeeder::class);
        $this->assertSame(4, User::role('super_admin')->count());
    }

    public function test_unknown_emails_fail_unless_create_is_given(): void
    {
        $this->artisan('admin:make-super', ['emails' => 'ghost@example.com,not-an-email'])
            ->expectsOutputToContain('no account with this email')
            ->expectsOutputToContain('not a valid email')
            ->assertFailed();
        $this->assertDatabaseMissing('users', ['email' => 'ghost@example.com']);

        $this->artisan('admin:make-super', ['emails' => 'ghost@example.com', '--create' => true])
            ->expectsOutputToContain('account created')
            ->assertSuccessful();
        $this->assertTrue(User::query()->where('email', 'ghost@example.com')->sole()->isSuperAdmin());
    }

    public function test_remove_super_demotes_but_never_the_last_one(): void
    {
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $a = User::factory()->create(['email' => 'a@example.com'])->assignRole(UserRole::SuperAdmin->value);
        $b = User::factory()->create(['email' => 'b@example.com'])->assignRole(UserRole::SuperAdmin->value);
        $c = User::factory()->create(['email' => 'c@example.com'])->assignRole(UserRole::SuperAdmin->value);

        $this->artisan('admin:remove-super', ['emails' => 'a@example.com', '--to' => 'member'])
            ->expectsOutput('a@example.com: is no longer a super admin (now member).')
            ->assertSuccessful();
        $this->assertSame(['member'], $a->fresh()->getRoleNames()->all());

        // Removing both remaining ones at once: the last one is refused.
        $this->artisan('admin:remove-super', ['emails' => 'b@example.com,c@example.com'])
            ->expectsOutput('b@example.com: is no longer a super admin (now admin).')
            ->expectsOutputToContain('c@example.com: is the last super admin')
            ->assertFailed();
        $this->assertSame(['admin'], $b->fresh()->getRoleNames()->all());
        $this->assertTrue($c->fresh()->isSuperAdmin());

        $this->artisan('admin:remove-super', ['emails' => 'a@example.com'])
            ->expectsOutput('a@example.com: is not a super admin, nothing changed.')
            ->assertSuccessful();
        $this->artisan('admin:remove-super', ['emails' => 'c@example.com', '--to' => 'super_admin'])->assertFailed();
        $this->assertSame(2, AuditLog::query()->where('action', 'user.removed_super_admin')->count());
    }
}
