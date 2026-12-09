<?php

namespace Tests\Feature;

use App\Mail\PasswordResetMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgot_password_emails_reset_link_pointing_to_frontend(): void
    {
        config(['app.frontend_url' => 'https://app.example.com/']);

        Mail::fake();

        $user = User::factory()->create(['email' => 'owner@example.com']);

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'owner@example.com'])
            ->assertOk()
            ->assertJsonPath('success', true);

        Mail::assertSent(PasswordResetMail::class, function (PasswordResetMail $mail) use ($user) {
            return $mail->hasTo($user->email)
                && str_starts_with($mail->resetUrl, 'https://app.example.com/reset-password?token=')
                && str_contains($mail->resetUrl, 'email=owner%40example.com');
        });

        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'owner@example.com']);
    }

    public function test_forgot_password_for_unknown_email_returns_error_and_sends_nothing(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'No account exists with this email address.']);

        Mail::assertNothingSent();
    }

    public function test_forgot_password_repeated_quickly_is_rejected(): void
    {
        Mail::fake();

        User::factory()->create(['email' => 'owner@example.com']);

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'owner@example.com'])->assertOk();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'owner@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        Mail::assertSent(PasswordResetMail::class, 1);
    }

    public function test_reset_password_for_unknown_email_returns_error(): void
    {
        $this->postJson('/api/v1/auth/reset-password', [
            'token' => 'any-token',
            'email' => 'nobody@example.com',
            'password' => 'new-secret-123',
            'password_confirmation' => 'new-secret-123',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'No account exists with this email address.']);
    }

    public function test_forgot_password_requires_valid_email(): void
    {
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'not-an-email'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_reset_password_with_valid_token_changes_password_and_revokes_tokens(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $user->createToken('old-device');
        $token = Password::createToken($user);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => 'owner@example.com',
            'password' => 'new-secret-123',
            'password_confirmation' => 'new-secret-123',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertTrue(Hash::check('new-secret-123', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'owner@example.com']);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@example.com',
            'password' => 'new-secret-123',
        ])->assertOk();
    }

    public function test_reset_password_rejects_invalid_token(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $originalHash = $user->password;

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => 'wrong-token',
            'email' => 'owner@example.com',
            'password' => 'new-secret-123',
            'password_confirmation' => 'new-secret-123',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertSame($originalHash, $user->fresh()->password);
    }

    public function test_reset_password_requires_matching_confirmation(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => Password::createToken($user),
            'email' => $user->email,
            'password' => 'new-secret-123',
            'password_confirmation' => 'different-123',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    public function test_password_reset_email_renders(): void
    {
        $user = User::factory()->make(['name' => 'Ayesha']);

        $html = (new PasswordResetMail($user, 'https://app.example.com/reset-password?token=abc', 60))->render();

        $this->assertStringContainsString('Reset your password', $html);
        $this->assertStringContainsString('Hi Ayesha', $html);
        $this->assertStringContainsString('https://app.example.com/reset-password?token=abc', $html);
        $this->assertStringContainsString('In 60 minutes', $html);
    }
}
