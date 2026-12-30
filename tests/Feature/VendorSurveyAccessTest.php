<?php

namespace Tests\Feature;

use App\Enums\QuestionType;
use App\Enums\SurveyStatus;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Filament\Vendor\Pages\Auth\SurveyAccess;
use App\Filament\Vendor\Resources\SurveyResource;
use App\Filament\Vendor\Resources\SurveyResource\Pages\ListSurveys;
use App\Filament\Vendor\Resources\SurveyResource\Pages\RespondToSurvey;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorUser;
use Filament\Auth\Notifications\VerifyEmailChange;
use Filament\Auth\Pages\EditProfile;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VendorSurveyAccessTest extends TestCase
{
    use RefreshDatabase;

    private const RESPONDENT = 'respondent@vendor.example';

    private const OLD_PASSWORD = 'Original-Passw0rd!';

    private const NEW_PASSWORD = 'Replaced-Passw0rd!';

    private Vendor $vendor;

    private Redirector $redirector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vendor = Vendor::factory()->create();
        $this->redirector = app('redirect');
    }

    /**
     * For cases that MySQL's case- and accent-insensitive comparison cannot reach.
     */
    private function requireSqlite(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Depends on how SQLite compares text.');
        }
    }

    private function survey(array $attributes = []): Survey
    {
        $admin = User::factory()->create();
        $template = SurveyTemplate::create([
            'title' => 'Security questionnaire',
            'status' => SurveyTemplateStatus::ACTIVE,
            'created_by_id' => $admin->id,
        ]);

        return Survey::create([
            'survey_template_id' => $template->id,
            'title' => 'Annual review',
            'status' => SurveyStatus::SENT,
            'type' => SurveyType::VENDOR_ASSESSMENT,
            'vendor_id' => $this->vendor->id,
            'respondent_email' => self::RESPONDENT,
            'created_by_id' => $admin->id,
            ...$attributes,
        ]);
    }

    private function vendorUser(array $attributes = []): VendorUser
    {
        return VendorUser::create([
            'vendor_id' => $this->vendor->id,
            'name' => 'Existing Contact',
            'email' => self::RESPONDENT,
            'password' => Hash::make(self::OLD_PASSWORD),
            ...$attributes,
        ]);
    }

    /**
     * Livewire swaps the redirector while a component runs, and a refused request never
     * swaps it back. Real requests start in a fresh process, tests share one.
     */
    private function startNewProcess(): void
    {
        app()->instance('redirect', $this->redirector);
    }

    /** Follow the signed link, which is the only way to obtain access. */
    private function openLink(Survey $survey, ?int $hours = null): void
    {
        $this->startNewProcess();

        $this->get($survey->getPublicUrl($hours))
            ->assertRedirectContains(route('filament.vendor.pages.survey-access', ['survey' => $survey->id]));
    }

    private function page(Survey $survey): Testable
    {
        return Livewire::withQueryParams(['survey' => $survey->id])->test(SurveyAccess::class);
    }

    private function accessUrl(Survey $survey, array $query = []): string
    {
        return route('filament.vendor.pages.survey-access', ['survey' => $survey->id, ...$query]);
    }

    private function fillAction(Testable $page, string $method, string $email = self::RESPONDENT): Testable
    {
        return match ($method) {
            'login' => $page
                ->set('loginData.email', $email)
                ->set('loginData.password', self::OLD_PASSWORD),
            'register' => $page
                ->set('registerData.name', 'New Contact')
                ->set('registerData.email', $email)
                ->set('registerData.password', self::NEW_PASSWORD)
                ->set('registerData.password_confirmation', self::NEW_PASSWORD),
            'setPassword' => $page
                ->set('passwordData.password', self::NEW_PASSWORD)
                ->set('passwordData.password_confirmation', self::NEW_PASSWORD),
            default => $page,
        };
    }

    private function assertRespondUrl(Testable $page, Survey $survey): void
    {
        $page->assertHasNoErrors()
            ->assertRedirect(route('filament.vendor.resources.surveys.respond', ['record' => $survey->id]));
    }

    // Reaching the page ------------------------------------------------------

    public function test_page_without_the_signed_link_redirects_to_login_and_discloses_nothing(): void
    {
        $survey = $this->survey();
        $this->vendorUser();

        $login = route('filament.vendor.auth.login');

        $this->get($this->accessUrl($survey))
            ->assertRedirect($login)
            ->assertDontSee(self::RESPONDENT)
            ->assertDontSee('Annual review');

        $this->get($this->accessUrl($survey, ['email' => self::RESPONDENT]))->assertRedirect($login);

        // Same answer for ids that do not exist or are not ids.
        foreach ([999999, 'abc', '', ['1']] as $value) {
            $this->get(route('filament.vendor.pages.survey-access', ['survey' => $value]))->assertRedirect($login);
        }

        $this->get(route('filament.vendor.pages.survey-access'))->assertRedirect($login);
    }

    public function test_signed_link_opens_the_page_without_putting_the_email_in_the_url(): void
    {
        $survey = $this->survey();

        $this->get($survey->getPublicUrl())->assertRedirect($this->accessUrl($survey));

        $this->get($this->accessUrl($survey))->assertOk()->assertSee('Annual review');
        $this->page($survey)
            ->assertSet('mode', 'register')
            ->assertSet('registerData.email', self::RESPONDENT);
    }

    public function test_tampered_and_expired_signatures_are_refused(): void
    {
        $survey = $this->survey();
        $other = $this->survey();
        $url = $survey->getPublicUrl();

        $this->get(str_replace("/survey/{$survey->id}/", "/survey/{$other->id}/", $url))->assertForbidden();
        $this->get(strtok($url, '?'))->assertForbidden();

        $this->travel(100)->hours();
        $this->get($url)->assertForbidden();

        $this->get($this->accessUrl($survey))->assertRedirect(route('filament.vendor.auth.login'));
        $this->get($this->accessUrl($other))->assertRedirect(route('filament.vendor.auth.login'));
    }

    public function test_access_ends_when_the_link_expires(): void
    {
        $survey = $this->survey();
        $this->openLink($survey, 2);

        $this->travel(90)->minutes();
        $this->get($this->accessUrl($survey))->assertOk();

        $this->travel(31)->minutes();
        $this->get($this->accessUrl($survey))->assertRedirect(route('filament.vendor.auth.login'));
    }

    public function test_a_signed_link_without_an_expiry_falls_back_to_the_configured_lifetime(): void
    {
        $survey = $this->survey();
        setting(['vendor_portal.magic_link_expiry_hours' => 3]);

        $this->get(URL::signedRoute('vendor.survey.magic-link', ['survey' => $survey->id]))->assertRedirect();

        $this->travel(2)->hours();
        $this->get($this->accessUrl($survey))->assertOk();

        $this->travel(2)->hours();
        $this->get($this->accessUrl($survey))->assertRedirect(route('filament.vendor.auth.login'));
    }

    public function test_access_to_one_survey_does_not_open_another(): void
    {
        $first = $this->survey();
        $second = $this->survey();
        $this->openLink($first);

        $this->get($this->accessUrl($first))->assertOk();
        $this->get($this->accessUrl($second))->assertRedirect(route('filament.vendor.auth.login'));
    }

    public function test_legacy_token_link_still_works(): void
    {
        $survey = $this->survey();

        $url = $this->get('/survey/'.$survey->access_token)->assertRedirect()->headers->get('Location');
        $this->get($url)->assertRedirect($this->accessUrl($survey));
        $this->get($this->accessUrl($survey))->assertOk();

        $this->get('/survey/'.str_repeat('x', 64))->assertNotFound();
    }

    public function test_a_link_stops_working_when_the_survey_gets_another_respondent(): void
    {
        $survey = $this->survey();
        $url = $survey->getPublicUrl();
        $this->assertStringNotContainsString(self::RESPONDENT, urldecode($url));

        $survey->update(['respondent_email' => 'successor@vendor.example']);

        $this->get($url)->assertForbidden();
        $this->get($survey->getPublicUrl())->assertRedirect($this->accessUrl($survey));
    }

    public function test_links_sent_before_they_named_the_respondent_still_work(): void
    {
        $survey = $this->survey();
        $url = URL::temporarySignedRoute('vendor.survey.magic-link', now()->addHour(), ['survey' => $survey->id]);

        $this->get($url)->assertRedirect($this->accessUrl($survey));
    }

    public function test_survey_past_its_link_expiration_date_is_refused(): void
    {
        $survey = $this->survey(['expiration_date' => now()->subDays(2)]);

        $this->get($survey->getPublicUrl())->assertForbidden();
        $this->get($this->accessUrl($survey))->assertRedirect(route('filament.vendor.auth.login'));
    }

    public function test_surveys_without_an_active_vendor_are_refused(): void
    {
        $checklist = $this->survey(['vendor_id' => null, 'type' => SurveyType::INTERNAL_CHECKLIST]);
        $this->get($checklist->getPublicUrl())->assertNotFound();

        $trashed = $this->survey();
        $url = $trashed->getPublicUrl();
        $trashed->delete();
        $this->get($url)->assertNotFound();

        $survey = $this->survey();
        $this->vendor->delete();
        $this->get($survey->getPublicUrl())->assertForbidden();
    }

    // Every action re-checks access ------------------------------------------

    public static function actions(): array
    {
        return [
            'login' => ['login'],
            'register' => ['register'],
            'setPassword' => ['setPassword'],
            'switchToLogin' => ['switchToLogin'],
            'switchToRegister' => ['switchToRegister'],
        ];
    }

    private function accountFor(string $method): void
    {
        match ($method) {
            'login' => $this->vendorUser(),
            'setPassword' => $this->vendorUser(['password' => null]),
            default => null,
        };
    }

    private function assertNothingHappened(string $method): void
    {
        $this->assertFalse(Auth::guard('vendor')->check());
        $this->assertSame(
            in_array($method, ['login', 'setPassword']) ? 1 : 0,
            VendorUser::withTrashed()->count()
        );

        if ($method === 'setPassword') {
            $this->assertNull(VendorUser::sole()->password);
        }
    }

    #[DataProvider('actions')]
    public function test_actions_are_refused_once_the_link_expired_after_page_load(string $method): void
    {
        $survey = $this->survey();
        $this->accountFor($method);
        $this->openLink($this->survey(), 48); // access to another survey must not help
        $this->openLink($survey, 1);

        $page = $this->fillAction($this->page($survey), $method);
        $this->travel(2)->hours();

        $page->call($method)->assertForbidden();
        $this->assertNothingHappened($method);
    }

    #[DataProvider('actions')]
    public function test_actions_are_refused_when_the_respondent_changed_after_page_load(string $method): void
    {
        $survey = $this->survey();
        $this->accountFor($method);
        $this->openLink($survey);

        $page = $this->fillAction($this->page($survey), $method);
        $survey->update(['respondent_email' => 'someone-else@vendor.example']);

        $page->call($method)->assertForbidden();
        $this->assertNothingHappened($method);
    }

    #[DataProvider('actions')]
    public function test_actions_are_refused_when_the_vendor_was_removed_after_page_load(string $method): void
    {
        $survey = $this->survey();
        $this->accountFor($method);
        $this->openLink($survey);

        $page = $this->fillAction($this->page($survey), $method);
        $this->vendor->delete();

        $page->call($method)->assertForbidden();
        $this->assertNothingHappened($method);
    }

    public static function lockedProperties(): array
    {
        return [
            'survey' => ['survey', 12345],
            'surveyRecord' => ['surveyRecord', 12345],
            'surveyRecord attribute' => ['surveyRecord.respondent_email', 'attacker@evil.example'],
            'mode' => ['mode', 'set-password'],
        ];
    }

    #[DataProvider('lockedProperties')]
    public function test_server_owned_properties_cannot_be_changed_by_the_client(string $property, mixed $value): void
    {
        $survey = $this->survey();
        $this->openLink($survey);
        $page = $this->page($survey);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $page->set($property, $value);
    }

    // Set password -----------------------------------------------------------

    public function test_set_password_is_refused_for_an_account_that_has_one(): void
    {
        $survey = $this->survey();
        $user = $this->vendorUser();
        $hash = $user->fresh()->password;
        $this->openLink($survey);

        $page = $this->page($survey)->assertSet('mode', 'login');
        $this->fillAction($page, 'setPassword')->call('setPassword')->assertForbidden();

        $this->assertSame($hash, $user->fresh()->password);
        $this->assertFalse(Auth::guard('vendor')->check());
    }

    public function test_set_password_is_refused_when_the_account_got_a_password_after_page_load(): void
    {
        $survey = $this->survey();
        $user = $this->vendorUser(['password' => null]);
        $this->openLink($survey);
        $page = $this->fillAction($this->page($survey)->assertSet('mode', 'set-password'), 'setPassword');

        $user->update(['password' => Hash::make(self::OLD_PASSWORD)]);
        $hash = $user->fresh()->password;

        $page->call('setPassword')->assertForbidden();
        $this->assertSame($hash, $user->fresh()->password);
    }

    public function test_set_password_is_refused_for_a_revoked_account(): void
    {
        $survey = $this->survey();
        $user = $this->vendorUser(['password' => null]);
        $this->openLink($survey);
        $page = $this->fillAction($this->page($survey), 'setPassword');

        $user->delete();

        $page->call('setPassword')->assertForbidden();
        $this->assertNull(VendorUser::withTrashed()->find($user->id)->password);
        $this->assertFalse(Auth::guard('vendor')->check());
    }

    public function test_set_password_is_refused_when_the_survey_has_no_respondent(): void
    {
        $survey = $this->survey(['respondent_email' => null]);
        $user = $this->vendorUser(['password' => null]);
        $this->openLink($survey);

        $this->fillAction($this->page($survey), 'setPassword')
            ->set('passwordData.email', self::RESPONDENT)
            ->call('setPassword')
            ->assertForbidden();

        $this->assertNull($user->fresh()->password);
    }

    #[DataProvider('invitedEmails')]
    public function test_invited_user_without_a_password_can_set_one(string $accountEmail): void
    {
        $survey = $this->survey();
        $user = $this->vendorUser(['password' => null, 'email' => $accountEmail]);
        $this->openLink($survey);

        $page = $this->page($survey)->assertSet('mode', 'set-password');
        $this->assertRespondUrl($this->fillAction($page, 'setPassword')->call('setPassword'), $survey);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
        $this->assertTrue(Auth::guard('vendor')->user()->is($user));

        // The new account can use the portal, and the link's access was used up.
        $this->get(route('filament.vendor.resources.surveys.respond', ['record' => $survey->id]))->assertOk();
        Auth::guard('vendor')->logout();
        $this->get($this->accessUrl($survey))->assertRedirect(route('filament.vendor.auth.login'));
    }

    public static function invitedEmails(): array
    {
        return ['same case' => [self::RESPONDENT], 'other case' => ['Respondent@Vendor.example']];
    }

    public function test_set_password_is_rate_limited(): void
    {
        $survey = $this->survey();
        $user = $this->vendorUser(['password' => null]);
        $this->openLink($survey);
        $page = $this->page($survey);

        for ($i = 0; $i < 5; $i++) {
            $page->call('setPassword')->assertHasErrors('passwordData.password');
        }

        $this->fillAction($page, 'setPassword')->call('setPassword')->assertNotified('Too many attempts');
        $this->assertNull($user->fresh()->password);
    }

    // Register ---------------------------------------------------------------

    public function test_only_the_respondent_address_can_be_registered(): void
    {
        $survey = $this->survey();
        $this->openLink($survey);

        $this->fillAction($this->page($survey), 'register', 'attacker@evil.example')
            ->call('register')
            ->assertHasErrors('registerData.email');

        $this->assertSame(0, VendorUser::count());
        $this->assertFalse(Auth::guard('vendor')->check());
    }

    #[DataProvider('invitedEmails')]
    public function test_respondent_can_register(string $submittedEmail): void
    {
        $survey = $this->survey();
        $this->openLink($survey);

        $page = $this->fillAction($this->page($survey), 'register', $submittedEmail)->call('register');
        $this->assertRespondUrl($page, $survey);

        $user = VendorUser::sole();
        $this->assertSame(self::RESPONDENT, $user->email);
        $this->assertSame($this->vendor->id, $user->vendor_id);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->password));
        // The link was issued for this address.
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Auth::guard('vendor')->user()->is($user));

        $this->get(route('filament.vendor.resources.surveys.respond', ['record' => $survey->id]))->assertOk();
        $this->get(route('filament.vendor.resources.surveys.index'))->assertOk();
    }

    public function test_link_holder_can_register_when_the_survey_has_no_respondent(): void
    {
        $survey = $this->survey(['respondent_email' => null]);
        $this->openLink($survey);

        $page = $this->page($survey)->assertSet('mode', 'login')->call('switchToRegister')->assertSet('mode', 'register');
        $page = $this->fillAction($page, 'register', 'own-address@vendor.example')->call('register');
        $this->assertRespondUrl($page, $survey);

        $user = VendorUser::sole();
        $this->assertSame('own-address@vendor.example', $user->email);
        $this->assertSame($this->vendor->id, $user->vendor_id);
        $this->assertNull($user->email_verified_at);

        // An unconfirmed address does not lock the vendor out of its own surveys.
        $this->assertSurveyIsVisible($survey, true);
    }

    public function test_link_holder_cannot_claim_the_address_of_another_vendors_respondent(): void
    {
        $this->survey(['vendor_id' => Vendor::factory()->create()->id, 'respondent_email' => 'victim@other.example']);
        $survey = $this->survey(['respondent_email' => null]);
        $this->openLink($survey);

        $this->fillAction($this->page($survey), 'register', 'Victim@Other.example')
            ->call('register')
            ->assertNotified('Email cannot be registered');

        $this->assertSame(0, VendorUser::count());
        $this->assertFalse(Auth::guard('vendor')->check());
    }

    #[DataProvider('invitedEmails')]
    public function test_registering_an_address_that_has_an_account_asks_to_sign_in(string $accountEmail): void
    {
        $survey = $this->survey();
        $user = $this->vendorUser(['email' => $accountEmail]);
        $hash = $user->fresh()->password;
        $this->openLink($survey);

        $page = $this->page($survey)->call('switchToRegister');
        $this->fillAction($page, 'register')
            ->call('register')
            ->assertNotified('Account already exists')
            ->assertSet('mode', 'login');

        $this->assertSame($hash, VendorUser::sole()->password);
        $this->assertFalse(Auth::guard('vendor')->check());
    }

    #[DataProvider('invitedEmails')]
    public function test_address_of_a_revoked_account_cannot_be_registered_again(string $accountEmail): void
    {
        $survey = $this->survey();
        $this->vendorUser(['email' => $accountEmail])->delete();
        $this->openLink($survey);

        $this->fillAction($this->page($survey), 'register')->call('register')->assertOk()->assertNoRedirect();

        $this->assertSame(0, VendorUser::count());
        $this->assertSame(1, VendorUser::withTrashed()->count());
        $this->assertFalse(Auth::guard('vendor')->check());
    }

    public function test_an_address_the_database_already_holds_never_causes_a_server_error(): void
    {
        $this->requireSqlite();

        // SQLite's lower() leaves the accented letter alone, so only the unique index notices this one.
        $address = "\u{c9}milie@vendor.example";
        $survey = $this->survey(['respondent_email' => null]);
        $this->vendorUser(['email' => $address]);
        $this->openLink($survey);

        $this->fillAction($this->page($survey), 'register', $address)
            ->call('register')
            ->assertNotified('Email cannot be registered');

        $this->assertSame(1, VendorUser::count());
        $this->assertFalse(Auth::guard('vendor')->check());
    }

    // Login ------------------------------------------------------------------

    public function test_respondent_can_sign_in_even_from_another_vendor(): void
    {
        $survey = $this->survey();
        $user = $this->vendorUser(['vendor_id' => Vendor::factory()->create()->id]);
        $this->openLink($survey);

        $page = $this->page($survey)->assertSet('mode', 'login')->assertSet('loginData.email', self::RESPONDENT);
        $this->assertRespondUrl($this->fillAction($page, 'login')->call('login'), $survey);

        $this->assertTrue(Auth::guard('vendor')->user()->is($user));
    }

    public function test_sign_in_is_refused_for_a_wrong_password_or_an_unrelated_vendor(): void
    {
        $survey = $this->survey();
        $this->vendorUser();
        $this->vendorUser(['email' => 'outsider@other.example', 'vendor_id' => Vendor::factory()->create()->id]);
        $this->openLink($survey);

        $this->fillAction($this->page($survey), 'login')
            ->set('loginData.password', 'wrong')
            ->call('login')
            ->assertNotified('Invalid credentials');

        $this->fillAction($this->page($survey), 'login', 'outsider@other.example')
            ->call('login')
            ->assertNotified('Access denied');

        $this->assertFalse(Auth::guard('vendor')->check());
    }

    // Confirmed addresses ----------------------------------------------------

    private function assertSurveyIsVisible(Survey $survey, bool $visible): void
    {
        foreach (['view', 'respond'] as $page) {
            $response = $this->get(route("filament.vendor.resources.surveys.{$page}", ['record' => $survey->id]));
            $visible ? $response->assertOk() : $this->assertContains($response->status(), [403, 404]);
        }

        Filament::setCurrentPanel(Filament::getPanel('vendor'));
        $list = Livewire::test(ListSurveys::class)->assertOk();
        $visible ? $list->assertCanSeeTableRecords([$survey]) : $list->assertCanNotSeeTableRecords([$survey]);
    }

    public function test_a_typed_address_gives_no_access_to_another_vendors_survey_until_its_link_is_opened(): void
    {
        // Register a typed address through a survey that names no respondent.
        $own = $this->survey(['respondent_email' => null]);
        $this->openLink($own);
        $page = $this->fillAction($this->page($own)->call('switchToRegister'), 'register', self::RESPONDENT);
        $this->assertRespondUrl($page->call('register'), $own);
        $user = VendorUser::sole();

        // Another vendor assigns a survey to that address later on.
        $other = $this->survey(['vendor_id' => Vendor::factory()->create()->id]);
        $this->assertSurveyIsVisible($other, false);
        $this->assertSurveyIsVisible($own, true);
        $this->assertNull($user->fresh()->email_verified_at);

        // Opening the link that was issued for the address, and signing in there, confirms it.
        $this->openLink($other);
        $this->assertFalse(Auth::guard('vendor')->check());
        $page = $this->page($other)->assertSet('mode', 'login')
            ->set('loginData.password', self::NEW_PASSWORD)
            ->call('login');
        $this->assertRespondUrl($page, $other);

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSurveyIsVisible($other, true);
        $this->assertSurveyIsVisible($own, true);
    }

    public function test_a_confirmed_address_only_opens_surveys_sent_to_it(): void
    {
        $outside = Vendor::factory()->create()->id;
        $theirs = $this->survey(['vendor_id' => $outside, 'respondent_email' => 'RESPONDENT@Vendor.example']);
        $unrelated = $this->survey(['vendor_id' => $outside, 'respondent_email' => 'somebody@vendor.example']);
        $unnamed = $this->survey(['vendor_id' => $outside, 'respondent_email' => null]);

        $this->actingAs($this->vendorUser(['email_verified_at' => now()]), 'vendor');

        $this->assertSurveyIsVisible($theirs, true);
        $this->assertSurveyIsVisible($unrelated, false);
        $this->assertSurveyIsVisible($unnamed, false);
    }

    public function test_accounts_from_before_the_upgrade_must_confirm_their_address(): void
    {
        $otherVendor = Vendor::factory()->create();
        $survey = $this->survey();
        $account = $this->vendorUser(['vendor_id' => $otherVendor->id, 'email_verified_at' => now()]);
        $ownSurvey = $this->survey(['vendor_id' => $otherVendor->id, 'respondent_email' => null]);

        (require database_path('migrations/2026_12_28_000000_reset_vendor_user_email_verification.php'))->up();

        $account->refresh();
        $this->assertFalse($account->can('view', $survey));
        $this->assertTrue($account->can('view', $ownSurvey));

        $this->openLink($survey);
        $this->assertRespondUrl($this->fillAction($this->page($survey), 'login')->call('login'), $survey);
        $this->assertTrue($account->fresh()->can('view', $survey));
    }

    public function test_signing_in_with_a_wrong_password_does_not_confirm_the_address(): void
    {
        $survey = $this->survey();
        $user = $this->vendorUser();
        $this->openLink($survey);

        $this->page($survey)->set('loginData.password', 'wrong')->call('login')->assertNotified('Invalid credentials');

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_signing_in_does_not_confirm_an_address_the_link_was_not_issued_for(): void
    {
        $colleague = $this->vendorUser(['email' => 'colleague@vendor.example']);

        foreach ([self::RESPONDENT, null] as $respondent) {
            $survey = $this->survey(['respondent_email' => $respondent]);
            $this->openLink($survey);
            $page = $this->fillAction($this->page($survey), 'login', 'colleague@vendor.example')->call('login');
            $this->assertRespondUrl($page, $survey);

            $this->assertNull($colleague->fresh()->email_verified_at);
            Auth::guard('vendor')->logout();
        }
    }

    public function test_mixed_case_respondent_from_another_vendor_can_set_a_password_and_open_the_survey(): void
    {
        $survey = $this->survey();
        $user = $this->vendorUser([
            'vendor_id' => Vendor::factory()->create()->id,
            'email' => 'Respondent@Vendor.example',
            'password' => null,
        ]);
        $this->openLink($survey);

        $page = $this->page($survey)->assertSet('mode', 'set-password');
        $this->assertRespondUrl($this->fillAction($page, 'setPassword')->call('setPassword'), $survey);

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSurveyIsVisible($survey, true);
    }

    // Links follow the survey's respondent and vendor ------------------------

    public function test_a_link_and_open_page_stop_working_when_the_survey_moves_to_another_vendor(): void
    {
        $survey = $this->survey();
        $url = $survey->getPublicUrl();
        $this->openLink($survey);
        $page = $this->fillAction($this->page($survey), 'register');

        $survey->update(['vendor_id' => Vendor::factory()->create()->id]);

        $page->call('register')->assertForbidden();
        $this->assertSame(0, VendorUser::count());

        $this->startNewProcess();
        $this->get($this->accessUrl($survey))->assertRedirect(route('filament.vendor.auth.login'));
        $this->get($url)->assertForbidden();

        $this->openLink($survey);
        $this->get($this->accessUrl($survey))->assertOk();
    }

    public static function surveyChanges(): array
    {
        return [
            'another respondent' => [fn () => ['respondent_email' => 'successor@vendor.example'], true],
            'no respondent' => [fn () => ['respondent_email' => null], true],
            'another vendor' => [fn () => ['vendor_id' => Vendor::factory()->create()->id], true],
            'respondent in another case' => [fn () => ['respondent_email' => 'Respondent@Vendor.example'], false],
            'other fields' => [fn () => ['title' => 'Renamed', 'status' => SurveyStatus::IN_PROGRESS], false],
        ];
    }

    #[DataProvider('surveyChanges')]
    public function test_the_token_link_is_replaced_only_when_the_respondent_or_vendor_changes(\Closure $changes, bool $replaced): void
    {
        $survey = $this->survey();
        $token = $survey->access_token;

        $survey->update($changes());

        $response = $this->get('/survey/'.$token);
        $replaced ? $response->assertNotFound() : $response->assertRedirect();

        $this->assertSame(64, strlen($survey->fresh()->access_token));
        $this->get('/survey/'.$survey->fresh()->access_token)->assertRedirect();
    }

    public function test_expired_surveys_are_refused_but_finished_ones_are_not(): void
    {
        foreach (SurveyStatus::cases() as $status) {
            $survey = $this->survey(['status' => $status]);
            $response = $this->get($survey->getPublicUrl());

            $status === SurveyStatus::EXPIRED
                ? $response->assertForbidden()
                : $response->assertRedirect($this->accessUrl($survey));
        }

        $survey = $this->survey();
        $this->openLink($survey);
        $page = $this->fillAction($this->page($survey), 'register');
        $survey->update(['status' => SurveyStatus::EXPIRED]);
        $page->call('register')->assertForbidden();
        $this->assertSame(0, VendorUser::count());
    }

    // Databases that ignore accents ------------------------------------------

    /**
     * MySQL's default collation matches jose@ with josé@. Make SQLite do the same for
     * the case-insensitive lookups, which all go through lower().
     */
    private function ignoreAccentsInLookups(): void
    {
        $this->requireSqlite();

        DB::connection()->getPdo()->sqliteCreateFunction(
            'lower',
            fn (?string $value): ?string => $value === null ? null : Str::lower(Str::ascii($value)),
            1
        );
    }

    public function test_an_account_that_differs_by_an_accent_is_never_used(): void
    {
        $this->ignoreAccentsInLookups();
        $survey = $this->survey(['respondent_email' => 'jose@vendor.example']);
        $pending = $this->vendorUser(['email' => 'josé@vendor.example', 'password' => null]);
        $this->openLink($survey);

        $page = $this->page($survey)->assertSet('mode', 'register')->assertSet('loginData.email', 'jose@vendor.example');
        $this->fillAction($page, 'setPassword')->call('setPassword')->assertForbidden();
        $this->assertNull($pending->fresh()->password);

        $pending->update(['password' => Hash::make(self::OLD_PASSWORD)]);
        $this->fillAction($this->page($survey), 'login', 'jose@vendor.example')
            ->call('login')
            ->assertNotified('Invalid credentials');
        $this->assertNull($pending->fresh()->email_verified_at);
        $this->assertFalse(Auth::guard('vendor')->check());
    }

    public function test_the_right_account_is_found_next_to_one_that_differs_by_an_accent(): void
    {
        $this->ignoreAccentsInLookups();
        $outside = Vendor::factory()->create()->id;
        $survey = $this->survey(['respondent_email' => 'jose@vendor.example']);
        $other = $this->vendorUser(['email' => 'josé@vendor.example', 'password' => null, 'vendor_id' => $outside]);
        $user = $this->vendorUser(['email' => 'jose@vendor.example', 'password' => null, 'vendor_id' => $outside]);
        $this->openLink($survey);

        $page = $this->page($survey)->assertSet('mode', 'set-password');
        $this->assertRespondUrl($this->fillAction($page, 'setPassword')->call('setPassword'), $survey);

        $this->assertTrue(Auth::guard('vendor')->user()->is($user));
        $this->assertNull($other->fresh()->password);
    }

    public function test_the_survey_list_ignores_a_respondent_that_differs_by_an_accent(): void
    {
        $this->ignoreAccentsInLookups();
        $outside = Vendor::factory()->create()->id;
        $theirs = $this->survey(['vendor_id' => $outside, 'respondent_email' => 'Jose@vendor.example']);
        $other = $this->survey(['vendor_id' => $outside, 'respondent_email' => 'josé@vendor.example']);

        $this->actingAs($this->vendorUser(['email' => 'jose@vendor.example', 'email_verified_at' => now()]), 'vendor');

        $this->assertSurveyIsVisible($theirs, true);
        $this->assertSurveyIsVisible($other, false);
    }

    public function test_the_account_with_the_same_case_wins_when_two_differ_only_by_case(): void
    {
        $this->requireSqlite();

        $survey = $this->survey();
        $this->vendorUser(['email' => 'Respondent@Vendor.example', 'password' => null]);
        $user = $this->vendorUser(['password' => null]);
        $this->openLink($survey);

        $page = $this->fillAction($this->page($survey), 'setPassword')->call('setPassword');

        $this->assertRespondUrl($page, $survey);
        $this->assertTrue(Auth::guard('vendor')->user()->is($user));
    }

    public function test_an_address_with_an_accented_capital_can_sign_in(): void
    {
        // SQLite's lower() leaves É alone, so the lowercase lookup alone misses this account.
        $survey = $this->survey(['respondent_email' => 'JOSÉ@vendor.example']);
        $user = $this->vendorUser(['email' => 'JOSÉ@vendor.example']);
        $this->openLink($survey);

        $page = $this->page($survey)->assertSet('mode', 'login')
            ->set('loginData.password', self::OLD_PASSWORD)
            ->call('login');

        $this->assertRespondUrl($page, $survey);
        $this->assertTrue(Auth::guard('vendor')->user()->is($user));
    }

    // Set password under concurrency -----------------------------------------

    public function test_a_password_set_while_the_request_runs_is_not_replaced(): void
    {
        $survey = $this->survey();
        $user = $this->vendorUser(['password' => null]);
        $this->openLink($survey);
        $page = $this->fillAction($this->page($survey), 'setPassword');

        // Another request stores a password right after this one has read the account.
        $winner = Hash::make(self::OLD_PASSWORD);
        VendorUser::retrieved(function (VendorUser $retrieved) use ($winner): void {
            DB::table('vendor_users')->where('id', $retrieved->id)->whereNull('password')->update(['password' => $winner]);
        });

        $page->call('setPassword')->assertForbidden();

        $this->assertSame($winner, DB::table('vendor_users')->where('id', $user->id)->value('password'));
        $this->assertFalse(Auth::guard('vendor')->check());
    }

    public function test_set_password_answers_nothing_about_an_account_that_has_one(): void
    {
        $survey = $this->survey();
        $this->vendorUser();
        $this->openLink($survey);

        // Refused outright, before the form is validated.
        $this->page($survey)->call('setPassword')->assertForbidden();
    }

    // Already signed in ------------------------------------------------------

    public function test_signed_in_users_with_access_go_straight_to_the_survey(): void
    {
        $survey = $this->survey();
        $respond = route('filament.vendor.resources.surveys.respond', ['record' => $survey->id]);
        $member = $this->vendorUser(['email' => 'colleague@vendor.example']);
        $respondent = $this->vendorUser([
            'vendor_id' => Vendor::factory()->create()->id,
            'email_verified_at' => now(),
        ]);

        foreach ([$member, $respondent] as $user) {
            // Each person has a browser session of their own.
            $this->flushSession();
            $this->actingAs($user, 'vendor');
            $this->get($survey->getPublicUrl())->assertRedirect($respond);
            $this->get($this->accessUrl($survey))->assertRedirect($respond);
            $this->assertTrue(Auth::guard('vendor')->user()->is($user));
        }
    }

    public function test_signed_in_users_without_access_need_the_link(): void
    {
        $survey = $this->survey();
        $outsider = $this->vendorUser(['email' => 'outsider@other.example', 'vendor_id' => Vendor::factory()->create()->id]);
        $this->actingAs($outsider, 'vendor');

        // A bare page visit neither discloses the survey nor signs them out.
        $this->get($this->accessUrl($survey))->assertRedirect(route('filament.vendor.auth.login'));
        $this->assertTrue(Auth::guard('vendor')->check());

        $this->openLink($survey);
        $this->assertFalse(Auth::guard('vendor')->check());
        $this->get($this->accessUrl($survey))->assertOk();
    }

    public function test_vendor_cannot_reach_an_assessment_that_staff_fill_in(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('vendor'));
        $internal = $this->survey([
            'respondent_email' => null,
            'assigned_to_id' => User::factory()->create()->id,
            'status' => SurveyStatus::IN_PROGRESS,
        ]);
        $sent = $this->survey(['assigned_to_id' => $internal->assigned_to_id]);
        $member = $this->vendorUser();
        $this->actingAs($member, 'vendor');

        Livewire::test(ListSurveys::class)->assertCanSeeTableRecords([$sent])->assertCanNotSeeTableRecords([$internal]);
        $this->assertFalse($member->can('view', $internal));
        $this->get(RespondToSurvey::getUrl(['record' => $internal]))->assertForbidden();
        $this->get(RespondToSurvey::getUrl(['record' => $sent]))->assertOk();
        Auth::guard('vendor')->logout();
        $this->get($internal->getPublicUrl())->assertForbidden();
    }

    /**
     * Checklists are for staff, whatever vendor, respondent or assignee they name.
     */
    public function test_vendor_cannot_reach_a_checklist(): void
    {
        $outside = Vendor::factory()->create()->id;
        $checklist = ['type' => SurveyType::INTERNAL_CHECKLIST];
        $surveys = [
            $this->survey([...$checklist, 'respondent_email' => null]),
            $this->survey($checklist),
            $this->survey([...$checklist, 'vendor_id' => $outside]),
            $this->survey([...$checklist, 'vendor_id' => $outside, 'assigned_to_id' => User::factory()->create()->id]),
        ];
        $member = $this->vendorUser(['email_verified_at' => now()]);
        $this->assertSame([], $member->respondentSurveyIds());

        foreach ($surveys as $survey) {
            $this->flushSession();
            $this->actingAs($member, 'vendor');
            $this->assertSurveyIsVisible($survey, false);
            $this->startNewProcess();
            $this->get($this->accessUrl($survey))->assertRedirect(route('filament.vendor.auth.login'));

            Auth::guard('vendor')->logout();
            $this->get($survey->getPublicUrl())->assertForbidden();

            // The same record as a survey is theirs.
            $survey->update(['type' => SurveyType::VENDOR_ASSESSMENT]);
            $this->actingAs($member, 'vendor');
            $this->assertSurveyIsVisible($survey, true);
        }
    }

    #[DataProvider('respondActions')]
    public function test_an_open_page_does_not_answer_a_checklist(string $method): void
    {
        Filament::setCurrentPanel(Filament::getPanel('vendor'));
        $survey = $this->survey();
        $question = $survey->template->questions()->create(['question_text' => 'Do you encrypt backups?', 'question_type' => QuestionType::TEXT]);
        $this->actingAs($this->vendorUser(), 'vendor');
        $page = Livewire::test(RespondToSurvey::class, ['record' => $survey->id])->assertOk()->set('data.question_'.$question->id, 'Yes');

        $survey->update(['type' => SurveyType::INTERNAL_CHECKLIST]);

        $page->call($method)->assertForbidden();
        $this->assertSame([SurveyStatus::SENT, 0], [$survey->fresh()->status, $survey->answers()->count()]);
    }

    #[DataProvider('actions')]
    public function test_link_access_does_not_open_a_checklist(string $method): void
    {
        $survey = $this->survey();
        $this->accountFor($method);
        $this->openLink($survey);
        $page = $this->fillAction($this->page($survey), $method);

        $survey->update(['type' => SurveyType::INTERNAL_CHECKLIST]);

        $page->call($method)->assertForbidden();
        $this->assertNothingHappened($method);
    }

    public function test_the_respondent_of_a_checklist_does_not_reserve_the_address(): void
    {
        $this->survey(['vendor_id' => Vendor::factory()->create()->id, 'respondent_email' => 'staff@other.example', 'type' => SurveyType::INTERNAL_CHECKLIST]);
        $survey = $this->survey(['respondent_email' => null]);
        $this->openLink($survey);

        $page = $this->fillAction($this->page($survey)->call('switchToRegister'), 'register', 'staff@other.example')->call('register');

        $this->assertRespondUrl($page, $survey);
    }

    #[DataProvider('respondActions')]
    public function test_an_open_page_stops_working_when_the_survey_is_deleted(string $method): void
    {
        Filament::setCurrentPanel(Filament::getPanel('vendor'));
        $survey = $this->survey();
        $this->actingAs($this->vendorUser(), 'vendor');
        $page = Livewire::test(RespondToSurvey::class, ['record' => $survey->id])->assertOk();

        $survey->delete();

        $page->call($method)->assertNotFound();
        $this->assertSame(SurveyStatus::SENT, Survey::withTrashed()->find($survey->id)->status);
    }

    public function test_link_access_ends_when_the_signed_link_expires(): void
    {
        $survey = $this->survey();

        $this->startNewProcess();
        $this->json('GET', $survey->getPublicUrl(1), ['expires' => now()->addYear()->getTimestamp()])->assertRedirect();
        $this->get($this->accessUrl($survey))->assertOk();

        $this->travel(2)->hours();
        $this->get($this->accessUrl($survey))->assertRedirect(route('filament.vendor.auth.login'));
    }

    #[DataProvider('accountChanges')]
    public function test_a_sign_in_link_stops_working_when_the_account_changes(\Closure $changes, bool $works): void
    {
        $user = $this->vendorUser();
        $url = $user->getMagicLoginUrl(now()->addHour());

        $user->fresh()->update($changes());

        $works ? $this->post($url)->assertRedirect() : $this->post($url)->assertForbidden();
        $this->assertSame($works, Auth::guard('vendor')->check());
    }

    public static function accountChanges(): array
    {
        return [
            'name' => [fn () => ['name' => 'Renamed'], true],
            'email' => [fn () => ['email' => 'successor@vendor.example'], false],
            'vendor' => [fn () => ['vendor_id' => Vendor::factory()->create()->id], false],
            'password' => [fn () => ['password' => Hash::make(self::NEW_PASSWORD)], false],
        ];
    }

    public function test_an_address_changed_by_staff_is_not_confirmed(): void
    {
        $user = $this->vendorUser(['vendor_id' => Vendor::factory()->create()->id, 'email' => 'old@other.example', 'email_verified_at' => now()])->fresh();
        $survey = $this->survey();

        $user->update(['name' => 'Renamed', 'email' => 'OLD@other.example']);
        $this->assertNotNull($user->fresh()->email_verified_at);

        $user->update(['email' => self::RESPONDENT]);
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertFalse($user->fresh()->can('view', $survey));
    }

    // Other portal pages -----------------------------------------------------

    public function test_profile_email_only_changes_after_the_new_address_is_verified(): void
    {
        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('vendor'));
        $user = $this->vendorUser(['email' => 'colleague@vendor.example']);
        $this->actingAs($user, 'vendor');

        Livewire::test(EditProfile::class)
            ->set('data.email', 'victim@other.example')
            ->set('data.currentPassword', self::OLD_PASSWORD)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('colleague@vendor.example', $user->fresh()->email);

        $url = null;
        Notification::assertSentOnDemand(
            VerifyEmailChange::class,
            function (VerifyEmailChange $notification, array $channels, object $notifiable) use (&$url): bool {
                $url = $notification->url;

                return $notifiable->routes['mail'] === 'victim@other.example';
            }
        );

        $this->get($url)->assertRedirect();
        $this->assertSame('victim@other.example', $user->fresh()->email);
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    #[DataProvider('respondActions')]
    public function test_survey_answers_are_locked_once_submitted_even_from_an_open_page(string $method): void
    {
        Filament::setCurrentPanel(Filament::getPanel('vendor'));
        $survey = $this->survey();
        $this->actingAs($this->vendorUser(), 'vendor');

        $question = $survey->template->questions()->create([
            'question_text' => 'Do you encrypt backups?',
            'question_type' => QuestionType::TEXT,
        ]);

        $page = Livewire::test(RespondToSurvey::class, ['record' => $survey->id])->assertOk();
        $survey->update(['status' => SurveyStatus::PENDING_SCORING]);

        $page->set('data.question_'.$question->id, 'Changed after submission')
            ->call($method)
            ->assertRedirect(SurveyResource::getUrl('view', ['record' => $survey]));

        $this->assertSame(SurveyStatus::PENDING_SCORING, $survey->fresh()->status);
        $this->assertSame(0, $survey->answers()->count());
    }

    #[DataProvider('respondActions')]
    public function test_survey_cannot_be_answered_after_the_session_switched_to_an_unrelated_user(string $method): void
    {
        Filament::setCurrentPanel(Filament::getPanel('vendor'));
        $survey = $this->survey();
        $this->actingAs($this->vendorUser(), 'vendor');
        $page = Livewire::test(RespondToSurvey::class, ['record' => $survey->id])->assertOk();

        $this->actingAs($this->vendorUser([
            'email' => 'outsider@other.example',
            'vendor_id' => Vendor::factory()->create()->id,
        ]), 'vendor');

        $page->call($method)->assertForbidden();
        $this->assertSame(SurveyStatus::SENT, $survey->fresh()->status);
    }

    public function test_survey_being_answered_cannot_be_swapped_by_the_client(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('vendor'));
        $survey = $this->survey();
        $this->actingAs($this->vendorUser(), 'vendor');
        $page = Livewire::test(RespondToSurvey::class, ['record' => $survey->id])->assertOk();

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $page->set('record', $this->survey()->id);
    }

    public function test_an_open_survey_page_stops_showing_questions_once_access_is_gone(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('vendor'));
        $survey = $this->survey();
        $survey->template->questions()->create([
            'question_text' => 'Do you encrypt backups?',
            'question_type' => QuestionType::TEXT,
        ]);
        $this->actingAs($this->vendorUser([
            'vendor_id' => Vendor::factory()->create()->id,
            'email_verified_at' => now(),
        ]), 'vendor');

        $page = Livewire::test(RespondToSurvey::class, ['record' => $survey->id])->assertSee('Do you encrypt backups?');
        $page->call('$refresh')->assertOk()->assertSee('Do you encrypt backups?');

        // Closing the survey alone does not interrupt somebody who may still see it.
        $survey->update(['status' => SurveyStatus::COMPLETED]);
        $page->call('$refresh')->assertOk()->assertNoRedirect();

        $survey->update(['respondent_email' => 'successor@vendor.example']);
        $page->call('$refresh')->assertForbidden();
    }

    public static function respondActions(): array
    {
        return ['save' => ['save'], 'submit' => ['submit']];
    }
}
