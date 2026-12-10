<?php

namespace App\Http\Resources\Admin;

use App\Enums\AdminScope;
use App\Enums\UserRole;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * One row of the admin console users table.
 * Expects the query to load `roles` and the counts/sums used below.
 *
 * @mixin \App\Models\User
 */
class AdminUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $roles = $this->roles->pluck('name');
        $primaryRole = $this->primaryRole($roles->all());

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'initials' => $this->initials(),
            'avatar_url' => null,
            'is_you' => $request->user()?->id === $this->id,

            'role' => $primaryRole,
            'role_label' => UserRole::tryFrom((string) $primaryRole)?->label(),
            'roles' => $roles->values(),
            'is_admin' => $roles->intersect(UserRole::adminRoles())->isNotEmpty(),

            'status' => $this->status?->value,
            'email_verified' => $this->email_verified_at !== null,

            'videos_count' => (int) ($this->videos_count ?? 0),
            'total_views' => (int) ($this->video_views_count ?? 0),
            'storage_bytes' => (int) ($this->videos_sum_size_bytes ?? 0),

            'added_by' => $this->addedByPayload(),
            // Admins this member is assigned to (empty for admins / super admin).
            // An admin limited to assigned members only sees their own assignment,
            // never which other admins share the member.
            // Stored assignments of a user who is not a member right now are kept
            // (they return on demotion) but not reported.
            'assigned_admins' => $this->whenLoaded('activeAssignedAdmins', fn () => $this->activeAssignedAdmins
                ->when(! in_array(UserRole::Member->value, $roles->all(), true), fn ($admins) => $admins->take(0))
                ->when(
                    $this->viewerSeesOnlyOwnAssignments($request),
                    fn ($admins) => $admins->where('id', $request->user()->id)
                )
                ->map(fn ($admin) => [
                    'id' => $admin->id,
                    'name' => $admin->name,
                    'email' => $admin->email,
                    'assigned_at' => $admin->pivot?->created_at?->toISOString(),
                ])->values()),
            // Only set for the admin role: "all" or "assigned".
            'admin_scope' => in_array(UserRole::Admin->value, $roles->all(), true) ? $this->admin_scope?->value : null,
            // Present only on GET /admin/users/{id}/assigned-members.
            'assignment' => $this->when($this->resource->getAttribute('assignment') !== null, fn () => $this->resource->getAttribute('assignment')),

            'registered_at' => $this->created_at?->toISOString(),
            'last_login_at' => $this->last_login_at?->toISOString(),
            'last_active_at' => $this->last_active_at?->toISOString(),
        ];
    }

    /**
     * type: self | admin | super_admin. `user` is null when self registered,
     * or when the admin who added the account has since been deleted.
     */
    private function addedByPayload(): array
    {
        $type = $this->added_by_role ?: 'self';
        $adder = $this->added_by_id ? $this->addedBy : null;

        return [
            'type' => $type,
            'label' => match ($type) {
                UserRole::SuperAdmin->value => 'Added by super admin',
                UserRole::Admin->value => 'Added by admin',
                default => 'Self registered',
            },
            'user' => $adder ? ['id' => $adder->id, 'name' => $adder->name, 'email' => $adder->email] : null,
        ];
    }

    private function viewerSeesOnlyOwnAssignments(Request $request): bool
    {
        $viewer = $request->user();

        return $viewer !== null
            && ! $viewer->isSuperAdmin()
            && $viewer->admin_scope === AdminScope::Assigned;
    }

    private function initials(): string
    {
        $parts = preg_split('/\s+/', trim((string) $this->name)) ?: [];
        $letters = collect($parts)->filter()->take(2)->map(fn ($p) => Str::upper(Str::substr($p, 0, 1)));

        return $letters->implode('') ?: Str::upper(Str::substr((string) $this->email, 0, 1));
    }

    /** @param  list<string>  $roles */
    private function primaryRole(array $roles): ?string
    {
        foreach (UserRole::values() as $role) { // ordered most → least privileged
            if (in_array($role, $roles, true)) {
                return $role;
            }
        }

        return $roles[0] ?? null;
    }
}
