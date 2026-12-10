<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Video;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StorageTotalsTest extends TestCase
{
    use RefreshDatabase;

    private function makeVideo(User $owner, array $attributes = []): Video
    {
        $video = Video::query()->create(array_merge([
            'user_id' => $owner->id,
            'title' => 'Demo',
            'slug' => Str::slug('demo-'.Str::random(8)),
            'status' => 'ready',
            'privacy' => 'public',
            'size_bytes' => 1000,
        ], collect($attributes)->except('created_at')->all()));

        if (isset($attributes['created_at'])) {
            $video->forceFill(['created_at' => $attributes['created_at']])->saveQuietly();
        }

        return $video;
    }

    public function test_storage_uses_one_rule_everywhere(): void
    {
        // Wednesday mid-month, so today / week / month are distinct windows.
        Carbon::setTestNow('2026-12-16 12:00:00');

        $member = User::factory()->create()->assignRole(UserRole::Member->value);
        $other = User::factory()->create()->assignRole(UserRole::Member->value);

        $this->makeVideo($member, ['size_bytes' => 100]);                                          // today
        $this->makeVideo($member, ['size_bytes' => 200, 'created_at' => now()->startOfWeek()]);    // this week
        $this->makeVideo($member, ['size_bytes' => 400, 'created_at' => now()->startOfMonth()]);   // this month
        $this->makeVideo($member, ['size_bytes' => 800, 'created_at' => now()->subYear()]);        // earlier
        $this->makeVideo($member, ['size_bytes' => null]);                                         // ready, size unknown

        // Never counted:
        $this->makeVideo($member, ['size_bytes' => 5000, 'status' => 'uploading']);
        $this->makeVideo($member, ['size_bytes' => 5000, 'status' => 'processing']);
        $this->makeVideo($member, ['size_bytes' => 5000, 'status' => 'failed']);
        $this->makeVideo($member, ['size_bytes' => 5000])->delete();

        $this->makeVideo($other, ['size_bytes' => 3]);

        // Smaller than one page, to prove the total is not per page.
        Sanctum::actingAs($member);
        $this->getJson('/api/v1/videos?per_page=1')
            ->assertOk()
            ->assertJsonPath('storage_overview', [
                'total_bytes' => 1500,
                'video_count' => 5,
                'today' => 100,
                'this_week' => 300,
                'this_month' => 700,
                'all_time' => 1500,
            ])
            ->assertJsonStructure(['activity_overview' => ['today', 'this_week', 'this_month', 'all_time']]);

        Sanctum::actingAs(User::factory()->create()->assignRole(UserRole::SuperAdmin->value));

        $this->getJson('/api/v1/admin/stats')->assertOk()->assertJsonPath('data.videos.storage_bytes', 1503);

        $rows = collect($this->getJson('/api/v1/admin/users?per_page=100')->assertOk()->json('data.users.data'));
        $this->assertSame(1500, $rows->firstWhere('id', $member->id)['storage_bytes']);
        $this->assertSame(3, $rows->firstWhere('id', $other->id)['storage_bytes']);

        $this->getJson("/api/v1/admin/users/{$member->id}")
            ->assertOk()
            ->assertJsonPath('data.user.storage_bytes', 1500)
            ->assertJsonPath('data.stats.videos.storage_bytes', 1500);
    }

    public function test_empty_library_reports_zeros(): void
    {
        Sanctum::actingAs(User::factory()->create()->assignRole(UserRole::Member->value));

        $this->getJson('/api/v1/videos')
            ->assertOk()
            ->assertJsonPath('storage_overview', [
                'total_bytes' => 0, 'video_count' => 0, 'today' => 0,
                'this_week' => 0, 'this_month' => 0, 'all_time' => 0,
            ]);
    }
}
