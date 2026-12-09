<?php

namespace App\Http\Controllers\Api\V1\Video;

use App\Http\Controllers\Controller;
use App\Http\Requests\Video\CreateCommentRequest;
use App\Http\Resources\VideoCommentResource;
use App\Mail\VideoCommentNotificationMail;
use App\Models\Video;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Throwable;

class VideoCommentController extends Controller
{
    public function index(Request $request, Video $video): JsonResponse
    {
        // if ($request->bearerToken()) {
        //     Auth::guard('sanctum')->setRequest($request);
        //     Auth::guard('sanctum')->user();
        // }

        // $user = Auth::guard('sanctum')->user();
        // if($user) abort_unless($video->user_id == $user?->id, 403);

        $comments = $video->comments()->oldest('timestamp_seconds')->get();

        return response()->json([
            'success' => true,
            'message' => 'Comments fetched successfully.',
            'data' => ['comments' => VideoCommentResource::collection($comments)],
            'errors' => null,
        ]);
    }

    public function store(CreateCommentRequest $request, Video $video): JsonResponse
    {
        $comment = $video->comments()->create([
            'user_id' => $request->user()?->id,
            'guest_name' => $request->input('guest_name'),
            'comment' => $request->input('comment'),
            'timestamp_seconds' => $request->integer('timestamp_seconds'),
        ]);

        $video->loadMissing('user');
        $owner = $video->user;

        if (
            $owner &&
            $owner->email &&
            (! $request->user() || $request->user()->id != $owner->id)
        ) {
            try {
                Mail::to($owner->email)->send(new VideoCommentNotificationMail($video, $comment));
            } catch (Throwable $e) {
                // The comment is already saved; a mail outage must not turn it into a 500.
                report($e);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Comment created successfully.',
            'data' => ['comment' => new VideoCommentResource($comment)],
            'errors' => null,
        ], 201);
    }
}
