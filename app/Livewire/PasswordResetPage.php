<?php

namespace App\Livewire;

use App\Console\Commands\RotateDefaultAdminPassword;
use App\Models\User;
use Closure;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Application;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Hash;
use Livewire\Component;
use Livewire\Features\SupportRedirects\Redirector;
use Session;

class PasswordResetPage extends Component implements HasActions, HasForms
{
    use InteractsWithActions, InteractsWithForms;

    public ?array $data = [];

    public function mount(): void
    {
        if (! $this->currentUser()->password_reset_required) {
            $this->redirect('/app');

            return;
        }

        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('password')
                    ->label('New Password')
                    ->password()
                    ->required()
                    ->minLength(12)
                    ->same('password_confirmation')
                    ->rule(fn (): Closure => $this->rejectKnownPassword(...))
                    ->live(),
                TextInput::make('password_confirmation')
                    ->label('Confirm Password')
                    ->password()
                    ->required()
                    ->minLength(12)
                    ->same('password')
                    ->live(),
            ]
            )
            ->statePath('data')
            ->model(User::class);
    }

    public function create(): RedirectResponse|Redirector
    {
        $user = $this->currentUser();

        // Only for a required change: the page does not ask for the current password.
        abort_unless((bool) $user->password_reset_required, 403);

        $data = $this->form->getState();
        $user->password = Hash::make($data['password']);
        $user->password_reset_required = false;
        $user->save();
        Filament::auth()->logout();
        Session::invalidate();
        Session::regenerateToken();

        return redirect()->route('filament.app.auth.login');

    }

    private function rejectKnownPassword(string $attribute, mixed $value, Closure $fail): void
    {
        if (in_array($value, RotateDefaultAdminPassword::PUBLISHED_DEFAULTS, true)) {
            $fail('This password is publicly known. Choose another one.');
        }

        // Unlike Hash::check(), password_verify() accepts a hash from another
        // algorithm than the configured one.
        if (is_string($value) && password_verify($value, $this->currentUser()->password)) {
            $fail('Choose a password other than your current one.');
        }
    }

    private function currentUser(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    public function render(): Factory|View|Application
    {
        return view('livewire.password-reset-page');
    }
}
