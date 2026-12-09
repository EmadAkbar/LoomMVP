<?php

namespace Tests\Feature;

use App\Enums\VideoPrivacy;
use App\Enums\VideoStatus;
use App\Mail\UniqueVideoViewAlertMail;
use App\Models\User;
use App\Models\Video;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VideoViewTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_unique_viewer_triggers_single_admin_email_for_same_fingerprint(): void
    {
        config([
            'loom.notifications.admin_emails' => ['admin@example.com'],
        ]);

        Mail::fake();

        $video = Video::query()->create([
            'user_id' => User::factory()->create()->id,
            'title' => 'Track Views Video',
            'slug' => 'track-views-video',
            'status' => VideoStatus::Ready,
            'privacy' => VideoPrivacy::Public,
        ]);

        $payload = [
            'watch_seconds' => 12,
            'viewer_device_id' => 'mac-or-device-123',
        ];

        $this->postJson('/api/v1/videos/' . $video->uuid . '/views', $payload)
            ->assertCreated()
            ->assertJsonPath('data.is_unique_viewer', true);

        $this->postJson('/api/v1/videos/' . $video->uuid . '/views', $payload)
            ->assertCreated()
            ->assertJsonPath('data.is_unique_viewer', false);

        // Views are deduplicated per fingerprint, so a repeat view reuses the same row.
        $this->assertDatabaseCount('video_views', 1);

        Mail::assertSent(UniqueVideoViewAlertMail::class, fn (Mailable $mail) => $mail->hasTo('admin@example.com'));
    }

    public function test_unique_view_notifies_video_creator(): void
    {
        config(['loom.notifications.admin_emails' => []]);

        Mail::fake();

        $owner = User::factory()->create(['email' => 'creator@example.com']);
        $video = $this->makeVideo($owner, 'creator-notified');

        $this->postJson('/api/v1/videos/' . $video->uuid . '/views', ['viewer_device_id' => 'device-a'])
            ->assertCreated();
        $this->postJson('/api/v1/videos/' . $video->uuid . '/views', ['viewer_device_id' => 'device-a'])
            ->assertCreated();

        Mail::assertSent(UniqueVideoViewAlertMail::class, 1);
        Mail::assertSent(UniqueVideoViewAlertMail::class, fn (Mailable $mail) => $mail->hasTo('creator@example.com'));
    }

    public function test_creator_viewing_own_video_is_not_notified(): void
    {
        config(['loom.notifications.admin_emails' => []]);

        Mail::fake();

        $owner = User::factory()->create(['email' => 'creator@example.com']);
        $video = $this->makeVideo($owner, 'own-view');

        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/videos/' . $video->uuid . '/views', ['viewer_device_id' => 'device-a'])
            ->assertCreated();

        Mail::assertNothingSent();
    }

    public function test_creator_who_is_also_admin_gets_one_email(): void
    {
        config(['loom.notifications.admin_emails' => ['Creator@Example.com']]);

        Mail::fake();

        $owner = User::factory()->create(['email' => 'creator@example.com']);
        $video = $this->makeVideo($owner, 'admin-creator');

        $this->postJson('/api/v1/videos/' . $video->uuid . '/views', ['viewer_device_id' => 'device-a'])
            ->assertCreated();

        Mail::assertSent(UniqueVideoViewAlertMail::class, 1);
    }

    private function makeVideo(User $owner, string $slug): Video
    {
        return Video::query()->create([
            'user_id' => $owner->id,
            'title' => 'Video ' . $slug,
            'slug' => $slug,
            'status' => VideoStatus::Ready,
            'privacy' => VideoPrivacy::Public,
        ]);
    }
}
