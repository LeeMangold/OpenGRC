<?php

namespace Tests\Feature;

use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * The profile page of both panels, on which people change their own name, e-mail address and API tokens.
 */
class ProfilePageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.com', 'password' => Hash::make('Correct-Horse-9')]);
        $this->actingAs($this->user);
    }

    /**
     * The section as the page of the panel shows it.
     */
    private function section(string $panel, string $section): Testable
    {
        Filament::setCurrentPanel($panel);
        Filament::bootCurrentPanel();

        return Livewire::test(filament('filament-breezy')->getRegisteredMyProfileComponents()[$section]);
    }

    #[Test]
    #[TestWith(['app', ['personal_info', 'update_password', 'two_factor_authentication', 'sanctum_tokens']])]
    #[TestWith(['admin', ['personal_info', 'update_password', 'two_factor_authentication']])]
    public function the_page_shows_each_of_its_sections_once(string $panel, array $sections): void
    {
        $page = $this->get("/{$panel}/me")->assertOk();

        foreach (['personal_info' => 'personal_info.subheading', 'update_password' => 'password.subheading', 'two_factor_authentication' => '2fa.description', 'sanctum_tokens' => 'sanctum.description'] as $section => $key) {
            $shown = substr_count($page->getContent(), e(__("filament-breezy::default.profile.{$key}")));

            $this->assertSame(in_array($section, $sections, true) ? 1 : 0, $shown, "{$section} on /{$panel}/me");
        }

        $this->assertSame($sections, array_keys(filament('filament-breezy')->getRegisteredMyProfileComponents()));
    }

    #[Test]
    #[TestWith(['app'])]
    #[TestWith(['admin'])]
    public function a_name_and_an_email_address_have_to_fit_their_column(string $panel): void
    {
        $email = fn (int $length): string => str_pad('', $length - strlen('@example.com'), 'a').'@example.com';

        $this->section($panel, 'personal_info')
            ->set('data.name', str_repeat('é', 256))
            ->set('data.email', $email(256))
            ->set('data.current_password', 'Correct-Horse-9')
            ->call('submit')
            ->assertHasErrors(['data.name' => 'max', 'data.email' => 'max']);
        $this->assertSame(['Ada', 'ada@example.com'], [$this->user->fresh()->name, $this->user->fresh()->email]);

        $this->section($panel, 'personal_info')
            ->set('data.name', str_repeat('é', 255))
            ->call('submit')
            ->assertHasNoErrors();
        $this->assertSame(str_repeat('é', 255), $this->user->fresh()->name);
    }

    #[Test]
    #[TestWith(['app'])]
    #[TestWith(['admin'])]
    public function changing_the_email_address_takes_the_current_password(string $panel): void
    {
        $page = $this->section($panel, 'personal_info')->set('data.email', 'eve@example.com');

        $page->call('submit')->assertHasErrors(['data.current_password' => 'required']);
        $page->set('data.current_password', 'wrong')->call('submit')->assertHasErrors(['data.current_password']);
        $this->assertSame('ada@example.com', $this->user->fresh()->email);

        $page->set('data.current_password', 'Correct-Horse-9')->call('submit')->assertHasNoErrors();
        $this->assertSame('eve@example.com', $this->user->fresh()->email);
    }

    #[Test]
    public function the_name_of_an_api_token_has_to_fit_its_column(): void
    {
        $token = fn (string $name): array => ['token_name' => $name, 'abilities' => ['view'], 'expires_at' => null];
        $create = TestAction::make('createToken')->table();

        $this->section('app', 'sanctum_tokens')
            ->callAction($create, $token(str_repeat('é', 256)))
            ->assertHasActionErrors(['token_name' => 'max']);
        $this->assertSame(0, $this->user->tokens()->count());

        $this->section('app', 'sanctum_tokens')
            ->callAction($create, $token(str_repeat('é', 255)))
            ->assertHasNoActionErrors();
        $this->assertSame([str_repeat('é', 255)], $this->user->tokens()->pluck('name')->all());

        // The name of a token that exists can't be changed.
        $this->section('app', 'sanctum_tokens')
            ->callAction(TestAction::make('edit')->table($this->user->tokens()->first()), ['abilities' => ['view', 'create'], 'expires_at' => null])
            ->assertHasNoActionErrors();
        $this->assertSame(['view', 'create'], $this->user->tokens()->first()->abilities);
    }

    #[Test]
    public function the_expiry_date_of_an_api_token_has_to_fit_its_column(): void
    {
        $create = TestAction::make('createToken')->table();
        $token = $this->user->createToken('Existing', ['view'])->accessToken;
        $edit = TestAction::make('edit')->table($token);

        foreach (['2038-02-01', '1969-12-31', '9999-12-31'] as $date) {
            $this->section('app', 'sanctum_tokens')
                ->callAction($create, ['token_name' => 'New', 'abilities' => ['view'], 'expires_at' => $date])
                ->assertHasActionErrors(['expires_at']);
            $this->section('app', 'sanctum_tokens')
                ->callAction($edit, ['abilities' => ['view'], 'expires_at' => $date])
                ->assertHasActionErrors(['expires_at']);
        }
        $this->assertNull($token->fresh()->expires_at);

        $this->section('app', 'sanctum_tokens')
            ->callAction($create, ['token_name' => 'New', 'abilities' => ['view'], 'expires_at' => '2038-01-17'])
            ->assertHasNoActionErrors();
        $this->section('app', 'sanctum_tokens')
            ->callAction($edit, ['abilities' => ['view'], 'expires_at' => '2030-05-01'])
            ->assertHasNoActionErrors();
        $this->assertSame(['2030-05-01', '2038-01-17'], $this->user->tokens()->oldest('id')->get()->map(fn ($token) => $token->expires_at->toDateString())->all());
    }
}
