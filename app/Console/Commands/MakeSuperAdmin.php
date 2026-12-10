<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\AuditLogger;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Promote one or more accounts to super admin. Other super admins are left as they are.
 *
 *   php artisan admin:make-super "a@example.com,b@example.com"
 *   php artisan admin:make-super "new@example.com" --create
 */
class MakeSuperAdmin extends Command
{
    protected $signature = 'admin:make-super
        {emails : Comma separated email addresses}
        {--create : Create accounts that do not exist yet (a password is generated and printed)}';

    protected $description = 'Make the given comma separated emails super admins';

    public function handle(AuditLogger $audit): int
    {
        $emails = collect(explode(',', (string) $this->argument('emails')))
            ->map(fn (string $e) => strtolower(trim($e)))
            ->filter()
            ->unique()
            ->values();

        if ($emails->isEmpty()) {
            $this->error('Give at least one email, e.g. php artisan admin:make-super "a@example.com,b@example.com"');

            return self::FAILURE;
        }

        // Make sure the roles exist (fresh databases).
        (new RolesAndPermissionsSeeder)->run();

        $failed = 0;

        foreach ($emails as $email) {
            if (Validator::make(['email' => $email], ['email' => 'email'])->fails()) {
                $this->error("{$email}: not a valid email, skipped.");
                $failed++;

                continue;
            }

            $user = User::query()->where('email', $email)->first();

            if (! $user) {
                if (! $this->option('create')) {
                    $this->error("{$email}: no account with this email. Register it first, or rerun with --create.");
                    $failed++;

                    continue;
                }

                $password = Str::password(16);
                $user = User::query()->forceCreate([
                    'name' => Str::of($email)->before('@')->replace(['.', '_', '-'], ' ')->title()->toString(),
                    'email' => $email,
                    'password' => Hash::make($password),
                    'email_verified_at' => now(),
                ]);

                $this->info("{$email}: account created. Password: {$password}");
                $this->warn('  Log in and change it with PUT /api/v1/auth/password.');
            }

            if ($user->isSuperAdmin()) {
                $this->line("{$email}: already a super admin.");

                continue;
            }

            $previous = $user->getRoleNames()->values()->all();

            // Admin assignments and scope stay stored, as with role changes in the console.
            $user->syncRoles([UserRole::SuperAdmin->value]);

            $audit->log(null, 'user.made_super_admin', $user, ['via' => 'console', 'previous_roles' => $previous]);

            $this->info("{$email}: is now a super admin.");

            if ($user->isSuspended()) {
                $this->warn('  This account is suspended and cannot log in until it is activated.');
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
