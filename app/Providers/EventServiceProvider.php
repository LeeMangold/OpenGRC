<?php

namespace App\Providers;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Listeners\LogFailedLogin;
use App\Listeners\LogSuccessfulLogin;
use App\Listeners\LogSuccessfulLogout;
use App\Listeners\SendCommentMentionNotification;
use App\Services\TaxonomyService;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Event;
use Kirschbaum\Commentions\Events\UserWasMentionedEvent;
use SocialiteProviders\Auth0\Auth0ExtendSocialite;
use SocialiteProviders\Azure\AzureExtendSocialite;
use SocialiteProviders\Google\GoogleExtendSocialite;
use SocialiteProviders\Manager\SocialiteWasCalled;
use SocialiteProviders\Okta\OktaExtendSocialite;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event to listener mappings for the application.
     *
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        Registered::class => [
            SendEmailVerificationNotification::class,
        ],
        SocialiteWasCalled::class => [
            OktaExtendSocialite::class.'@handle',
            AzureExtendSocialite::class.'@handle',
            GoogleExtendSocialite::class.'@handle',
            Auth0ExtendSocialite::class.'@handle',
        ],
        Login::class => [
            LogSuccessfulLogin::class,
        ],
        Logout::class => [
            LogSuccessfulLogout::class,
        ],
        Failed::class => [
            LogFailedLogin::class,
        ],
        UserWasMentionedEvent::class => [
            SendCommentMentionNotification::class,
        ],
    ];

    /**
     * Register any events for your application.
     */
    public function boot(): void
    {
        // Once the model has booted, so after the package's own listener that makes a new slug from a new name.
        Event::listen('eloquent.booted: '.Taxonomy::class, fn () => Taxonomy::updating(TaxonomyService::keepProtectedSlug(...)));
    }

    /**
     * Determine if events and listeners should be automatically discovered.
     */
    public function shouldDiscoverEvents(): bool
    {
        return false;
    }
}
