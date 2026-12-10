<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileAndEmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(UserRole $role, array $attributes = []): User
    {
        return User::factory()->create($attributes)->assignRole($role->value);
    }

    // PATCH /auth/me

    public function test_user_can_rename_themselves_and_it_is_audited(): void
    {
        $user = $this->userWithRole(UserRole::Member, ['name' => 'Old Name', 'email' => 'me@example.com']);
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/auth/me', [
            'name' => '   New   Name  ',
            'email' => 'hacker@example.com',
            'role' => 'super_admin',
        ])
            ->assertOk()
            ->assertJsonPath('data.user.name', 'New Name')
            ->assertJsonPath('data.user.email', 'me@example.com')
            ->assertJsonPath('data.user.roles', ['member'])
            ->assertJsonStructure(['data' => ['user' => ['id', 'name', 'email', 'email_verified_at', 'status', 'roles', 'permissions', 'is_admin', 'is_super_admin']]]);

        $this->assertSame('New Name', $user->refresh()->name);
        $this->assertSame('me@example.com', $user->email);

        $log = AuditLog::query()->sole();
        $this->assertSame(AuditLogger::PROFILE_NAME_UPDATED, $log->action);
        $this->assertSame($user->id, $log->actor_id);
        $this->assertSame($user->id, $log->subject_id);
        $this->assertSame(['from' => 'Old Name', 'to' => 'New Name'], $log->properties);
    }

    public function test_rename_validates_and_skips_audit_when_unchanged(): void
    {
        $user = $this->userWithRole(UserRole::Member, ['name' => 'Same Name']);
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/auth/me', [])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->patchJson('/api/v1/auth/me', ['name' => '  a  '])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->patchJson('/api/v1/auth/me', ['name' => str_repeat('a', 101)])->assertUnprocessable();

        $this->patchJson('/api/v1/auth/me', ['name' => 'Same Name'])->assertOk();
        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_rename_requires_authentication(): void
    {
        $this->patchJson('/api/v1/auth/me', ['name' => 'Anyone'])->assertUnauthorized();
    }

    // POST / DELETE /admin/users/{id}/verify-email

    public function test_super_admin_verifies_email_idempotently(): void
    {
        $super = $this->userWithRole(UserRole::SuperAdmin, ['name' => 'Boss', 'email' => 'boss@example.com']);
        $member = $this->userWithRole(UserRole::Member, ['email_verified_at' => null]);
        Sanctum::actingAs($super);

        $this->postJson("/api/v1/admin/users/{$member->id}/verify-email")
            ->assertOk()
            ->assertJsonPath('message', 'Email marked as verified.')
            ->assertJsonPath('data.user.email_verified', true)
            ->assertJsonPath('data.account.email_verified_by.id', $super->id)
            ->assertJsonPath('data.account.email_verified_by.name', 'Boss')
            ->assertJsonPath('data.account.email_verified_by.email', 'boss@example.com')
            ->assertJsonStructure(['data' => ['user', 'account', 'management', 'stats', 'recent_videos']]);

        $verifiedAt = $member->refresh()->email_verified_at;
        $this->assertNotNull($verifiedAt);

        $this->travel(5)->minutes();

        $this->postJson("/api/v1/admin/users/{$member->id}/verify-email")
            ->assertOk()
            ->assertJsonPath('message', 'Email is already verified.');

        $this->assertTrue($verifiedAt->equalTo($member->refresh()->email_verified_at));
        $this->assertSame(1, AuditLog::query()->where('action', AuditLogger::USER_EMAIL_VERIFIED)->count());
    }

    public function test_super_admin_can_undo_verification(): void
    {
        $super = $this->userWithRole(UserRole::SuperAdmin);
        $member = $this->userWithRole(UserRole::Member, ['email_verified_at' => null]);
        Sanctum::actingAs($super);

        $this->postJson("/api/v1/admin/users/{$member->id}/verify-email")->assertOk();

        $this->deleteJson("/api/v1/admin/users/{$member->id}/verify-email")
            ->assertOk()
            ->assertJsonPath('message', 'Email marked as unverified.')
            ->assertJsonPath('data.user.email_verified', false)
            ->assertJsonPath('data.account.email_verified_at', null)
            ->assertJsonPath('data.account.email_verified_by', null);

        $this->deleteJson("/api/v1/admin/users/{$member->id}/verify-email")
            ->assertOk()
            ->assertJsonPath('message', 'Email is already unverified.');

        $this->assertSame(1, AuditLog::query()->where('action', AuditLogger::USER_EMAIL_UNVERIFIED)->count());
    }

    public function test_admins_and_members_cannot_verify_emails(): void
    {
        $member = $this->userWithRole(UserRole::Member, ['email_verified_at' => null]);

        Sanctum::actingAs($this->userWithRole(UserRole::Admin));
        $this->postJson("/api/v1/admin/users/{$member->id}/verify-email")->assertForbidden();
        $this->deleteJson("/api/v1/admin/users/{$member->id}/verify-email")->assertForbidden();

        Sanctum::actingAs($this->userWithRole(UserRole::Member));
        $this->postJson("/api/v1/admin/users/{$member->id}/verify-email")->assertForbidden();

        $this->assertNull($member->refresh()->email_verified_at);
        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_permission_is_reported_only_to_super_admin(): void
    {
        Sanctum::actingAs($this->userWithRole(UserRole::SuperAdmin));
        $this->assertContains('users.verify-email', $this->getJson('/api/v1/auth/me')->json('data.user.permissions'));

        Sanctum::actingAs($this->userWithRole(UserRole::Admin));
        $this->assertNotContains('users.verify-email', $this->getJson('/api/v1/auth/me')->json('data.user.permissions'));
    }

    public function test_changing_email_clears_verified_by(): void
    {
        $super = $this->userWithRole(UserRole::SuperAdmin);
        $member = $this->userWithRole(UserRole::Member, ['email_verified_at' => null]);
        Sanctum::actingAs($super);

        $this->postJson("/api/v1/admin/users/{$member->id}/verify-email")->assertOk();

        // Renaming alone keeps the verification.
        $this->patchJson("/api/v1/admin/users/{$member->id}", ['name' => 'Renamed'])->assertOk();
        $this->assertSame($super->id, $member->refresh()->email_verified_by_id);

        $this->patchJson("/api/v1/admin/users/{$member->id}", ['email' => 'new-address@example.com'])->assertOk();

        $this->getJson("/api/v1/admin/users/{$member->id}")
            ->assertOk()
            ->assertJsonPath('data.account.email_verified_at', null)
            ->assertJsonPath('data.account.email_verified_by', null);
    }
}
