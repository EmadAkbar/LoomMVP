<?php

namespace App\Services\Admin;

use App\Enums\AdminScope;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Enums\VideoStatus;
use App\Models\User;
use App\Models\Video;
use App\Models\VideoComment;
use App\Models\VideoFavorite;
use App\Models\VideoView;
use App\Services\AuditLogger;
use App\Services\Video\VideoService;
use App\Services\Video\VideoViewService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AdminUserService
{
    /** Columns the users table may be sorted by → SQL expression. */
    private const SORTABLE = [
        'name' => 'name',
        'email' => 'email',
        'registered_at' => 'created_at',
        'last_active_at' => 'last_active_at',
        'last_login_at' => 'last_login_at',
        'videos_count' => 'videos_count',
        'total_views' => 'video_views_count',
    ];

    public function __construct(
        private readonly VideoService $videoService,
        private readonly VideoViewService $videoViewService,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * withSum / loadSum argument for a user's storage_bytes. Uses the same
     * rule as the library's storage_overview (Video::countsTowardStorage).
     */
    public static function storageSum(): array
    {
        return ['videos' => fn ($q) => $q->countsTowardStorage()];
    }

    /**
     * Relations every AdminUserResource row needs. Eager loaded, so a page of
     * rows costs one query per relation rather than one per row.
     */
    public static function rowRelations(): array
    {
        return [
            'roles:id,name',
            'addedBy:id,name,email',
            // admin_member also has an `id`, so the columns must be qualified.
            'activeAssignedAdmins' => fn ($q) => $q->select('users.id', 'users.name', 'users.email')->orderBy('users.name'),
        ];
    }

    // ---------------------------------------------------------------------
    // Visibility: the single rule every admin read and write goes through
    // ---------------------------------------------------------------------

    /**
     * Users the actor may see in the admin console.
     *
     * super_admin              everyone
     * admin, scope "all"       everyone except the super admin
     * admin, scope "assigned"  themselves + members they added + members assigned to them
     *
     * "Members" means users who currently hold the member role: an assigned
     * member who was promoted to admin drops out of the scope until demoted again.
     */
    public function visibleUsers(User $actor): Builder
    {
        $query = User::query();

        if ($actor->isSuperAdmin()) {
            return $query;
        }

        $query->whereDoesntHave('roles', fn (Builder $q) => $q->where('name', UserRole::SuperAdmin->value));

        if ($actor->admin_scope === AdminScope::Assigned) {
            $query->where(fn (Builder $q) => $q
                ->whereKey($actor->id)
                ->orWhere(fn (Builder $q) => $q
                    ->whereHas('roles', fn (Builder $r) => $r->where('name', UserRole::Member->value))
                    ->where(fn (Builder $q) => $q
                        ->where('added_by_id', $actor->id)
                        ->orWhereIn('users.id', DB::table('admin_member')->select('member_id')->where('admin_id', $actor->id)))));
        }

        return $query;
    }

    /** Videos whose owner the actor may see. */
    public function visibleVideos(User $actor, bool $withTrashed = false): Builder
    {
        $query = $withTrashed ? Video::withTrashed() : Video::query();

        if ($actor->isSuperAdmin()) {
            return $query;
        }

        return $query->whereIn('user_id', $this->visibleUsers($actor)->select('users.id'));
    }

    public function ensureCanView(User $actor, User $target): void
    {
        if (! $this->visibleUsers($actor)->whereKey($target->id)->exists()) {
            throw new AuthorizationException('You do not have access to this user.');
        }
    }

    public function ensureCanViewVideo(User $actor, Video $video): void
    {
        if (! $this->visibleVideos($actor, withTrashed: true)->whereKey($video->id)->exists()) {
            throw new AuthorizationException('You do not have access to this video.');
        }
    }

    /**
     * Admins manage members they can see; only super admins manage other admins.
     * Nobody manages themselves through the admin console.
     */
    public function ensureCanManage(User $actor, User $target, bool $allowSelf = false): void
    {
        if (! $allowSelf && $actor->is($target)) {
            throw new AuthorizationException('You cannot perform this action on your own account.');
        }

        $this->ensureCanView($actor, $target);

        if ($target->isAdmin() && ! $actor->isSuperAdmin() && ! $actor->is($target)) {
            throw new AuthorizationException('Only a super admin can manage admin accounts.');
        }
    }

    // ---------------------------------------------------------------------
    // Reads
    // ---------------------------------------------------------------------

    /**
     * @param  array{search?:string, role?:string, status?:string, sort?:string, direction?:string, per_page?:int}  $filters
     */
    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $sort = self::SORTABLE[$filters['sort'] ?? 'registered_at'] ?? 'created_at';
        $direction = ($filters['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));

        return $this->filteredQuery($actor, $filters)
            ->with(self::rowRelations())
            ->withCount(['videos', 'videoViews'])
            ->withSum(self::storageSum(), 'size_bytes')
            ->orderBy($sort, $direction)
            ->orderBy('id', $direction)
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Counts for the tabs above the table (All / Admins / Members / Suspended).
     * Search applies to the counts so "x of y showing" stays consistent.
     */
    public function tabCounts(User $actor, array $filters): array
    {
        $base = $this->filteredQuery($actor, ['search' => $filters['search'] ?? '']);

        return [
            'all' => (clone $base)->count(),
            'super_admins' => (clone $base)->role(UserRole::SuperAdmin->value)->count(),
            'admins' => (clone $base)->role(UserRole::adminRoles())->count(),
            'members' => (clone $base)->role(UserRole::Member->value)->count(),
            'active' => (clone $base)->where('status', UserStatus::Active->value)->count(),
            'suspended' => (clone $base)->where('status', UserStatus::Suspended->value)->count(),
            'self_registered' => (clone $base)->whereNull('added_by_role')->count(),
            'added_by_admins' => (clone $base)->whereNotNull('added_by_role')->count(),
        ];
    }

    /**
     * Everything the single-user admin page needs, in one payload.
     */
    public function details(User $user, ?User $viewer = null): array
    {
        $user->loadMissing([...self::rowRelations(), 'emailVerifiedBy:id,name,email']);
        $user->loadCount(['videos', 'videoViews'])->loadSum(self::storageSum(), 'size_bytes');

        $videoIds = Video::withTrashed()->where('user_id', $user->id)->pluck('id');
        $liveVideos = Video::query()->where('user_id', $user->id);
        $views = VideoView::query()->whereIn('video_id', (clone $liveVideos)->select('id'));

        $byStatus = (clone $liveVideos)->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')->pluck('total', 'status');
        $byPrivacy = (clone $liveVideos)->select('privacy', DB::raw('count(*) as total'))
            ->groupBy('privacy')->pluck('total', 'privacy');

        $latestToken = $user->tokens()->latest('last_used_at')->first();

        return [
            'account' => [
                'registered_at' => $user->created_at?->toISOString(),
                'days_since_registration' => (int) $user->created_at?->diffInDays(now()),
                'email_verified_at' => $user->email_verified_at?->toISOString(),
                'email_verified_by' => $user->emailVerifiedBy
                    ? ['id' => $user->emailVerifiedBy->id, 'name' => $user->emailVerifiedBy->name, 'email' => $user->emailVerifiedBy->email]
                    : null,
                'last_login_at' => $user->last_login_at?->toISOString(),
                'last_login_ip' => $user->last_login_ip,
                'last_active_at' => $user->last_active_at?->toISOString(),
                'password_changed_at' => $user->password_changed_at?->toISOString(),
                'suspended_at' => $user->suspended_at?->toISOString(),
                'suspension_reason' => $user->suspension_reason,
                'active_sessions' => $user->tokens()->count(),
                'last_token_used_at' => $latestToken?->last_used_at?->toISOString(),
                'permissions' => $user->getAllPermissions()->pluck('name')->values(),
            ],
            'management' => $this->managementInfo($user, $viewer),
            'stats' => [
                'videos' => [
                    'total' => (int) $user->videos_count,
                    'deleted' => Video::onlyTrashed()->where('user_id', $user->id)->count(),
                    'by_status' => collect(VideoStatus::cases())
                        ->mapWithKeys(fn ($s) => [$s->value => (int) ($byStatus[$s->value] ?? 0)]),
                    'by_privacy' => $byPrivacy->map(fn ($n) => (int) $n),
                    'total_duration_seconds' => (int) (clone $liveVideos)->sum('duration_seconds'),
                    'storage_bytes' => (int) ($user->videos_sum_size_bytes ?? 0),
                    'uploaded_last_30_days' => (clone $liveVideos)->where('created_at', '>=', now()->subDays(30))->count(),
                    'first_uploaded_at' => $this->iso((clone $liveVideos)->min('created_at')),
                    'last_uploaded_at' => $this->iso((clone $liveVideos)->max('created_at')),
                ],
                'engagement' => [
                    'total_views' => (int) $user->video_views_count,
                    'views_today' => (clone $views)->whereDate('created_at', today())->count(),
                    'views_last_7_days' => (clone $views)->where('created_at', '>=', now()->subDays(7))->count(),
                    'views_last_30_days' => (clone $views)->where('created_at', '>=', now()->subDays(30))->count(),
                    'unique_viewers' => (clone $views)->whereNotNull('viewer_fingerprint')
                        ->distinct()->count('viewer_fingerprint'),
                    'comments_received' => VideoComment::query()->whereIn('video_id', $videoIds)->count(),
                    'comments_written' => $user->comments()->count(),
                    'shares_created' => $user->videoShares()->count(),
                    'favorites_received' => VideoFavorite::query()
                        ->whereIn('video_id', (clone $liveVideos)->select('id'))->count(),
                    'favorites_given' => $user->favoriteVideos()->count(),
                ],
            ],
            'recent_videos' => Video::query()
                ->where('user_id', $user->id)
                ->withCount(['views', 'favoritedBy', 'comments', 'shares'])
                ->withMax('views', 'created_at')
                ->latest()
                ->limit(5)
                ->get(),
        ];
    }

    /**
     * One video for the admin player: playback data, comments, shares and
     * view insights. Never records a view and never sends a notification.
     */
    public function videoDetails(User $actor, Video $video, int $days = 30): array
    {
        $this->ensureCanViewVideo($actor, $video);

        $video->load('user:id,name,email')
            ->loadCount(['views', 'favoritedBy', 'comments', 'shares'])
            ->loadMax('views', 'created_at');

        return [
            'video' => $video,
            'comments' => $video->comments()->with('user:id,name,email')->oldest('timestamp_seconds')->oldest('id')->get(),
            'shares' => $video->shares()->latest()->get(),
            'insights' => $this->videoViewService->insights($video, $days),
        ];
    }

    /**
     * @param  array{search?:string, status?:string, privacy?:string, include_deleted?:bool, per_page?:int, user_id?:int}  $filters
     */
    public function paginateVideos(User $actor, array $filters): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));

        return $this->visibleVideos($actor, (bool) ($filters['include_deleted'] ?? false))
            ->when($filters['user_id'] ?? null, fn (Builder $q, $id) => $q->where('user_id', $id))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('title', 'like', "%{$search}%")
                ->orWhere('description', 'like', "%{$search}%")))
            ->when($filters['status'] ?? null, fn (Builder $q, $s) => $q->where('status', $s))
            ->when($filters['privacy'] ?? null, fn (Builder $q, $p) => $q->where('privacy', $p))
            ->with('user:id,name,email')
            ->withCount(['views', 'favoritedBy', 'comments', 'shares'])
            ->withMax('views', 'created_at')
            ->latest()
            ->paginate($perPage)
            ->withQueryString();
    }

    /** Totals over everything the actor can see. */
    public function platformStats(User $actor): array
    {
        $users = $this->visibleUsers($actor);
        $videos = $this->visibleVideos($actor);
        $videoIds = (clone $videos)->select('id');
        $views = VideoView::query()->whereIn('video_id', $videoIds);

        return [
            'users' => [
                'total' => (clone $users)->count(),
                'admins' => (clone $users)->role(UserRole::adminRoles())->count(),
                'active' => (clone $users)->where('status', UserStatus::Active->value)->count(),
                'suspended' => (clone $users)->where('status', UserStatus::Suspended->value)->count(),
                'new_today' => (clone $users)->whereDate('created_at', today())->count(),
                'new_last_7_days' => (clone $users)->where('created_at', '>=', now()->subDays(7))->count(),
                'new_last_30_days' => (clone $users)->where('created_at', '>=', now()->subDays(30))->count(),
                'active_last_7_days' => (clone $users)->where('last_active_at', '>=', now()->subDays(7))->count(),
            ],
            'videos' => [
                'total' => (clone $videos)->count(),
                'ready' => (clone $videos)->where('status', VideoStatus::Ready->value)->count(),
                'processing' => (clone $videos)->whereIn('status', [VideoStatus::Uploading->value, VideoStatus::Processing->value])->count(),
                'failed' => (clone $videos)->where('status', VideoStatus::Failed->value)->count(),
                'uploaded_last_7_days' => (clone $videos)->where('created_at', '>=', now()->subDays(7))->count(),
                'total_duration_seconds' => (int) (clone $videos)->sum('duration_seconds'),
                'storage_bytes' => (int) (clone $videos)->countsTowardStorage()->sum('size_bytes'),
            ],
            'engagement' => [
                'total_views' => (clone $views)->count(),
                'views_last_7_days' => (clone $views)->where('created_at', '>=', now()->subDays(7))->count(),
                'comments' => VideoComment::query()->whereIn('video_id', $videoIds)->count(),
                'favorites' => VideoFavorite::query()->whereIn('video_id', $videoIds)->count(),
            ],
        ];
    }

    /** Members an admin is responsible for: assigned by the super admin, or added by them. */
    public function membersOfAdmin(User $admin): Collection
    {
        $assigned = $admin->assignedMembers()->pluck('admin_member.created_at', 'users.id');

        return User::query()
            ->where(fn (Builder $q) => $q
                ->whereIn('id', $assigned->keys())
                ->orWhere('added_by_id', $admin->id))
            ->role(UserRole::Member->value)
            ->with(self::rowRelations())
            ->withCount(['videos', 'videoViews'])
            ->withSum(self::storageSum(), 'size_bytes')
            ->orderBy('name')
            ->get()
            ->each(function (User $member) use ($assigned, $admin) {
                $member->setAttribute('assignment', [
                    'assigned' => $assigned->has($member->id),
                    'assigned_at' => $this->iso($assigned->get($member->id)),
                    'added_by_this_admin' => $member->added_by_id === $admin->id,
                ]);
            });
    }

    // ---------------------------------------------------------------------
    // Mutations
    // ---------------------------------------------------------------------

    /**
     * Admins create members; the super admin may also create admins.
     * Without a password the user gets an email to set one.
     *
     * @return array{user: User, password_email_sent: bool}
     */
    public function createUser(User $actor, array $data): array
    {
        $role = UserRole::from($data['role'] ?? UserRole::Member->value);

        if ($role !== UserRole::Member && ! $actor->isSuperAdmin()) {
            throw new AuthorizationException('Only a super admin can create admin accounts.');
        }

        $password = $data['password'] ?? null;

        $user = DB::transaction(function () use ($actor, $data, $role, $password) {
            $user = User::query()->forceCreate([
                'name' => $data['name'],
                'email' => strtolower($data['email']),
                'password' => Hash::make($password ?: Str::password(32)),
                'added_by_id' => $actor->id,
                'added_by_role' => $actor->isSuperAdmin() ? UserRole::SuperAdmin->value : UserRole::Admin->value,
            ]);

            $user->assignRole($role->value);

            return $user;
        });

        $emailSent = false;

        if (! $password) {
            try {
                $emailSent = Password::sendResetLink(['email' => $user->email]) === Password::RESET_LINK_SENT;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return ['user' => $user->refresh(), 'password_email_sent' => $emailSent];
    }

    public function update(User $actor, User $target, array $data): User
    {
        $this->ensureCanManage($actor, $target, allowSelf: true);

        if (array_key_exists('email', $data) && $data['email'] !== $target->email) {
            // A new address has not been verified by anyone yet.
            $data['email_verified_at'] = null;
            $data['email_verified_by_id'] = null;
        }

        $target->forceFill($data)->save();

        return $target->refresh();
    }

    public function assignRole(User $actor, User $target, UserRole $role): User
    {
        $this->ensureCanManage($actor, $target);

        if ($role !== UserRole::Member && ! $actor->isSuperAdmin()) {
            throw new AuthorizationException('Only a super admin can grant admin roles.');
        }

        if ($target->isSuperAdmin() && $role !== UserRole::SuperAdmin) {
            $this->ensureNotLastSuperAdmin($target);
        }

        // Assignments and admin_scope are deliberately kept. While the role does
        // not match they are inactive (see User::activeAssigned*), and switching
        // the role back restores them exactly as they were.
        $target->syncRoles([$role->value]);

        return $target->refresh();
    }

    public function setAdminScope(User $actor, User $target, AdminScope $scope): User
    {
        $this->ensureSuperAdminActingOnAdmin($actor, $target);

        $target->forceFill(['admin_scope' => $scope])->save();

        return $target->refresh();
    }

    /**
     * Replace the set of members assigned to an admin.
     *
     * Only current members are replaced. Stored assignments of users who are
     * not members right now (promoted to admin) are not in the list the client
     * sees, so they are left untouched and return if that user is demoted.
     *
     * @param  list<int>  $memberIds
     */
    public function syncAssignedMembers(User $actor, User $target, array $memberIds): User
    {
        $this->ensureSuperAdminActingOnAdmin($actor, $target);

        $memberIds = array_values(array_unique(array_map('intval', $memberIds)));
        $valid = User::query()->whereIn('id', $memberIds)->role(UserRole::Member->value)->pluck('id')->all();

        if (count($valid) !== count($memberIds)) {
            throw ValidationException::withMessages([
                'member_ids' => ['Only member accounts can be assigned to an admin.'],
            ]);
        }

        DB::transaction(function () use ($actor, $target, $valid) {
            $current = $target->activeAssignedMembers()->pluck('users.id')->all();

            $removed = array_diff($current, $valid);
            if ($removed !== []) {
                $target->assignedMembers()->detach($removed);
            }

            $added = array_diff($valid, $current);
            if ($added !== []) {
                $target->assignedMembers()->syncWithoutDetaching(
                    collect($added)->mapWithKeys(fn ($id) => [$id => ['assigned_by_id' => $actor->id]])->all()
                );
            }
        });

        return $target->refresh();
    }

    /**
     * Super admin marks the email as verified. Returns false (and changes
     * nothing) when it already is.
     */
    public function verifyEmail(User $actor, User $target): bool
    {
        $this->ensureCanManage($actor, $target, allowSelf: true);

        if ($target->email_verified_at !== null) {
            return false;
        }

        $target->forceFill([
            'email_verified_at' => now(),
            'email_verified_by_id' => $actor->id,
        ])->save();

        $this->audit->log($actor, AuditLogger::USER_EMAIL_VERIFIED, $target, ['email' => $target->email]);

        return true;
    }

    /** Undoes verifyEmail(). Returns false (and changes nothing) when not verified. */
    public function unverifyEmail(User $actor, User $target): bool
    {
        $this->ensureCanManage($actor, $target, allowSelf: true);

        if ($target->email_verified_at === null) {
            return false;
        }

        $previous = [
            'email' => $target->email,
            'verified_at' => $target->email_verified_at->toISOString(),
            'verified_by_id' => $target->email_verified_by_id,
        ];

        $target->forceFill(['email_verified_at' => null, 'email_verified_by_id' => null])->save();

        $this->audit->log($actor, AuditLogger::USER_EMAIL_UNVERIFIED, $target, $previous);

        return true;
    }

    public function suspend(User $actor, User $target, ?string $reason): User
    {
        $this->ensureCanManage($actor, $target);

        if ($target->isSuperAdmin()) {
            $this->ensureNotLastSuperAdmin($target);
        }

        $target->forceFill([
            'status' => UserStatus::Suspended,
            'suspended_at' => now(),
            'suspension_reason' => $reason,
        ])->save();

        // Log them out everywhere immediately.
        $target->tokens()->delete();

        return $target->refresh();
    }

    public function activate(User $actor, User $target): User
    {
        $this->ensureCanManage($actor, $target);

        $target->forceFill([
            'status' => UserStatus::Active,
            'suspended_at' => null,
            'suspension_reason' => null,
        ])->save();

        return $target->refresh();
    }

    public function revokeSessions(User $actor, User $target): int
    {
        $this->ensureCanManage($actor, $target);

        return $target->tokens()->delete();
    }

    /**
     * Deletes the account and its videos, including the Cloudflare Stream assets.
     * A Cloudflare failure is reported but does not block the account deletion.
     */
    public function delete(User $actor, User $target): void
    {
        $this->ensureCanManage($actor, $target);

        if ($target->isSuperAdmin()) {
            $this->ensureNotLastSuperAdmin($target);
        }

        Video::withTrashed()->where('user_id', $target->id)->each(function (Video $video) {
            try {
                $this->videoService->delete($video);
            } catch (Throwable $e) {
                report($e);
            }
        });

        $target->tokens()->delete();
        $target->syncRoles([]);
        $target->delete(); // DB cascades remove video rows, comments, favorites, assignments, etc.
    }

    public function deleteVideo(User $actor, Video $video): void
    {
        $this->ensureCanViewVideo($actor, $video);

        $this->videoService->delete($video);
    }

    // ---------------------------------------------------------------------

    private function filteredQuery(User $actor, array $filters): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $role = $filters['role'] ?? null;
        $status = $filters['status'] ?? null;
        $addedBy = $filters['added_by'] ?? null;

        return $this->visibleUsers($actor)
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")))
            ->when($role === 'admins', fn (Builder $q) => $q->role(UserRole::adminRoles()))
            ->when($role === 'members', fn (Builder $q) => $q->role(UserRole::Member->value))
            ->when(in_array($role, UserRole::values(), true), fn (Builder $q) => $q->role($role))
            ->when($status, fn (Builder $q, $s) => $q->where('status', $s))
            ->when($addedBy === 'self', fn (Builder $q) => $q->whereNull('added_by_role'))
            ->when(in_array($addedBy, [UserRole::Admin->value, UserRole::SuperAdmin->value], true),
                fn (Builder $q) => $q->where('added_by_role', $addedBy));
    }

    private function managementInfo(User $user, ?User $viewer = null): array
    {
        if ($user->hasRole(UserRole::Admin->value)) {
            return [
                'admin_scope' => $user->admin_scope?->value,
                'assigned_members_count' => $user->activeAssignedMembers()->count(),
                'added_members_count' => User::query()->where('added_by_id', $user->id)
                    ->role(UserRole::Member->value)->count(),
            ];
        }

        if ($user->hasRole(UserRole::Member->value)) {
            return [
                // An admin limited to assigned members sees only their own assignment.
                'assigned_admins' => $user->activeAssignedAdmins()
                    ->when($viewer && ! $viewer->isSuperAdmin() && $viewer->admin_scope === AdminScope::Assigned,
                        fn ($q) => $q->where('users.id', $viewer->id))
                    ->get(['users.id', 'users.name', 'users.email'])
                    ->map(fn (User $a) => ['id' => $a->id, 'name' => $a->name, 'email' => $a->email])
                    ->values(),
            ];
        }

        return [];
    }

    private function ensureSuperAdminActingOnAdmin(User $actor, User $target): void
    {
        if (! $actor->isSuperAdmin()) {
            throw new AuthorizationException('Only a super admin can change admin access.');
        }

        if (! $target->hasRole(UserRole::Admin->value)) {
            throw ValidationException::withMessages([
                'user' => ['This setting applies only to admin accounts.'],
            ]);
        }
    }

    private function ensureNotLastSuperAdmin(User $target): void
    {
        $others = User::role(UserRole::SuperAdmin->value)->whereKeyNot($target->id)->count();

        if ($others === 0) {
            throw ValidationException::withMessages([
                'user' => ['The platform must keep at least one super admin.'],
            ]);
        }
    }

    private function iso(mixed $value): ?string
    {
        return $value ? Carbon::parse($value)->toISOString() : null;
    }
}
