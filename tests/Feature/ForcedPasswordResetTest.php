<?php

namespace Tests\Feature;

use App\Console\Commands\RotateDefaultAdminPassword;
use App\Filament\Admin\Resources\UserResource;
use App\Models\Asset;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Jeffgreco13\FilamentBreezy\Models\BreezySession;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * A user flagged with password_reset_required must change the password
 * before using either panel, through page loads and Livewire requests alike.
 */
class ForcedPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    private function user(bool $mustReset): User
    {
        return User::factory()->create(['password_reset_required' => $mustReset]);
    }

    /** Like a real sign-in, actingAs() plus the password hash the guard records in the session. */
    public function actingAs(Authenticatable $user, $guard = null)
    {
        return parent::actingAs($user, $guard)
            ->withSession(['password_hash_web' => Auth::guard('web')->hashPasswordForCookie($user->getAuthPassword())]);
    }

    public function test_session_without_a_recorded_password_cannot_reach_the_reset_page(): void
    {
        parent::actingAs($this->user(true));

        $this->get(route('password-reset-page'))->assertRedirect(route('filament.app.auth.login'));
        $this->assertGuest();
    }

    public function test_session_from_before_the_reset_cannot_download_private_files(): void
    {
        Storage::fake('private');
        Storage::disk('private')->put('evidence.txt', 'secret');
        Asset::create(['name' => 'Laptop', 'asset_tag' => 'A-1', 'image_url' => 'evidence.txt']);
        $user = $this->user(false);
        $user->givePermissionTo(Permission::findOrCreate('Read Assets', 'web'));
        $user->forceFill(['password' => Hash::make('old-password')])->save();
        $this->signIn($user, 'old-password');
        $this->get('/app/priv-storage/evidence.txt')->assertOk();

        $user->forceFill(['password' => Hash::make('chosen-by-the-admin')])->save();
        $this->startNextRequest();

        $this->get('/app/priv-storage/evidence.txt')->assertRedirect(route('filament.app.auth.login'));
        $this->assertGuest();
    }

    public function test_flagged_user_is_sent_to_the_reset_page_from_the_app_panel(): void
    {
        $this->actingAs($this->user(true))
            ->get('/app/dashboard')
            ->assertRedirect(route('password-reset-page'));
    }

    public function test_flagged_user_is_sent_to_the_reset_page_from_the_admin_panel(): void
    {
        $this->actingAs($this->user(true))
            ->get('/admin')
            ->assertRedirect(route('password-reset-page'));
    }

    public function test_unflagged_user_reaches_the_dashboard(): void
    {
        $this->actingAs($this->user(false))
            ->get('/app/dashboard')
            ->assertOk();
    }

    public function test_reset_page_loads_for_a_flagged_user(): void
    {
        $this->actingAs($this->user(true))
            ->get(route('password-reset-page'))
            ->assertOk()
            ->assertSee('You must change your password before proceeding.');
    }

    public function test_flagged_user_can_change_the_password_through_the_reset_page(): void
    {
        $user = $this->user(true);
        $this->actingAs($user);

        $snapshot = $this->firstSnapshot($this->get(route('password-reset-page')));

        $this->livewireUpdate($snapshot, [
            'data.password' => 'a-brand-new-password',
            'data.password_confirmation' => 'a-brand-new-password',
        ], [['path' => '', 'method' => 'create', 'params' => []]])->assertOk();

        $user->refresh();
        $this->assertFalse((bool) $user->password_reset_required);
        $this->assertTrue(Hash::check('a-brand-new-password', $user->password));
    }

    public function test_flagged_user_can_sign_out(): void
    {
        $this->actingAs($this->user(true))
            ->post('/app/logout')
            ->assertRedirect();

        $this->assertGuest();
    }

    public function test_unflagged_user_can_call_a_panel_component(): void
    {
        $this->actingAs($this->user(false));

        $snapshot = $this->firstSnapshot($this->get('/app/dashboard'));

        $this->livewireUpdate($snapshot)
            ->assertOk()
            ->assertJsonStructure(['components']);
    }

    public function test_flagged_user_cannot_call_a_panel_component(): void
    {
        $user = $this->user(false);
        $this->actingAs($user);

        // Render the dashboard while allowed, then flag the user, as an admin's
        // "force password reset" does to a user who is already signed in.
        $snapshot = $this->firstSnapshot($this->get('/app/dashboard'));
        $user->forceFill(['password_reset_required' => true])->save();

        $this->livewireUpdate($snapshot)
            ->assertRedirect(route('password-reset-page'));
    }

    public function test_admin_forced_reset_takes_effect_on_the_next_request(): void
    {
        Mail::fake();
        setting(['general.url' => 'https://opengrc.test']); // used by the reset mail
        $user = $this->user(false);

        $this->actingAs($user)->get('/app/dashboard')->assertOk();

        UserResource::resetPasswordAction($user);

        // The new password ends the old session, so sign in again with it.
        $this->flushSession();
        $this->actingAs($user->fresh())
            ->get('/app/dashboard')
            ->assertRedirect(route('password-reset-page'));
    }

    public function test_session_from_before_a_password_change_is_signed_out_of_the_reset_page(): void
    {
        $user = $this->signedInUserOnTheDefaultPassword();

        $this->artisan('opengrc:rotate-default-admin-password')->assertSuccessful();
        $this->startNextRequest();

        $this->get(route('password-reset-page'))
            ->assertRedirect(route('filament.app.auth.login'));

        $this->startNextRequest();
        $this->assertGuest();
        $this->assertTrue((bool) $user->fresh()->password_reset_required);
    }

    public function test_session_from_before_a_password_change_cannot_choose_the_new_password(): void
    {
        $user = $this->signedInUserOnTheDefaultPassword();
        $snapshot = $this->firstSnapshot($this->get(route('password-reset-page')));

        $this->artisan('opengrc:rotate-default-admin-password')->assertSuccessful();
        $rotatedHash = $user->fresh()->password;
        $this->startNextRequest();

        $this->submitNewPassword($snapshot, 'chosen-by-an-intruder')->assertUnauthorized();

        $this->assertSame($rotatedHash, $user->fresh()->password);
        $this->assertTrue((bool) $user->fresh()->password_reset_required);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function panelsWithTwoFactor(): array
    {
        return ['app panel' => ['app'], 'admin panel' => ['admin']];
    }

    #[DataProvider('panelsWithTwoFactor')]
    public function test_two_factor_user_passes_the_challenge_before_resetting(string $panel): void
    {
        $user = $this->user(true);
        $twoFactor = $this->enrollInTwoFactor($user, $panel);
        $this->signIn($user, 'password');

        $challenge = route("filament.{$panel}.auth.two-factor", [
            'next' => route('password-reset-page', absolute: false),
        ]);

        $this->get(route('password-reset-page'))->assertRedirect($challenge);
        $this->startNextRequest();

        $snapshot = $this->firstSnapshot($this->get($challenge), 'authenticate');
        $this->startNextRequest();

        $response = $this->livewireUpdate($snapshot, [
            'data.code' => app(Google2FA::class)->getCurrentOtp($twoFactor->two_factor_secret),
        ], [['path' => '', 'method' => 'authenticate', 'params' => []]])->assertOk();

        $this->assertStringEndsWith(
            route('password-reset-page', absolute: false),
            (string) $response->json('components.0.effects.redirect'),
        );
        $this->startNextRequest();

        $snapshot = $this->firstSnapshot($this->get(route('password-reset-page')));
        $this->startNextRequest();
        $this->submitNewPassword($snapshot, 'a-brand-new-password')->assertOk();

        $this->assertTrue(Hash::check('a-brand-new-password', $user->fresh()->password));
        $this->assertFalse((bool) $user->fresh()->password_reset_required);
    }

    #[DataProvider('panelsWithTwoFactor')]
    public function test_opening_a_panel_leads_a_two_factor_user_to_the_challenge(string $panel): void
    {
        $user = $this->user(true);
        $this->enrollInTwoFactor($user, $panel);
        $this->signIn($user, 'password');

        // The panel, the reset page and the challenge must not redirect in a circle.
        $url = "/{$panel}/me";
        for ($hops = 0; $hops < 5; $hops++) {
            $response = $this->get($url);
            $this->startNextRequest();

            if (! $response->isRedirect()) {
                break;
            }

            $url = (string) $response->headers->get('Location');
        }

        $response->assertOk();
        $this->assertStringStartsWith(route("filament.{$panel}.auth.two-factor"), $url);
    }

    #[DataProvider('panelsWithTwoFactor')]
    public function test_two_factor_user_cannot_change_the_password_without_the_second_factor(string $panel): void
    {
        $user = $this->user(true);
        $this->signIn($user, 'password');
        $snapshot = $this->firstSnapshot($this->get(route('password-reset-page')));

        // Enrolled from another browser, so this session never passed the challenge.
        $this->enrollInTwoFactor($user, $panel);
        $hash = $user->fresh()->password;
        $this->startNextRequest();

        $this->submitNewPassword($snapshot, 'a-brand-new-password')
            ->assertRedirectToRoute("filament.{$panel}.auth.two-factor", [
                'next' => route('password-reset-page', absolute: false),
            ]);

        $this->assertSame($hash, $user->fresh()->password);
        $this->assertTrue((bool) $user->fresh()->password_reset_required);
    }

    public function test_unfinished_two_factor_enrollment_does_not_block_the_reset(): void
    {
        $user = $this->user(true);
        $this->enrollInTwoFactor($user, 'app')->update(['two_factor_confirmed_at' => null]);
        $this->signIn($user, 'password');

        $this->get(route('password-reset-page'))->assertOk();
    }

    public function test_single_sign_on_user_can_change_the_password(): void
    {
        $user = $this->user(true);
        Socialite::shouldReceive('driver->user')
            ->andReturn((new SocialiteUser)->map(['email' => $user->email, 'name' => $user->name]));

        $this->get('/auth/google/callback')->assertRedirect('/app');
        $this->startNextRequest();
        $this->get('/app/dashboard')->assertRedirect(route('password-reset-page'));
        $this->startNextRequest();

        $snapshot = $this->firstSnapshot($this->get(route('password-reset-page')));
        $this->startNextRequest();
        $this->submitNewPassword($snapshot, 'a-brand-new-password')->assertOk();

        $this->assertTrue(Hash::check('a-brand-new-password', $user->fresh()->password));
    }

    public function test_the_temporary_password_cannot_be_kept(): void
    {
        $user = $this->user(true);
        $user->forceFill(['password' => Hash::make('the-temporary-password')])->save();
        $this->actingAs($user);
        $hash = $user->fresh()->password;

        $response = $this->submitNewPassword(
            $this->firstSnapshot($this->get(route('password-reset-page'))),
            'the-temporary-password',
        );

        $this->assertFieldError('data.password', 'Choose a password other than your current one.', $response);
        $this->assertSame($hash, $user->fresh()->password);
        $this->assertTrue((bool) $user->fresh()->password_reset_required);
    }

    public function test_a_published_default_cannot_be_chosen(): void
    {
        $user = $this->user(true);
        $this->actingAs($user);
        $hash = $user->fresh()->password;

        foreach (RotateDefaultAdminPassword::PUBLISHED_DEFAULTS as $default) {
            $response = $this->submitNewPassword(
                $this->firstSnapshot($this->get(route('password-reset-page'))),
                $default,
            );

            $this->assertFieldError('data.password', 'This password is publicly known. Choose another one.', $response);
        }

        $this->assertSame($hash, $user->fresh()->password);
        $this->assertTrue((bool) $user->fresh()->password_reset_required);
    }

    public function test_the_new_password_uses_the_configured_hasher(): void
    {
        $user = $this->user(true); // still has a bcrypt hash
        config(['hashing.driver' => 'argon2id']);
        $this->actingAs($user);

        $this->submitNewPassword(
            $this->firstSnapshot($this->get(route('password-reset-page'))),
            'a-brand-new-password',
        )->assertOk();

        $this->assertSame('argon2id', password_get_info($user->fresh()->password)['algoName']);
        $this->assertTrue(password_verify('a-brand-new-password', $user->fresh()->password));
    }

    public function test_reset_page_sends_an_unflagged_user_to_the_app(): void
    {
        $this->actingAs($this->user(false))
            ->get(route('password-reset-page'))
            ->assertRedirect('/app');
    }

    public function test_unflagged_user_cannot_change_the_password_through_the_reset_page(): void
    {
        $user = $this->user(true);
        $this->actingAs($user);
        $snapshot = $this->firstSnapshot($this->get(route('password-reset-page')));

        $user->forceFill(['password_reset_required' => false])->save();
        $hash = $user->fresh()->password;

        $this->submitNewPassword($snapshot, 'a-brand-new-password')->assertForbidden();

        $this->assertSame($hash, $user->fresh()->password);
    }

    private function signedInUserOnTheDefaultPassword(): User
    {
        $user = $this->user(true);
        $user->forceFill(['password' => Hash::make('admin123')])->save();
        $this->signIn($user, 'admin123');

        return $user;
    }

    /**
     * Sign in through the login form, so the session holds what a real one does.
     */
    private function signIn(User $user, string $password): void
    {
        $snapshot = $this->firstSnapshot($this->get('/app/login'), 'authenticate');

        $this->livewireUpdate($snapshot, [
            'data.email' => $user->email,
            'data.password' => $password,
        ], [['path' => '', 'method' => 'authenticate', 'params' => []]])->assertOk();

        $this->startNextRequest();
        $this->assertAuthenticatedAs($user);
    }

    /**
     * Drop what the application keeps in memory for one request: the user (the
     * next request loads it from the session), the current panel and Livewire's
     * and Filament's own state.
     */
    private function startNextRequest(): void
    {
        Auth::forgetGuards();
        Livewire::flushState();
        $this->app->forgetScopedInstances();
    }

    private function enrollInTwoFactor(User $user, string $panel): BreezySession
    {
        /** @var BreezySession $session */
        $session = $user->breezySessions()->create([
            'panel_id' => $panel,
            'two_factor_secret' => app(Google2FA::class)->generateSecretKey(),
            'two_factor_recovery_codes' => ['a-recovery-code'],
            'two_factor_confirmed_at' => now(),
        ]);

        return $session;
    }

    private function submitNewPassword(string $snapshot, string $password): TestResponse
    {
        return $this->livewireUpdate($snapshot, [
            'data.password' => $password,
            'data.password_confirmation' => $password,
        ], [['path' => '', 'method' => 'create', 'params' => []]]);
    }

    private function assertFieldError(string $field, string $message, TestResponse $response): void
    {
        $response->assertOk();
        $snapshot = json_decode((string) $response->json('components.0.snapshot'), true);

        $this->assertContains($message, $snapshot['memo']['errors'][$field] ?? []);
    }

    /**
     * The first Livewire component on the page, or the first with a form that
     * submits to the given method.
     */
    private function firstSnapshot(TestResponse $response, ?string $submitsTo = null): string
    {
        $response->assertOk();

        $pattern = '/wire:snapshot="([^"]+)"/';

        if ($submitsTo !== null) {
            $pattern = '/wire:snapshot="([^"]+)"(?:(?!wire:snapshot=).)*wire:submit="'.$submitsTo.'"/s';
        }

        preg_match($pattern, (string) $response->getContent(), $match);
        $this->assertNotEmpty($match, 'The page rendered no Livewire component.');

        return html_entity_decode($match[1], ENT_QUOTES);
    }

    /**
     * POST to the real Livewire endpoint, as the browser does.
     *
     * @param  array<string, mixed>  $updates
     * @param  list<array<string, mixed>>  $calls
     */
    private function livewireUpdate(string $snapshot, array $updates = [], array $calls = []): TestResponse
    {
        // Not withHeader(), which would add the header to later page loads as well.
        return $this->postJson(app('livewire')->getUpdateUri(), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => (object) $updates,
                'calls' => $calls,
            ]],
        ], ['X-Livewire' => 'true']);
    }
}
