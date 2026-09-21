<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Throwable;

class ResendEmailVerification extends Command
{
    /**
     * Usage:
     *   php artisan users:resend-verification                 # all unverified users
     *   php artisan users:resend-verification user@shop.com   # a single user
     *   php artisan users:resend-verification --dry-run       # preview only, sends nothing
     */
    protected $signature = 'users:resend-verification
                            {email? : Only send to this address}
                            {--dry-run : List who would be emailed without sending}';

    protected $description = 'Resend the email verification link to users who registered but have not verified yet';

    public function handle(): int
    {
        $email = $this->argument('email');
        $dryRun = (bool) $this->option('dry-run');

        $query = User::whereNull('email_verified_at');

        if ($email) {
            $user = User::where('email', $email)->first();

            if (!$user) {
                $this->error("No user found with email: {$email}");
                return self::FAILURE;
            }
            if ($user->hasVerifiedEmail()) {
                $this->warn("{$email} is already verified — nothing to send.");
                return self::SUCCESS;
            }

            $query->whereKey($user->id);
        }

        $users = $query->orderBy('id')->get();

        if ($users->isEmpty()) {
            $this->info('No unverified users found.');
            return self::SUCCESS;
        }

        $this->info(($dryRun ? '[DRY RUN] ' : '') . "Found {$users->count()} unverified user(s).");

        $sent = 0;
        $failed = 0;

        foreach ($users as $user) {
            if ($dryRun) {
                $this->line("  would send → {$user->email}");
                continue;
            }

            try {
                $user->sendEmailVerificationNotification();
                $sent++;
                $this->line("  sent → {$user->email}");
            } catch (Throwable $e) {
                $failed++;
                $this->error("  FAILED → {$user->email}: {$e->getMessage()}");
            }
        }

        if ($dryRun) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->info("Done. Sent: {$sent}" . ($failed ? ", Failed: {$failed}" : ''));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
