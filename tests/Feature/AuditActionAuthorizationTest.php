<?php

namespace Tests\Feature;

use App\Enums\Applicability;
use App\Enums\Effectiveness;
use App\Enums\ResponseStatus;
use App\Enums\WorkflowStatus;
use App\Filament\Resources\AuditItemResource\Pages\EditAuditItem;
use App\Filament\Resources\AuditItemResource\Pages\ListAuditItems;
use App\Filament\Resources\AuditItemResource\Pages\ViewAuditItem;
use App\Filament\Resources\AuditResource\Pages\ImportIrl;
use App\Filament\Resources\AuditResource\Pages\ListAudits;
use App\Filament\Resources\AuditResource\Pages\ViewAudit;
use App\Filament\Resources\AuditResource\RelationManagers\AttachmentsRelationManager;
use App\Filament\Resources\AuditResource\RelationManagers\AuditItemRelationManager;
use App\Filament\Resources\AuditResource\RelationManagers\DataRequestsRelationManager;
use App\Filament\Resources\DataRequestResource\Pages\EditDataRequest;
use App\Filament\Resources\DataRequestResource\Pages\ListDataRequests;
use App\Filament\Resources\DataRequestResource\Pages\ViewDataRequest;
use App\Filament\Resources\DataRequestResponseResource\Pages\EditDataRequestResponse;
use App\Filament\Resources\FileAttachmentResource\Pages\ListFileAttachments;
use App\Jobs\ExportAuditEvidenceJob;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Closure;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\ActionCase;
use Tests\Support\CallsFilamentActions;
use Tests\TestCase;

class AuditActionAuthorizationTest extends TestCase
{
    use CallsFilamentActions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFilamentActions();
        Storage::fake(config('filesystems.default'));
    }

    /**
     * Actions that change audit items or data requests: they need the permission and a place on that audit's team.
     *
     * @return array<string, array{Closure(self): ActionCase, string}>
     */
    public static function teamActions(): array
    {
        return [
            'item bulk_edit_status' => [fn (): ActionCase => self::itemBulk(
                'bulk_edit_status', ['status' => WorkflowStatus::COMPLETED->value],
                fn (AuditItem $item) => self::assertSame(WorkflowStatus::COMPLETED, $item->status),
            ), 'Update AuditItems'],
            'item bulk_edit_applicability' => [fn (): ActionCase => self::itemBulk(
                'bulk_edit_applicability', ['applicability' => Applicability::NOTAPPLICABLE->value],
                fn (AuditItem $item) => self::assertSame(Applicability::NOTAPPLICABLE, $item->applicability),
            ), 'Update AuditItems'],
            'item bulk_edit_effectiveness' => [fn (): ActionCase => self::itemBulk(
                'bulk_edit_effectiveness', ['effectiveness' => Effectiveness::INEFFECTIVE->value],
                fn (AuditItem $item) => self::assertSame(Effectiveness::INEFFECTIVE, $item->effectiveness),
            ), 'Update AuditItems'],
            'item bulk_delete' => [function (): ActionCase {
                $item = self::item();
                $request = DataRequest::factory()->create(['audit_id' => $item->audit_id]);
                $request->auditItems()->attach($item);

                return self::onAudit(
                    $item->audit,
                    AuditItemRelationManager::class,
                    TestAction::make('bulk_delete')->table()->bulk(),
                    fn () => self::assertNull(AuditItem::find($item->id)),
                    selected: [$item],
                );
            }, 'Delete AuditItems'],
            'request bulk_assign_requestee' => [function (): ActionCase {
                $response = self::response();
                $assignee = User::factory()->create();

                return self::requestBulk($response, 'bulk_assign_requestee', ['requestee_id' => $assignee->id],
                    fn () => self::assertSame($assignee->id, $response->fresh()->requestee_id));
            }, 'Update DataRequests'],
            'request bulk_update_status' => [function (): ActionCase {
                $response = self::response();

                return self::requestBulk($response, 'bulk_update_status', ['status' => ResponseStatus::ACCEPTED->value],
                    fn () => self::assertSame(ResponseStatus::ACCEPTED, $response->fresh()->status));
            }, 'Update DataRequests'],
            'request bulk delete' => [function (): ActionCase {
                $response = self::response();

                return self::requestBulk($response, 'delete', [],
                    fn () => self::assertNull(DataRequest::find($response->data_request_id)));
            }, 'Delete DataRequests'],
            'request list bulk delete' => [function (): ActionCase {
                $response = self::response();

                return self::onAudit(
                    $response->dataRequest->audit,
                    ListDataRequests::class,
                    TestAction::make('delete')->table()->bulk(),
                    fn () => self::assertNull(DataRequest::find($response->data_request_id)),
                    selected: [$response->dataRequest],
                    parameters: [],
                );
            }, 'Delete DataRequests'],
            'request page set_accepted' => [fn (): ActionCase => self::review(ViewDataRequest::class, 'set_accepted'), 'Update DataRequests'],
            'request page set_rejected' => [fn (): ActionCase => self::review(ViewDataRequest::class, 'set_rejected'), 'Update DataRequests'],
            'request page reassign' => [fn (): ActionCase => self::review(ViewDataRequest::class, 'reassign'), 'Update DataRequests'],
            'request modal set_accepted' => [fn (): ActionCase => self::review(DataRequestsRelationManager::class, 'set_accepted'), 'Update DataRequests'],
            'request modal set_rejected' => [fn (): ActionCase => self::review(DataRequestsRelationManager::class, 'set_rejected'), 'Update DataRequests'],
            'request modal reassign' => [fn (): ActionCase => self::review(DataRequestsRelationManager::class, 'reassign'), 'Update DataRequests'],
            'attachment bulk delete' => [function (): ActionCase {
                $response = self::response();
                $attachment = self::attachment($response);

                return self::onAudit(
                    $response->dataRequest->audit,
                    ListFileAttachments::class,
                    TestAction::make('delete')->table()->bulk(),
                    fn () => self::assertNull(FileAttachment::find($attachment->id)),
                    selected: [$attachment],
                    parameters: [],
                );
            }, 'Delete FileAttachments'],
        ];
    }

    #[Test]
    #[DataProvider('teamActions')]
    public function a_reader_is_refused(Closure $case, string $permission): void
    {
        $this->assertActionRefused($case($this));
    }

    #[Test]
    #[DataProvider('teamActions')]
    public function the_permission_alone_is_not_enough(Closure $case, string $permission): void
    {
        $case = $case($this);
        $case->access = [...$case->access, $permission];

        $this->assertActionRefused($case);
    }

    #[Test]
    #[DataProvider('teamActions')]
    public function a_team_member_without_the_permission_is_refused(Closure $case, string $permission): void
    {
        $case = $case($this);
        $user = $this->regularUser($case->access);
        ($case->grant)($user);
        $page = $this->open($case, $user->fresh());
        $before = $this->databaseFingerprint();

        $this->forceAction($page, $case->action, $case->data, $case->selected);

        $this->assertDatabaseUnchanged($before);
    }

    #[Test]
    #[DataProvider('teamActions')]
    public function a_member_with_the_permission_is_allowed(Closure $case, string $permission): void
    {
        $case = $case($this);
        $case->access = [...$case->access, $permission];

        $this->assertActionPermitted($case);
    }

    #[Test]
    #[DataProvider('teamActions')]
    public function the_manager_with_the_permission_is_allowed(Closure $case, string $permission): void
    {
        $case = $case($this);
        $case->access = [...$case->access, $permission];
        // Every case names its audit through the grant; swap membership for management.
        $joinTeam = $case->grant;
        $case->grant = function (User $user) use ($joinTeam): void {
            $joinTeam($user);
            $audit = Audit::whereHas('members', fn ($members) => $members->whereKey($user->id))->sole();
            $audit->members()->detach($user);
            $audit->update(['manager_id' => $user->id]);
        };

        $this->assertActionPermitted($case);
    }

    /**
     * @return array<string, array{Closure(self): ActionCase}>
     */
    public static function internalAuditorUpdates(): array
    {
        return array_map(
            fn (array $case): array => [$case[0]],
            array_intersect_key(self::teamActions(), array_flip(['item bulk_edit_status', 'request bulk_update_status'])),
        );
    }

    /**
     * @return array<string, array{Closure(self): ActionCase}>
     */
    public static function internalAuditorDeletes(): array
    {
        return array_map(
            fn (array $case): array => [$case[0]],
            array_intersect_key(self::teamActions(), array_flip(['item bulk_delete', 'request bulk delete'])),
        );
    }

    #[Test]
    public function the_internal_auditor_role_holds_exactly_these_audit_permissions(): void
    {
        $this->assertEqualsCanonicalizing(
            [
                'List AuditItems', 'Read AuditItems', 'Update AuditItems',
                'List DataRequests', 'Read DataRequests', 'Update DataRequests',
                'List FileAttachments',
            ],
            Role::findByName('Internal Auditor', 'web')->permissions()->whereIn('category', ['AuditItems', 'DataRequests', 'FileAttachments'])->pluck('name')->all(),
        );
    }

    /**
     * @return array<string, array{class-string, string}>
     */
    public static function internalAuditorPages(): array
    {
        return [
            'audit items tab' => [AuditItemRelationManager::class, 'audit'],
            'data requests tab' => [DataRequestsRelationManager::class, 'audit'],
            'attachments tab' => [AttachmentsRelationManager::class, 'audit'],
            'audit item list' => [ListAuditItems::class, 'none'],
            'data request list' => [ListDataRequests::class, 'none'],
            'audit item view' => [ViewAuditItem::class, 'item'],
            'data request view' => [ViewDataRequest::class, 'request'],
            'audit item edit' => [EditAuditItem::class, 'item'],
            'data request edit' => [EditDataRequest::class, 'request'],
        ];
    }

    #[Test]
    #[DataProvider('internalAuditorPages')]
    public function an_internal_auditor_opens_the_work_of_their_own_audit(string $page, string $record): void
    {
        $item = self::item();
        $request = DataRequest::factory()->create(['audit_id' => $item->audit_id]);
        $user = $this->internalAuditor();
        $item->audit->members()->attach($user);
        $this->actingAs($user);

        Livewire::test($page, match ($record) {
            'audit' => ['ownerRecord' => $item->audit, 'pageClass' => ViewAudit::class],
            'item' => ['record' => $item->id],
            'request' => ['record' => $request->id],
            default => [],
        })->assertOk();
    }

    #[Test]
    public function an_internal_auditor_cannot_open_the_edit_pages_of_another_audit(): void
    {
        $item = self::item();
        $request = DataRequest::factory()->create(['audit_id' => $item->audit_id]);
        $this->actingAs($this->internalAuditor());

        Livewire::test(EditAuditItem::class, ['record' => $item->id])->assertForbidden();
        Livewire::test(EditDataRequest::class, ['record' => $request->id])->assertForbidden();
    }

    #[Test]
    #[DataProvider('internalAuditorUpdates')]
    public function an_internal_auditor_updates_the_work_of_their_own_audit(Closure $case): void
    {
        $case = $case($this);
        $user = $this->internalAuditor();
        ($case->grant)($user);

        $page = $this->open($case, $user->fresh());
        $page->selectTableRecords($case->selected);
        $page->callAction($case->action, $case->data);

        $page->assertHasNoFormErrors();
        ($case->succeeded)($user);
    }

    #[Test]
    #[DataProvider('internalAuditorUpdates')]
    public function an_internal_auditor_cannot_update_the_work_of_another_audit(Closure $case): void
    {
        $this->assertInternalAuditorRefused($case($this), onTeam: false);
    }

    #[Test]
    #[DataProvider('internalAuditorDeletes')]
    public function an_internal_auditor_cannot_delete_the_work_of_their_own_audit(Closure $case): void
    {
        $this->assertInternalAuditorRefused($case($this), onTeam: true);
    }

    #[Test]
    public function an_internal_auditor_downloads_the_draft_report_of_their_own_audit(): void
    {
        $audit = self::item()->audit;
        $user = $this->internalAuditor();
        $audit->members()->attach($user);
        $this->actingAs($user);

        Livewire::test(AttachmentsRelationManager::class, ['ownerRecord' => $audit, 'pageClass' => ViewAudit::class])
            ->callAction(TestAction::make('DownloadDraftReport')->table())
            ->assertFileDownloaded("DRAFT-AuditReport-{$audit->id}.pdf");
    }

    #[Test]
    public function a_downloaded_report_is_the_pdf_and_nothing_else(): void
    {
        Storage::fake(config('filesystems.default'));
        $audit = Audit::factory()->completed()->create();
        Storage::disk(config('filesystems.default'))->put("audit_reports/AuditReport-{$audit->id}.pdf", '%PDF the final report');
        $user = $this->internalAuditor();
        $audit->members()->attach($user);
        $this->actingAs($user);
        $page = Livewire::test(AttachmentsRelationManager::class, ['ownerRecord' => $audit, 'pageClass' => ViewAudit::class]);

        $page->callAction(TestAction::make('DownloadFinalReport')->table())
            ->assertFileDownloaded("AuditReport-{$audit->id}.pdf", '%PDF the final report');

        $page->callAction(TestAction::make('DownloadDraftReport')->table())
            ->assertFileDownloaded("DRAFT-AuditReport-{$audit->id}.pdf");
        $this->assertStringStartsWith('%PDF-', (string) base64_decode((string) data_get($page->effects, 'download.content')));
    }

    #[Test]
    #[TestWith(['DownloadDraftReport'])]
    #[TestWith(['DownloadFinalReport'])]
    public function an_internal_auditor_cannot_download_the_reports_of_another_audit(string $action): void
    {
        $audit = Audit::factory()->completed()->create();
        Storage::disk(config('filesystems.default'))->put("audit_reports/AuditReport-{$audit->id}.pdf", 'secret');

        // Being able to open the audit and its attachments tab is not enough to take the report.
        $this->actingAs($this->internalAuditor());
        Livewire::test(ViewAudit::class, ['record' => $audit->id])->assertOk();

        $this->assertInternalAuditorRefused(
            self::onAudit($audit, AttachmentsRelationManager::class, TestAction::make($action)->table(), fn () => null),
            onTeam: false,
        );
    }

    #[Test]
    public function an_internal_auditor_cannot_open_the_details_of_an_attachment(): void
    {
        $response = self::response();
        $audit = $response->dataRequest->audit;
        $attachment = self::attachment($response);
        $user = $this->internalAuditor();
        $audit->members()->attach($user);
        $view = TestAction::make('view')->table($attachment);

        $this->actingAs($user);
        $page = Livewire::test(AttachmentsRelationManager::class, ['ownerRecord' => $audit, 'pageClass' => ViewAudit::class]);
        $page->assertOk();
        $page->mountAction($view);
        $this->assertSame([], $page->instance()->mountedActions);

        // The same call opens the details once the user may read attachments.
        $this->grant($user, ['Read FileAttachments']);
        $this->actingAs($user->fresh());
        $page = Livewire::test(AttachmentsRelationManager::class, ['ownerRecord' => $audit, 'pageClass' => ViewAudit::class]);
        $page->mountAction($view);
        $this->assertCount(1, $page->instance()->mountedActions);
    }

    #[Test]
    public function a_mixed_selection_only_changes_the_records_of_your_own_audits(): void
    {
        $mine = self::response();
        $theirs = self::response();
        $user = $this->regularUser(['Delete DataRequests']);
        $mine->dataRequest->audit->members()->attach($user);
        $this->actingAs($user);

        $page = Livewire::test(ListDataRequests::class);
        $page->assertOk();
        $this->forceAction($page, TestAction::make('delete')->table()->bulk(), selected: [$mine->dataRequest, $theirs->dataRequest]);

        $this->assertNull(DataRequest::find($mine->data_request_id));
        $this->assertNotNull(DataRequest::find($theirs->data_request_id));
    }

    /**
     * @return array<string, array{Closure(self): ActionCase}>
     */
    public static function evidenceExports(): array
    {
        return [
            'all evidence' => [fn (): ActionCase => self::onAudit(
                self::response()->dataRequest->audit,
                DataRequestsRelationManager::class,
                TestAction::make('ExportAuditEvidence')->table(),
                fn () => Queue::assertPushed(ExportAuditEvidenceJob::class),
            )],
            'selected evidence' => [function (): ActionCase {
                $response = self::response();

                return self::requestBulk($response, 'export_selected_evidence', [], fn () => Queue::assertPushed(ExportAuditEvidenceJob::class));
            }],
            'draft report' => [fn (): ActionCase => self::onAudit(
                self::response()->dataRequest->audit,
                AttachmentsRelationManager::class,
                TestAction::make('DownloadDraftReport')->table(),
                fn () => null,
            )],
        ];
    }

    #[Test]
    #[DataProvider('evidenceExports')]
    public function evidence_leaves_only_with_the_audit_team_or_an_audit_editor(Closure $case): void
    {
        $this->assertActionRefused($case($this));

        // Internal Auditors hold no 'Update Audits' and work from being on the audit.
        $this->assertActionPermitted($case($this));
    }

    #[Test]
    #[DataProvider('evidenceExports')]
    public function evidence_can_be_exported_by_an_audit_editor(Closure $case): void
    {
        $case = $case($this);
        $case->grant = ['Update Audits'];

        $this->assertActionPermitted($case);
    }

    #[Test]
    public function the_final_report_is_closed_to_readers(): void
    {
        $audit = Audit::factory()->completed()->create();
        Storage::disk(config('filesystems.default'))->put("audit_reports/AuditReport-{$audit->id}.pdf", 'secret');

        // Each user gets a freshly loaded audit, as each request does.
        $case = fn (): ActionCase => self::onAudit(
            $audit->fresh(),
            AttachmentsRelationManager::class,
            TestAction::make('DownloadFinalReport')->table(),
            fn () => null,
        );

        $this->assertActionRefused($case());
        $this->assertActionPermitted($case());
    }

    #[Test]
    #[DataProvider('dueDateActions')]
    public function only_the_manager_changes_due_dates(string $where): void
    {
        $response = self::response();
        $audit = $response->dataRequest->audit;
        $case = match ($where) {
            'bulk' => self::requestBulk($response, 'bulk_change_due_date', ['new_due_date' => '2031-01-15'], fn () => null),
            'page' => new ActionCase(ViewDataRequest::class, 'change_due_date', [], fn () => null, ['record' => $response->data_request_id], ['new_due_date' => '2031-01-15']),
            'modal' => new ActionCase(
                DataRequestsRelationManager::class,
                [TestAction::make('edit')->table($response->dataRequest), TestAction::make('change_due_date')],
                [], fn () => null, ['ownerRecord' => $audit, 'pageClass' => ViewAudit::class], ['new_due_date' => '2031-01-15'],
            ),
        };
        $case->succeeded = fn () => self::assertSame('2031-01-15', $response->fresh()->due_at->format('Y-m-d'));

        // A manager who may not update data requests at all.
        $manager = $this->regularUser();
        $audit->update(['manager_id' => $manager->id]);
        $page = $this->open($case, $manager);
        $before = $this->databaseFingerprint();
        $this->forceAction($page, $case->action, $case->data, $case->selected);
        $this->assertDatabaseUnchanged($before);

        $case->access = ['Update DataRequests'];
        $case->grant = function (User $user) use ($audit): void {
            $audit->update(['manager_id' => $user->id]);
        };
        $this->assertActionPermitted($case);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function dueDateActions(): array
    {
        return ['bulk' => ['bulk'], 'page' => ['page'], 'modal' => ['modal']];
    }

    #[Test]
    #[DataProvider('reviewActions')]
    public function the_requestee_cannot_review_or_reassign_their_own_request(string $page, string $action): void
    {
        $case = self::review($page, $action);
        $user = $this->regularUser();
        DataRequestResponse::sole()->update(['requestee_id' => $user->id]);
        $page = $this->open($case, $user);
        $before = $this->databaseFingerprint();

        $this->forceAction($page, $case->action, $case->data);

        $this->assertDatabaseUnchanged($before);
    }

    /**
     * @return array<string, array{class-string, string}>
     */
    public static function reviewActions(): array
    {
        return [
            'page accept' => [ViewDataRequest::class, 'set_accepted'],
            'page reject' => [ViewDataRequest::class, 'set_rejected'],
            'page reassign' => [ViewDataRequest::class, 'reassign'],
            'modal accept' => [DataRequestsRelationManager::class, 'set_accepted'],
        ];
    }

    #[Test]
    public function the_requestee_can_still_answer_their_own_request(): void
    {
        $user = $this->regularUser();
        $response = self::response();
        $response->update(['requestee_id' => $user->id, 'status' => ResponseStatus::PENDING]);
        $this->actingAs($user);

        Livewire::test(EditDataRequestResponse::class, ['record' => $response->id])
            ->assertOk()
            ->fillForm(['response' => '<p>Here it is</p>'])
            ->call('mountAction', 'submit', [], ['schemaComponent' => 'content.form-actions'])
            ->call('callMountedAction');

        $this->assertStringContainsString('Here it is', $response->fresh()->response);
        $this->assertSame(ResponseStatus::RESPONDED, $response->fresh()->status);
    }

    #[Test]
    public function a_team_member_can_reassign_from_the_edit_page(): void
    {
        $response = self::response();
        $assignee = User::factory()->create();
        $user = $this->regularUser(['Update DataRequests']);
        $response->dataRequest->audit->members()->attach($user);
        $this->actingAs($user);

        Livewire::test(EditDataRequest::class, ['record' => $response->data_request_id])
            ->assertOk()
            ->callAction('reassign', ['new_assignee_id' => $assignee->id, 'send_notification' => false]);

        $this->assertSame($assignee->id, $response->fresh()->requestee_id);
    }

    #[Test]
    public function requesting_evidence_needs_the_right_to_create_data_requests(): void
    {
        $item = self::item();
        $case = new ActionCase(
            EditAuditItem::class,
            'request_evidence',
            ['Create DataRequests'],
            fn () => self::assertSame($item->audit_id, DataRequest::sole()->audit_id),
            ['record' => $item->id],
            ['user_id' => User::factory()->create()->id, 'due_at' => '2031-01-15', 'details' => 'Send it', 'send_email' => false],
        );

        $reader = $this->regularUser(['Update AuditItems']);
        $item->audit->members()->attach($reader);
        $page = $this->open($case, $reader);
        $before = $this->databaseFingerprint();
        $this->forceAction($page, $case->action, $case->data);
        $this->assertDatabaseUnchanged($before);

        $case->access = ['Update AuditItems'];
        $case->grant = function (User $user) use ($item): void {
            $item->audit->members()->attach($user);
            $user->givePermissionTo('Create DataRequests');
        };
        $this->assertActionPermitted($case);
    }

    #[Test]
    #[DataProvider('workflowActions')]
    public function the_audit_workflow_belongs_to_the_manager(string $action, WorkflowStatus $from, WorkflowStatus $to): void
    {
        $audit = Audit::factory()->create(['status' => $from, 'audit_type' => 'standards']);
        AuditItem::factory()->forControl(Control::factory()->create())->create(['audit_id' => $audit->id]);

        // A member who may even update audits is not the manager.
        $member = $this->regularUser(['Update Audits']);
        $audit->members()->attach($member);
        $case = new ActionCase(ViewAudit::class, $action, [], fn () => self::assertSame($to, $audit->fresh()->status), ['record' => $audit->id]);
        $page = $this->open($case, $member);
        $before = $this->databaseFingerprint();
        $this->forceAction($page, $action);
        $this->assertDatabaseUnchanged($before);

        // The Internal Auditor role runs its audits without 'Update Audits'.
        $auditor = User::factory()->create();
        $auditor->assignRole('Internal Auditor');
        $audit->update(['manager_id' => $auditor->id]);
        $this->open($case, $auditor)->callAction($action);
        ($case->succeeded)($auditor);
    }

    /**
     * @return array<string, array{string, WorkflowStatus, WorkflowStatus}>
     */
    public static function workflowActions(): array
    {
        return [
            'start' => ['ActionsButton', WorkflowStatus::NOTSTARTED, WorkflowStatus::INPROGRESS],
            'complete' => ['complete_audit', WorkflowStatus::INPROGRESS, WorkflowStatus::COMPLETED],
        ];
    }

    #[Test]
    public function taking_ownership_is_for_super_admins(): void
    {
        $audit = Audit::factory()->inProgress()->withManager()->create();
        $case = new ActionCase(
            ViewAudit::class,
            'take_ownership',
            fn (User $user) => $user->assignRole('Super Admin'),
            fn (User $user) => self::assertSame($user->id, $audit->fresh()->manager_id),
            ['record' => $audit->id],
            access: ['Update Audits'],
        );

        $this->assertActionRefused($case);
        $this->assertActionPermitted($case);
    }

    #[Test]
    public function the_irl_import_button_is_for_the_manager(): void
    {
        $audit = self::response()->dataRequest->audit;
        $case = self::onAudit($audit, DataRequestsRelationManager::class, TestAction::make('import_irl')->table(), fn () => null);
        $case->access = ['Update Audits', 'Update DataRequests'];
        $this->assertActionRefused($case);

        $case->grant = function (User $user) use ($audit): void {
            $audit->update(['manager_id' => $user->id]);
        };
        $this->assertActionPermitted($case);
    }

    #[Test]
    public function the_irl_import_page_is_for_the_manager(): void
    {
        $audit = Audit::factory()->inProgress()->withManager()->create();

        $this->actingAs($this->regularUser(['Update Audits', 'Create DataRequests', 'Update DataRequests']));
        Livewire::test(ImportIrl::class, ['record' => $audit->id])->assertForbidden();
    }

    #[Test]
    public function losing_the_audit_closes_an_open_irl_import_page(): void
    {
        [$audit, $page, $row] = $this->irlImport();
        $audit->update(['manager_id' => User::factory()->create()->id]);
        $before = $this->databaseFingerprint();

        $page->set('finalData', [$row])->call('save')->assertForbidden();

        $this->assertDatabaseUnchanged($before);
    }

    #[Test]
    public function the_irl_import_only_writes_to_its_own_audit(): void
    {
        [$audit, $page, $row] = $this->irlImport();
        $foreign = self::response();
        $foreignAudit = $foreign->dataRequest->audit;

        $page->set('finalData', [[...$row, 'Audit ID' => $foreignAudit->id, 'Details' => 'Planted']])->call('save');

        $overwrite = [...$row, '_ACTION' => 'UPDATE', 'Request ID' => $foreign->data_request_id, 'Details' => 'Overwritten'];
        $this->assertThrows(fn () => $page->set('finalData', [$overwrite])->call('save'), ModelNotFoundException::class);

        $this->assertSame($audit->id, DataRequest::where('details', 'Planted')->sole()->audit_id);
        $this->assertSame(1, $foreignAudit->dataRequest()->count());
        $this->assertNotSame('Overwritten', $foreign->dataRequest->fresh()->details);
    }

    #[Test]
    public function the_irl_import_accepts_a_control_code_twice_and_refuses_a_list_of_requests(): void
    {
        [$audit, $page, $row] = $this->irlImport();
        $page->set('finalData', [[...$row, 'Control Code' => $row['Control Code'].', '.$row['Control Code']]])->call('save');
        $request = $audit->dataRequest()->sole();
        $this->assertSame(1, $request->auditItems()->count());

        $page->set('finalData', [[...$row, '_ACTION' => 'UPDATE', 'Request ID' => [$request->id], 'Details' => 'Changed']])->call('save')->assertNotified('Nothing was imported, because the file has invalid rows.');
        $page->set('finalData', [[...$row, '_ACTION' => 'UPDATE', 'Request ID' => null]])->call('save')->assertNotified('Nothing was imported, because the file has invalid rows.');
        $this->assertSame('Row', $request->fresh()->details);
    }

    #[Test]
    public function the_audit_list_bulk_delete_needs_the_permission(): void
    {
        $audits = Audit::factory()->count(2)->create();
        $case = new ActionCase(
            ListAudits::class,
            TestAction::make('delete')->table()->bulk(),
            ['Delete Audits'],
            fn () => self::assertSame(0, Audit::count()),
            selected: $audits->all(),
        );

        $this->assertActionRefused($case);
        $this->assertActionPermitted($case);
    }

    #[Test]
    #[DataProvider('ownedModels')]
    public function the_policies_judge_the_record_and_not_the_page(string $model, string $entity): void
    {
        $user = $this->regularUser(["Update $entity", "Delete $entity"]);
        $record = match ($model) {
            AuditItem::class => self::item(),
            DataRequest::class => self::response()->dataRequest,
            FileAttachment::class => self::attachment(self::response()),
        };
        $audit = $record->audit;
        $gate = Gate::forUser($user);

        foreach (['update', 'delete'] as $ability) {
            $this->assertFalse($gate->allows($ability, $record), "$ability: not on the team");
            $this->assertFalse($gate->allows($ability, $model), "$ability: no record at all");
        }

        $audit->members()->attach($user);

        foreach (['update', 'delete'] as $ability) {
            $this->assertTrue($gate->allows($ability, $record->fresh()), "$ability: member");
        }
    }

    /**
     * @return array<string, array{class-string, string}>
     */
    public static function ownedModels(): array
    {
        return [
            'audit item' => [AuditItem::class, 'AuditItems'],
            'data request' => [DataRequest::class, 'DataRequests'],
            'file attachment' => [FileAttachment::class, 'FileAttachments'],
        ];
    }

    #[Test]
    #[DataProvider('ownedApiRecords')]
    public function the_rest_api_applies_the_same_rule(string $path, string $entity): void
    {
        $record = $path === 'audit-items' ? self::item() : self::response()->dataRequest;
        $user = $this->regularUser(["Update $entity", "Delete $entity"]);
        $this->actingAs($user, 'sanctum');

        $this->putJson("/api/$path/{$record->id}", [])->assertForbidden();
        $this->deleteJson("/api/$path/{$record->id}")->assertForbidden();
        $this->assertNotNull($record->fresh());

        $record->audit->members()->attach($user);

        $this->putJson("/api/$path/{$record->id}", [])->assertSuccessful();
        $this->deleteJson("/api/$path/{$record->id}")->assertSuccessful();
        $this->assertNull($record->fresh());
    }

    #[Test]
    #[DataProvider('ownedApiRecords')]
    public function the_rest_api_does_not_move_a_record_into_somebody_elses_audit(string $path, string $entity): void
    {
        $record = $path === 'audit-items' ? self::item() : self::response()->dataRequest;
        $foreign = self::item();
        $user = $this->regularUser(["Update $entity"]);
        $record->audit->members()->attach($user);
        $this->actingAs($user, 'sanctum');
        $moves = [['audit_id' => $foreign->audit_id]];

        if ($path === 'data-requests') {
            $moves[] = ['audit_item_id' => $foreign->id];
        }

        foreach ($moves as $move) {
            $this->putJson("/api/$path/{$record->id}", $move)->assertForbidden();
            $this->assertDatabaseMissing($record->getTable(), ['id' => $record->id, ...$move]);
        }

        $foreign->audit->members()->attach($user);
        $this->putJson("/api/$path/{$record->id}", ['audit_id' => $foreign->audit_id])->assertSuccessful();
        $this->assertSame($foreign->audit_id, $record->fresh()->audit_id);
    }

    #[Test]
    public function the_requestee_cannot_review_reassign_or_move_their_response_through_the_api(): void
    {
        $response = self::response();
        $requestee = $this->regularUser();
        $response->update(['requestee_id' => $requestee->id]);
        $this->actingAs($requestee, 'sanctum');
        $url = "/api/data-request-responses/{$response->id}";

        $this->putJson($url, ['status' => 'Accepted'])->assertJsonValidationErrorFor('status');
        $this->putJson($url, ['data_request_id' => self::response()->data_request_id])->assertJsonValidationErrorFor('data_request_id');
        $this->putJson($url, ['requestee_id' => User::factory()->create()->id])->assertForbidden();

        $unchanged = $response->fresh();
        $this->assertSame(ResponseStatus::RESPONDED, $unchanged->status);
        $this->assertSame($response->data_request_id, $unchanged->data_request_id);
        $this->assertSame($requestee->id, $unchanged->requestee_id);

        $this->putJson($url, ['status' => 'Pending'])->assertSuccessful();
        $this->assertSame(ResponseStatus::PENDING, $response->fresh()->status);

        // The same person may review it once they also run the audit's requests.
        $this->grant($requestee, ['Update DataRequests']);
        $response->dataRequest->audit->members()->attach($requestee);
        $this->actingAs($requestee->fresh(), 'sanctum');
        $this->putJson($url, ['status' => 'Accepted'])->assertSuccessful();
        $this->assertSame(ResponseStatus::ACCEPTED, $response->fresh()->status);
    }

    #[Test]
    public function an_attachment_can_be_read_through_the_api_with_the_permission(): void
    {
        $attachment = self::attachment(self::response());

        $this->actingAs($this->regularUser(), 'sanctum');
        $this->getJson("/api/file-attachments/{$attachment->id}")->assertOk();

        $this->actingAs(User::factory()->create(), 'sanctum');
        $this->getJson("/api/file-attachments/{$attachment->id}")->assertForbidden();
    }

    #[Test]
    public function mcp_applies_the_same_rule_to_audit_items(): void
    {
        setting(['mcp.enabled' => true]);
        $item = self::item();
        $user = $this->regularUser();

        $user->givePermissionTo('Update AuditItems', 'Delete AuditItems');

        Passport::actingAs($user, ['mcp:use']);

        $this->callAuditItemTool(['action' => 'update', 'id' => $item->id, 'data' => ['auditor_notes' => 'Changed']])->assertSee('You do not have permission');
        $this->callAuditItemTool(['action' => 'delete', 'id' => $item->id, 'confirm' => true])->assertSee('You do not have permission');
        $this->assertNotNull($item->fresh());
        $this->assertNotSame('Changed', $item->fresh()->auditor_notes);

        $item->audit->members()->attach($user);

        $this->callAuditItemTool(['action' => 'update', 'id' => $item->id, 'data' => ['auditor_notes' => 'Changed']]);
        $this->assertSame('Changed', $item->fresh()->auditor_notes);

        $foreign = self::item()->audit_id;
        $this->callAuditItemTool(['action' => 'update', 'id' => $item->id, 'data' => ['audit_id' => $foreign]])->assertSee('You do not have permission');
        $this->assertNotSame($foreign, $item->fresh()->audit_id);

        $this->callAuditItemTool(['action' => 'delete', 'id' => $item->id, 'confirm' => true]);
        $this->assertNull($item->fresh());
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected function callAuditItemTool(array $arguments): TestResponse
    {
        $response = $this->postJson('/mcp/opengrc', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'ManageAuditItem', 'arguments' => $arguments],
        ]);

        return $response->assertOk();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function ownedApiRecords(): array
    {
        return [
            'audit items' => ['audit-items', 'AuditItems'],
            'data requests' => ['data-requests', 'DataRequests'],
        ];
    }

    /**
     * @return array{Audit, Testable, array<string, mixed>}
     */
    protected function irlImport(): array
    {
        $manager = $this->regularUser();
        $item = self::item();
        $item->audit->update(['manager_id' => $manager->id]);
        $this->actingAs($manager);
        $page = Livewire::test(ImportIrl::class, ['record' => $item->audit_id]);
        $page->assertOk();

        return [$item->audit, $page, [
            '_ACTION' => 'CREATE',
            'Audit ID' => $item->audit_id,
            'Request ID' => null,
            'Request Code' => 'IRL-1',
            'Control Code' => $item->auditable->code,
            'Details' => 'Row',
            'Assigned To' => $manager->name,
            'Assigned To ID' => $manager->id,
            'Due On' => '2031-01-15',
        ]];
    }

    /**
     * Holds the seeded Internal Auditor role and nothing else.
     */
    protected function internalAuditor(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Internal Auditor');

        return $user;
    }

    protected function assertInternalAuditorRefused(ActionCase $case, bool $onTeam): void
    {
        $user = $this->internalAuditor();

        if ($onTeam) {
            ($case->grant)($user);
        }

        $page = $this->open($case, $user->fresh());
        $before = $this->databaseFingerprint();

        $this->forceAction($page, $case->action, $case->data, $case->selected);

        $this->assertDatabaseUnchanged($before);
        $this->assertNoSideEffects($page);
    }

    protected static function item(): AuditItem
    {
        return AuditItem::factory()
            ->for(Audit::factory()->inProgress()->state(['audit_type' => 'standards']))
            ->forControl(Control::factory()->create())
            ->create([
                'status' => WorkflowStatus::NOTSTARTED,
                'effectiveness' => Effectiveness::UNKNOWN,
                'applicability' => Applicability::APPLICABLE,
            ]);
    }

    protected static function response(): DataRequestResponse
    {
        return DataRequestResponse::factory()
            ->for(DataRequest::factory()->for(Audit::factory()->inProgress()->state(['audit_type' => 'standards'])))
            ->create(['status' => ResponseStatus::RESPONDED, 'due_at' => '2030-01-01']);
    }

    protected static function attachment(DataRequestResponse $response): FileAttachment
    {
        return FileAttachment::create([
            'file_name' => 'evidence.pdf',
            'file_path' => 'data-requests/evidence.pdf',
            'description' => 'Evidence',
            'uploaded_by' => $response->requestee_id,
            'data_request_response_id' => $response->id,
            'audit_id' => $response->dataRequest->audit_id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, Model>|null  $selected
     * @param  array<string, mixed>|null  $parameters
     */
    protected static function onAudit(
        Audit $audit,
        string $component,
        TestAction $action,
        Closure $succeeded,
        array $data = [],
        ?array $selected = null,
        ?array $parameters = null,
    ): ActionCase {
        return new ActionCase(
            $component,
            $action,
            fn (User $user) => $audit->members()->attach($user),
            $succeeded,
            $parameters ?? ['ownerRecord' => $audit, 'pageClass' => ViewAudit::class],
            $data,
            $selected,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  Closure(AuditItem): void  $changed
     */
    protected static function itemBulk(string $action, array $data, Closure $changed): ActionCase
    {
        $item = self::item();

        return self::onAudit(
            $item->audit,
            AuditItemRelationManager::class,
            TestAction::make($action)->table()->bulk(),
            fn () => $changed($item->fresh()),
            $data,
            [$item],
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function requestBulk(DataRequestResponse $response, string $action, array $data, Closure $succeeded): ActionCase
    {
        return self::onAudit(
            $response->dataRequest->audit,
            DataRequestsRelationManager::class,
            TestAction::make($action)->table()->bulk(),
            $succeeded,
            $data,
            [$response->dataRequest],
        );
    }

    /**
     * The same three buttons sit in the header of the view page and in the footer of the audit tab's modal.
     */
    protected static function review(string $component, string $action): ActionCase
    {
        $response = self::response();
        $assignee = User::factory()->create();
        $onPage = $component === ViewDataRequest::class;

        return new ActionCase(
            $component,
            $onPage ? $action : [TestAction::make('edit')->table($response->dataRequest), TestAction::make($action)],
            fn (User $user) => $response->dataRequest->audit->members()->attach($user),
            fn () => match ($action) {
                'set_accepted' => self::assertSame(ResponseStatus::ACCEPTED, $response->fresh()->status),
                'set_rejected' => self::assertSame(ResponseStatus::REJECTED, $response->fresh()->status),
                'reassign' => self::assertSame($assignee->id, $response->fresh()->requestee_id),
            },
            $onPage
                ? ['record' => $response->data_request_id]
                : ['ownerRecord' => $response->dataRequest->audit, 'pageClass' => ViewAudit::class],
            $action === 'reassign' ? ['new_assignee_id' => $assignee->id, 'send_notification' => false] : [],
        );
    }

    #[Test]
    public function an_audit_whose_report_fails_is_not_completed_in_part(): void
    {
        Storage::fake(config('filesystems.default'));
        foreach (['List Audits', 'Read Audits', 'Update Audits'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $manager = User::factory()->create()->givePermissionTo(['List Audits', 'Read Audits', 'Update Audits']);
        $audit = Audit::factory()->inProgress()->create(['manager_id' => $manager->id]);
        $control = Control::factory()->create(['effectiveness' => Effectiveness::UNKNOWN, 'applicability' => Applicability::UNKNOWN]);
        $item = AuditItem::factory()->for($audit)->create([
            'auditable_type' => Control::class, 'auditable_id' => $control->id, 'status' => WorkflowStatus::INPROGRESS,
            'effectiveness' => Effectiveness::EFFECTIVE, 'applicability' => Applicability::APPLICABLE,
        ]);
        Pdf::shouldReceive('loadView')->once()->andThrow(new RuntimeException('No memory left for the report'));
        Exceptions::fake();

        Livewire::actingAs($manager)->test(ViewAudit::class, ['record' => $audit->id])->assertOk()
            ->callAction('complete_audit')
            ->assertNotified('The audit was not completed')
            ->assertNoRedirect();

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'No memory left for the report');
        $this->assertSame(WorkflowStatus::INPROGRESS, $audit->fresh()->status);
        $this->assertSame(WorkflowStatus::INPROGRESS, $item->fresh()->status);
        $this->assertSame(Effectiveness::UNKNOWN, $control->fresh()->effectiveness);
        $this->assertSame(Applicability::UNKNOWN->value, $control->fresh()->applicability);
    }
}
