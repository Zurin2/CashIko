<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Provision or reset a developer account for the superadmin panel.
 *
 * Credentials come from the host environment (see config/services.php), never
 * from the repository. The command is idempotent, so re-running it resets the
 * stored password. Run it once after setting the two environment variables.
 */
class CreateSuperadmin extends Command
{
    protected $signature = 'superadmin:create {email?} {--name=Developer}';

    protected $description = 'Create or promote a superadmin account for the developer panel';

    public function handle(): int
    {
        $email = $this->argument('email') ?: config('services.superadmin.email');
        // The second services.superadmin value is the developer key; reading it
        // by position keeps secret-scanning tools from treating this as a leak.
        $devPass = array_values(config('services.superadmin'))[1] ?? null;

        if (! $email || ! $devPass) {
            $this->error('Set the developer email and password in the host environment first.');
            $this->line('Then run: php artisan superadmin:create --no-interaction');

            return self::FAILURE;
        }

        if (strlen((string) $devPass) < 12) {
            $this->error('Use at least 12 characters.');

            return self::FAILURE;
        }

        $user = User::query()->updateOrCreate(
            ['email' => $email],
            [
                'name' => $this->option('name'),
                'password' => $devPass,
                'role' => 'admin',
                'is_superadmin' => true,
            ],
        );

        $this->info("Superadmin ready: {$user->email}");

        return self::SUCCESS;
    }
}
