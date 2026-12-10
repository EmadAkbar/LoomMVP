<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListVideosRequest;
use App\Http\Resources\Admin\AdminVideoResource;
use App\Models\Video;
use App\Models\VideoComment;
use App\Models\VideoShare;
use App\Services\Admin\AdminUserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminVideoController extends Controller
{
    public function __construct(private readonly AdminUserService $adminService) {}

    /** GET /admin/videos — every video the admin may see, with its owner. */
    public function index(ListVideosRequest $request): JsonResponse
    {
        $videos = $this->adminService->paginateVideos($request->user(), $request->validated());

        return response()->json([
            'success' => true,
            'message' => 'Videos fetched successfully.',
            'data' => ['videos' => AdminVideoResource::collection($videos)->response()->getData(true)],
            'errors' => null,
        ]);
    }

    /**
     * GET /admin/videos/{video} — everything to play and review one video.
     *
     * Read-only for analytics: it records no view and sends no email. The
     * admin player must not call POST /videos/{video}/views (and if it does,
     * views from admin accounts are ignored there too).
     */
    public function show(Request $request, Video $video): JsonResponse
    {
        $validated = $request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:365']]);

        $details = $this->adminService->videoDetails($request->user(), $video, (int) ($validated['days'] ?? 30));
        $frontend = rtrim((string) config('app.frontend_url'), '/');

        return response()->json([
            'success' => true,
            'message' => 'Video fetched successfully.',
            'data' => [
                'video' => new AdminVideoResource($details['video']),
                'share_url' => $frontend.'/share/'.$video->uuid,
                'comments' => $details['comments']->map(fn (VideoComment $c) => [
                    'id' => $c->id,
                    'comment' => $c->comment,
                    'timestamp_seconds' => $c->timestamp_seconds,
                    'author' => $c->user
                        ? ['type' => 'user', 'id' => $c->user->id, 'name' => $c->user->name, 'email' => $c->user->email]
                        : ['type' => 'guest', 'id' => null, 'name' => $c->guest_name ?: 'Guest', 'email' => null],
                    'created_at' => $c->created_at?->toISOString(),
                ])->values(),
                'shares' => $details['shares']->map(fn (VideoShare $s) => [
                    'share_uuid' => $s->share_uuid,
                    'is_active' => (bool) $s->is_active,
                    'is_password_protected' => $s->password_hash !== null,
                    'expires_at' => $s->expires_at?->toISOString(),
                    'created_at' => $s->created_at?->toISOString(),
                ])->values(),
                'insights' => $details['insights'],
            ],
            'errors' => null,
        ]);
    }

    /** DELETE /admin/videos/{video} — moderation delete (also removes it from Cloudflare). */
    public function destroy(Request $request, Video $video): JsonResponse
    {
        $this->adminService->deleteVideo($request->user(), $video);

        return response()->json([
            'success' => true,
            'message' => 'Video deleted successfully.',
            'data' => null,
            'errors' => null,
        ]);
    }
}
