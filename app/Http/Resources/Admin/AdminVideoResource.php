<?php

namespace App\Http\Resources\Admin;

use App\Http\Resources\VideoResource;
use Illuminate\Http\Request;

/**
 * A video as seen by an admin: the normal video payload plus engagement
 * counts, moderation data and (when loaded) its owner.
 *
 * @mixin \App\Models\Video
 */
class AdminVideoResource extends VideoResource
{
    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'id' => $this->id,
            'cloudflare_uid' => $this->cloudflare_uid,
            'is_password_protected' => $this->password_hash !== null,
            'comments_count' => (int) ($this->comments_count ?? 0),
            'shares_count' => (int) ($this->shares_count ?? 0),
            'last_viewed_at' => $this->views_max_created_at
                ? \Illuminate\Support\Carbon::parse($this->views_max_created_at)->toISOString()
                : null,
            'deleted_at' => $this->deleted_at?->toISOString(),
            'owner' => $this->whenLoaded('user', fn () => [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'email' => $this->user->email,
            ]),
        ]);
    }
}
