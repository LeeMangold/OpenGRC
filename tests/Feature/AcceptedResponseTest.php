<?php

namespace Tests\Feature;

use App\Enums\ResponseStatus;
use App\Enums\WorkflowStatus;
use App\Filament\Exports\AuditExporter;
use App\Filament\Resources\AuditResource\Pages\ViewAudit;
use App\Filament\Resources\AuditResource\RelationManagers\DataRequestsRelationManager;
use App\Filament\Resources\DataRequestResource\Pages\ViewDataRequest;
use App\Filament\Resources\DataRequestResponseResource\Pages\EditDataRequestResponse;
use App\Filament\Resources\PolicyResource\Pages\ListPolicies;
use App\Models\DataRequestResponse;
use App\Models\DataRequestResponsePolicy;
use App\Models\FileAttachment;
use App\Models\Policy;
use App\Models\User;
use Closure;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Exports\Models\Export;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * What a reviewer accepted is not changed without the acceptance being taken back.
 */
class AcceptedResponseTest extends TestCase
{
    use RefreshDatabase;

    private const TEXT = '<p>The firewall <strong>denies</strong> by default, Q&amp;A in C:\\</p>';

    private const NOTICE = 'If you change the response or its attachments, it has to be accepted again.';

    private User $requestee;

    private DataRequestResponse $response;

    private FileAttachment $attachment;

    private DataRequestResponsePolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        config(['filesystems.default' => 'private']);
        Storage::fake('private');
        Storage::disk('private')->put('data-request-attachments/own.pdf', 'evidence');

        $this->requestee = $this->userWith('List DataRequestResponses', 'Read DataRequestResponses');
        $this->response = DataRequestResponse::factory()->create(['requestee_id' => $this->requestee->id, 'status' => ResponseStatus::RESPONDED, 'response' => self::TEXT, 'due_at' => null]);
        $this->attachment = $this->response->attachments()->create([
            'audit_id' => $this->response->dataRequest->audit_id,
            'file_path' => 'data-request-attachments/own.pdf',
            'file_name' => 'own.pdf',
            'description' => 'Rules',
            'uploaded_by' => $this->requestee->id,
        ]);
        $this->policy = $this->response->policyAttachments()->create(['policy_id' => Policy::factory()->create()->id, 'description' => 'Relevant']);
        $this->response->update(['status' => ResponseStatus::ACCEPTED]);
    }

    private function userWith(string ...$permissions): User
    {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    private function editPage(): Testable
    {
        $this->actingAs($this->requestee);

        return Livewire::test(EditDataRequestResponse::class, ['record' => $this->response->getRouteKey()]);
    }

    private function assertStatus(ResponseStatus $status): void
    {
        $this->assertSame($status, $this->response->fresh()->status);
    }

    #[Test]
    public function saving_the_page_without_a_change_keeps_the_acceptance(): void
    {
        $this->editPage()
            ->assertSee(self::NOTICE)
            ->call('save', false)
            ->assertHasNoErrors()
            ->assertSee(self::NOTICE);

        $this->assertStatus(ResponseStatus::ACCEPTED);
        $this->assertSame(self::TEXT, $this->response->fresh()->response);
    }

    #[Test]
    #[TestWith(['before the page is opened'])]
    #[TestWith(['while the page is open'])]
    public function a_response_keeps_a_policy_that_moved_to_the_trash(string $deleted): void
    {
        $policy = $this->policy->policy;
        $deleted === 'before the page is opened' && $policy->delete();
        $page = $this->editPage();
        $deleted === 'while the page is open' && $policy->delete();

        $page->call('save', false)->assertHasNoErrors()->assertSee("({$policy->code}) {$policy->name} (Deleted)");
        $this->assertStatus(ResponseStatus::ACCEPTED);
        $this->assertSame([$policy->id, 'Relevant'], [$this->policy->fresh()->policy_id, $this->policy->fresh()->description]);

        // The rest of the response can still be changed and submitted.
        $page->set('data.response', '<p>It allows by default.</p>')
            ->callAction(TestAction::make('submit')->schemaComponent('form-actions', schema: 'content'))
            ->assertHasNoErrors();
        $this->assertStatus(ResponseStatus::RESPONDED);
        $this->assertSame('<p>It allows by default.</p>', $this->response->fresh()->response);
        $this->assertSame([$policy->id], $this->response->policyAttachments()->pluck('policy_id')->all());
    }

    #[Test]
    public function a_policy_in_the_trash_cannot_be_attached(): void
    {
        $other = $this->response->policyAttachments()->create(['policy_id' => Policy::factory()->create()->id, 'description' => 'Also relevant']);
        $this->response->fresh()->update(['status' => ResponseStatus::ACCEPTED]);
        $this->policy->policy->delete();
        $trashed = Policy::factory()->create();
        $trashed->delete();
        $item = "data.policyAttachments.record-{$this->policy->id}";
        $page = $this->editPage()->assertDontSee($trashed->code);

        // Neither one that was never attached, nor the one of another item.
        foreach ([[$item, $trashed->id], ["data.policyAttachments.record-{$other->id}", $trashed->id], ["data.policyAttachments.record-{$other->id}", $this->policy->policy_id]] as [$path, $id]) {
            $before = $page->get("{$path}.policy_id");
            $page->set("{$path}.policy_id", $id)->call('save', false)->assertHasErrors(["{$path}.policy_id" => 'in']);
            $page->set("{$path}.policy_id", $before);
        }

        foreach ([$trashed->id, $this->policy->policy_id] as $id) {
            $page->set('data.policyAttachments.new', ['policy_id' => $id, 'description' => 'More'])
                ->call('save', false)
                ->assertHasErrors(['data.policyAttachments.new.policy_id' => 'in']);
        }

        $this->assertStatus(ResponseStatus::ACCEPTED);
        $this->assertSame([$this->policy->policy_id, $other->policy_id], $this->response->policyAttachments()->orderBy('id')->pluck('policy_id')->all());
    }

    #[Test]
    public function a_policy_in_the_trash_can_be_replaced(): void
    {
        $this->policy->policy->delete();
        $new = Policy::factory()->create();

        $this->editPage()
            ->set("data.policyAttachments.record-{$this->policy->id}.policy_id", $new->id)
            ->call('save', false)
            ->assertHasNoErrors()
            ->assertDontSee('(Deleted)');

        $this->assertSame($new->id, $this->policy->fresh()->policy_id);
        $this->assertStatus(ResponseStatus::RESPONDED);
    }

    /**
     * @return array<string, array{Closure(Testable, self): mixed}>
     */
    public static function changesOnThePage(): array
    {
        return [
            'text' => [fn (Testable $page) => $page->set('data.response', '<p>It allows by default.</p>')],
            'attachment description' => [fn (Testable $page, self $test) => $page->set("data.attachments.record-{$test->attachment->id}.description", 'Other rules')],
            'attachment file' => [fn (Testable $page, self $test) => $page->set("data.attachments.record-{$test->attachment->id}.file_path", [UploadedFile::fake()->create('other.pdf', 10, 'application/pdf')])],
            'new attachment' => [fn (Testable $page) => $page
                ->set('data.attachments.new', ['description' => 'More', 'file_path' => []])
                ->set('data.attachments.new.file_path', [UploadedFile::fake()->create('more.pdf', 10, 'application/pdf')])],
            'removed attachment' => [fn (Testable $page) => $page->set('data.attachments', [])],
            'policy description' => [fn (Testable $page, self $test) => $page->set("data.policyAttachments.record-{$test->policy->id}.description", 'Other')],
            'policy' => [fn (Testable $page, self $test) => $page->set("data.policyAttachments.record-{$test->policy->id}.policy_id", Policy::factory()->create()->id)],
            'new policy' => [fn (Testable $page) => $page->set('data.policyAttachments.new', ['policy_id' => Policy::factory()->create()->id, 'description' => 'More'])],
            'removed policy' => [fn (Testable $page) => $page->set('data.policyAttachments', [])],
        ];
    }

    /**
     * @param  Closure(Testable, self): mixed  $change
     */
    #[Test]
    #[DataProvider('changesOnThePage')]
    public function a_change_on_the_page_takes_the_acceptance_back(Closure $change): void
    {
        $page = $this->editPage();
        $change($page, $this);
        $page->call('save', false)->assertHasNoErrors()->assertDontSee(self::NOTICE);
        $this->assertStatus(ResponseStatus::RESPONDED);

        // The page holds the new status, and does not write the old one with a later save.
        $page->call('save', false)->assertHasNoErrors();
        $this->assertStatus(ResponseStatus::RESPONDED);
    }

    #[Test]
    public function an_attachment_and_the_text_change_in_one_save(): void
    {
        $this->editPage()
            ->set('data.attachments', [])
            ->set('data.response', '<p>It allows by default.</p>')
            ->call('save', false)
            ->assertHasNoErrors();

        $this->assertStatus(ResponseStatus::RESPONDED);
        $this->assertSame('<p>It allows by default.</p>', $this->response->fresh()->response);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function submitting_an_accepted_response_marks_it_responded(bool $withoutAttachment): void
    {
        $page = $this->editPage();
        $withoutAttachment && $page->set('data.attachments', []);
        $page->callAction(TestAction::make('submit')->schemaComponent('form-actions', schema: 'content'))->assertHasNoErrors();

        $this->assertStatus(ResponseStatus::RESPONDED);
    }

    #[Test]
    public function a_page_opened_before_the_acceptance_does_not_undo_or_keep_it_by_mistake(): void
    {
        $this->response->update(['status' => ResponseStatus::RESPONDED]);
        $page = $this->editPage()->assertDontSee(self::NOTICE);
        $this->response->update(['status' => ResponseStatus::ACCEPTED]);

        // The old page saves nothing, so the acceptance still is for the text that was accepted.
        $page->set('data.response', '<p>It allows by default.</p>')->call('save', false)->assertNotified('Nothing was saved');
        $this->assertStatus(ResponseStatus::ACCEPTED);
        $this->assertSame(self::TEXT, $this->response->fresh()->response);

        $this->editPage()->set('data.response', '<p>It allows by default.</p>')->call('save', false)->assertHasNoErrors();
        $this->assertStatus(ResponseStatus::RESPONDED);
    }

    #[Test]
    public function an_acceptance_between_reading_and_saving_a_response_does_not_cover_the_new_text(): void
    {
        $this->response->update(['status' => ResponseStatus::RESPONDED]);
        $read = $this->response->fresh();
        $this->response->update(['status' => ResponseStatus::ACCEPTED]);

        $read->update(['response' => '<p>It allows by default.</p>']);

        $this->assertStatus(ResponseStatus::RESPONDED);
    }

    #[Test]
    #[TestWith(['Rules reviewed, Q&A in C:\\\\'])]
    #[TestWith(["First line\nSecond < line"])]
    public function plain_text_stays_accepted_when_the_page_is_saved_unedited(string $text): void
    {
        DB::table('data_request_responses')->update(['response' => $text]);

        $this->editPage()->call('save', false)->assertHasNoErrors();
        $this->assertStatus(ResponseStatus::ACCEPTED);

        DB::table('data_request_responses')->update(['response' => $text]);
        $this->editPage()->set('data.response', '<p>Rules</p>')->call('save', false)->assertHasNoErrors();
        $this->assertStatus(ResponseStatus::RESPONDED);
    }

    #[Test]
    public function an_edit_through_the_api_takes_the_acceptance_back(): void
    {
        Sanctum::actingAs($this->requestee);
        $url = "/api/data-request-responses/{$this->response->id}";

        $this->putJson($url, ['response' => $this->response->response, 'status' => 'Accepted'])->assertOk()->assertJsonPath('data.status', 'Accepted');
        $this->putJson($url, ['response' => '<p>Other</p>', 'status' => 'Accepted'])->assertOk()->assertJsonPath('data.status', 'Responded');
        $this->assertStatus(ResponseStatus::RESPONDED);
        $this->assertSame('<p>Other</p>', $this->response->fresh()->response);
    }

    #[Test]
    public function attachments_changed_through_the_api_take_the_acceptance_back(): void
    {
        $user = $this->userWith('Create FileAttachments', 'Update FileAttachments', 'Delete FileAttachments');
        $this->response->dataRequest->audit->members()->attach($user);
        $this->response->update(['requestee_id' => $user->id]);
        $this->assertStatus(ResponseStatus::ACCEPTED);
        Sanctum::actingAs($user);
        $url = "/api/file-attachments/{$this->attachment->id}";

        $this->putJson($url, ['description' => 'Rules'])->assertOk();
        $this->assertStatus(ResponseStatus::ACCEPTED);

        foreach ([
            fn () => $this->putJson($url, ['description' => 'Other'])->assertOk(),
            fn () => $this->post('/api/file-attachments', ['file' => UploadedFile::fake()->create('a.pdf', 1), 'description' => 'New', 'data_request_response_id' => $this->response->id], ['Accept' => 'application/json'])->assertCreated(),
            fn () => $this->deleteJson($url)->assertSuccessful(),
        ] as $change) {
            $this->response->refresh()->update(['status' => ResponseStatus::ACCEPTED]);
            $change();
            $this->assertStatus(ResponseStatus::RESPONDED);
        }
    }

    #[Test]
    public function moving_an_attachment_takes_back_the_acceptance_of_both_responses(): void
    {
        $other = DataRequestResponse::factory()->create(['status' => ResponseStatus::ACCEPTED]);

        $this->attachment->update(['data_request_response_id' => $other->id]);

        $this->assertStatus(ResponseStatus::RESPONDED);
        $this->assertSame(ResponseStatus::RESPONDED, $other->fresh()->status);
    }

    #[Test]
    public function people_dates_and_a_new_judgement_do_not_count_as_an_edit(): void
    {
        $this->response->update(['due_at' => '2031-01-15', 'requestee_id' => User::factory()->create()->id]);
        $this->attachment->update(['uploaded_by' => null]);
        $this->assertStatus(ResponseStatus::ACCEPTED);

        $this->response->update(['status' => ResponseStatus::REJECTED]);
        $this->response->update(['response' => '<p>Other</p>']);
        $this->attachment->update(['description' => 'Other']);
        $this->assertStatus(ResponseStatus::REJECTED);
    }

    #[Test]
    public function text_from_before_the_sanitizer_stays_accepted_when_it_is_saved_unedited(): void
    {
        $old = '<p onclick="x()">Old &amp; accepted</p>';
        DB::table('data_request_responses')->where('id', $this->response->id)->update(['response' => $old]);

        $this->response->fresh()->update(['response' => $old]);
        $this->assertStatus(ResponseStatus::ACCEPTED);
        $this->assertSame('<p>Old &amp; accepted</p>', $this->response->fresh()->response);
    }

    #[Test]
    #[TestWith(['page'])]
    #[TestWith(['modal'])]
    #[TestWith(['bulk'])]
    public function a_reviewer_still_accepts_a_response(string $where): void
    {
        $this->response->update(['status' => ResponseStatus::RESPONDED]);
        $request = $this->response->dataRequest;
        $request->audit->update(['status' => WorkflowStatus::INPROGRESS]);
        $reviewer = $this->userWith('List Audits', 'Read Audits', 'List DataRequests', 'Read DataRequests', 'Update DataRequests');
        $request->audit->members()->attach($reviewer);
        $this->actingAs($reviewer);
        $tab = fn (): Testable => Livewire::test(DataRequestsRelationManager::class, ['ownerRecord' => $request->audit->fresh(), 'pageClass' => ViewAudit::class]);

        match ($where) {
            'page' => Livewire::test(ViewDataRequest::class, ['record' => $request->id])->callAction('set_accepted'),
            'modal' => $tab()->callAction([TestAction::make('edit')->table($request), TestAction::make('set_accepted')]),
            'bulk' => $tab()->selectTableRecords([$request])->callAction(TestAction::make('bulk_update_status')->table()->bulk(), ['status' => ResponseStatus::ACCEPTED]),
        };

        $this->assertStatus(ResponseStatus::ACCEPTED);
    }

    #[Test]
    #[TestWith(['response'])]
    #[TestWith(['request'])]
    #[TestWith(['audit'])]
    public function an_accepted_response_can_be_deleted_with_everything_around_it(string $what): void
    {
        $request = $this->response->dataRequest;

        match ($what) {
            'response' => $this->response->delete(),
            'request' => $request->delete(),
            'audit' => $request->audit->delete(),
        };

        $this->assertNull($this->response->fresh());
        $this->assertNull($this->attachment->fresh());
        $this->assertNull($this->policy->fresh());
        Storage::disk('private')->assertMissing('data-request-attachments/own.pdf');

        // The model events of what is left do not need the response.
        $this->policy->delete();
        $this->assertSame(0, DataRequestResponse::count());
    }

    #[Test]
    public function permanently_deleting_a_policy_takes_the_acceptance_back(): void
    {
        $policy = $this->policy->policy;
        $other = DataRequestResponse::factory()->create(['status' => ResponseStatus::ACCEPTED]);
        $other->policyAttachments()->create(['policy_id' => Policy::factory()->create()->id, 'description' => 'Relevant']);
        $other->refresh()->update(['status' => ResponseStatus::ACCEPTED]);
        $this->actingAs($this->userWith('List Policies', 'Read Policies', 'Delete Policies'));
        $list = fn (): Testable => Livewire::test(ListPolicies::class)->loadTable();

        // A policy in the trash is still shown as evidence.
        $list()->selectTableRecords([$policy])->callAction(TestAction::make('delete')->table()->bulk());
        $this->assertSoftDeleted($policy);
        $this->assertNotNull($this->policy->fresh()?->policy);
        $this->assertStatus(ResponseStatus::ACCEPTED);

        $list()->filterTable('trashed', false)->selectTableRecords([$policy])->callAction(TestAction::make('forceDelete')->table()->bulk());
        $this->assertModelMissing($policy);
        $this->assertNull($this->policy->fresh());
        $this->assertStatus(ResponseStatus::RESPONDED);
        $this->assertSame(ResponseStatus::ACCEPTED, $other->fresh()->status);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function a_policy_whose_deletion_is_refused_stays_attached(bool $throws): void
    {
        Policy::deleting(fn () => $throws ? throw new RuntimeException : false);

        try {
            $this->assertFalse($this->policy->policy->forceDelete());
            $this->assertFalse($throws);
        } catch (RuntimeException) {
            $this->assertTrue($throws);
        }

        $this->assertNotNull(Policy::find($this->policy->policy_id));
        $this->assertNotNull($this->policy->fresh());
        $this->assertStatus(ResponseStatus::ACCEPTED);
    }

    #[Test]
    public function an_audit_shows_and_exports_its_dates_without_a_time(): void
    {
        $audit = $this->response->dataRequest->audit;
        $audit->update(['start_date' => '2031-01-15', 'end_date' => '2031-02-15 10:00:00']);
        $audit = $audit->fresh();
        $user = $this->userWith('List Audits', 'Read Audits');
        $this->actingAs($user);

        Livewire::test(ViewAudit::class, ['record' => $audit->id])->assertSee('2031-01-15')->assertSee('2031-02-15')->assertDontSee('00:00');

        $exporter = new AuditExporter(new Export, ['start_date' => 'Start', 'end_date' => 'End'], []);
        $this->assertSame(['2031-01-15', '2031-02-15'], $exporter($audit));

        foreach (['reports.audit', 'reports.implementation-report'] as $view) {
            $html = view($view, ['audit' => $audit, 'auditItems' => $audit->auditItems])->render();
            $this->assertStringContainsString('2031-01-15 - 2031-02-15', $html);
        }
    }
}
