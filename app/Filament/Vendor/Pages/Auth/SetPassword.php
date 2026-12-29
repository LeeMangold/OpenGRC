<?php

namespace App\Filament\Vendor\Pages\Auth;

use App\Models\VendorUser;
use App\Services\VendorPortalSession;
use App\Services\VendorSurveyAccess;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Locked;

/**
 * Where a user who signed in through an emailed link chooses a first password. It does
 * not ask for a current password, so it must never act on an account that has one.
 *
 * @property-read Schema $form
 */
class SetPassword extends SimplePage
{
    use WithRateLimiting;

    /** Session key for the address whose link this session signed in with. */
    public const string CONFIRMED_EMAIL = 'vendor_magic_login_email';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** The account the page was opened for. Another tab may have signed in another one since. */
    #[Locked]
    public ?int $accountId = null;

    public function mount(): void
    {
        $user = $this->userWithoutPassword();

        if ($user === null) {
            $this->redirect(Filament::getUrl());

            return;
        }

        $this->accountId = $user->id;
        $this->form->fill();
    }

    protected function userWithoutPassword(): ?VendorUser
    {
        $user = Auth::guard('vendor')->user();

        return $user instanceof VendorUser && ! $user->hasPassword() ? $user : null;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('password')
                    ->label('Password')
                    ->password()
                    ->autocomplete('new-password')
                    ->revealable(filament()->arePasswordsRevealable())
                    ->required()
                    ->rule(Password::default())
                    ->same('passwordConfirmation')
                    ->validationAttribute('password'),
                TextInput::make('passwordConfirmation')
                    ->label('Confirm Password')
                    ->password()
                    ->autocomplete('new-password')
                    ->revealable(filament()->arePasswordsRevealable())
                    ->required()
                    ->dehydrated(false),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('setPassword')
                    ->footer([
                        Actions::make([
                            Action::make('setPassword')
                                ->label('Set Password')
                                ->submit('setPassword'),
                        ])->fullWidth(),
                    ]),
            ]);
    }

    public function setPassword(): void
    {
        $user = $this->userWithoutPassword();

        abort_unless($user !== null, 403);

        if ($user->id !== $this->accountId) {
            Notification::make()
                ->title('Signed in with another account')
                ->body('Another sign-in link was used in this browser, which is now signed in as '.e($user->email).'. No password was set. For the other account, ask your contact for a new link.')
                ->danger()
                ->send();

            $this->redirect(Filament::getUrl());

            return;
        }

        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            Notification::make()
                ->title('Too many attempts')
                ->body("Please wait {$exception->secondsUntilAvailable} seconds before trying again.")
                ->danger()
                ->send();

            return;
        }

        $data = $this->form->getState();

        // Staff may have changed the address since the link was used
        $isConfirmed = $user->email_verified_at === null
            && VendorSurveyAccess::normalizeEmail(session(self::CONFIRMED_EMAIL)) === VendorSurveyAccess::normalizeEmail($user->email);

        // Conditional, so that a password or address set by another request in the meantime
        // is respected. A query does not apply the model's `hashed` cast.
        $updated = VendorUser::query()
            ->whereKey($user->getKey())
            ->where('email', $user->email)
            ->whereNull('password')
            ->update([
                'password' => Hash::make($data['password']),
                ...($isConfirmed ? ['email_verified_at' => now()] : []),
            ]);

        abort_unless($updated === 1, 403);

        $user->refresh();

        session()->forget(self::CONFIRMED_EMAIL);
        // The old session still counts as signed in, so it must not outlive this
        session()->regenerate(destroy: true);
        // What the panel's AuthenticateSession compares with, as after a normal sign-in
        session()->put('password_hash_vendor', Auth::guard('vendor')->hashPasswordForCookie($user->getAuthPassword()));

        Notification::make()
            ->title('Password Set')
            ->body('Your password has been set successfully.')
            ->success()
            ->send();

        $this->redirect(app(VendorPortalSession::class)->pullIntendedUrl());
    }

    public function getTitle(): string
    {
        return 'Set Your Password';
    }

    public function getHeading(): string
    {
        return 'Set Your Password';
    }

    public function getSubheading(): ?string
    {
        return 'Please create a password to secure your account.';
    }
}
