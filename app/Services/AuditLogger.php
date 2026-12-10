<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AuditLogger
{
    public const PROFILE_NAME_UPDATED = 'profile.name_updated';
    public const USER_EMAIL_VERIFIED = 'user.email_verified';
    public const USER_EMAIL_UNVERIFIED = 'user.email_unverified';

    /**
     * @param  array<string, mixed>  $properties
     */
    public function log(?User $actor, string $action, ?Model $subject = null, array $properties = []): AuditLog
    {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        return AuditLog::query()->create([
            'actor_id' => $actor?->id,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'properties' => $properties ?: null,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? Str::limit((string) $request->userAgent(), 509) ?: null : null,
        ]);
    }
}
