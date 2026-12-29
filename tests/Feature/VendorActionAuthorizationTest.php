<?php

namespace Tests\Feature;

use App\Enums\AccessRequestStatus;
use App\Enums\SurveyStatus;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Enums\VendorDocumentStatus;
use App\Enums\VendorDocumentType;
use App\Filament\Resources\TrustCenterAccessRequestResource\Pages\ListTrustCenterAccessRequests;
use App\Filament\Resources\TrustCenterAccessRequestResource\Pages\ViewTrustCenterAccessRequest;
use App\Filament\Resources\VendorDocumentResource\Pages\ListVendorDocuments;
use App\Filament\Resources\VendorDocumentResource\Pages\ViewVendorDocument;
use App\Filament\Resources\VendorResource\Pages\ListVendors;
use App\Filament\Resources\VendorResource\Pages\ViewVendor;
use App\Filament\Resources\VendorResource\RelationManagers\SurveysRelationManager;
use App\Filament\Resources\VendorResource\RelationManagers\VendorDocumentsRelationManager;
use App\Filament\Resources\VendorResource\RelationManagers\VendorUsersRelationManager;
use App\Filament\Widgets\TrustCenter\PendingAccessRequestsWidget;
use App\Filament\Widgets\VendorsTableWidget;
use App\Mail\SurveyInvitationMail;
use App\Mail\VendorInvitationMail;
use App\Mail\VendorMagicLinkMail;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\TrustCenterAccessRequest;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Models\VendorUser;
use Closure;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ActionCase;
use Tests\Support\CallsFilamentActions;
use Tests\TestCase;

class VendorActionAuthorizationTest extends TestCase
{
    use CallsFilamentActions;
    use RefreshDatabase;

    private const array READ_SURVEYS = ['List Surveys', 'Read Surveys'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFilamentActions();
        Storage::fake(config('filesystems.default'));
    }

    /**
     * @return array<string, array{Closure(): ActionCase}>
     */
    public static function actions(): array
    {
        $cases = [];

        foreach (['approve' => VendorDocumentStatus::APPROVED, 'reject' => VendorDocumentStatus::REJECTED] as $action => $status) {
            foreach (['list' => ListVendorDocuments::class, 'page' => ViewVendorDocument::class, 'vendor tab' => VendorDocumentsRelationManager::class] as $where => $component) {
                $cases["document $where $action"] = [function () use ($component, $action, $status): ActionCase {
                    $document = self::document();

                    return new ActionCase(
                        $component,
                        $component === ViewVendorDocument::class ? $action : TestAction::make($action)->table($document),
                        ['Update Surveys'],
                        fn () => self::assertSame($status, $document->fresh()->status),
                        match ($component) {
                            ViewVendorDocument::class => ['record' => $document->id],
                            VendorDocumentsRelationManager::class => ['ownerRecord' => $document->vendor, 'pageClass' => ViewVendor::class],
                            default => [],
                        },
                        $action === 'approve' && $component === VendorDocumentsRelationManager::class ? [] : ['review_notes' => 'Reviewed'],
                        access: self::READ_SURVEYS,
                    );
                }];
            }
        }

        foreach (['vendor list' => ListVendors::class, 'vendor widget' => VendorsTableWidget::class] as $where => $component) {
            $cases["$where delete"] = [function () use ($component): ActionCase {
                $vendor = Vendor::factory()->create();

                return new ActionCase($component, TestAction::make('delete')->table($vendor), ['Delete Vendors'], fn () => self::assertNull(Vendor::find($vendor->id)));
            }];
            $cases["$where bulk delete"] = [function () use ($component): ActionCase {
                $vendor = Vendor::factory()->create();

                return new ActionCase($component, TestAction::make('delete')->table()->bulk(), ['Delete Vendors'], fn () => self::assertNull(Vendor::find($vendor->id)), selected: [$vendor]);
            }];
        }

        return [
            ...$cases,
            'vendor send_survey' => [function (): ActionCase {
                $vendor = Vendor::factory()->create();

                return new ActionCase(
                    ListVendors::class, TestAction::make('send_survey')->table($vendor), ['Update Vendors'],
                    fn () => self::assertSame(SurveyStatus::SENT, $vendor->surveys()->sole()->status),
                    data: ['survey_template_id' => self::template()->id, 'respondent_email' => 'vendor@example.com'],
                );
            }],
            'vendor widget assess_risk' => [fn (): ActionCase => self::assessRisk(VendorsTableWidget::class)],
            'vendor page assess_risk' => [fn (): ActionCase => self::assessRisk(ViewVendor::class)],
            'vendor tab assess_risk' => [fn (): ActionCase => self::assessRisk(SurveysRelationManager::class)],
            'vendor tab resend_invitation' => [function (): ActionCase {
                $survey = self::survey();

                return new ActionCase(
                    SurveysRelationManager::class, TestAction::make('resend_invitation')->table($survey), ['Update Surveys'],
                    fn () => Mail::assertSent(SurveyInvitationMail::class),
                    ['ownerRecord' => $survey->vendor, 'pageClass' => ViewVendor::class], access: self::READ_SURVEYS,
                );
            }],
            'vendor tab survey bulk delete' => [function (): ActionCase {
                $survey = self::survey();

                return new ActionCase(
                    SurveysRelationManager::class, TestAction::make('delete')->table()->bulk(), ['Delete Surveys'],
                    fn () => self::assertNull(Survey::find($survey->id)),
                    ['ownerRecord' => $survey->vendor, 'pageClass' => ViewVendor::class], selected: [$survey], access: self::READ_SURVEYS,
                );
            }],
            'document bulk delete' => [function (): ActionCase {
                $document = self::document();

                return new ActionCase(
                    ListVendorDocuments::class, TestAction::make('delete')->table()->bulk(), ['Delete Surveys'],
                    fn () => self::assertNull(VendorDocument::find($document->id)), selected: [$document], access: self::READ_SURVEYS,
                );
            }],
            'vendor user create' => [function (): ActionCase {
                $vendor = Vendor::factory()->create();

                return self::onVendorUsers($vendor, TestAction::make('create')->table(),
                    fn () => self::assertSame('new@example.com', $vendor->vendorUsers()->sole()->email),
                    ['name' => 'New', 'email' => 'new@example.com']);
            }],
            'vendor user edit' => [function (): ActionCase {
                $contact = self::vendorUser();

                return self::onVendorUsers($contact->vendor, TestAction::make('edit')->table($contact),
                    fn () => self::assertSame('Renamed', $contact->fresh()->name), ['name' => 'Renamed']);
            }],
            'vendor user resend_invitation' => [function (): ActionCase {
                $contact = self::vendorUser();

                return self::onVendorUsers($contact->vendor, TestAction::make('resend_invitation')->table($contact),
                    fn () => Mail::assertSent(VendorInvitationMail::class));
            }],
            'vendor user send_magic_link' => [function (): ActionCase {
                $contact = self::vendorUser(['password' => bcrypt('secret-password')]);

                return self::onVendorUsers($contact->vendor, TestAction::make('send_magic_link')->table($contact),
                    fn () => Mail::assertSent(VendorMagicLinkMail::class));
            }],
            'vendor user delete' => [function (): ActionCase {
                $contact = self::vendorUser();

                return self::onVendorUsers($contact->vendor, TestAction::make('delete')->table($contact),
                    fn () => self::assertNull(VendorUser::find($contact->id)));
            }],
            'vendor user bulk delete' => [function (): ActionCase {
                $contact = self::vendorUser();
                $case = self::onVendorUsers($contact->vendor, TestAction::make('delete')->table()->bulk(),
                    fn () => self::assertNull(VendorUser::find($contact->id)));
                $case->selected = [$contact];

                return $case;
            }],
        ];
    }

    #[Test]
    #[DataProvider('actions')]
    public function an_action_is_refused_without_its_ability(Closure $case): void
    {
        $this->assertActionRefused($case());
    }

    #[Test]
    #[DataProvider('actions')]
    public function an_action_works_with_exactly_its_ability(Closure $case): void
    {
        $this->assertActionPermitted($case());
    }

    #[Test]
    #[DataProvider('accessRequestBulkActions')]
    public function access_requests_are_decided_in_bulk_by_their_managers(string $action, ?AccessRequestStatus $status): void
    {
        $request = self::accessRequest(AccessRequestStatus::PENDING);
        $case = new ActionCase(
            PendingAccessRequestsWidget::class,
            TestAction::make($action)->table()->bulk(),
            ['Manage Trust Center'],
            fn () => self::assertSame($status, TrustCenterAccessRequest::find($request->id)?->status),
            selected: [$request],
        );

        $this->assertActionRefused($case);
        $this->assertActionPermitted($case);
    }

    /**
     * @return array<string, array{string, AccessRequestStatus|null}>
     */
    public static function accessRequestBulkActions(): array
    {
        return [
            'approve' => ['bulk_approve', AccessRequestStatus::APPROVED],
            'reject' => ['bulk_reject', AccessRequestStatus::REJECTED],
            'delete' => ['delete', null],
        ];
    }

    #[Test]
    #[DataProvider('accessRequestWidgetActions')]
    public function the_access_request_widget_refuses_readers(string $action, AccessRequestStatus $from, AccessRequestStatus $to): void
    {
        $request = self::accessRequest($from);
        $case = new ActionCase(
            PendingAccessRequestsWidget::class,
            TestAction::make($action)->table($request),
            ['Manage Trust Access'],
            fn () => self::assertSame($to, $request->fresh()->status),
        );

        $this->assertActionRefused($case);
        $this->assertActionPermitted($case);
    }

    /**
     * @return array<string, array{string, AccessRequestStatus, AccessRequestStatus}>
     */
    public static function accessRequestWidgetActions(): array
    {
        return [
            'approve' => ['approve', AccessRequestStatus::PENDING, AccessRequestStatus::APPROVED],
            'reject' => ['reject', AccessRequestStatus::PENDING, AccessRequestStatus::REJECTED],
            'revoke' => ['revoke', AccessRequestStatus::APPROVED, AccessRequestStatus::REVOKED],
        ];
    }

    #[Test]
    public function readers_cannot_choose_the_primary_contact(): void
    {
        $contact = self::vendorUser();

        $case = self::onVendorUsers($contact->vendor, TestAction::make('make_primary')->table($contact), fn () => null);

        $this->assertActionRefused($case);
        $this->open($case, $this->regularUser(['Update Vendors']))->assertActionVisible($case->action);
    }

    /**
     * Whoever may open these two pages may decide on requests, so only the pages can refuse.
     */
    #[Test]
    #[DataProvider('accessRequestWidgetActions')]
    public function the_access_request_pages_keep_working_for_their_managers(string $action, AccessRequestStatus $from, AccessRequestStatus $to): void
    {
        $this->actingAs($this->regularUser());
        Livewire::test(ListTrustCenterAccessRequests::class)->assertForbidden();
        Livewire::test(ViewTrustCenterAccessRequest::class, ['record' => self::accessRequest($from)->id])->assertForbidden();

        // The list opens on pending requests, so there is nothing to revoke in it.
        $components = $from === AccessRequestStatus::PENDING
            ? [ListTrustCenterAccessRequests::class, ViewTrustCenterAccessRequest::class]
            : [ViewTrustCenterAccessRequest::class];

        foreach ($components as $component) {
            $request = self::accessRequest($from);
            $onPage = $component === ViewTrustCenterAccessRequest::class;

            $this->assertActionPermitted(new ActionCase(
                $component,
                $onPage ? $action : TestAction::make($action)->table($request),
                [],
                fn () => self::assertSame($to, $request->fresh()->status),
                $onPage ? ['record' => $request->id] : [],
                access: ['Manage Trust Access'],
            ));
        }
    }

    #[Test]
    public function a_security_admin_can_still_assess_a_vendor(): void
    {
        $case = self::assessRisk(ViewVendor::class);
        $case->grant = fn (User $user) => $user->syncRoles('Security Admin');

        $this->assertActionPermitted($case);
    }

    #[Test]
    public function vendor_portal_accounts_have_no_say_over_other_vendor_accounts(): void
    {
        $contact = self::vendorUser();
        $colleague = self::vendorUser(vendor: $contact->vendor);
        $gate = Gate::forUser($contact);

        foreach (['view', 'update', 'delete', 'restore', 'forceDelete'] as $ability) {
            $this->assertFalse($gate->allows($ability, $colleague), $ability);
        }

        foreach (['viewAny', 'create', 'deleteAny', 'restoreAny', 'forceDeleteAny'] as $ability) {
            $this->assertFalse($gate->allows($ability, VendorUser::class), $ability);
        }
    }

    #[Test]
    public function a_vendor_cannot_change_a_document_once_it_is_submitted(): void
    {
        $document = self::document();
        $gate = Gate::forUser(self::vendorUser(vendor: $document->vendor));
        $editable = [VendorDocumentStatus::DRAFT, VendorDocumentStatus::REJECTED];

        foreach (VendorDocumentStatus::cases() as $status) {
            $document->status = $status;
            $this->assertSame(in_array($status, $editable, true), $gate->allows('update', $document), $status->value);
        }

        $document->status = VendorDocumentStatus::DRAFT;
        $this->assertFalse(Gate::forUser(self::vendorUser())->allows('update', $document));
    }

    #[Test]
    #[DataProvider('vendorOwnedModels')]
    public function vendor_portal_accounts_cannot_delete_in_bulk(string $model): void
    {
        $gate = Gate::forUser(self::vendorUser());

        foreach (['deleteAny', 'restoreAny', 'forceDeleteAny'] as $ability) {
            $this->assertFalse($gate->allows($ability, $model), $ability);
        }
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function vendorOwnedModels(): array
    {
        return ['surveys' => [Survey::class], 'documents' => [VendorDocument::class]];
    }

    protected static function template(): SurveyTemplate
    {
        return SurveyTemplate::create([
            'title' => 'Template',
            'status' => SurveyTemplateStatus::ACTIVE,
            'type' => SurveyType::VENDOR_ASSESSMENT,
            'created_by_id' => User::factory()->create()->id,
        ]);
    }

    protected static function survey(): Survey
    {
        return Survey::create([
            'survey_template_id' => self::template()->id,
            'vendor_id' => Vendor::factory()->create()->id,
            'title' => 'Survey',
            'status' => SurveyStatus::SENT,
            'type' => SurveyType::VENDOR_ASSESSMENT,
            'created_by_id' => User::factory()->create()->id,
            'respondent_email' => 'vendor@example.com',
        ])->fresh();
    }

    protected static function document(): VendorDocument
    {
        return VendorDocument::create([
            'vendor_id' => Vendor::factory()->create()->id,
            'document_type' => VendorDocumentType::cases()[0],
            'name' => 'Report',
            'file_path' => 'vendor-documents/report.pdf',
            'file_name' => 'report.pdf',
            'status' => VendorDocumentStatus::PENDING,
        ])->fresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected static function vendorUser(array $attributes = [], ?Vendor $vendor = null): VendorUser
    {
        return VendorUser::create([
            'vendor_id' => ($vendor ?? Vendor::factory()->create())->id,
            'name' => 'Contact',
            'email' => fake()->unique()->safeEmail(),
            ...$attributes,
        ])->fresh();
    }

    protected static function accessRequest(AccessRequestStatus $status): TrustCenterAccessRequest
    {
        return TrustCenterAccessRequest::create([
            'requester_name' => 'Requester',
            'requester_email' => 'requester@example.com',
            'requester_company' => 'Company',
            'nda_agreed' => true,
            'status' => $status,
        ])->fresh();
    }

    protected static function assessRisk(string $component): ActionCase
    {
        $vendor = Vendor::factory()->create();

        return new ActionCase(
            $component,
            match ($component) {
                VendorsTableWidget::class => TestAction::make('assess_risk')->table($vendor),
                SurveysRelationManager::class => TestAction::make('assess_risk')->table(),
                default => 'assess_risk',
            },
            ['Update Vendors'],
            fn () => self::assertSame(SurveyStatus::DRAFT, $vendor->surveys()->sole()->status),
            match ($component) {
                ViewVendor::class => ['record' => $vendor->id],
                SurveysRelationManager::class => ['ownerRecord' => $vendor, 'pageClass' => ViewVendor::class],
                default => [],
            },
            ['assessment_type' => 'internal', 'survey_template_id' => self::template()->id],
            access: $component === SurveysRelationManager::class ? self::READ_SURVEYS : [],
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function onVendorUsers(Vendor $vendor, TestAction $action, Closure $succeeded, array $data = []): ActionCase
    {
        return new ActionCase(
            VendorUsersRelationManager::class, $action, ['Update Vendors'], $succeeded,
            ['ownerRecord' => $vendor, 'pageClass' => ViewVendor::class], $data,
        );
    }
}
