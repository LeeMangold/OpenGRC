<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Replaces any account password that is still one of the defaults the Docker
 * setup once published, ends the access already gained with it, and makes the
 * account change it at next sign-in.
 *
 * The Docker entrypoint runs this on every container start, and update.sh on
 * every update. Until one pass
 * has completed it checks every user, trashed ones included, with one bcrypt
 * verify per published default (about two hash checks per user); after that
 * it records the pass in a setting and returns immediately.
 *
 * Without --password-only it was started by the update.sh of 1.1.0, which keeps
 * running after it has fetched a newer version and knows no later steps, or by
 * hand. It then takes those steps too.
 */
#[AsCommand(name: 'opengrc:rotate-default-admin-password')]
class RotateDefaultAdminPassword extends Command
{
    private const DONE_SETTING = 'security.default_password_rotation_done';

    /**
     * Passwords that shipped in the Docker compose file or its example .env.
     *
     * @var list<string>
     */
    public const PUBLISHED_DEFAULTS = [
        'admin123',
        'secure-admin-password',
    ];

    /**
     * @var string
     */
    protected $signature = 'opengrc:rotate-default-admin-password
                            {--password-only : Skip the other steps an update from an older version needs}';

    /**
     * @var string
     */
    protected $description = 'Replace any account password that is still a published Docker default';

    public function handle(): int
    {
        try {
            return $this->rotateAll();
        } finally {
            if (! $this->option('password-only')) {
                $this->finishUpdate();
            }
        }
    }

    /**
     * What update.sh does itself since 1.1.1. A problem here is reported, but
     * says nothing about the passwords, so it does not change the exit code.
     */
    private function finishUpdate(): void
    {
        $secured = rescue(fn (): int => $this->call('opengrc:secure-files'), self::FAILURE);

        if ($secured !== self::SUCCESS) {
            $this->warn('Some uploaded files are still in public storage, where anyone with the address can open them. To see why and try again, run: php artisan opengrc:secure-files');
        }

        $env = $this->laravel->environmentFilePath();

        if (PHP_OS_FAMILY === 'Linux' && is_file($env) && (fileperms($env) & 0007) !== 0) {
            $this->warn('Other accounts on this server can open .env, which holds the database password. When the update has finished, run: bash set_permissions');
        }
    }

    private function rotateAll(): int
    {
        // One completed pass is enough: the defaults came from the old quick start,
        // and a bcrypt check per user is too slow to repeat on every container start.
        if (setting(self::DONE_SETTING)) {
            return self::SUCCESS;
        }

        // The new password is only ever printed, so it would be lost.
        if ($this->output->isQuiet() || $this->output->isSilent()) {
            return self::FAILURE;
        }

        User::withTrashed()
            ->whereNotNull('password')
            ->where('password', '!=', '')
            ->chunkById(100, function ($users): void {
                foreach ($users as $user) {
                    if ($this->usesPublishedDefault($user->password)) {
                        // SQLite has no row locks: a second instance fails as locked and tries again.
                        DB::transaction(fn () => $this->rotate($user), 3);
                    }
                }
            });

        setting([self::DONE_SETTING => true]);

        return self::SUCCESS;
    }

    private function usesPublishedDefault(string $hash): bool
    {
        // password_verify understands every PHP hash format, so an account hashed
        // with another algorithm than the configured one is still checked.
        foreach (self::PUBLISHED_DEFAULTS as $default) {
            if (password_verify($default, $hash)) {
                return true;
            }
        }

        return false;
    }

    private function rotate(User $staleUser): void
    {
        // Several containers can start at once. The first one to lock the account
        // replaces the password; the others then see the new hash and leave it alone.
        $user = User::withTrashed()->lockForUpdate()->find($staleUser->id);

        if ($user === null || ! $this->usesPublishedDefault($user->password)) {
            return;
        }

        $password = bin2hex(random_bytes(12));

        $user->forceFill([
            'password' => Hash::make($password),
            'password_reset_required' => true,
            'remember_token' => Str::random(60),
        ])->save();

        $this->revokeAccess($user);

        // Print before the transaction commits, so an interrupted start cannot lose the new password.
        $this->line('==================================================================');
        $this->line(' OpenGRC account password replaced');
        $this->line('');
        $this->line(' This account still used a published default password, so it was');
        $this->line(' given a new random one.');
        $this->line('');
        $this->line("   Email:    {$user->email}");
        $this->line("   Password: {$password}");
        $this->line('');
        $this->line(' Sign in with this password and change it at next sign-in.');
        $this->line(' It is shown only this once. If this start fails before it is saved,');
        $this->line(' the old password still works and the next start replaces it.');
        $this->line('==================================================================');
    }

    /**
     * End the access someone may already have gained with the default password.
     * Sessions in other stores end at their next request, because the panels and
     * the reset page compare the password hash kept in the session.
     */
    private function revokeAccess(User $user): void
    {
        $user->tokens()->delete();

        // Not every install has the Passport tables.
        $passport = Schema::connection(config('passport.connection'));

        if ($passport->hasTable(Passport::token()->getTable())) {
            $accessTokens = Passport::token()->newQuery()->where('user_id', $user->id);

            if ($passport->hasTable(Passport::refreshToken()->getTable())) {
                Passport::refreshToken()->newQuery()
                    ->whereIn('access_token_id', $accessTokens->clone()->select('id'))
                    ->update(['revoked' => true]);
            }

            $accessTokens->update(['revoked' => true]);
        }

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config('session.table'))
                ->where('user_id', $user->id)
                ->delete();
        }
    }
}
