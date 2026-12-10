<?php

use App\Http\Controllers\Api\V1\Admin\AdminDashboardController;
use App\Http\Controllers\Api\V1\Admin\AdminUserController;
use App\Http\Controllers\Api\V1\Admin\AdminVideoController;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\Video\VideoCommentController;
use App\Http\Controllers\Api\V1\Video\VideoController;
use App\Http\Controllers\Api\V1\Video\VideoFavoriteController;
use App\Http\Controllers\Api\V1\Video\VideoShareController;
use App\Http\Controllers\Api\V1\Video\VideoViewController;
use App\Http\Controllers\Api\V1\Webhook\CloudflareWebhookController;
use App\Http\Middleware\VerifyCloudflareWebhookSignature;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::prefix('auth')->group(function () {
        Route::post('/register', [AuthController::class, 'register']);
        Route::post('/login', [AuthController::class, 'login']);
        Route::middleware('throttle:6,1')->post('/forgot-password', [AuthController::class, 'forgotPassword']);
        Route::middleware('throttle:6,1')->post('/reset-password', [AuthController::class, 'resetPassword']);

        Route::middleware(['auth:sanctum', 'active'])->group(function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::middleware('throttle:20,1')->patch('/me', [AuthController::class, 'updateProfile']);
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::middleware('throttle:6,1')->put('/password', [AuthController::class, 'changePassword']);
        });
    });

    Route::middleware('throttle:30,1')->post('/webhooks/cloudflare', CloudflareWebhookController::class)
        ->middleware(VerifyCloudflareWebhookSignature::class);

    Route::middleware(['auth:sanctum', 'active'])->group(function () {
        Route::get('/videos', [VideoController::class, 'index']);
        Route::post('/videos/upload-url', [VideoController::class, 'createUploadUrl']);
        Route::post('/videos/tus-upload-url', [VideoController::class, 'createTusUploadUrl']);

        // Called repeatedly while a single upload is in flight, so it sits outside
        // the generic update endpoint: it accepts only a percentage and can never
        // promote a video to ready.
        Route::patch('/videos/{video:uuid}/upload-progress', [VideoController::class, 'updateUploadProgress']);

        Route::patch('/videos/{video:uuid}', [VideoController::class, 'update']);
        Route::delete('/videos/{video:uuid}', [VideoController::class, 'destroy']);
        Route::get('/videos/{video:uuid}/insights/views', [VideoViewController::class, 'insights']);
        Route::post('/videos/{video:uuid}/favorite', [VideoFavoriteController::class, 'store']);
        Route::delete('/videos/{video:uuid}/favorite', [VideoFavoriteController::class, 'destroy']);
        Route::get('/favorites/videos', [VideoFavoriteController::class, 'index']);

        Route::post('/videos/{video:uuid}/comments', [VideoCommentController::class, 'store']);

        Route::post('/videos/{video:uuid}/shares', [VideoShareController::class, 'store']);
    });

    /*
     * Admin console. Every route needs `admin.access`; each action also needs its
     * own permission. super_admin passes all checks (Gate::before), and the
     * admin-vs-admin rules live in AdminUserService::ensureCanManage().
     */
    Route::prefix('admin')
        ->middleware(['auth:sanctum', 'active', 'can:admin.access'])
        ->group(function () {
            Route::get('/stats', [AdminDashboardController::class, 'stats']);
            Route::get('/roles', [AdminDashboardController::class, 'roles']);

            Route::middleware('can:users.view')->group(function () {
                Route::get('/users', [AdminUserController::class, 'index']);
                Route::get('/users/{user}', [AdminUserController::class, 'show']);
                Route::get('/users/{user}/assigned-members', [AdminUserController::class, 'assignedMembers']);
            });
            Route::post('/users', [AdminUserController::class, 'store'])->middleware('can:users.create');

            // Super admin only (users.assign-role is not given to admins).
            Route::middleware('can:users.assign-role')->group(function () {
                Route::put('/users/{user}/scope', [AdminUserController::class, 'setScope']);
                Route::put('/users/{user}/assigned-members', [AdminUserController::class, 'syncAssignedMembers']);
            });
            Route::get('/users/{user}/videos', [AdminUserController::class, 'videos'])->middleware('can:videos.view');

            Route::patch('/users/{user}', [AdminUserController::class, 'update'])->middleware('can:users.update');
            Route::put('/users/{user}/role', [AdminUserController::class, 'assignRole'])->middleware('can:users.assign-role');
            Route::post('/users/{user}/suspend', [AdminUserController::class, 'suspend'])->middleware('can:users.suspend');
            Route::post('/users/{user}/activate', [AdminUserController::class, 'activate'])->middleware('can:users.suspend');
            Route::delete('/users/{user}/sessions', [AdminUserController::class, 'revokeSessions'])->middleware('can:users.suspend');
            Route::post('/users/{user}/password-reset', [AdminUserController::class, 'sendPasswordReset'])
                ->middleware(['can:users.reset-password', 'throttle:6,1']);
            Route::delete('/users/{user}', [AdminUserController::class, 'destroy'])->middleware('can:users.delete');

            // Super admin only (users.verify-email is not given to admins).
            Route::middleware('can:users.verify-email')->group(function () {
                Route::post('/users/{user}/verify-email', [AdminUserController::class, 'verifyEmail']);
                Route::delete('/users/{user}/verify-email', [AdminUserController::class, 'unverifyEmail']);
            });

            Route::get('/videos', [AdminVideoController::class, 'index'])->middleware('can:videos.view');
            Route::get('/videos/{video:uuid}', [AdminVideoController::class, 'show'])->middleware('can:videos.view');
            Route::delete('/videos/{video:uuid}', [AdminVideoController::class, 'destroy'])->middleware('can:videos.delete');
        });

    Route::get('/videos/{video:uuid}/comments', [VideoCommentController::class, 'index']);
    Route::get('/videos/{video:uuid}', [VideoController::class, 'show']);
    Route::middleware('throttle:120,1')->post('/videos/{video:uuid}/views', [VideoViewController::class, 'store']);

    Route::middleware('throttle:120,1')->get('/share/{share:share_uuid}', [VideoShareController::class, 'show']);
    Route::middleware('throttle:20,1')->post('/share/{share:share_uuid}/verify-password', [VideoShareController::class, 'verifyPassword']);
});
