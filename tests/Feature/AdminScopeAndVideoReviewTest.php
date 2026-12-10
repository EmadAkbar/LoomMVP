<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Mail\PasswordResetMail;
use App\Mail\UniqueVideoViewAlertMail;
use App\Models\User;
use App\Models\Video;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminScopeAndVideoReviewTest extends TestCase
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
            'privacy' => 'private',
            'playback_url' => 'https://example.com/play.m3u8',
        ], $attributes));
    }

    // 1) Admin reviews a member's video without counting a view or sending email

    public function test_admin_video_detail_returns_player_comments_and_records_nothing(): void
    {
        Mail::fake();
        $member = $this->userWithRole(UserRole::Member);
        $commenter = $this->userWithRole(UserRole::Member, ['name' => 'Ali']);
        $video = $this->makeVideo($member);
        $video->comments()->create(['user_id' => $commenter->id, 'comment' => 'Nice', 'timestamp_seconds' => 3]);
        $video->comments()->create(['guest_name' => 'Visitor', 'comment' => 'Hi', 'timestamp_seconds' => 9]);

        Sanctum::actingAs($this->userWithRole(UserRole::Admin));

        $this->getJson("/api/v1/admin/videos/{$video->uuid}")
            ->assertOk()
            ->assertJsonPath('data.video.playback_url', 'https://example.com/play.m3u8')
            ->assertJsonPath('data.video.owner.id', $member->id)
            ->assertJsonPath('data.comments.0.author.name', 'Ali')
            ->assertJsonPath('data.comments.1.author.type', 'guest')
            ->assertJsonPath('data.insights.total_views', 0);

        $this->assertSame(0, $video->views()->count());
        Mail::assertNothingSent();
    }

    public function test_view_tracking_ignores_admins_but_counts_others(): void
    {
        Mail::fake();
        $member = $this->userWithRole(UserRole::Member);
        $video = $this->makeVideo($member, ['privacy' => 'public']);

        $adminToken = $this->userWithRole(UserRole::Admin)->createToken('t')->plainTextToken;

        $this->withToken($adminToken)->postJson("/api/v1/videos/{$video->uuid}/views", ['viewer_device_id' => 'admin-device'])
            ->assertOk()
            ->assertJsonPath('data.recorded', false);

        $this->assertSame(0, $video->views()->count());
        Mail::assertNotSent(UniqueVideoViewAlertMail::class);

        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->postJson("/api/v1/videos/{$video->uuid}/views", ['viewer_device_id' => 'guest-device'])
            ->assertCreated()
            ->assertJsonPath('data.recorded', true);

        $this->assertSame(1, $video->views()->count());
    }

    // 2) Admin cannot see the super admin

    public function test_admin_cannot_see_super_admin_in_list_or_details(): void
    {
        $super = $this->userWithRole(UserRole::SuperAdmin);
        $admin = $this->userWithRole(UserRole::Admin);

        Sanctum::actingAs($admin);

        $ids = collect($this->getJson('/api/v1/admin/users')->assertOk()->json('data.users.data'))->pluck('id');
        $this->assertNotContains($super->id, $ids);
        $this->assertContains($admin->id, $ids);

        $this->getJson("/api/v1/admin/users/{$super->id}")->assertForbidden();
        $this->getJson("/api/v1/admin/users/{$super->id}/videos")->assertForbidden();

        Sanctum::actingAs($super);
        $this->getJson("/api/v1/admin/users/{$admin->id}")->assertOk();
    }

    // 3) Super admin limits an admin to assigned members

    public function test_assigned_scope_limits_admin_to_added_and_assigned_members(): void
    {
        $super = $this->userWithRole(UserRole::SuperAdmin);
        $admin = $this->userWithRole(UserRole::Admin);
        $assigned = $this->userWithRole(UserRole::Member);
        $other = $this->userWithRole(UserRole::Member);
        $this->makeVideo($other);
        $assignedVideo = $this->makeVideo($assigned);

        Sanctum::actingAs($super);
        $this->putJson("/api/v1/admin/users/{$admin->id}/scope", ['admin_scope' => 'assigned'])
            ->assertOk()
            ->assertJsonPath('data.user.admin_scope', 'assigned');
        $this->putJson("/api/v1/admin/users/{$admin->id}/assigned-members", ['member_ids' => [$assigned->id]])
            ->assertOk()
            ->assertJsonPath('data.members.0.id', $assigned->id)
            ->assertJsonPath('data.members.0.assignment.assigned', true);

        $rows = collect($this->getJson('/api/v1/admin/users')->assertOk()->json('data.users.data'))->keyBy('id');
        $this->assertSame($admin->id, $rows[$assigned->id]['assigned_admins'][0]['id']);
        $this->assertNotNull($rows[$assigned->id]['assigned_admins'][0]['assigned_at']);
        $this->assertSame([], $rows[$other->id]['assigned_admins']);
        $this->assertSame([], $rows[$admin->id]['assigned_admins']);

        // assigning a non-member is rejected
        $this->putJson("/api/v1/admin/users/{$admin->id}/assigned-members", ['member_ids' => [$super->id]])
            ->assertUnprocessable();

        Sanctum::actingAs($admin->fresh());

        // the admin adds a member of their own
        $own = $this->postJson('/api/v1/admin/users', ['name' => 'Own', 'email' => 'own@example.com', 'password' => 'password123'])
            ->assertCreated()->json('data.user.id');

        $ids = collect($this->getJson('/api/v1/admin/users')->json('data.users.data'))->pluck('id')->sort()->values()->all();
        $this->assertEquals(collect([$admin->id, $assigned->id, $own])->sort()->values()->all(), $ids);

        $this->getJson("/api/v1/admin/users/{$other->id}")->assertForbidden();
        $this->postJson("/api/v1/admin/users/{$other->id}/suspend")->assertForbidden();
        $this->getJson("/api/v1/admin/users/{$assigned->id}")->assertOk();

        $this->getJson('/api/v1/admin/videos')
            ->assertJsonPath('data.videos.meta.total', 1)
            ->assertJsonPath('data.videos.data.0.uuid', $assignedVideo->uuid);

        $this->getJson('/api/v1/admin/stats')->assertJsonPath('data.users.total', 3);

        // admins cannot change scope or assignments
        $this->putJson("/api/v1/admin/users/{$admin->id}/scope", ['admin_scope' => 'all'])->assertForbidden();
    }

    public function test_users_list_query_count_does_not_grow_with_rows(): void
    {
        $super = $this->userWithRole(UserRole::SuperAdmin);
        $admin = $this->userWithRole(UserRole::Admin);
        Sanctum::actingAs($super);

        $countQueries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/admin/users?per_page=100')->assertOk();

            return count(DB::getQueryLog());
        };

        $member = $this->userWithRole(UserRole::Member);
        $admin->assignedMembers()->attach($member->id);
        $countQueries(); // warm-up: permission cache, last_active_at write
        $few = $countQueries();

        foreach (range(1, 10) as $_) {
            $admin->assignedMembers()->attach($this->userWithRole(UserRole::Member)->id);
        }

        $this->assertSame($few, $countQueries());
    }

    public function test_assigned_scope_admin_sees_only_own_name_in_assigned_admins(): void
    {
        $super = $this->userWithRole(UserRole::SuperAdmin);
        $limited = $this->userWithRole(UserRole::Admin, ['admin_scope' => 'assigned']);
        $other = $this->userWithRole(UserRole::Admin);
        $shared = $this->userWithRole(UserRole::Member);
        $limited->assignedMembers()->attach($shared->id);
        $other->assignedMembers()->attach($shared->id);

        $assignedIds = function (User $viewer) use ($shared): array {
            Sanctum::actingAs($viewer->fresh());
            $row = collect($this->getJson('/api/v1/admin/users')->assertOk()->json('data.users.data'))
                ->firstWhere('id', $shared->id);

            return collect($row['assigned_admins'])->pluck('id')->sort()->values()->all();
        };

        $both = collect([$limited->id, $other->id])->sort()->values()->all();

        $this->assertSame([$limited->id], $assignedIds($limited));
        $this->assertSame($both, $assignedIds($other));
        $this->assertSame($both, $assignedIds($super));

        // same rule on the detail page
        Sanctum::actingAs($limited->fresh());
        $this->getJson("/api/v1/admin/users/{$shared->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data.user.assigned_admins')
            ->assertJsonPath('data.user.assigned_admins.0.id', $limited->id)
            ->assertJsonCount(1, 'data.management.assigned_admins')
            ->assertJsonPath('data.management.assigned_admins.0.id', $limited->id);

        Sanctum::actingAs($super->fresh());
        $this->getJson("/api/v1/admin/users/{$shared->id}")
            ->assertJsonCount(2, 'data.management.assigned_admins');
    }

    public function test_demoting_and_re_promoting_an_admin_restores_scope_and_members(): void
    {
        $super = $this->userWithRole(UserRole::SuperAdmin);
        $admin = $this->userWithRole(UserRole::Admin);
        $m1 = $this->userWithRole(UserRole::Member);
        $m2 = $this->userWithRole(UserRole::Member);

        Sanctum::actingAs($super);
        $this->putJson("/api/v1/admin/users/{$admin->id}/scope", ['admin_scope' => 'assigned'])->assertOk();
        $this->putJson("/api/v1/admin/users/{$admin->id}/assigned-members", ['member_ids' => [$m1->id, $m2->id]])->assertOk();

        // demote: assignments become inactive, nothing is deleted
        $this->putJson("/api/v1/admin/users/{$admin->id}/role", ['role' => 'member'])
            ->assertOk()
            ->assertJsonPath('data.user.admin_scope', null);
        $this->assertSame(2, $admin->assignedMembers()->count());

        $rows = collect($this->getJson('/api/v1/admin/users')->json('data.users.data'))->keyBy('id');
        $this->assertSame([], $rows[$m1->id]['assigned_admins']);
        $this->assertSame([], $rows[$admin->id]['assigned_admins']);
        $this->getJson("/api/v1/admin/users/{$m1->id}")->assertJsonCount(0, 'data.management.assigned_admins');

        // re-promote: scope and members come back as they were
        $this->putJson("/api/v1/admin/users/{$admin->id}/role", ['role' => 'admin'])
            ->assertOk()
            ->assertJsonPath('data.user.admin_scope', 'assigned');

        $members = collect($this->getJson("/api/v1/admin/users/{$admin->id}/assigned-members")->json('data.members'))
            ->pluck('id')->sort()->values()->all();
        $this->assertEquals(collect([$m1->id, $m2->id])->sort()->values()->all(), $members);

        $rows = collect($this->getJson('/api/v1/admin/users')->json('data.users.data'))->keyBy('id');
        $this->assertSame($admin->id, $rows[$m1->id]['assigned_admins'][0]['id']);
        $this->getJson("/api/v1/admin/users/{$admin->id}")
            ->assertJsonPath('data.management.admin_scope', 'assigned')
            ->assertJsonPath('data.management.assigned_members_count', 2);

        Sanctum::actingAs($admin->fresh());
        $ids = collect($this->getJson('/api/v1/admin/users')->json('data.users.data'))->pluck('id')->sort()->values()->all();
        $this->assertEquals(collect([$admin->id, $m1->id, $m2->id])->sort()->values()->all(), $ids);
    }

    public function test_promoting_and_demoting_an_assigned_member_restores_their_assignment(): void
    {
        $super = $this->userWithRole(UserRole::SuperAdmin);
        $admin = $this->userWithRole(UserRole::Admin, ['admin_scope' => 'assigned']);
        $m1 = $this->userWithRole(UserRole::Member);
        $m2 = $this->userWithRole(UserRole::Member);
        $admin->assignedMembers()->attach([$m1->id, $m2->id]);

        Sanctum::actingAs($super);
        $this->putJson("/api/v1/admin/users/{$m1->id}/role", ['role' => 'admin'])->assertOk();

        // while m1 is an admin: not in the admin's list, and not reported as assigned
        $this->getJson("/api/v1/admin/users/{$admin->id}/assigned-members")
            ->assertJsonCount(1, 'data.members')
            ->assertJsonPath('data.members.0.id', $m2->id);

        // saving the admin's list (which no longer shows m1) must not drop m1's stored row
        $this->putJson("/api/v1/admin/users/{$admin->id}/assigned-members", ['member_ids' => [$m2->id]])->assertOk();
        $this->assertTrue($admin->assignedMembers()->whereKey($m1->id)->exists());

        Sanctum::actingAs($admin->fresh());
        $this->assertNotContains($m1->id, collect($this->getJson('/api/v1/admin/users')->json('data.users.data'))->pluck('id'));

        // demote m1: the assignment is back
        Sanctum::actingAs($super->fresh());
        $this->putJson("/api/v1/admin/users/{$m1->id}/role", ['role' => 'member'])
            ->assertOk()
            ->assertJsonPath('data.user.assigned_admins.0.id', $admin->id);

        Sanctum::actingAs($admin->fresh());
        $this->assertContains($m1->id, collect($this->getJson('/api/v1/admin/users')->json('data.users.data'))->pluck('id'));
        $this->getJson("/api/v1/admin/users/{$m1->id}")->assertOk();
    }

    public function test_scope_and_assignments_apply_only_to_admins(): void
    {
        Sanctum::actingAs($this->userWithRole(UserRole::SuperAdmin));
        $member = $this->userWithRole(UserRole::Member);

        $this->putJson("/api/v1/admin/users/{$member->id}/scope", ['admin_scope' => 'assigned'])
            ->assertUnprocessable();
    }

    // 4) added_by

    public function test_added_by_reports_self_admin_and_super_admin(): void
    {
        Mail::fake();
        $super = $this->userWithRole(UserRole::SuperAdmin);
        $admin = $this->userWithRole(UserRole::Admin);

        $this->postJson('/api/v1/auth/register', ['name' => 'Self', 'email' => 'self@example.com', 'password' => 'password123'])
            ->assertCreated();

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/users', ['name' => 'By Admin', 'email' => 'byadmin@example.com'])
            ->assertCreated()
            ->assertJsonPath('data.password_email_sent', true)
            ->assertJsonPath('data.user.added_by.type', 'admin')
            ->assertJsonPath('data.user.added_by.user.id', $admin->id);
        Mail::assertSent(PasswordResetMail::class, fn ($m) => $m->hasTo('byadmin@example.com'));

        // admins cannot create admins
        $this->postJson('/api/v1/admin/users', ['name' => 'X', 'email' => 'x@example.com', 'role' => 'admin'])
            ->assertForbidden();

        Sanctum::actingAs($super);
        $this->postJson('/api/v1/admin/users', ['name' => 'New Admin', 'email' => 'newadmin@example.com', 'password' => 'password123', 'role' => 'admin'])
            ->assertCreated()
            ->assertJsonPath('data.user.role', 'admin')
            ->assertJsonPath('data.user.added_by.type', 'super_admin')
            ->assertJsonPath('data.user.admin_scope', 'all');

        $rows = collect($this->getJson('/api/v1/admin/users')->json('data.users.data'))->keyBy('email');
        $this->assertSame('self', $rows['self@example.com']['added_by']['type']);
        $this->assertSame('Self registered', $rows['self@example.com']['added_by']['label']);
        $this->assertNull($rows['self@example.com']['added_by']['user']);

        $this->getJson('/api/v1/admin/users?added_by=self')->assertJsonPath('data.users.meta.total', 3);
        $this->getJson('/api/v1/admin/users?added_by=admin')->assertJsonPath('data.users.meta.total', 1);
        $this->getJson('/api/v1/admin/users')->assertJsonPath('data.counts.added_by_admins', 2);
    }
}
