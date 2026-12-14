<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RotateDefaultAdminPasswordCommandTest extends TestCase
{
    use RefreshDatabase;

    private function userWithPassword(string $password, bool $trashed = false): User
    {
        $user = User::factory()->create([
            'password' => Hash::make($password),
            'password_reset_required' => false,
        ]);

        if ($trashed) {
            $user->delete();
        }

        return $user;
    }

    public function test_accounts_on_a_published_default_get_a_new_password_they_must_change(): void
    {
        $compose = $this->userWithPassword('admin123');
        $example = $this->userWithPassword('secure-admin-password', trashed: true);

        $exitCode = Artisan::call('opengrc:rotate-default-admin-password');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('still used a published default password', $output);

        foreach ([$compose, $example] as $user) {
            $user = User::withTrashed()->findOrFail($user->id);

            $this->assertTrue((bool) $user->password_reset_required);
            $this->assertFalse(Hash::check('admin123', $user->password));
            $this->assertFalse(Hash::check('secure-admin-password', $user->password));

            // The printed password is the one now stored for this account.
            $pattern = '/Email:\s+'.preg_quote($user->email, '/').'\s+Password:\s+([0-9a-f]{24})/';
            $this->assertSame(1, preg_match($pattern, $output, $match), "No new password printed for {$user->email}.");
            $this->assertTrue(Hash::check($match[1], $user->password));
        }
    }

    public function test_accounts_with_other_passwords_are_left_alone(): void
    {
        $user = $this->userWithPassword('a-password-nobody-published');
        $columns = ['password', 'password_reset_required', 'remember_token', 'updated_at'];
        $before = Arr::only($user->fresh()->getRawOriginal(), $columns);

        $this->userWithPassword('admin123');

        Artisan::call('opengrc:rotate-default-admin-password');

        $this->assertSame($before, Arr::only($user->fresh()->getRawOriginal(), $columns));
        $this->assertStringNotContainsString($user->email, Artisan::output());
    }

    public function test_prints_nothing_and_changes_nothing_when_no_account_matches(): void
    {
        $user = $this->userWithPassword('a-password-nobody-published');
        $hash = $user->fresh()->password;

        $exitCode = Artisan::call('opengrc:rotate-default-admin-password');

        $this->assertSame(0, $exitCode);
        $this->assertSame('', trim(Artisan::output()));
        $this->assertSame($hash, $user->fresh()->password);
        $this->assertFalse((bool) $user->fresh()->password_reset_required);
    }

    public function test_a_completed_pass_is_not_repeated(): void
    {
        $this->artisan('opengrc:rotate-default-admin-password')->assertSuccessful();

        $user = $this->userWithPassword('admin123');
        $hash = $user->getRawOriginal('password');

        $this->artisan('opengrc:rotate-default-admin-password')->assertSuccessful();

        $this->assertSame($hash, $user->fresh()->getRawOriginal('password'));
    }
}
