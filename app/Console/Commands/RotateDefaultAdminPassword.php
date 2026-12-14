<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Replaces any account password that is still one of the defaults the Docker
 * setup once published, and makes the account change it at next sign-in.
 *
 * The Docker entrypoint runs this on every container start. Until one pass
 * has completed it checks every user, trashed ones included, with one bcrypt
 * verify per published default (about two hash checks per user); after that
 * it records the pass in a setting and returns immediately.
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
    protected $signature = 'opengrc:rotate-default-admin-password';

    /**
     * @var string
     */
    protected $description = 'Replace any account password that is still a published Docker default';

    public function handle(): int
    {
        // One completed pass is enough: the defaults came from the old quick start,
        // and a bcrypt check per user is too slow to repeat on every container start.
        if (setting(self::DONE_SETTING)) {
            return self::SUCCESS;
        }

        User::withTrashed()
            ->whereNotNull('password')
            ->where('password', '!=', '')
            ->chunkById(100, function ($users): void {
                foreach ($users as $user) {
                    if ($this->usesPublishedDefault($user->password)) {
                        $this->rotate($user);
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

    private function rotate(User $user): void
    {
        $password = bin2hex(random_bytes(12));

        // Print before saving, so an interrupted start cannot lose the new password.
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

        $user->forceFill([
            'password' => Hash::make($password),
            'password_reset_required' => true,
            'remember_token' => Str::random(60),
        ])->save();
    }
}
