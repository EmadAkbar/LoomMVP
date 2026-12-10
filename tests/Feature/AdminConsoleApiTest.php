<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Mail\PasswordResetMail;
use App\Models\User;
use App\Models\Video;
use App\Models\VideoView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminConsoleApiTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(UserRole $role, array $attributes = []): User
    {
        return User::factory()->create($attributes)->assignRole($role->value);
    }

    private function makeVideo(User $owner, array $attributes = []): Video
    {
        return Video::query()->create(array_merge([
            'user_id' => $owner->id,
            'title' => 'Demo',
            'slug' => Str::slug('demo-'.Str::random(8)),
            'status' => 'ready',
            'privacy' => 'public',
            'size_bytes' => 1000,
            'duration_seconds' => 60,
        ], $attributes));
    }

    public function test_register_assigns_member_role_and_me_returns_roles(): void
    {
        $token = $this->postJson('/api/v1/auth/register', [
            'name' => 'New Person',
            'email' => 'new@example.com',
            'password' => 'password123',
        ])->assertCreated()
            ->assertJsonPath('data.user.roles', ['member'])
            ->assertJsonPath('data.user.is_admin', false)
            ->json('data.token');

        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.email', 'new@example.com')
            ->assertJsonPath('data.user.status', 'active');
    }

    public function test_member_cannot_access_admin_console(): void
    {
        Sanctum::actingAs($this->userWithRole(UserRole::Member));

        $this->getJson('/api/v1/admin/users')->assertForbidden();
        $this->getJson('/api/v1/admin/stats')->assertForbidden();
    }

    public function test_guest_cannot_access_admin_console(): void
    {
        $this->getJson('/api/v1/admin/users')->assertUnauthorized();
    }

    public function test_admin_lists_users_with_counts_and_row_data(): void
    {
        $admin = $this->userWithRole(UserRole::Admin);
        $member = $this->userWithRole(UserRole::Member, ['name' => 'Muhammad Usman']);
        $video = $this->makeVideo($member);
        VideoView::query()->create(['video_id' => $video->id, 'viewer_ip' => '1.1.1.1']);

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/v1/admin/users?sort=name&direction=asc')
            ->assertOk()
            ->assertJsonPath('data.counts.all', 2)
            ->assertJsonPath('data.counts.admins', 1)
            ->assertJsonPath('data.counts.members', 1)
            ->assertJsonPath('data.users.meta.total', 2);

        $row = collect($response->json('data.users.data'))->firstWhere('id', $member->id);
        $this->assertSame('MU', $row['initials']);
        $this->assertSame('member', $row['role']);
        $this->assertSame(1, $row['videos_count']);
        $this->assertSame(1, $row['total_views']);
        $this->assertSame(1000, $row['storage_bytes']);

        $this->getJson('/api/v1/admin/users?role=admins')
            ->assertJsonPath('data.users.meta.total', 1)
            ->assertJsonPath('data.users.data.0.id', $admin->id)
            ->assertJsonPath('data.users.data.0.is_you', true);

        $this->getJson('/api/v1/admin/users?search=usman')
            ->assertJsonPath('data.users.meta.total', 1);
    }

    public function test_admin_views_user_details_and_videos(): void
    {
        $member = $this->userWithRole(UserRole::Member);
        $this->makeVideo($member, ['title' => 'First']);
        $this->makeVideo($member, ['title' => 'Second', 'status' => 'processing']);

        Sanctum::actingAs($this->userWithRole(UserRole::Admin));

        $this->getJson("/api/v1/admin/users/{$member->id}")
            ->assertOk()
            ->assertJsonPath('data.user.id', $member->id)
            ->assertJsonPath('data.stats.videos.total', 2)
            ->assertJsonPath('data.stats.videos.by_status.ready', 1)
            ->assertJsonPath('data.stats.videos.by_status.processing', 1)
            ->assertJsonPath('data.stats.videos.storage_bytes', 1000) // only the ready video counts
            ->assertJsonStructure(['data' => [
                'account' => ['registered_at', 'last_login_at', 'last_active_at', 'active_sessions'],
                'stats' => ['engagement' => ['total_views', 'unique_viewers', 'comments_received']],
                'recent_videos' => [['uuid', 'title', 'views', 'comments_count', 'shares_count']],
            ]]);

        $this->getJson("/api/v1/admin/users/{$member->id}/videos?status=ready")
            ->assertOk()
            ->assertJsonPath('data.videos.meta.total', 1)
            ->assertJsonPath('data.videos.data.0.title', 'First');
    }

    public function test_admin_can_suspend_member_and_suspended_user_is_locked_out(): void
    {
        $member = $this->userWithRole(UserRole::Member, ['password' => Hash::make('password123')]);
        $memberToken = $member->createToken('api-token')->plainTextToken;

        Sanctum::actingAs($this->userWithRole(UserRole::Admin));

        $this->postJson("/api/v1/admin/users/{$member->id}/suspend", ['reason' => 'Spam'])
            ->assertOk()
            ->assertJsonPath('data.user.status', 'suspended');

        $this->assertSame(0, $member->tokens()->count());

        $this->app['auth']->forgetGuards();
        $this->withToken($memberToken)->getJson('/api/v1/auth/me')->assertUnauthorized();

        $this->postJson('/api/v1/auth/login', ['email' => $member->email, 'password' => 'password123'])
            ->assertForbidden();
    }

    public function test_admin_cannot_manage_other_admins_or_grant_admin_role(): void
    {
        $admin = $this->userWithRole(UserRole::Admin);
        $otherAdmin = $this->userWithRole(UserRole::Admin);
        $member = $this->userWithRole(UserRole::Member);

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/admin/users/{$otherAdmin->id}/suspend")->assertForbidden();
        $this->putJson("/api/v1/admin/users/{$member->id}/role", ['role' => 'admin'])->assertForbidden();
        $this->deleteJson("/api/v1/admin/users/{$member->id}")->assertForbidden(); // no users.delete
    }

    public function test_super_admin_can_promote_and_delete_but_not_themselves(): void
    {
        $super = $this->userWithRole(UserRole::SuperAdmin);
        $member = $this->userWithRole(UserRole::Member);
        $this->makeVideo($member);

        Sanctum::actingAs($super);

        $this->putJson("/api/v1/admin/users/{$member->id}/role", ['role' => 'admin'])
            ->assertOk()
            ->assertJsonPath('data.user.role', 'admin');

        $this->deleteJson("/api/v1/admin/users/{$super->id}")->assertForbidden();
        $this->putJson("/api/v1/admin/users/{$super->id}/role", ['role' => 'member'])->assertForbidden();

        // super_admin is reserved for the configured account
        $this->putJson("/api/v1/admin/users/{$member->id}/role", ['role' => 'super_admin'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        $this->deleteJson("/api/v1/admin/users/{$member->id}")->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $member->id]);
        $this->assertDatabaseMissing('videos', ['user_id' => $member->id]);
    }

    public function test_super_admin_seeder_creates_the_super_admin_and_keeps_others(): void
    {
        config(['loom.super_admin' => [
            'email' => 'Boss@Example.com',
            'name' => 'Boss',
            'password' => 'super-secret-1',
        ]]);

        $formerSuper = $this->userWithRole(UserRole::SuperAdmin);
        $roleless = User::factory()->create();

        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $this->seed(\Database\Seeders\SuperAdminSeeder::class); // idempotent

        $this->assertSame(2, User::role('super_admin')->count());
        $this->assertTrue($formerSuper->fresh()->hasRole('super_admin'));
        $this->assertTrue($roleless->fresh()->hasRole('member'));

        $this->postJson('/api/v1/auth/login', ['email' => 'boss@example.com', 'password' => 'super-secret-1'])
            ->assertOk()
            ->assertJsonPath('data.user.roles', ['super_admin'])
            ->assertJsonPath('data.user.is_super_admin', true);
    }

    public function test_admin_can_send_password_reset_email_to_member(): void
    {
        Mail::fake();
        $member = $this->userWithRole(UserRole::Member);

        Sanctum::actingAs($this->userWithRole(UserRole::Admin));

        $this->postJson("/api/v1/admin/users/{$member->id}/password-reset")->assertOk();

        Mail::assertSent(PasswordResetMail::class, fn ($mail) => $mail->hasTo($member->email));
    }

    public function test_admin_lists_all_platform_videos_and_stats(): void
    {
        $member = $this->userWithRole(UserRole::Member);
        $this->makeVideo($member);

        Sanctum::actingAs($this->userWithRole(UserRole::Admin));

        $this->getJson('/api/v1/admin/videos')
            ->assertOk()
            ->assertJsonPath('data.videos.meta.total', 1)
            ->assertJsonPath('data.videos.data.0.owner.id', $member->id);

        $this->getJson('/api/v1/admin/stats')
            ->assertOk()
            ->assertJsonPath('data.users.total', 2)
            ->assertJsonPath('data.videos.total', 1);

        $this->getJson('/api/v1/admin/roles')
            ->assertOk()
            ->assertJsonPath('data.roles.0.name', 'super_admin');
    }

    public function test_user_can_change_password(): void
    {
        $user = $this->userWithRole(UserRole::Member, ['password' => Hash::make('old-password')]);
        $user->createToken('other-device');
        $token = $user->createToken('api-token')->plainTextToken;

        $this->withToken($token)->putJson('/api/v1/auth/password', [
            'current_password' => 'wrong-password',
            'password' => 'new-password1',
            'password_confirmation' => 'new-password1',
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');

        $this->withToken($token)->putJson('/api/v1/auth/password', [
            'current_password' => 'old-password',
            'password' => 'new-password1',
            'password_confirmation' => 'new-password1',
        ])->assertOk();

        $user->refresh();
        $this->assertTrue(Hash::check('new-password1', $user->password));
        $this->assertNotNull($user->password_changed_at);
        $this->assertSame(1, $user->tokens()->count(), 'other devices are signed out');
    }
}
