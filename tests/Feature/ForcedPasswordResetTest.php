<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\UserResource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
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

    private function firstSnapshot(TestResponse $response): string
    {
        $response->assertOk();

        preg_match('/wire:snapshot="([^"]+)"/', (string) $response->getContent(), $match);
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
        return $this->withHeader('X-Livewire', 'true')
            ->postJson(app('livewire')->getUpdateUri(), [
                'components' => [[
                    'snapshot' => $snapshot,
                    'updates' => (object) $updates,
                    'calls' => $calls,
                ]],
            ]);
    }
}
