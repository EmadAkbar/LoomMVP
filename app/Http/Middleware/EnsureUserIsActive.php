<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after auth:sanctum. Rejects suspended accounts and keeps
 * users.last_active_at fresh (written at most once every 5 minutes).
 */
class EnsureUserIsActive
{
    private const ACTIVITY_WRITE_INTERVAL_SECONDS = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->isSuspended()) {
            // Kill the token that was just used so the client is forced back to login.
            $user->currentAccessToken()?->delete();

            return response()->json([
                'success' => false,
                'message' => 'Your account has been suspended. Please contact support.',
                'data' => null,
                'errors' => ['account' => ['suspended']],
            ], 403);
        }

        if ($user && (! $user->last_active_at || $user->last_active_at->diffInSeconds(now()) >= self::ACTIVITY_WRITE_INTERVAL_SECONDS)) {
            $user->forceFill(['last_active_at' => now()])->saveQuietly();
        }

        return $next($request);
    }
}
