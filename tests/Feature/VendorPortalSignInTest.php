<?php

namespace Tests\Feature;

use App\Enums\SurveyStatus;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Enums\VendorDocumentStatus;
use App\Enums\VendorDocumentType;
use App\Filament\Admin\Resources\VendorUserResource\Pages\ListVendorUsers;
use App\Filament\Resources\VendorResource\Pages\ViewVendor;
use App\Filament\Resources\VendorResource\RelationManagers\VendorUsersRelationManager;
use App\Filament\Vendor\Pages\Auth\SetPassword;
use App\Mail\VendorDocumentExpiringMail;
use App\Mail\VendorInvitationMail;
use App\Mail\VendorMagicLinkMail;
use App\Mail\VendorSurveyAssignedMail;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Models\VendorUser;
use App\Services\VendorSurveyAccess;
use Closure;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The links mailed to vendor portal users: each signs in once, and the first one
 * leads to choosing a password.
 */
class VendorPortalSignInTest extends TestCase
{
    use RefreshDatabase;

    private const string EMAIL = 'contact@vendor.example';

    private const string PASSWORD = 'Chosen-Passw0rd!';

    private const int OTHER_VENDOR = 4711;

    private const string EXPIRED = 'This link has expired or was already used';

    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->vendor = Vendor::factory()->create();
    }

    private function vendorUser(array $attributes = []): VendorUser
    {
        return VendorUser::create([
            'vendor_id' => $this->vendor->id,
            'name' => 'Vendor Contact',
            'email' => self::EMAIL,
            ...$attributes,
        ])->fresh();
    }

    private function activeUser(array $attributes = []): VendorUser
    {
        return $this->vendorUser(['password' => Hash::make(self::PASSWORD), ...$attributes]);
    }

    private function link(VendorUser $user): string
    {
        return $user->fresh()->getMagicLoginUrl(now()->addHour());
    }

    /** What a page load in the same browser keeps is the session only. */
    private function startNextRequest(): void
    {
        Auth::forgetGuards();
        Livewire::flushState();
        $this->app->forgetScopedInstances();
        Filament::clearResolvedInstance('filament');
    }

    private function assertSignedOut(): void
    {
        $this->startNextRequest();
        $this->assertGuest('vendor');
    }

    private function assertExpiredPage(TestResponse $response): void
    {
        $response->assertForbidden()
            ->assertSee(self::EXPIRED)
            ->assertSee(route('filament.vendor.auth.login'))
            ->assertDontSee(self::EMAIL)
            ->assertDontSee('<form', false);
        $this->assertSignedOut();
    }

    /** @param class-string<Mailable> $mailable */
    private function mailedLink(string $mailable): string
    {
        $mail = Mail::sent($mailable)->sole();
        preg_match('/href="([^"]*magic-login[^"]*)"/', $mail->render(), $match);

        return html_entity_decode($match[1]);
    }

    private function staff(): User
    {
        $staff = User::factory()->create();
        foreach (['List Vendors', 'Read Vendors', 'Update Vendors'] as $permission) {
            $staff->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $staff;
    }

    private function snapshot(TestResponse $response, string $submitsTo): string
    {
        $response->assertOk();
        preg_match(
            '/wire:snapshot="([^"]+)"(?:(?!wire:snapshot=).)*wire:submit="'.$submitsTo.'"/s',
            (string) $response->getContent(),
            $match,
        );
        $this->assertNotEmpty($match, "No component on the page submits to {$submitsTo}().");

        return html_entity_decode($match[1], ENT_QUOTES);
    }

    /** POST to the real Livewire endpoint, as the browser does. */
    private function livewire(string $snapshot, array $updates = [], ?string $method = null): TestResponse
    {
        return $this->postJson(app('livewire')->getUpdateUri(), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => (object) $updates,
                'calls' => $method === null ? [] : [['path' => '', 'method' => $method, 'params' => []]],
            ]],
        ], ['X-Livewire' => 'true']);
    }

    private function submitPassword(string $snapshot, string $password = self::PASSWORD, ?string $confirmation = null): TestResponse
    {
        return $this->livewire($snapshot, [
            'data.password' => $password,
            'data.passwordConfirmation' => $confirmation ?? $password,
        ], 'setPassword');
    }

    /**
     * Send a request the way a browser does: it keeps the cookies it is given, and the
     * server knows nothing but what those cookies lead to.
     */
    private function browse(Closure $request): TestResponse
    {
        $this->startNextRequest();
        Auth::setDefaultDriver('web');
        session()->flush();
        Cookie::flushQueuedCookies();

        $this->withCredentials();
        $response = $request();

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->defaultCookies[$cookie->getName()]);
            } else {
                $this->withCookie($cookie->getName(), $response->getCookie($cookie->getName())->getValue());
            }
        }

        return $response;
    }

    private function assertPortalOpen(): void
    {
        $this->browse(fn () => $this->get(route('filament.vendor.resources.surveys.index')))->assertOk();
    }

    private function assertPortalClosed(): void
    {
        $this->browse(fn () => $this->get(route('filament.vendor.resources.surveys.index')))
            ->assertRedirect(route('filament.vendor.auth.login'));
    }

    /** Sign in on a login page, with "remember me". */
    private function signInWithPassword(string $loginRoute, string $email): void
    {
        $snapshot = $this->snapshot($this->browse(fn () => $this->get(route($loginRoute))), 'authenticate');
        $this->browse(fn () => $this->livewire($snapshot, [
            'data.email' => $email, 'data.password' => self::PASSWORD, 'data.remember' => true,
        ], 'authenticate'))->assertOk();
        $this->assertArrayHasKey($this->rememberCookie($loginRoute === 'filament.vendor.auth.login' ? 'vendor' : 'web'), $this->defaultCookies);
    }

    private function rememberCookie(string $guard): string
    {
        return Auth::guard($guard)->getRecallerName();
    }

    private function survey(): Survey
    {
        $author = User::factory()->create();
        $template = SurveyTemplate::create([
            'title' => 'Security questionnaire', 'status' => SurveyTemplateStatus::ACTIVE, 'created_by_id' => $author->id,
        ]);

        return Survey::create([
            'survey_template_id' => $template->id, 'title' => 'Annual review', 'status' => SurveyStatus::SENT,
            'type' => SurveyType::VENDOR_ASSESSMENT, 'vendor_id' => $this->vendor->id, 'created_by_id' => $author->id,
        ]);
    }

    /** Sign in through a link and load the page that asks for a password. */
    private function openSetPasswordPage(VendorUser $user): string
    {
        $this->post($this->link($user))->assertRedirect(route('filament.vendor.auth.set-password'));
        $this->startNextRequest();
        $snapshot = $this->snapshot($this->get(route('filament.vendor.auth.set-password')), 'setPassword');
        $this->startNextRequest();

        return $snapshot;
    }

    // Invitations ------------------------------------------------------------

    public function test_an_invited_user_sets_a_password_and_can_sign_in_with_it(): void
    {
        Mail::fake();
        $this->actingAs($this->staff());
        Livewire::test(VendorUsersRelationManager::class, ['ownerRecord' => $this->vendor, 'pageClass' => ViewVendor::class])
            ->callAction(TestAction::make('create')->table(), ['name' => 'Vendor Contact', 'email' => self::EMAIL])
            ->assertHasNoActionErrors();
        $url = $this->mailedLink(VendorInvitationMail::class);
        Auth::guard('web')->logout();
        $this->flushSession();
        $this->startNextRequest();

        $this->get($url)->assertOk()->assertSee('Sign in to the vendor portal');
        $this->assertSignedOut();

        $this->browse(fn () => $this->post($url))->assertRedirect(route('filament.vendor.auth.set-password'));

        $user = VendorUser::sole();
        $this->assertAuthenticatedAs($user, 'vendor');
        $this->assertNotNull($user->last_login_at);

        $snapshot = $this->snapshot($this->browse(fn () => $this->get(route('filament.vendor.auth.set-password'))), 'setPassword');
        $response = $this->browse(fn () => $this->submitPassword($snapshot))->assertOk();
        $this->assertSame(Filament::getPanel('vendor')->getUrl(), $response->json('components.0.effects.redirect'));
        $this->assertTrue(Hash::check(self::PASSWORD, $user->fresh()->password));
        $this->assertNotNull($user->fresh()->email_verified_at);

        // Still signed in, on this page and the one after it.
        $surveys = route('filament.vendor.resources.surveys.index');
        $this->browse(fn () => $this->get(Filament::getPanel('vendor')->getUrl()))->assertRedirect($surveys);
        $this->assertPortalOpen();

        $this->browse(fn () => $this->post(route('filament.vendor.auth.logout')))->assertRedirect();
        $this->assertPortalClosed();

        $this->signInWithPassword('filament.vendor.auth.login', self::EMAIL);
        $this->assertPortalOpen();
        $this->assertAuthenticatedAs($user, 'vendor');
    }

    public function test_a_link_sent_to_a_user_with_a_password_opens_the_portal(): void
    {
        Mail::fake();
        $user = $this->activeUser();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->staff());
        Livewire::test(ListVendorUsers::class)
            ->callAction(TestAction::make('send_magic_link')->table($user))
            ->assertHasNoActionErrors();
        $url = $this->mailedLink(VendorMagicLinkMail::class);
        $this->startNextRequest();

        $this->get($url)->assertOk();
        $this->post($url)->assertRedirect(Filament::getPanel('vendor')->getUrl());
        $this->startNextRequest();

        $this->assertAuthenticatedAs($user, 'vendor');
        $this->get(route('filament.vendor.resources.surveys.index'))->assertOk();
    }

    // Links work once --------------------------------------------------------

    public function test_opening_a_link_neither_signs_in_nor_uses_it_up(): void
    {
        $user = $this->activeUser();
        $url = $this->link($user);

        foreach (['get', 'head', 'get'] as $method) {
            $response = $this->{$method}($url)
                ->assertOk()
                ->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertDontSee(self::EMAIL)
                ->assertDontSee('Vendor Contact');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertSignedOut();
        }

        $this->get('/')->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertNull($user->fresh()->last_login_at);

        $this->post($url)->assertRedirect();
        $this->startNextRequest();
        $this->assertAuthenticatedAs($user, 'vendor');
    }

    public function test_a_link_signs_in_only_once(): void
    {
        $url = $this->link($this->activeUser());

        $this->post($url)->assertRedirect();
        $this->flushSession();
        $this->assertSignedOut();

        $this->assertExpiredPage($this->post($url));
        $this->assertExpiredPage($this->get($url));
    }

    public function test_using_a_link_ends_the_other_links_of_that_account_only(): void
    {
        $user = $this->activeUser();
        $other = $this->activeUser(['email' => 'other@vendor.example']);
        $first = $user->getMagicLoginUrl(now()->addHour());
        $second = $user->getMagicLoginUrl(now()->addHours(2));
        $others = $this->link($other);

        $this->post($second)->assertRedirect();
        $this->flushSession();
        $this->startNextRequest();

        $this->assertExpiredPage($this->post($first));
        $this->post($others)->assertRedirect();
        $this->startNextRequest();
        $this->assertAuthenticatedAs($other, 'vendor');
    }

    #[DataProvider('changesDuringTheRequest')]
    public function test_a_link_is_refused_when_the_account_changes_after_the_check(array $change): void
    {
        Vendor::factory()->create(['id' => self::OTHER_VENDOR]);
        $user = $this->activeUser();
        $url = $this->link($user);

        // The controller has read the account; now another request gets in first.
        $pending = true;
        VendorUser::retrieved(function (VendorUser $loaded) use (&$pending, $change): void {
            if ($pending) {
                $pending = false;
                DB::table('vendor_users')->where('id', $loaded->id)->update($change);
            }
        });

        $this->assertExpiredPage($this->post($url));
        $this->assertFalse($pending);
        $this->assertNull($user->fresh()->last_login_at);
    }

    public static function changesDuringTheRequest(): array
    {
        return [
            'the link is used' => [['magic_login_version' => 1]],
            'another password' => [['password' => 'another-hash']],
            'another address' => [['email' => 'other@vendor.example']],
            'another vendor' => [['vendor_id' => self::OTHER_VENDOR]],
            'the account is revoked' => [['deleted_at' => '2026-01-01 00:00:00']],
        ];
    }

    public function test_a_link_mailed_before_uses_were_counted_works_once(): void
    {
        $user = $this->activeUser();
        // The key as v1.1.0 computed it
        $account = hash_hmac('sha256', implode('|', [$user->id, $user->vendor_id, self::EMAIL, $user->password]), (string) config('app.key'));
        $url = URL::temporarySignedRoute('vendor.magic-login', now()->addHour(), ['vendorUser' => $user->id, 'account' => $account]);

        $this->get($url)->assertOk();
        $this->post($url)->assertRedirect(Filament::getPanel('vendor')->getUrl());
        $this->assertAuthenticatedAs($user, 'vendor');

        $this->flushSession();
        $this->startNextRequest();
        $this->assertExpiredPage($this->post($url));
    }

    public function test_a_link_signs_a_remembered_other_account_out_on_this_device(): void
    {
        $first = $this->activeUser();
        $second = $this->activeUser(['email' => 'second@vendor.example']);
        $this->signInWithPassword('filament.vendor.auth.login', self::EMAIL);
        $token = $first->fresh()->remember_token;
        $before = [config('session.cookie') => $this->defaultCookies[config('session.cookie')]];

        $this->browse(fn () => $this->post($this->link($second)))->assertRedirect();
        $this->assertPortalOpen();
        $this->assertAuthenticatedAs($second, 'vendor');
        $this->assertArrayNotHasKey($this->rememberCookie('vendor'), $this->defaultCookies);

        // Other devices of the first account stay signed in
        $this->assertNotNull($token);
        $this->assertSame($token, $first->fresh()->remember_token);

        // Neither the second account's expired session nor the replaced one leads back to the first
        unset($this->defaultCookies[config('session.cookie')]);
        $this->assertPortalClosed();
        $this->defaultCookies = $before;
        $this->assertPortalClosed();
    }

    public function test_a_link_keeps_the_same_account_remembered(): void
    {
        $user = $this->activeUser();
        $this->signInWithPassword('filament.vendor.auth.login', self::EMAIL);

        $this->browse(fn () => $this->post($this->link($user)))->assertRedirect();

        unset($this->defaultCookies[config('session.cookie')]);
        $this->assertPortalOpen();
    }

    public function test_a_link_for_another_account_drops_what_the_session_held_for_the_first(): void
    {
        $survey = $this->survey();
        $first = $this->vendorUser();
        $this->openSetPasswordPage($first);
        app(VendorSurveyAccess::class)->grant($survey);
        $this->assertSame(self::EMAIL, session(SetPassword::CONFIRMED_EMAIL));

        $this->post($this->link($this->activeUser(['email' => 'second@vendor.example'])))->assertRedirect();

        $this->assertNull(session(SetPassword::CONFIRMED_EMAIL));
        $this->assertFalse(app(VendorSurveyAccess::class)->allows($survey));
    }

    public function test_a_link_leaves_a_staff_member_signed_in(): void
    {
        $staff = User::factory()->create(['password' => Hash::make(self::PASSWORD), 'password_reset_required' => false]);
        $this->activeUser();
        $second = $this->activeUser(['email' => 'second@vendor.example']);
        $this->signInWithPassword('filament.app.auth.login', $staff->email);
        $this->signInWithPassword('filament.vendor.auth.login', self::EMAIL);

        $this->browse(fn () => $this->post($this->link($second)))->assertRedirect(Filament::getPanel('vendor')->getUrl());
        // The session itself must hold the login, not only the remember cookie
        unset($this->defaultCookies[$this->rememberCookie('web')]);

        $this->assertPortalOpen();
        $this->assertAuthenticatedAs($second, 'vendor');
        $this->assertAuthenticatedAs($staff, 'web');
    }

    // Where a sign-in leads ---------------------------------------------------

    #[DataProvider('intendedUrls')]
    public function test_a_sign_in_only_leads_to_a_page_of_the_portal(string $intended, bool $followed): void
    {
        $intended = str_replace('PORTAL', url('/portal'), $intended);
        $expected = $followed ? url($intended) : Filament::getPanel('vendor')->getUrl();

        $this->withSession(['url.intended' => url($intended)]);
        $this->post($this->link($this->activeUser()))->assertRedirect($expected);
        $this->assertFalse(session()->has('url.intended'));

        $this->flushSession();
        $this->startNextRequest();
        $this->withSession(['url.intended' => url($intended)]);
        $snapshot = $this->openSetPasswordPage($this->vendorUser(['email' => 'second@vendor.example']));
        $this->assertSame($expected, $this->submitPassword($snapshot)->json('components.0.effects.redirect'));
        $this->assertFalse(session()->has('url.intended'));
    }

    public static function intendedUrls(): array
    {
        return [
            'a portal page' => ['/portal/documents?page=2', true],
            'the portal' => ['/portal', true],
            'the portal with a query' => ['/portal?a=1', true],
            'the staff panel' => ['/admin', false],
            'a path that starts alike' => ['/portal-x', false],
            'a way out of the portal' => ['/portal/../admin', false],
            'an encoded way out' => ['/portal/%2e%2e/admin', false],
            'another host' => ['https://evil.example/portal/documents', false],
            'another host that names this one' => ['https://evil.example/?to=PORTAL/documents', false],
        ];
    }

    public function test_a_staff_page_opened_before_a_link_is_not_where_the_vendor_lands(): void
    {
        $url = $this->link($this->activeUser());
        $this->browse(fn () => $this->get('/app'))->assertRedirect(route('filament.app.auth.login'));

        $this->browse(fn () => $this->post($url))->assertRedirect(Filament::getPanel('vendor')->getUrl());
    }

    public function test_a_page_another_account_asked_for_is_not_opened(): void
    {
        $this->actingAs($this->activeUser(), 'vendor');
        $this->withSession(['url.intended' => route('filament.vendor.resources.documents.index')]);

        $this->post($this->link($this->activeUser(['email' => 'second@vendor.example'])))
            ->assertRedirect(Filament::getPanel('vendor')->getUrl());
        $this->assertFalse(session()->has('url.intended'));
    }

    #[DataProvider('badLinks')]
    public function test_every_bad_link_gets_the_same_page(Closure $prepare): void
    {
        $user = $this->activeUser();
        $url = $prepare($user, $this->link($user));

        foreach (['get', 'post'] as $method) {
            $response = $this->{$method}($url);
            $response->assertHeader('Referrer-Policy', 'no-referrer');
            $this->assertExpiredPage($response);
        }

        $this->assertNull(VendorUser::withTrashed()->find($user->id)?->last_login_at);
    }

    public static function badLinks(): array
    {
        $signed = fn (array $parameters): string => URL::temporarySignedRoute('vendor.magic-login', now()->addHour(), $parameters);

        return [
            'no signature' => [fn (VendorUser $user, string $url) => strtok($url, '?')],
            'changed signature' => [fn (VendorUser $user, string $url) => $url.'0'],
            'another account' => [fn (VendorUser $user, string $url) => str_replace("magic-login/{$user->id}?", 'magic-login/'.($user->id + 1).'?', $url)],
            'later expiry' => [fn (VendorUser $user, string $url) => preg_replace('/expires=\d+/', 'expires='.now()->addYear()->getTimestamp(), $url)],
            'expired' => [fn (VendorUser $user) => $user->getMagicLoginUrl(now()->subMinute())],
            'sent before links worked once' => [fn (VendorUser $user) => $signed(['vendorUser' => $user->id])],
            'account is a list' => [fn (VendorUser $user) => $signed(['vendorUser' => $user->id, 'account' => [$user->magicLoginKey()]])],
            'someone else\'s key' => [fn (VendorUser $user) => $signed(['vendorUser' => $user->id, 'account' => str_repeat('0', 64)])],
            'no such account' => [fn (VendorUser $user) => $signed(['vendorUser' => 999999, 'account' => $user->magicLoginKey()])],
            'not an id' => [fn (VendorUser $user) => $signed(['vendorUser' => 'abc', 'account' => $user->magicLoginKey()])],
            'revoked account' => [function (VendorUser $user, string $url) {
                $user->delete();

                return $url;
            }],
            'deleted account' => [function (VendorUser $user, string $url) {
                $user->forceDelete();

                return $url;
            }],
            'changed password' => [function (VendorUser $user, string $url) {
                $user->update(['password' => Hash::make('Another-Passw0rd!')]);

                return $url;
            }],
            'changed email' => [function (VendorUser $user, string $url) {
                $user->update(['email' => 'successor@vendor.example']);

                return $url;
            }],
        ];
    }

    public function test_an_expiry_in_the_request_body_does_not_revive_a_link(): void
    {
        $url = $this->activeUser()->getMagicLoginUrl(now()->subMinute());

        $this->assertExpiredPage($this->post($url, ['expires' => now()->addYear()->getTimestamp()]));
    }

    public function test_signing_in_needs_the_form_token(): void
    {
        $user = $this->activeUser();
        $url = $this->link($user);
        $page = (string) $this->get($url)->getContent();
        preg_match('/name="_token" value="([^"]+)"/', $page, $token);
        $this->startNextRequest();

        // Laravel does not check the token while the environment is "testing".
        $this->app->instance('env', 'local');

        $this->post($url)->assertStatus(419);
        $this->assertSignedOut();

        $this->post($url, ['_token' => $token[1]])->assertRedirect();
        $this->startNextRequest();
        $this->assertAuthenticatedAs($user, 'vendor');
    }

    public function test_sign_in_attempts_are_rate_limited(): void
    {
        $url = $this->link($this->activeUser());

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post($url.'0')->assertForbidden();
        }

        $this->post($url)->assertTooManyRequests();
        $this->assertSignedOut();
    }

    public function test_opening_links_is_rate_limited(): void
    {
        $url = $this->link($this->activeUser());

        for ($attempt = 0; $attempt < 60; $attempt++) {
            $this->get($url)->assertOk();
        }

        $this->get($url)->assertTooManyRequests();
    }

    public function test_the_link_version_is_not_exposed_or_mass_assigned(): void
    {
        $user = $this->activeUser();
        $this->post($this->link($user))->assertRedirect();

        $user = $user->fresh();
        $this->assertSame(1, $user->magic_login_version);
        $this->assertArrayNotHasKey('magic_login_version', $user->toArray());

        $user->update(['name' => 'Renamed', 'magic_login_version' => 0]);
        $this->assertSame('Renamed', $user->fresh()->name);
        $this->assertSame(1, $user->fresh()->magic_login_version);
        $this->assertSame(0, VendorUser::create([
            'vendor_id' => $this->vendor->id, 'name' => 'New', 'email' => 'new@vendor.example', 'magic_login_version' => 7,
        ])->fresh()->magic_login_version);
    }

    // Choosing the first password ----------------------------------------------

    public function test_a_password_is_only_set_when_it_is_valid_and_confirmed(): void
    {
        $user = $this->vendorUser();
        $snapshot = $this->openSetPasswordPage($user);

        foreach ([['short', 'short'], [self::PASSWORD, 'Something-Else1!'], ['', '']] as [$password, $confirmation]) {
            $response = $this->submitPassword($snapshot, $password, $confirmation)->assertOk();
            $errors = json_decode((string) $response->json('components.0.snapshot'), true)['memo']['errors'];
            $this->assertArrayHasKey('data.password', $errors);
            $this->startNextRequest();
        }

        $this->assertNull($user->fresh()->password);

        $this->submitPassword($snapshot)->assertOk();
        $this->assertTrue(Hash::check(self::PASSWORD, $user->fresh()->password));
    }

    public function test_setting_a_password_is_rate_limited(): void
    {
        $user = $this->vendorUser();
        $snapshot = $this->openSetPasswordPage($user);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->submitPassword($snapshot, 'short')->assertOk();
            $this->startNextRequest();
        }

        $this->submitPassword($snapshot)->assertOk();
        $this->assertNull($user->fresh()->password);
    }

    public function test_a_user_with_a_password_cannot_open_the_page(): void
    {
        $this->actingAs($this->activeUser(), 'vendor')
            ->get(route('filament.vendor.auth.set-password'))
            ->assertRedirect(Filament::getPanel('vendor')->getUrl());
    }

    public function test_a_page_opened_earlier_cannot_replace_a_password_set_since(): void
    {
        $user = $this->vendorUser();
        $snapshot = $this->openSetPasswordPage($user);

        $user->update(['password' => Hash::make('Set-Elsewhere1!')]);
        $hash = $user->fresh()->password;

        $this->submitPassword($snapshot)->assertForbidden();
        $this->startNextRequest();
        // Refused before the form is even looked at
        $this->submitPassword($snapshot, '')->assertForbidden();
        $this->assertSame($hash, $user->fresh()->password);
    }

    public function test_a_password_set_during_the_request_is_kept(): void
    {
        $user = $this->vendorUser();
        $this->actingAs($user, 'vendor');
        Filament::setCurrentPanel(Filament::getPanel('vendor'));
        $page = Livewire::test(SetPassword::class)
            ->set('data.password', self::PASSWORD)
            ->set('data.passwordConfirmation', self::PASSWORD);

        // The signed-in user in memory still has none.
        DB::table('vendor_users')->where('id', $user->id)->update(['password' => 'set-by-another-request']);

        $page->call('setPassword')->assertForbidden();
        $this->assertSame('set-by-another-request', DB::table('vendor_users')->value('password'));
    }

    public function test_no_password_is_set_when_the_address_changes_during_the_request(): void
    {
        $user = $this->vendorUser();
        $this->actingAs($user, 'vendor');
        Filament::setCurrentPanel(Filament::getPanel('vendor'));
        $page = Livewire::test(SetPassword::class)
            ->set('data.password', self::PASSWORD)
            ->set('data.passwordConfirmation', self::PASSWORD);

        DB::table('vendor_users')->where('id', $user->id)->update(['email' => 'other@vendor.example']);

        $page->call('setPassword')->assertForbidden();
        $this->assertNull($user->fresh()->password);
    }

    public function test_guests_and_staff_cannot_use_the_page(): void
    {
        $user = $this->vendorUser();
        $snapshot = $this->openSetPasswordPage($user);
        $page = route('filament.vendor.auth.set-password');
        $login = route('filament.vendor.auth.login');

        foreach ([null, User::factory()->create()] as $visitor) {
            $this->flushSession();
            $this->startNextRequest();
            if ($visitor !== null) {
                $this->actingAs($visitor, 'web');
            }

            $this->get($page)->assertRedirect($login);
            $this->submitPassword($snapshot)->assertUnauthorized();
        }

        $this->assertNull($user->fresh()->password);
    }

    public function test_the_page_itself_refuses_a_visitor_who_is_no_longer_signed_in(): void
    {
        $user = $this->vendorUser();
        $this->actingAs($user, 'vendor');
        Filament::setCurrentPanel(Filament::getPanel('vendor'));
        $page = Livewire::test(SetPassword::class)
            ->set('data.password', self::PASSWORD)
            ->set('data.passwordConfirmation', self::PASSWORD);

        // Livewire::test() skips the panel's middleware
        Auth::guard('vendor')->logout();

        $page->call('setPassword')->assertForbidden();
        $this->assertNull($user->fresh()->password);
    }

    #[DataProvider('claimedAccounts')]
    public function test_a_page_opened_for_another_account_sets_no_password(bool $claimsToBeForTheSecond): void
    {
        $first = $this->vendorUser();
        $second = $this->vendorUser(['email' => 'second@vendor.example']);
        $firstTab = $this->openSetPasswordPage($first);
        $secondTab = $this->openSetPasswordPage($second);

        $response = $this->livewire($firstTab, [
            'data.password' => self::PASSWORD,
            'data.passwordConfirmation' => self::PASSWORD,
            ...($claimsToBeForTheSecond ? ['accountId' => $second->id] : []),
        ], 'setPassword');

        $this->assertNull($first->fresh()->password);
        $this->assertNull($second->fresh()->password);
        $this->assertNull($second->fresh()->email_verified_at);

        if ($claimsToBeForTheSecond) {
            return;
        }

        $this->assertSame(Filament::getPanel('vendor')->getUrl(), $response->assertOk()->json('components.0.effects.redirect'));
        $this->startNextRequest();
        $this->submitPassword($secondTab)->assertOk();
        $this->assertTrue($second->fresh()->hasPassword());
    }

    public static function claimedAccounts(): array
    {
        return ['the first tab as it is' => [false], 'the first tab with a changed account' => [true]];
    }

    public function test_a_page_opened_for_another_account_says_so(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('vendor'));
        $this->actingAs($this->vendorUser(), 'vendor');
        $page = Livewire::test(SetPassword::class);

        $this->actingAs($this->vendorUser(['email' => 'second@vendor.example']), 'vendor');

        $page->call('setPassword')->assertNotified('Signed in with another account');
    }

    public function test_the_session_from_before_the_password_is_ended(): void
    {
        $this->browse(fn () => $this->post($this->link($this->vendorUser())))->assertRedirect();
        $snapshot = $this->snapshot($this->browse(fn () => $this->get(route('filament.vendor.auth.set-password'))), 'setPassword');
        $before = $this->defaultCookies;

        $this->browse(fn () => $this->submitPassword($snapshot))->assertOk();
        $this->assertPortalOpen();

        $this->defaultCookies = $before;
        $this->assertPortalClosed();
    }

    public function test_an_address_changed_since_the_link_was_used_is_not_confirmed(): void
    {
        $user = $this->vendorUser();
        $snapshot = $this->openSetPasswordPage($user);

        $user->update(['email' => 'successor@vendor.example']);
        $this->submitPassword($snapshot)->assertOk();

        $this->assertTrue($user->fresh()->hasPassword());
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_a_user_without_a_password_is_kept_out_of_the_portal(): void
    {
        Storage::fake(config('filesystems.default'));
        $user = $this->vendorUser();
        $path = UploadedFile::fake()->create('report.pdf', 1)->store('vendor-documents');
        $urls = [
            Filament::getPanel('vendor')->getUrl(),
            route('filament.vendor.resources.surveys.index'),
            route('filament.vendor.resources.documents.index'),
            route('filament.vendor.resources.documents.create'),
            route('filament.vendor.auth.profile'),
            route('vendor.document.download', $this->document($user, ['file_path' => $path])),
        ];

        foreach ($urls as $url) {
            $this->startNextRequest();
            $this->actingAs($user, 'vendor')->get($url)->assertRedirect(route('filament.vendor.auth.set-password'));
        }

        $user->update(['password' => Hash::make(self::PASSWORD)]);
        $this->flushSession();
        foreach (array_slice($urls, 1) as $url) {
            $this->startNextRequest();
            $this->actingAs($user->fresh(), 'vendor')->get($url)->assertOk();
        }
    }

    public function test_a_user_without_a_password_can_sign_out(): void
    {
        $this->browse(fn () => $this->post($this->link($this->vendorUser())))->assertRedirect();
        $this->browse(fn () => $this->get(route('filament.vendor.auth.set-password')))->assertOk();

        $this->browse(fn () => $this->post(route('filament.vendor.auth.logout')))->assertRedirect();

        $this->assertPortalClosed();
    }

    public function test_a_page_opened_earlier_is_closed_to_a_user_without_a_password(): void
    {
        $user = $this->activeUser();
        $this->post($this->link($user))->assertRedirect();
        $this->startNextRequest();
        $snapshot = $this->snapshot($this->get(route('filament.vendor.auth.profile')), 'save');
        $this->startNextRequest();
        $this->livewire($snapshot)->assertOk();
        $this->startNextRequest();

        $user->forceFill(['password' => null])->save();

        $this->livewire($snapshot, ['data.name' => 'Renamed'], 'save')
            ->assertRedirect(route('filament.vendor.auth.set-password'));
        $this->assertSame('Vendor Contact', $user->fresh()->name);
        $this->startNextRequest();

        // The session still holds the hash of the old password, which must not sign the user out.
        $snapshot = $this->snapshot($this->get(route('filament.vendor.auth.set-password')), 'setPassword');
        $this->startNextRequest();
        $this->submitPassword($snapshot, 'Replaced-Passw0rd!')->assertOk();
        $this->startNextRequest();
        $this->get(route('filament.vendor.resources.surveys.index'))->assertOk();
    }

    // Mail ---------------------------------------------------------------------

    private function document(VendorUser $user, array $attributes = []): VendorDocument
    {
        return VendorDocument::create([
            'vendor_id' => $user->vendor_id,
            'document_type' => VendorDocumentType::PENETRATION_TEST,
            'name' => 'Penetration test',
            'file_path' => 'vendor-documents/report.pdf',
            'file_name' => 'report.pdf',
            'status' => VendorDocumentStatus::DRAFT,
            'expiration_date' => now()->addDays(10),
            'uploaded_by' => $user->id,
            ...$attributes,
        ]);
    }

    public function test_portal_links_in_mail_open_a_page_for_the_recipient(): void
    {
        $user = $this->activeUser();
        $survey = $this->survey();
        $this->actingAs($user, 'vendor');

        $home = (new VendorSurveyAssignedMail($survey, $user))->portalUrl;
        $this->get($home)->assertRedirect(route('filament.vendor.resources.surveys.index'));
        $this->get(route('filament.vendor.resources.surveys.index'))->assertOk()->assertSee('Security questionnaire');

        $this->get((new VendorDocumentExpiringMail($this->document($user), $user))->portalUrl)
            ->assertOk()
            ->assertSee('Penetration test');

        $this->get($survey->getVendorPanelUrl())->assertOk()->assertSee('Security questionnaire');
    }

    public function test_mail_says_that_the_link_works_once(): void
    {
        setting(['vendor_portal.magic_link_expiry_hours' => 36]);
        $user = $this->vendorUser();

        $this->assertStringContainsString('This link works once and expires in 36 hours.', (new VendorInvitationMail($user))->render());
        $this->assertStringContainsString('This link works once and expires at ', (new VendorMagicLinkMail($user))->render());
    }

    public function test_the_wording_migration_leaves_customised_templates_alone(): void
    {
        $migration = require database_path('migrations/2026_12_28_000300_say_that_vendor_sign_in_links_work_once.php');
        $body = fn (string $mail): string => json_decode((string) DB::table('settings')->where('key', "mail.templates.{$mail}_body")->value('value'));
        $shipped = $body('vendor_invitation');

        $migration->down();
        $this->assertStringContainsString('This link will expire in 24 hours.', $body('vendor_invitation'));
        DB::table('settings')->where('key', 'mail.templates.vendor_magic_link_body')
            ->update(['value' => json_encode('<p>Our own words. This link will expire at {{ $expiresAt }}.</p>')]);

        $migration->up();

        $this->assertSame($shipped, $body('vendor_invitation'));
        $this->assertSame('<p>Our own words. This link will expire at {{ $expiresAt }}.</p>', $body('vendor_magic_link'));
    }
}
