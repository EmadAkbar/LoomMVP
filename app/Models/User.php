<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Mail\PasswordResetMail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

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
        ];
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
