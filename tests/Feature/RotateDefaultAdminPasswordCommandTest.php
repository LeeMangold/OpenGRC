<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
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

    public function test_access_gained_with_the_default_password_is_revoked(): void
    {
        config(['session.driver' => 'database']);
        $user = $this->userWithPassword('admin123');
        $other = $this->userWithPassword('a-password-nobody-published');

        foreach ([$user, $other] as $account) {
            $account->createToken('api');
            $this->oauthTokens($account);
            $this->databaseSession($account);
        }

        Artisan::call('opengrc:rotate-default-admin-password');

        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame([true, true], $this->oauthRevocations($user));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());

        $this->assertSame(1, $other->tokens()->count());
        $this->assertSame([false, false], $this->oauthRevocations($other));
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count());
    }

    public function test_rotates_without_the_passport_tables(): void
    {
        $user = $this->userWithPassword('admin123');
        Schema::drop('oauth_refresh_tokens');
        Schema::drop('oauth_access_tokens');

        $this->artisan('opengrc:rotate-default-admin-password')->assertSuccessful();

        $this->assertFalse(Hash::check('admin123', $user->fresh()->password));
    }

    public function test_account_another_replica_just_rotated_is_not_rotated_again(): void
    {
        $user = $this->userWithPassword('admin123');
        $otherReplicasHash = Hash::make('printed-by-the-other-replica');

        // The other replica saves right after this one has read the default hash.
        $raced = false;
        User::retrieved(function (User $retrieved) use ($user, $otherReplicasHash, &$raced): void {
            if (! $raced && $retrieved->is($user)) {
                $raced = true;
                DB::table('users')->where('id', $user->id)->update(['password' => $otherReplicasHash]);
            }
        });

        Artisan::call('opengrc:rotate-default-admin-password');

        $this->assertTrue($raced);
        $this->assertSame('', trim(Artisan::output()));
        $this->assertSame($otherReplicasHash, DB::table('users')->where('id', $user->id)->value('password'));
    }

    public function test_a_failed_revocation_leaves_the_account_for_the_next_start(): void
    {
        config(['session.driver' => 'database', 'session.table' => 'no_such_table']);
        $user = $this->userWithPassword('admin123');

        try {
            Artisan::call('opengrc:rotate-default-admin-password');
            $this->fail('The revocation did not fail.');
        } catch (QueryException) {
            // expected
        }

        $this->assertTrue(Hash::check('admin123', $user->fresh()->password));

        config(['session.table' => 'sessions']);
        $this->artisan('opengrc:rotate-default-admin-password')->assertSuccessful();

        $this->assertFalse(Hash::check('admin123', $user->fresh()->password));
    }

    private function oauthTokens(User $user): void
    {
        DB::table('oauth_access_tokens')->insert([
            'id' => "access-{$user->id}",
            'user_id' => $user->id,
            'client_id' => (string) Str::uuid(),
            'revoked' => false,
        ]);
        DB::table('oauth_refresh_tokens')->insert([
            'id' => "refresh-{$user->id}",
            'access_token_id' => "access-{$user->id}",
            'revoked' => false,
        ]);
    }

    /**
     * @return array{bool, bool}
     */
    private function oauthRevocations(User $user): array
    {
        return [
            (bool) DB::table('oauth_access_tokens')->where('id', "access-{$user->id}")->value('revoked'),
            (bool) DB::table('oauth_refresh_tokens')->where('id', "refresh-{$user->id}")->value('revoked'),
        ];
    }

    private function databaseSession(User $user): void
    {
        DB::table('sessions')->insert([
            'id' => Str::random(40),
            'user_id' => $user->id,
            'payload' => '',
            'last_activity' => now()->timestamp,
        ]);
    }

    public function test_nothing_changes_when_the_new_password_could_not_be_shown(): void
    {
        $user = User::factory()->create(['password' => Hash::make('admin123')]);

        $this->artisan('opengrc:rotate-default-admin-password --quiet')->assertFailed();
        $this->assertTrue(Hash::check('admin123', $user->fresh()->password));

        $this->artisan('opengrc:rotate-default-admin-password')->assertSuccessful();
        $this->assertFalse(Hash::check('admin123', $user->fresh()->password));
    }
}
