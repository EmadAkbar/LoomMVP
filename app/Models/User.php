<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\AdminScope;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Mail\PasswordResetMail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable;

    /** Mirrors the column default so freshly created models report it too. */
    protected $attributes = [
        'status' => 'active',
        'admin_scope' => 'all',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'status' => UserStatus::class,
            'suspended_at' => 'datetime',
            'last_login_at' => 'datetime',
            'last_active_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'admin_scope' => AdminScope::class,
        ];
    }

    /** The admin / super admin who created this account; null when self registered. */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by_id');
    }

    /** The super admin who manually verified this email; null otherwise. */
    public function emailVerifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'email_verified_by_id');
    }

    /*
     * Assignments are kept across role changes: demoting an admin, or promoting
     * an assigned member, leaves the admin_member rows in place so they come
     * back when the role does. The raw relations below return every stored row;
     * the "active" ones return only rows whose roles currently apply, and are
     * what every read should use.
     */

    /** For an admin: every member ever assigned to them (stored rows). */
    public function assignedMembers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'admin_member', 'admin_id', 'member_id')
            ->withPivot('assigned_by_id')
            ->withTimestamps();
    }

    /** For a member: every admin they were assigned to (stored rows). */
    public function assignedAdmins(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'admin_member', 'member_id', 'admin_id')
            ->withTimestamps();
    }

    /** Assigned members who currently have the member role. */
    public function activeAssignedMembers(): BelongsToMany
    {
        return $this->assignedMembers()->whereHas('roles', fn ($q) => $q->where('name', UserRole::Member->value));
    }

    /** Assigned admins who currently have the admin role. */
    public function activeAssignedAdmins(): BelongsToMany
    {
        return $this->assignedAdmins()->whereHas('roles', fn ($q) => $q->where('name', UserRole::Admin->value));
    }

    public function videos(): HasMany
    {
        return $this->hasMany(Video::class);
    }

    /** Views on videos this user uploaded. */
    public function videoViews(): HasManyThrough
    {
        return $this->hasManyThrough(VideoView::class, Video::class);
    }

    /** Comments left (by anyone) on videos this user uploaded. */
    public function receivedComments(): HasManyThrough
    {
        return $this->hasManyThrough(VideoComment::class, Video::class);
    }

    /** Share links created for videos this user uploaded. */
    public function videoShares(): HasManyThrough
    {
        return $this->hasManyThrough(VideoShare::class, Video::class);
    }

    /** Comments this user wrote while logged in. */
    public function comments(): HasMany
    {
        return $this->hasMany(VideoComment::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(UserRole::SuperAdmin->value);
    }

    public function isAdmin(): bool
    {
        return $this->hasAnyRole(UserRole::adminRoles());
    }

    public function isSuspended(): bool
    {
        return $this->status === UserStatus::Suspended;
    }

    /**
     * Send our branded reset email; the link opens the SPA's reset page.
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $resetUrl = rtrim((string) config('app.frontend_url'), '/')
            . '/' . ltrim((string) config('loom.password_reset_path', '/reset-password'), '/')
            . '?' . http_build_query(['token' => $token, 'email' => $this->email]);

        $expiresInMinutes = (int) config('auth.passwords.' . config('auth.defaults.passwords') . '.expire', 60);

        Mail::to($this->email)->send(new PasswordResetMail($this, $resetUrl, $expiresInMinutes));
    }

    public function favoriteVideos(): BelongsToMany
    {
        return $this->belongsToMany(Video::class, 'video_favorites')
            ->withTimestamps();
    }
}
