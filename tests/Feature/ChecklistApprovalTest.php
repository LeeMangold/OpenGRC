<?php

namespace Tests\Feature;

use App\Enums\ChecklistApprovalRefusal;
use App\Enums\QuestionType;
use App\Enums\SurveyStatus;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Exceptions\ChecklistApprovalRefusedException;
use App\Filament\Resources\ChecklistResource\Pages\ApproveChecklist;
use App\Models\Approval;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyQuestion;
use App\Models\SurveyTemplate;
use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\PersonalAccessTokenFactory;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Modules\DataManager\Filament\Admin\Pages\Import;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The web page, the API and MCP approve, check and complete a checklist by the same rules.
 */
class ChecklistApprovalTest extends TestCase
{
    use RefreshDatabase;

    /** @var array{string, string}|null */
    private static ?array $passportKeys = null;

    private const array SIGNATURE = ['approval_signature' => 'Ann Approver', 'approval_notes' => 'Looks good'];

    protected function setUp(): void
    {
        parent::setUp();

        if (self::$passportKeys === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048]);
            $this->assertNotFalse($key);
            openssl_pkey_export($key, $private);
            $details = openssl_pkey_get_details($key);
            $this->assertIsArray($details);
            self::$passportKeys = [(string) $private, (string) $details['key']];
        }

        config(['passport.private_key' => self::$passportKeys[0], 'passport.public_key' => self::$passportKeys[1]]);
        app(ClientRepository::class)->createPersonalAccessGrantClient('Tests', 'users');
        setting(['mcp.enabled' => true]);
    }

    #[Test]
    public function the_approver_approves_through_the_api(): void
    {
        $approver = $this->userWith('Update Checklists', 'Read Surveys', 'List Surveys');
        $checklist = $this->checklist($approver);
        Sanctum::actingAs($approver);

        $response = $this->postJson("/api/checklists/{$checklist->id}/approve", self::SIGNATURE)->assertOk();

        $this->assertApprovedBy($approver, $checklist);
        $shown = [
            $response->json('data.latest_approval'),
            $this->getJson("/api/checklists/{$checklist->id}")->assertOk()->json('data.latest_approval'),
            $this->getJson('/api/checklists')->assertOk()->json('data.0.latest_approval'),
        ];
        foreach ($shown as $approval) {
            $this->assertSame('Ann Approver', $approval['signature']);
            $this->assertSame('Looks good', $approval['notes']);
            $this->assertSame($approver->id, $approval['approver_id']);
            $this->assertNotNull($approval['approved_at']);
        }
    }

    #[Test]
    public function the_approver_approves_through_mcp(): void
    {
        $approver = $this->userWith('Update Checklists', 'Read Checklists', 'List Checklists');
        $checklist = $this->checklist($approver);

        $result = $this->callTool($approver, ['action' => 'approve', 'id' => $checklist->id, 'data' => self::SIGNATURE]);

        $this->assertTrue($result['success'], (string) json_encode($result));
        $this->assertApprovedBy($approver, $checklist);
        $approvedAt = Approval::sole()->approved_at->toIso8601String();
        $detail = $this->callTool($approver, ['action' => 'get', 'id' => $checklist->id])['checklist'];
        $listed = $this->callTool($approver, ['action' => 'list'])['checklists'][0];
        foreach ([$result['checklist'], $detail, $listed] as $item) {
            $this->assertTrue($item['is_approved']);
            $this->assertSame($approvedAt, $item['approved_at']);
        }
        $this->assertSame('Ann Approver', $detail['approval_signature']);
        $this->assertSame('Looks good', $detail['approval_notes']);
    }

    /**
     * Who asks, what the checklist is like, and the API's answer.
     *
     * @return array<string, array{Closure(self): array{User, Survey}, ChecklistApprovalRefusal, int}>
     */
    public static function refusals(): array
    {
        return [
            'another user with the permission' => [
                fn (self $test): array => [$test->userWith('Update Checklists', 'Update Surveys'), $test->checklist($test->userWith('Update Checklists'))],
                ChecklistApprovalRefusal::NOT_THE_APPROVER, 403,
            ],
            'a super admin who is not the approver' => [
                fn (self $test): array => [$test->superAdmin(), $test->checklist($test->userWith('Update Checklists'))],
                ChecklistApprovalRefusal::NOT_THE_APPROVER, 403,
            ],
            'no approver' => [
                fn (self $test): array => [$test->superAdmin(), $test->checklist(null)],
                ChecklistApprovalRefusal::NOT_THE_APPROVER, 403,
            ],
            'the approver without the permission' => [
                function (self $test): array {
                    $approver = $test->userWith('Read Checklists', 'Update Surveys');

                    return [$approver, $test->checklist($approver)];
                },
                ChecklistApprovalRefusal::NO_PERMISSION, 403,
            ],
            'not completed' => [
                function (self $test): array {
                    $approver = $test->userWith('Update Checklists', 'Update Surveys');

                    return [$approver, $test->checklist($approver, SurveyStatus::IN_PROGRESS)];
                },
                ChecklistApprovalRefusal::NOT_COMPLETED, 400,
            ],
            'approved already' => [
                function (self $test): array {
                    $approver = $test->userWith('Update Checklists', 'Update Surveys');
                    $checklist = $test->checklist($approver);
                    $checklist->approve($approver, 'First');

                    return [$approver, $checklist];
                },
                ChecklistApprovalRefusal::ALREADY_APPROVED, 400,
            ],
        ];
    }

    /**
     * @param  Closure(self): array{User, Survey}  $case
     */
    #[Test]
    #[DataProvider('refusals')]
    public function the_api_refuses(Closure $case, ChecklistApprovalRefusal $refusal, int $status): void
    {
        [$user, $checklist] = $case($this);
        $before = Approval::pluck('signature')->all();
        Sanctum::actingAs($user);

        $this->postJson("/api/checklists/{$checklist->id}/approve", self::SIGNATURE)
            ->assertStatus($status)
            ->assertExactJson(['message' => $refusal->message()]);

        $this->assertSame($before, Approval::pluck('signature')->all());
    }

    /**
     * @param  Closure(self): array{User, Survey}  $case
     */
    #[Test]
    #[DataProvider('refusals')]
    public function mcp_refuses(Closure $case, ChecklistApprovalRefusal $refusal, int $status): void
    {
        [$user, $checklist] = $case($this);
        $before = Approval::pluck('signature')->all();

        $result = $this->callTool($user, ['action' => 'approve', 'id' => $checklist->id, 'data' => self::SIGNATURE]);

        $this->assertFalse($result['success']);
        // The tool checks the permission of every action first, in its own words.
        $this->assertSame($refusal === ChecklistApprovalRefusal::NO_PERMISSION
            ? 'You do not have permission to Update checklists.'
            : $refusal->message().'.', $result['error']);
        $this->assertSame($before, Approval::pluck('signature')->all());
    }

    /**
     * @param  Closure(self): array{User, Survey}  $case
     */
    #[Test]
    #[DataProvider('refusals')]
    public function the_model_refuses_whoever_calls_it(Closure $case, ChecklistApprovalRefusal $refusal, int $status): void
    {
        [$user, $checklist] = $case($this);
        $before = Approval::count();

        try {
            $checklist->approveChecklist($user, 'Signature');
            $this->fail('The checklist was approved.');
        } catch (ChecklistApprovalRefusedException $e) {
            $this->assertSame($refusal, $e->reason);
        }

        $this->assertSame($before, Approval::count());
    }

    #[Test]
    #[TestWith(['api'])]
    #[TestWith(['mcp'])]
    #[TestWith(['web'])]
    public function a_checklist_approved_in_the_meantime_is_not_approved_twice(string $surface): void
    {
        $approver = $this->userWith('Update Checklists', 'List Surveys', 'Read Surveys');
        $checklist = $this->checklist($approver);
        $approveFirst = fn () => $checklist->fresh()?->approve($approver, 'First');

        if ($surface === 'web') {
            Filament::setCurrentPanel(Filament::getPanel('app'));
            $this->actingAs($approver);
            $page = Livewire::test(ApproveChecklist::class, ['record' => $checklist->id])->assertOk();
            $page->set('data.approval_signature', 'Second');
        }

        // The request has checked the checklist and starts to save. Right then somebody approves.
        $saving = false;
        Event::listen(function (TransactionBeginning $event) use (&$saving, $approveFirst): void {
            if (! $saving) {
                $saving = true;
                $approveFirst();
            }
        });

        if ($surface === 'api') {
            Sanctum::actingAs($approver);
            $this->postJson("/api/checklists/{$checklist->id}/approve", self::SIGNATURE)->assertStatus(400);
        } elseif ($surface === 'mcp') {
            $result = $this->callTool($approver, ['action' => 'approve', 'id' => $checklist->id, 'data' => self::SIGNATURE]);
            $this->assertSame('Checklist is already approved.', $result['error']);
        } else {
            $page->call('approve')->assertForbidden();
        }

        $this->assertTrue($saving);
        // The first one was saved within the transaction of the refused one, so it is undone too.
        $this->assertSame([], Approval::pluck('signature')->all());
    }

    #[Test]
    #[TestWith([['approval_notes' => 'No signature'], 'approval_signature'])]
    #[TestWith([['approval_signature' => ''], 'approval_signature'])]
    #[TestWith([['approval_signature' => ['Ann']], 'approval_signature'])]
    #[TestWith([['approval_signature' => 'x256'], 'approval_signature'])]
    #[TestWith([['approval_signature' => 'Ann', 'approval_notes' => 'x2001'], 'approval_notes'])]
    public function signature_and_notes_are_validated(array $data, string $field): void
    {
        $data = array_map(fn (mixed $value): mixed => is_string($value) && preg_match('/^x(\d+)$/', $value, $length) ? str_repeat('x', (int) $length[1]) : $value, $data);
        $approver = $this->userWith('Update Checklists');
        $checklist = $this->checklist($approver);

        $result = $this->callTool($approver, ['action' => 'approve', 'id' => $checklist->id, 'data' => $data]);
        $this->assertSame('Validation failed', $result['error']);
        $this->assertSame(["data.{$field}"], array_keys($result['validation_errors']));

        Sanctum::actingAs($approver);
        $this->postJson("/api/checklists/{$checklist->id}/approve", $data)->assertJsonValidationErrors([$field]);

        $this->assertSame(0, Approval::count());
    }

    #[Test]
    public function a_reader_who_cannot_list_users_sees_only_the_name_and_email_of_the_approver(): void
    {
        $approver = $this->userWith('Update Checklists');
        $checklist = $this->checklist($approver);
        $checklist->approveChecklist($approver, 'Ann Approver');
        Sanctum::actingAs($this->userWith('List Surveys', 'Read Surveys'));

        foreach (["/api/checklists/{$checklist->id}" => 'data', "/api/checklists/{$checklist->id}?with=latestApproval,approver" => 'data', '/api/checklists' => 'data.0'] as $url => $path) {
            $data = $this->getJson($url)->assertOk()->json($path);

            $this->assertEqualsCanonicalizing(['id', 'name', 'email'], array_keys($data['approver']));
            $this->assertEqualsCanonicalizing([
                'id', 'approvable_type', 'approvable_id', 'approver_id', 'approver_name', 'approver_email',
                'signature', 'notes', 'approved_at', 'created_at', 'updated_at',
            ], array_keys($data['latest_approval']));
        }

        $this->getJson("/api/checklists/{$checklist->id}?with=latestApproval.approver")->assertUnprocessable();
    }

    #[Test]
    public function a_list_reads_the_approvals_in_one_query(): void
    {
        $approver = $this->userWith('Update Checklists', 'List Checklists', 'List Surveys');
        foreach (range(1, 3) as $i) {
            $this->checklist($approver)->approveChecklist($approver, "Signature {$i}");
        }
        $this->checklist($approver);
        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            $queries += str_contains($query->sql, 'approvals') ? 1 : 0;
        });

        $listed = $this->callTool($approver, ['action' => 'list'])['checklists'];
        $this->assertSame([1, 3], [$queries, count(array_filter(array_column($listed, 'approved_at')))]);

        Sanctum::actingAs($approver);
        $listed = $this->getJson('/api/checklists')->assertOk()->json('data');
        $this->assertSame([2, 3], [$queries, count(array_filter(array_column($listed, 'latest_approval')))]);
    }

    #[Test]
    public function the_approver_cannot_be_set_through_the_api_or_mcp(): void
    {
        $user = $this->userWith('Create Surveys', 'Update Surveys', 'Create Checklists', 'Update Checklists');
        $template = $this->checklist(null)->template;
        $create = ['survey_template_id' => $template->id, 'title' => 'New', 'approver_id' => $user->id];
        $update = ['title' => 'Changed', 'approver_id' => $user->id];

        $id = $this->callTool($user, ['action' => 'create', 'data' => $create])['checklist']['id'];
        $this->assertTrue($this->callTool($user, ['action' => 'update', 'id' => $id, 'data' => $update])['success']);
        Sanctum::actingAs($user);
        $id = $this->postJson('/api/checklists', $create)->assertCreated()->json('data.id');
        $this->putJson("/api/checklists/{$id}", $update)->assertOk();

        $this->assertSame(2, Survey::where('title', 'Changed')->count());
        $this->assertSame(0, Survey::whereNotNull('approver_id')->count());
    }

    #[Test]
    #[TestWith(['status', 'Completed'])]
    #[TestWith(['status', null])]
    #[TestWith(['status', ''])]
    #[TestWith(['title', null])]
    #[TestWith(['title', ''])]
    #[TestWith(['title', ['a']])]
    #[TestWith(['description', ['a']])]
    #[TestWith(['assigned_to_id', 'deactivated'])]
    #[TestWith(['assigned_to_id', '1abc'])]
    #[TestWith(['assigned_to_id', 4711])]
    public function a_checklist_update_checks_every_value(string $field, mixed $value): void
    {
        $user = $this->userWith('Update Surveys', 'Update Checklists');
        $checklist = $this->checklist(null);
        $before = $checklist->fresh()->getAttributes();
        $value = $value === 'deactivated' ? $this->deactivatedUser()->id : $value;

        $result = $this->callTool($user, ['action' => 'update', 'id' => $checklist->id, 'data' => [$field => $value]]);
        $this->assertSame(["data.{$field}"], array_keys($result['validation_errors'] ?? []), (string) json_encode($result));

        Sanctum::actingAs($user);
        $this->putJson("/api/checklists/{$checklist->id}", [$field => $value])->assertJsonValidationErrors([$field]);

        $this->assertSame($before, $checklist->fresh()->getAttributes());
    }

    #[Test]
    #[TestWith(['title', ['a']])]
    #[TestWith(['description', ['a']])]
    #[TestWith(['assigned_to_id', 'deactivated'])]
    #[TestWith(['assigned_to_id', '1abc'])]
    public function a_new_checklist_checks_every_value(string $field, mixed $value): void
    {
        $user = $this->userWith('Create Surveys', 'Create Checklists');
        $data = ['survey_template_id' => $this->checklist(null)->survey_template_id, $field => $value === 'deactivated' ? $this->deactivatedUser()->id : $value];

        $result = $this->callTool($user, ['action' => 'create', 'data' => $data]);
        $this->assertSame(["data.{$field}"], array_keys($result['validation_errors'] ?? []), (string) json_encode($result));

        Sanctum::actingAs($user);
        $this->postJson('/api/checklists', $data)->assertJsonValidationErrors([$field]);

        $this->assertSame(1, Survey::count());
    }

    #[Test]
    public function a_checklist_keeps_its_deactivated_assignee_and_takes_valid_values(): void
    {
        $user = $this->userWith('Update Surveys', 'Update Checklists');
        $checklist = $this->checklist(null);
        $checklist->update(['assigned_to_id' => $this->deactivatedUser()->id]);
        $data = ['title' => 'Changed', 'assigned_to_id' => $checklist->assigned_to_id, 'due_date' => '2031-01-15'];

        $result = $this->callTool($user, ['action' => 'update', 'id' => $checklist->id, 'data' => [...$data, 'status' => 'in_progress']]);
        $this->assertTrue($result['success'], (string) json_encode($result));
        $this->assertSame(SurveyStatus::IN_PROGRESS, $checklist->fresh()->status);

        Sanctum::actingAs($user);
        $this->putJson("/api/checklists/{$checklist->id}", [...$data, 'status' => 'completed'])->assertOk();
        $this->assertSame(SurveyStatus::COMPLETED, $checklist->fresh()->status);
        $this->assertSame('Changed', $checklist->fresh()->title);
    }

    #[Test]
    #[TestWith(['title', ''])]
    #[TestWith(['title', ['a']])]
    #[TestWith(['description', ['a']])]
    #[TestWith(['status', 'Active'])]
    #[TestWith(['status', null])]
    #[TestWith(['status', ''])]
    #[TestWith(['recurrence_frequency', 'hourly'])]
    #[TestWith(['recurrence_interval', 0])]
    #[TestWith(['default_assignee_id', 'deactivated'])]
    #[TestWith(['default_assignee_id', '1abc'])]
    public function a_checklist_template_checks_every_value(string $field, mixed $value): void
    {
        $user = $this->userWith('Create SurveyTemplates', 'Update SurveyTemplates', 'Create ChecklistTemplates', 'Update ChecklistTemplates');
        $template = $this->checklist(null)->template;
        $before = $template->fresh()->getAttributes();
        $value = $value === 'deactivated' ? $this->deactivatedUser()->id : $value;

        $results = [
            $this->callTool($user, ['action' => 'create', 'data' => ['title' => 'New', $field => $value]], 'ManageChecklistTemplate'),
            $this->callTool($user, ['action' => 'update', 'id' => $template->id, 'data' => [$field => $value]], 'ManageChecklistTemplate'),
        ];
        foreach ($results as $result) {
            $this->assertSame('Validation failed', $result['error'] ?? null, (string) json_encode($result));
            $this->assertSame(["data.{$field}"], array_keys($result['validation_errors']));
        }

        Sanctum::actingAs($user);
        $this->postJson('/api/checklist-templates', ['title' => 'New', $field => $value])->assertJsonValidationErrors([$field]);
        $this->putJson("/api/checklist-templates/{$template->id}", [$field => $value])->assertJsonValidationErrors([$field]);

        $this->assertSame(1, SurveyTemplate::where('type', SurveyType::INTERNAL_CHECKLIST)->count());
        $this->assertSame($before, $template->fresh()->getAttributes());
    }

    #[Test]
    public function mcp_reads_empty_text_of_a_checklist_as_no_value(): void
    {
        $user = $this->userWith('Create Checklists', 'Update Checklists');
        $template = SurveyTemplate::create(['title' => 'Template', 'type' => SurveyType::INTERNAL_CHECKLIST, 'status' => SurveyTemplateStatus::ACTIVE, 'created_by_id' => $user->id]);
        $empty = ['assigned_to_id' => '', 'due_date' => '', 'description' => ''];
        $stored = fn (int $id): array => array_values(array_intersect_key(Survey::findOrFail($id)->getAttributes(), [...$empty, 'title' => '']));

        $created = $this->callTool($user, ['action' => 'create', 'data' => ['survey_template_id' => $template->id, 'title' => '', ...$empty]]);
        $this->assertTrue($created['success'], (string) json_encode($created));
        $id = $created['checklist']['id'];
        $this->assertSame([null, null, null, null], $stored($id));

        Survey::findOrFail($id)->update(['title' => 'Kept', 'due_date' => '2030-01-01', 'assigned_to_id' => $user->id, 'description' => 'Old']);
        $updated = $this->callTool($user, ['action' => 'update', 'id' => $id, 'data' => $empty]);
        $this->assertTrue($updated['success'], (string) json_encode($updated));
        $this->assertEqualsCanonicalizing(['Kept', null, null, null], $stored($id));
    }

    #[Test]
    public function mcp_saves_the_status_and_recurrence_of_a_checklist_template(): void
    {
        $assignee = User::factory()->create();
        $user = $this->userWith('Create ChecklistTemplates', 'Update ChecklistTemplates');
        $call = fn (array $arguments): array => $this->callTool($user, $arguments, 'ManageChecklistTemplate');

        $created = $call(['action' => 'create', 'data' => ['title' => 'New', 'recurrence_frequency' => 'weekly']]);
        $this->assertTrue($created['success'], (string) json_encode($created));
        $id = $created['checklist_template']['id'];
        $this->assertSame(SurveyTemplateStatus::DRAFT, SurveyTemplate::findOrFail($id)->status);

        // Empty text means no value, as in the API.
        $updated = $call(['action' => 'update', 'id' => $id, 'data' => [
            'status' => 'active', 'recurrence_frequency' => '', 'recurrence_interval' => '', 'default_assignee_id' => $assignee->id,
        ]]);
        $this->assertTrue($updated['success'], (string) json_encode($updated));
        $template = SurveyTemplate::findOrFail($id);
        $this->assertSame(
            [SurveyTemplateStatus::ACTIVE, null, null, $assignee->id],
            [$template->status, $template->recurrence_frequency, $template->recurrence_interval, $template->default_assignee_id],
        );

        // A deactivated assignee can stay, but nobody else like that can be chosen.
        $assignee->delete();
        $this->assertTrue($call(['action' => 'update', 'id' => $id, 'data' => ['default_assignee_id' => $assignee->id]])['success']);
    }

    #[Test]
    public function the_api_saves_the_status_and_recurrence_of_a_checklist_template(): void
    {
        $assignee = User::factory()->create();
        Sanctum::actingAs($this->userWith('Create SurveyTemplates', 'Update SurveyTemplates'));

        $id = $this->postJson('/api/checklist-templates', ['title' => 'New', 'recurrence_frequency' => 'weekly'])->assertCreated()->json('data.id');
        $this->assertSame(SurveyTemplateStatus::DRAFT, SurveyTemplate::findOrFail($id)->status);

        $this->putJson("/api/checklist-templates/{$id}", ['status' => 'active', 'recurrence_frequency' => null, 'default_assignee_id' => $assignee->id])->assertOk();
        $template = SurveyTemplate::findOrFail($id);
        $this->assertSame([SurveyTemplateStatus::ACTIVE, null, $assignee->id], [$template->status, $template->recurrence_frequency, $template->default_assignee_id]);

        $assignee->delete();
        $this->putJson("/api/checklist-templates/{$id}", ['default_assignee_id' => $assignee->id])->assertOk();
    }

    #[Test]
    #[TestWith(['api'])]
    #[TestWith(['mcp'])]
    public function a_completed_checklist_gets_the_time_it_was_completed(string $surface): void
    {
        $this->travelTo('2031-01-15 10:00:00');
        $user = $this->userWith('Update Surveys', 'Update Checklists');
        $checklist = $this->checklist(null, SurveyStatus::IN_PROGRESS);
        $update = function (string $status) use ($surface, $user, $checklist): ?string {
            if ($surface === 'mcp') {
                $result = $this->callTool($user, ['action' => 'update', 'id' => $checklist->id, 'data' => ['status' => $status]]);
                $this->assertTrue($result['success'], (string) json_encode($result));
            } else {
                Sanctum::actingAs($user);
                $this->putJson("/api/checklists/{$checklist->id}", ['status' => $status])->assertOk();
            }

            return $checklist->fresh()->completed_at?->toDateTimeString();
        };

        $this->assertNull($update('pending_scoring'));
        $this->assertSame('2031-01-15 10:00:00', $update('completed'));

        // As on the edit page, another status leaves the time alone.
        $this->travel(1)->days();
        $this->assertSame('2031-01-15 10:00:00', $update('completed'));
        $this->assertSame('2031-01-15 10:00:00', $update('in_progress'));
    }

    #[Test]
    public function a_time_of_completion_that_is_given_is_kept(): void
    {
        $this->travelTo('2031-01-15 10:00:00');
        $checklist = $this->checklist(null, SurveyStatus::IN_PROGRESS);

        $checklist->update(['status' => SurveyStatus::COMPLETED, 'completed_at' => '2030-12-01 08:00:00']);

        $this->assertSame('2030-12-01 08:00:00', $checklist->fresh()->completed_at->toDateTimeString());
    }

    #[Test]
    public function an_unknown_time_of_completion_is_not_made_up_by_a_later_change(): void
    {
        $checklist = $this->checklist(null);
        Survey::whereKey($checklist->id)->update(['completed_at' => null]);
        Sanctum::actingAs($this->userWith('Update Surveys'));

        $this->putJson("/api/checklists/{$checklist->id}", ['title' => 'Changed', 'status' => 'completed'])->assertOk();

        $this->assertSame('Changed', $checklist->fresh()->title);
        $this->assertNull($checklist->fresh()->completed_at);
    }

    #[Test]
    #[TestWith(['2020-12-01 08:00:00', '2020-12-01 08:00:00'])]
    #[TestWith(['', null])]
    #[TestWith([null, 'now'])]
    public function an_import_keeps_the_time_of_completion_in_the_file(?string $value, ?string $expected): void
    {
        $this->freezeSecond();
        $template = $this->checklist(null)->template;
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->userWith('Import Data'));
        // Without a value here, the file does not have the column.
        $row = ['id' => 4711, 'survey_template_id' => $template->id, 'created_by_id' => $template->created_by_id, 'title' => 'Imported', 'status' => 'Completed', 'type' => 'internal_checklist', 'access_token' => str_repeat('a', 64)];
        $row += $value === null ? [] : ['completed_at' => $value];

        $page = Livewire::test(Import::class);
        $page->assertOk();
        $page->set('entity_type', 'surveys');
        $page->set('upload_file', [UploadedFile::fake()->createWithContent('import.csv', implode(',', array_keys($row))."\n".implode(',', $row)."\n")]);
        $page->call('save');

        $this->assertSame([], $page->get('import_result')['errors'] ?? null);
        $this->assertSame($expected === 'now' ? now()->toDateTimeString() : $expected, Survey::findOrFail(4711)->completed_at?->toDateTimeString());
    }

    #[Test]
    public function mcp_shows_the_text_and_type_of_a_question(): void
    {
        $user = $this->userWith('Read Checklists', 'Read ChecklistTemplates');
        $checklist = $this->checklist(null);
        $question = $this->question($checklist->template);
        SurveyAnswer::create(['survey_id' => $checklist->id, 'survey_question_id' => $question->id, 'answer_value' => 'yes']);
        $expected = ['id' => $question->id, 'question' => 'Is the door locked?', 'type' => 'boolean', 'is_required' => true];

        $shown = $this->callTool($user, ['action' => 'get', 'id' => $checklist->id])['checklist'];
        $this->assertSame([[...$expected, 'answer' => 'yes']], $shown['questions']);

        $shown = $this->callTool($user, ['action' => 'get', 'id' => $checklist->survey_template_id], 'ManageChecklistTemplate')['checklist_template'];
        $this->assertSame([[...$expected, 'sort_order' => 1]], $shown['questions']);
    }

    #[Test]
    public function a_list_counts_the_progress_without_a_query_per_checklist(): void
    {
        $user = $this->userWith('List Checklists');
        $expected = [];
        // Of three questions, this many are answered; one more answer is empty.
        foreach ([0, 1, 2] as $answered) {
            $checklist = $this->checklist(null);
            foreach (range(1, 3) as $i) {
                $question = $this->question($checklist->template);
                if ($i <= $answered + 1) {
                    SurveyAnswer::create(['survey_id' => $checklist->id, 'survey_question_id' => $question->id, 'answer_value' => $i <= $answered ? 'yes' : null]);
                }
            }
            $expected[$checklist->id] = [0, 33, 67][$answered];
        }
        $expected[$this->checklist(null)->id] = 0;
        $deleted = $this->checklist(null);
        $this->question($deleted->template);
        $deleted->template->delete();
        $expected[$deleted->id] = 0;

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, 'survey_questions') || str_contains($query->sql, 'survey_answers')) {
                $queries[] = $query->sql;
            }
        });
        $listed = $this->callTool($user, ['action' => 'list'])['checklists'];

        $this->assertEquals($expected, array_column($listed, 'progress', 'id'));
        // The answers are counted with the checklists, the questions with their templates.
        $this->assertCount(2, $queries, implode("\n", $queries));
    }

    private function question(SurveyTemplate $template): SurveyQuestion
    {
        return SurveyQuestion::create([
            'survey_template_id' => $template->id, 'question_text' => 'Is the door locked?', 'question_type' => QuestionType::BOOLEAN,
            'is_required' => true, 'sort_order' => 1,
        ]);
    }

    private function assertApprovedBy(User $approver, Survey $checklist): void
    {
        $approval = $checklist->approvals()->sole();

        $this->assertSame(
            ['Ann Approver', 'Looks good', $approver->id, $approver->name, $approver->email],
            [$approval->signature, $approval->notes, $approval->approver_id, $approval->approver_name, $approval->approver_email],
        );
        $this->assertTrue($checklist->fresh()->isApproved());
    }

    private function checklist(?User $approver, SurveyStatus $status = SurveyStatus::COMPLETED): Survey
    {
        $creator = User::factory()->create();
        $template = SurveyTemplate::create([
            'title' => 'Quarterly check', 'status' => SurveyTemplateStatus::ACTIVE, 'type' => SurveyType::INTERNAL_CHECKLIST, 'created_by_id' => $creator->id,
        ]);

        return Survey::create([
            'survey_template_id' => $template->id, 'title' => 'Q1 check', 'status' => $status, 'type' => SurveyType::INTERNAL_CHECKLIST,
            'created_by_id' => $creator->id, 'approver_id' => $approver?->id,
        ]);
    }

    /**
     * A non-admin with exactly these permissions, on the guards of the web and the API, and of MCP.
     */
    private function userWith(string ...$permissions): User
    {
        $user = User::factory()->create(['password_reset_required' => false]);

        foreach (['web', 'api'] as $guard) {
            $role = Role::create(['name' => 'Test role '.uniqid(), 'guard_name' => $guard]);
            foreach ($permissions as $permission) {
                // Only names the application seeds, so a typo cannot pass as a refusal.
                $this->assertDatabaseHas('permissions', ['name' => $permission, 'guard_name' => 'web']);
                $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => $guard]));
            }
            $user->roles()->attach($role);
        }

        return $user->fresh();
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create(['password_reset_required' => false]);
        $user->assignRole(Role::findOrCreate('Super Admin', 'web'));

        return $user;
    }

    private function deactivatedUser(): User
    {
        $user = User::factory()->create();
        $user->delete();

        return $user;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function callTool(User $user, array $arguments, string $tool = 'ManageChecklist'): array
    {
        $token = app(PersonalAccessTokenFactory::class)->make($user->id, 'test', ['mcp:use'], 'users')->accessToken;
        auth()->forgetGuards();

        $response = $this->withToken($token)->postJson('/mcp/opengrc', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ])->assertOk();
        $result = json_decode((string) $response->json('result.content.0.text'), true);
        $this->assertIsArray($result, (string) $response->getContent());

        return $result;
    }
}
