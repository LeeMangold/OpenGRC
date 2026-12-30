<?php

namespace App\Filament\Vendor\Pages\Auth;

use App\Models\Survey;
use App\Models\VendorUser;
use App\Services\VendorSurveyAccess;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Public page where a survey respondent signs in, registers or sets a first
 * password. Only visitors who opened the survey's signed link may use it. Any
 * visitor can call the public methods below directly, so each of them goes
 * through authorizedSurvey() first.
 */
class SurveyAccess extends SimplePage implements HasForms
{
    use InteractsWithForms;
    use WithRateLimiting;

    protected string $view = 'filament.vendor.pages.auth.survey-access';

    protected static string $layout = 'filament-panels::components.layout.simple';

    #[Locked]
    public ?int $survey = null;

    #[Locked]
    public ?Survey $surveyRecord = null;

    #[Locked]
    public string $mode = 'login'; // 'login', 'register', 'set-password'

    public ?array $loginData = [];

    public ?array $registerData = [];

    public ?array $passwordData = [];

    public function mount(): void
    {
        // Set the vendor panel context
        Filament::setCurrentPanel(Filament::getPanel('vendor'));

        $surveyId = filter_var(request()->query('survey'), FILTER_VALIDATE_INT);
        $survey = $surveyId === false ? null : Survey::find($surveyId);

        // Already logged in with access to this survey (vendor member or respondent)
        if ($survey?->vendor_id && Auth::guard('vendor')->user()?->can('view', $survey)) {
            $this->redirectToSurvey($survey);

            return;
        }

        // Same answer whether the survey is missing or the visitor did not come through its signed link
        if (! $survey || ! app(VendorSurveyAccess::class)->allows($survey)) {
            $this->redirect(route('filament.vendor.auth.login'));

            return;
        }

        // User doesn't have access to this survey - log them out
        if (Auth::guard('vendor')->check()) {
            Auth::guard('vendor')->logout();
        }

        $this->survey = $survey->id;
        $this->surveyRecord = $survey;

        // Check if a vendor user exists for the respondent (not scoped to survey's vendor,
        // since users can be assigned surveys for vendors they don't belong to)
        if ($email = $survey->respondent_email) {
            $existingUser = $this->findAccount($email);

            $this->loginData['email'] = $existingUser->email ?? $email;
            $this->registerData['email'] = $email;
            $this->passwordData['email'] = $email;

            $this->mode = match (true) {
                $existingUser === null => 'register',
                $existingUser->hasPassword() => 'login',
                default => 'set-password',
            };
        }
    }

    /**
     * The survey as it is now, for a visitor who still holds access to it.
     * mount() only covers the first request, so every action calls this.
     */
    protected function authorizedSurvey(): Survey
    {
        $survey = Survey::find($this->survey);

        abort_unless($survey && app(VendorSurveyAccess::class)->allows($survey), 403);

        return $survey;
    }

    /**
     * Accounts that rule out registering this address, whatever its case. The database
     * may also match other people's addresses here (MySQL ignores accents), so use
     * findAccount() to pick the account to act on.
     *
     * @return Builder<VendorUser>
     */
    protected function accountQuery(string $email): Builder
    {
        return VendorUser::query()
            ->whereRaw('lower(email) = ?', [VendorSurveyAccess::normalizeEmail($email)]);
    }

    /**
     * The account that uses exactly this address apart from its case. An account with
     * the same case wins, because some databases can hold both.
     */
    protected function findAccount(string $email): ?VendorUser
    {
        $accounts = $this->accountQuery($email)
            ->orWhere('email', $email)
            ->get()
            ->filter(fn (VendorUser $user): bool => VendorSurveyAccess::normalizeEmail($user->email)
                === VendorSurveyAccess::normalizeEmail($email));

        return $accounts->firstWhere('email', $email) ?? $accounts->first();
    }

    /**
     * The visitor holds the link that was issued for the respondent's address, which
     * confirms that address for the respondent's account. Call this only with the survey
     * authorizedSurvey() returned and a user who has just proven to own the account.
     */
    protected function confirmRespondentEmail(VendorUser $user, Survey $survey): void
    {
        $email = VendorSurveyAccess::normalizeEmail($survey->respondent_email);

        if ($user->email_verified_at === null
            && $email !== null
            && $email === VendorSurveyAccess::normalizeEmail($user->email)) {
            // Conditional, in case the account got another address in the meantime
            VendorUser::query()
                ->whereKey($user->getKey())
                ->where('email', $user->email)
                ->whereNull('email_verified_at')
                ->update(['email_verified_at' => now()]);

            $user->refresh();
        }
    }

    public function getTitle(): string|Htmlable
    {
        return match ($this->mode) {
            'register' => 'Create Your Account',
            'set-password' => 'Set Your Password',
            default => 'Sign In to Continue',
        };
    }

    public function getSubheading(): ?string
    {
        $surveyTitle = $this->surveyRecord?->display_title ?? 'Survey';

        return "Access survey: {$surveyTitle}";
    }

    protected function getForms(): array
    {
        return [
            'loginForm',
            'registerForm',
            'setPasswordForm',
        ];
    }

    public function loginForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Placeholder::make('vendor_info')
                    ->label('')
                    ->content(fn () => 'Sign in with your vendor portal credentials to access this survey.'),
                TextInput::make('email')
                    ->label('Email')
                    ->email()
                    ->required()
                    ->autocomplete('email'),
                TextInput::make('password')
                    ->label('Password')
                    ->password()
                    ->required()
                    ->autocomplete('current-password'),
            ])
            ->statePath('loginData');
    }

    public function registerForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Placeholder::make('vendor_info')
                    ->label('')
                    ->content(fn () => "Creating an account for {$this->surveyRecord?->vendor?->name}"),
                TextInput::make('name')
                    ->label('Full Name')
                    ->required()
                    ->maxLength(255)
                    ->autocomplete('name'),
                TextInput::make('email')
                    ->label('Email')
                    ->email()
                    ->required()
                    ->maxLength(255)
                    ->autocomplete('email')
                    // Presentation only: register() enforces the respondent's address
                    ->disabled(fn (): bool => filled($this->surveyRecord?->respondent_email))
                    ->dehydrated(),
                TextInput::make('password')
                    ->label('Password')
                    ->password()
                    ->required()
                    ->rule(Password::default())
                    ->autocomplete('new-password'),
                TextInput::make('password_confirmation')
                    ->label('Confirm Password')
                    ->password()
                    ->required()
                    ->same('password')
                    ->autocomplete('new-password'),
            ])
            ->statePath('registerData');
    }

    public function setPasswordForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Placeholder::make('welcome')
                    ->label('')
                    ->content(fn () => 'Welcome! Please set a password for your account to continue.'),
                TextInput::make('email')
                    ->label('Email')
                    ->email()
                    ->disabled(),
                TextInput::make('password')
                    ->label('Password')
                    ->password()
                    ->required()
                    ->rule(Password::default())
                    ->autocomplete('new-password'),
                TextInput::make('password_confirmation')
                    ->label('Confirm Password')
                    ->password()
                    ->required()
                    ->same('password')
                    ->autocomplete('new-password'),
            ])
            ->statePath('passwordData');
    }

    public function login(): void
    {
        $survey = $this->authorizedSurvey();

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

        $data = $this->loginForm->getState();

        // Find user by email (not scoped to vendor)
        $user = $this->findAccount($data['email']);

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            Notification::make()
                ->title('Invalid credentials')
                ->body('The email or password you entered is incorrect.')
                ->danger()
                ->send();

            return;
        }

        $this->confirmRespondentEmail($user, $survey);

        // Verify user can access this survey (belongs to vendor OR is the respondent)
        if (! $user->can('view', $survey)) {
            Notification::make()
                ->title('Access denied')
                ->body('You do not have permission to access this survey.')
                ->danger()
                ->send();

            return;
        }

        $this->loginUser($user, $survey);
    }

    public function register(): void
    {
        $survey = $this->authorizedSurvey();

        try {
            $this->rateLimit(3);
        } catch (TooManyRequestsException $exception) {
            Notification::make()
                ->title('Too many attempts')
                ->body("Please wait {$exception->secondsUntilAvailable} seconds before trying again.")
                ->danger()
                ->send();

            return;
        }

        $data = $this->registerForm->getState();

        $email = trim($data['email']);

        // The invitation is for the respondent only, whatever the client submitted
        if (filled($survey->respondent_email)) {
            if (VendorSurveyAccess::normalizeEmail($email) !== VendorSurveyAccess::normalizeEmail($survey->respondent_email)) {
                throw ValidationException::withMessages([
                    'registerData.email' => 'Please register with the email address this survey was sent to.',
                ]);
            }

            $email = $survey->respondent_email;
        }

        // Emails are unique across all vendors
        if ($this->accountQuery($email)->exists()) {
            Notification::make()
                ->title('Account already exists')
                ->body('An account with this email already exists. Please sign in instead.')
                ->warning()
                ->send();

            $this->mode = 'login';
            $this->loginData['email'] = $email;

            return;
        }

        if (! $this->canClaimEmail($email, $survey)) {
            $this->notifyEmailCannotBeRegistered();

            return;
        }

        try {
            $user = VendorUser::create([
                'vendor_id' => $survey->vendor_id,
                'name' => $data['name'],
                'email' => $email,
                'password' => Hash::make($data['password']),
                // Stays empty for an address the visitor typed in: nothing proves who owns it
                'email_verified_at' => null,
            ]);
        } catch (UniqueConstraintViolationException) {
            $this->notifyEmailCannotBeRegistered();

            return;
        }

        $this->confirmRespondentEmail($user, $survey);

        Notification::make()
            ->title('Account created')
            ->body('Your account has been created successfully.')
            ->success()
            ->send();

        $this->loginUser($user, $survey);
    }

    /**
     * Whether a new account may use this address: it does not belong to a revoked
     * account and, when typed in by the visitor, is not the respondent of another
     * vendor's survey, so nobody can occupy it before that respondent registers.
     */
    protected function canClaimEmail(string $email, Survey $survey): bool
    {
        if ($this->accountQuery($email)->withTrashed()->exists()) {
            return false;
        }

        return filled($survey->respondent_email)
            || ! Survey::query()
                ->external()
                ->whereRaw('lower(respondent_email) = ?', [VendorSurveyAccess::normalizeEmail($email)])
                ->where('vendor_id', '!=', $survey->vendor_id)
                ->exists();
    }

    protected function notifyEmailCannotBeRegistered(): void
    {
        Notification::make()
            ->title('Email cannot be registered')
            ->body('This email address cannot be registered here. Please contact the person who sent you this survey.')
            ->danger()
            ->send();
    }

    public function setPassword(): void
    {
        $survey = $this->authorizedSurvey();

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

        // Only the respondent's own account, and only while it has never had a password
        $user = filled($survey->respondent_email)
            ? $this->findAccount($survey->respondent_email)
            : null;

        abort_unless($user && ! $user->hasPassword(), 403);

        $data = $this->setPasswordForm->getState();

        // Conditional, so that a password or address set by another request in the meantime
        // is respected. A query does not apply the model's `hashed` cast.
        $updated = VendorUser::query()
            ->whereKey($user->getKey())
            ->where('email', $user->email)
            ->whereNull('password')
            ->update(['password' => Hash::make($data['password'])]);

        abort_unless($updated === 1, 403);

        $user->refresh();

        $this->confirmRespondentEmail($user, $survey);

        Notification::make()
            ->title('Password set')
            ->body('Your password has been set successfully.')
            ->success()
            ->send();

        $this->loginUser($user, $survey);
    }

    protected function loginUser(VendorUser $user, Survey $survey): void
    {
        // The account now has its own credentials
        app(VendorSurveyAccess::class)->revoke($survey);

        Auth::guard('vendor')->login($user);

        $user->update(['last_login_at' => now()]);

        session()->regenerate();

        $this->redirectToSurvey($survey);
    }

    protected function redirectToSurvey(Survey $survey): void
    {
        $this->redirect(route('filament.vendor.resources.surveys.respond', ['record' => $survey->id]));
    }

    public function switchToLogin(): void
    {
        $this->authorizedSurvey();

        $this->mode = 'login';
    }

    public function switchToRegister(): void
    {
        $this->authorizedSurvey();

        $this->mode = 'register';
    }

    public static function getSlug(): string
    {
        return 'survey-access';
    }
}
