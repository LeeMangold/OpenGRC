<?php

namespace App\Providers\Filament;

use App\Filament\Vendor\Pages\Auth\Login;
use App\Filament\Vendor\Pages\Auth\SetPassword;
use App\Filament\Vendor\Resources\SurveyResource;
use App\Http\Middleware\RequireVendorPassword;
use DB;
use Exception;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class VendorPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('vendor')
            ->path('portal')
            ->authGuard('vendor')
            ->authPasswordBroker('vendor_users')
            ->login(Login::class)
            ->passwordReset()
            ->emailVerification()
            // Surveys are matched to users by email, so a new address must be confirmed before it is used
            ->emailChangeVerification()
            ->profile()
            ->colors([
                'primary' => Color::Teal,
            ])
            ->brandName($this->getPortalName())
            ->spa()
            ->discoverResources(in: app_path('Filament/Vendor/Resources'), for: 'App\\Filament\\Vendor\\Resources')
            ->discoverPages(in: app_path('Filament/Vendor/Pages'), for: 'App\\Filament\\Vendor\\Pages')
            ->discoverWidgets(in: app_path('Filament/Vendor/Widgets'), for: 'App\\Filament\\Vendor\\Widgets')
            ->widgets([])
            ->homeUrl(fn () => SurveyResource::getUrl())
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                // Persistent, so Livewire updates from panel pages are checked too.
                RequireVendorPassword::class,
            ], isPersistent: true)
            ->authenticatedRoutes(fn () => Route::get('/set-password', SetPassword::class)->name('auth.set-password'))
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('components.session-expiration-handler')
            );
    }

    private function getPortalName(): string
    {
        try {
            DB::connection()->getPdo();

            return setting('vendor_portal.name', 'Vendor Portal');
        } catch (Exception $e) {
            return 'Vendor Portal';
        }
    }
}
