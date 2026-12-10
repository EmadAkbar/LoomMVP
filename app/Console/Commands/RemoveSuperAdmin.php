<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Console\Command;

/**
 * Demote one or more super admins to admin (default) or member.
 * The account, its videos and any stored admin assignments are kept.
 *
 *   php artisan admin:remove-super "a@example.com,b@example.com"
 *   php artisan admin:remove-super "a@example.com" --to=member
 */
class RemoveSuperAdmin extends Command
{
    protected $signature = 'admin:remove-super
        {emails : Comma separated email addresses}
        {--to=admin : The role they get instead: admin or member}';

    protected $description = 'Remove the super admin role from the given comma separated emails';

    public function handle(AuditLogger $audit): int
    {
        $to = strtolower((string) $this->option('to'));

        if (! in_array($to, [UserRole::Admin->value, UserRole::Member->value], true)) {
            $this->error('--to must be "admin" or "member".');

            return self::FAILURE;
        }

        $emails = collect(explode(',', (string) $this->argument('emails')))
            ->map(fn (string $e) => strtolower(trim($e)))
            ->filter()
            ->unique()
            ->values();

        if ($emails->isEmpty()) {
            $this->error('Give at least one email, e.g. php artisan admin:remove-super "a@example.com"');

            return self::FAILURE;
        }

        $envEmail = strtolower(trim((string) config('loom.super_admin.email')));
        $failed = 0;

        foreach ($emails as $email) {
            $user = User::query()->where('email', $email)->first();

            if (! $user) {
                $this->error("{$email}: no account with this email.");
                $failed++;

                continue;
            }

            if (! $user->isSuperAdmin()) {
                $this->line("{$email}: is not a super admin, nothing changed.");

                continue;
            }

            // Checked per email, so removing several at once can never leave zero.
            if (User::role(UserRole::SuperAdmin->value)->whereKeyNot($user->id)->doesntExist()) {
                $this->error("{$email}: is the last super admin and cannot be removed. Add another one first with admin:make-super.");
                $failed++;

                continue;
            }

            $user->syncRoles([$to]);

            $audit->log(null, 'user.removed_super_admin', $user, ['via' => 'console', 'new_role' => $to]);

            $this->info("{$email}: is no longer a super admin (now {$to}).");

            if ($email === $envEmail) {
                $this->warn('  This is SUPER_ADMIN_EMAIL in .env: running db:seed will make it super admin again. Change or clear it in .env.');
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
