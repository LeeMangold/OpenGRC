<?php

namespace Tests\Feature;

use App\Enums\AccessRequestStatus;
use App\Enums\SurveyStatus;
use App\Enums\SurveyType;
use App\Filament\Admin\Resources\UserResource\Pages\ListUsers;
use App\Filament\Admin\Resources\VendorUserResource\Pages\ListVendorUsers;
use App\Filament\Resources\AuditResource\Pages\ImportIrl;
use App\Filament\Resources\SurveyResource\Pages\ListSurveys;
use App\Filament\Resources\TrustCenterAccessRequestResource\Pages\ListTrustCenterAccessRequests;
use App\Filament\Resources\TrustCenterAccessRequestResource\Pages\ViewTrustCenterAccessRequest;
use App\Filament\Resources\VendorResource\Pages\ListVendors;
use App\Filament\Widgets\SurveysTableWidget;
use App\Http\Controllers\BundleController;
use App\Models\Audit;
use App\Models\Bundle;
use App\Models\Standard;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\TrustCenterAccessRequest;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorUser;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use JsonException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Support\CallsFilamentActions;
use Tests\TestCase;

/**
 * When something fails, the page says what happened and what to do next. The text of the exception
 * goes to the log only.
 */
class ExceptionTextTest extends TestCase
{
    use CallsFilamentActions;
    use RefreshDatabase;

    private const string SERVER_ANSWER = '535 5.7.8 mailer@mail.internal refused';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel('app');
        Exceptions::fake();
    }

    #[Test]
    public function a_survey_that_could_not_be_emailed_is_still_marked_as_sent_in_the_list_of_surveys(): void
    {
        $survey = $this->survey();
        $page = $this->openPage(ListSurveys::class, ['List Surveys', 'Read Surveys', 'Update Surveys']);
        $this->breakMail();

        $page->callAction(TestAction::make('send_invitation')->table($survey));

        $this->assertMailFailureExplained('The survey was marked as sent. The email was not sent. Please use "Resend Invitation"');
        $this->assertSame(SurveyStatus::SENT, $survey->fresh()->status);

        $page->callAction(TestAction::make('resend_invitation')->table($survey));
        $this->assertMailFailureExplained('The email was not sent. Please try again', times: 2);
    }

    #[Test]
    public function a_survey_that_could_not_be_emailed_stays_a_draft_in_the_widget(): void
    {
        $survey = $this->survey();
        $page = $this->openPage(SurveysTableWidget::class, ['List Surveys', 'Read Surveys', 'Update Surveys']);
        $action = TestAction::make('send_invitation')->table($survey);
        $this->breakMail();

        $page->callAction($action);
        $this->assertMailFailureExplained('The email was not sent. Please try again');
        $this->assertSame(SurveyStatus::DRAFT, $survey->fresh()->status);

        $this->repairMail();
        $page->callAction($action);
        $this->assertSame(SurveyStatus::SENT, $survey->fresh()->status);
    }

    #[Test]
    public function a_survey_for_a_vendor_that_could_not_be_emailed_stays_a_draft(): void
    {
        $vendor = Vendor::factory()->create();
        $page = $this->openPage(ListVendors::class, ['Create Surveys', 'Update Vendors']);
        $this->breakMail();

        $page->callAction(TestAction::make('send_survey')->table($vendor), [
            'survey_template_id' => $this->template()->id, 'respondent_email' => 'vendor@example.com',
        ])->assertHasNoFormErrors();

        $this->assertMailFailureExplained('The survey was created as a draft. The email was not sent.');
        $this->assertSame(SurveyStatus::DRAFT, $vendor->surveys()->sole()->status);
    }

    #[Test]
    public function an_invited_user_is_created_when_the_email_could_not_be_sent(): void
    {
        setting(['general.url' => 'https://grc.example.com']);
        $page = $this->openPage(ListUsers::class, ['Manage Users'], 'admin');
        $this->breakMail();

        $page->callAction('create', ['name' => 'New', 'email' => 'new@example.com', 'role' => 'Regular User'])->assertHasNoFormErrors();

        $this->assertMailFailureExplained('The email was not sent. Please use "Re-invite User"');
        $this->assertTrue(User::where('email', 'new@example.com')->sole()->hasRole('Regular User'));
    }

    /**
     * @return array<string, array{string, bool, string}>
     */
    public static function newPasswords(): array
    {
        return [
            'forced reset' => ['reset_password', true, 'Please use "Force Password Reset" to try again'],
            'new invitation' => ['reinvite', false, 'Please use "Re-invite User" to try again'],
        ];
    }

    #[Test]
    #[DataProvider('newPasswords')]
    public function a_new_password_that_could_not_be_emailed_is_explained(string $action, bool $wasActive, string $next): void
    {
        // Without the address in the settings, the emails link to the configured one.
        setting(['general.url' => null]);
        $user = User::factory()->create();
        $user->forceFill(['last_activity' => $wasActive ? now() : null, 'password_reset_required' => false])->save();
        $page = $this->openPage(ListUsers::class, ['Manage Users'], 'admin');
        $this->breakMail();

        $page->callAction(TestAction::make($action)->table($user));

        $this->assertMailFailureExplained('The old password no longer works. The email was not sent. '.$next);
        $this->assertNotSame($user->password, $user->fresh()->password);
        $this->assertTrue((bool) $user->fresh()->password_reset_required);
    }

    #[Test]
    public function invitations_that_were_not_sent_are_not_counted_as_sent(): void
    {
        $contacts = collect(['a', 'b'])->map(fn (string $name): VendorUser => VendorUser::create([
            'vendor_id' => Vendor::factory()->create()->id, 'name' => $name, 'email' => "{$name}@example.com",
        ]));
        $page = $this->openPage(ListVendorUsers::class, ['Update Vendors', 'Manage Users'], 'admin');
        $this->breakMail();

        $page->selectTableRecords($contacts)->callAction(TestAction::make('resend_invitations')->table()->bulk());

        $this->assertMailFailureExplained('2 invitation(s) could not be sent.', 'Sent 0 invitation(s)', times: 2);
    }

    /** @return array<string, array{class-string, string, AccessRequestStatus, string}> */
    public static function decisions(): array
    {
        $approved = 'The access was approved. The email was not sent. Please copy the access link';
        $rejected = 'The request was rejected. The email was not sent. Please inform the requester';

        return [
            'approve in the list' => [ListTrustCenterAccessRequests::class, 'approve', AccessRequestStatus::APPROVED, $approved],
            'reject in the list' => [ListTrustCenterAccessRequests::class, 'reject', AccessRequestStatus::REJECTED, $rejected],
            'approve on the page' => [ViewTrustCenterAccessRequest::class, 'approve', AccessRequestStatus::APPROVED, $approved],
            'reject on the page' => [ViewTrustCenterAccessRequest::class, 'reject', AccessRequestStatus::REJECTED, $rejected],
        ];
    }

    /** @param  class-string  $component */
    #[Test]
    #[DataProvider('decisions')]
    public function a_decision_on_an_access_request_stands_when_the_email_could_not_be_sent(string $component, string $action, AccessRequestStatus $status, string $explanation): void
    {
        $request = TrustCenterAccessRequest::create([
            'requester_name' => 'Requester', 'requester_email' => 'requester@example.com', 'requester_company' => 'Company',
            'nda_agreed' => true, 'status' => AccessRequestStatus::PENDING,
        ]);
        $isList = $component === ListTrustCenterAccessRequests::class;
        $page = $this->openPage($component, ['Manage Trust Access'], parameters: $isList ? [] : ['record' => $request->id]);
        $this->breakMail();

        $page->callAction($isList ? TestAction::make($action)->table($request) : $action);

        $this->assertMailFailureExplained($explanation);
        $this->assertSame($status, $request->fresh()->status);
    }

    #[Test]
    public function a_list_of_bundles_that_was_not_fetched_is_not_called_updated(): void
    {
        foreach ([
            [fn () => throw new ConnectionException('cURL error 6: Could not resolve proxy.internal'), 'could not be reached', ConnectionException::class],
            [fn () => Http::response('Denied by proxy.internal', 403), 'could not be reached', RequestException::class],
            [fn () => Http::response('<html>proxy.internal</html>'), 'did not send a valid list', JsonException::class],
        ] as [$answer, $explanation, $exception]) {
            Http::swap(new Factory);
            Http::fake($answer);

            BundleController::retrieve();

            $this->assertShown('Error Updating Repository', $explanation, 'proxy.internal');
            Exceptions::assertReported($exception);
        }

        $this->assertSame(0, Bundle::count());
    }

    #[Test]
    public function a_bundle_that_is_not_valid_is_not_imported(): void
    {
        $bundle = Bundle::factory()->create(['code' => 'NEW', 'repo_url' => 'https://repo.internal/new.json']);

        foreach (['Not JSON', '"text"', '{"code": "NEW"}'] as $content) {
            Http::swap(new Factory);
            Http::fake(['repo.internal/*' => Http::response($content)]);

            BundleController::importBundle($bundle);

            $this->assertShown('Bundle Import Failed', 'is not a valid bundle, so nothing was imported', 'repo.internal');
        }

        Exceptions::assertReportedCount(3);
        $this->assertFalse(Standard::where('code', 'NEW')->exists());
    }

    #[Test]
    public function a_request_list_that_cannot_be_read_is_explained(): void
    {
        $manager = $this->regularUser();
        $this->actingAs($manager);
        $audit = Audit::factory()->inProgress()->create(['manager_id' => $manager->id]);

        foreach ([
            "Audit ID,Request ID,Request Code,Control Code,Details,Assigned To,Due On,Details\n" => ['could not be read as CSV', 'duplicate', 1],
            "audit id,request id,request code,control code,details,assigned to,due on\n{$audit->id},,R-1,C-1,Text,1,01/15/2031\n" => ['written exactly as in the provided template', 'Undefined array key', 2],
        ] as $content => [$explanation, $text, $reported]) {
            $page = Livewire::test(ImportIrl::class, ['record' => $audit->id])->assertOk()
                ->set('irl_file', UploadedFile::fake()->createWithContent('irl.csv', $content));

            $error = $page->errors()->first('irl_file');
            $this->assertStringContainsString($explanation, $error);
            $this->assertStringNotContainsStringIgnoringCase($text, $error);
            Exceptions::assertReportedCount($reported);
        }

        $page->assertNotified('The rows of the file could not be checked')->assertSet('isIrlFileValid', false);
    }

    #[Test]
    public function an_answer_of_a_survey_address_names_only_http_errors(): void
    {
        $this->getJson('/survey/unknown')->assertNotFound()->assertExactJson(['error' => 'Survey not found']);

        Route::get('survey/broken/test', fn () => throw new RuntimeException('SQLSTATE[42S02]: /var/www/secret'));

        config(['app.debug' => false]);
        $this->getJson('/survey/broken/test')->assertStatus(500)->assertExactJson(['error' => 'An error occurred']);
        Exceptions::assertReported(RuntimeException::class);

        config(['app.debug' => true]);
        $this->getJson('/survey/broken/test')->assertStatus(500)->assertExactJson(['error' => 'SQLSTATE[42S02]: /var/www/secret']);
    }

    /**
     * @param  class-string  $component
     * @param  array<string>  $permissions
     * @param  array<string, mixed>  $parameters
     */
    private function openPage(string $component, array $permissions, string $panel = 'app', array $parameters = []): Testable
    {
        Filament::setCurrentPanel(Filament::getPanel($panel));
        $this->actingAs($this->regularUser($permissions));

        return Livewire::test($component, $parameters)->assertOk();
    }

    private function breakMail(): void
    {
        Mail::extend('refusing', fn (): AbstractTransport => new class(self::SERVER_ANSWER) extends AbstractTransport
        {
            public function __construct(private readonly string $answer)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                throw new TransportException($this->answer);
            }

            public function __toString(): string
            {
                return 'refusing';
            }
        });
        config(['mail.mailers.refusing' => ['transport' => 'refusing'], 'mail.default' => 'refusing']);
    }

    private function repairMail(): void
    {
        config(['mail.default' => 'array']);
    }

    private function assertMailFailureExplained(string $explanation, ?string $title = null, int $times = 1): void
    {
        $this->assertShown($title, $explanation, self::SERVER_ANSWER);
        Exceptions::assertReported(fn (TransportException $exception): bool => $exception->getMessage() === self::SERVER_ANSWER);
        Exceptions::assertReportedCount($times);
    }

    /**
     * There is one new notification, and it says this.
     */
    private function assertShown(?string $title, string $explanation, string $secret): void
    {
        app(NotificationMailbox::class)->flush();
        $component = new Notifications;
        $component->mount();
        $component->pullNotifications();
        $notification = $component->notifications->sole();

        $this->assertInstanceOf(Notification::class, $notification);
        $this->assertStringContainsString($explanation, (string) $notification->getBody());
        $this->assertStringNotContainsString($secret, $notification->getTitle().$notification->getBody());

        if ($title !== null) {
            $this->assertSame($title, $notification->getTitle());
        }
    }

    private function template(): SurveyTemplate
    {
        return SurveyTemplate::create(['title' => 'Template', 'status' => 'active', 'type' => SurveyType::VENDOR_ASSESSMENT, 'created_by_id' => User::factory()->create()->id]);
    }

    private function survey(): Survey
    {
        return Survey::create([
            'survey_template_id' => $this->template()->id, 'vendor_id' => Vendor::factory()->create()->id, 'title' => 'Survey',
            'status' => SurveyStatus::DRAFT, 'type' => SurveyType::VENDOR_ASSESSMENT, 'created_by_id' => User::factory()->create()->id,
            'respondent_email' => 'vendor@example.com',
        ])->fresh();
    }
}
