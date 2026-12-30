<?php

namespace Tests\Feature;

use App\Enums\AccessRequestStatus;
use App\Enums\QuestionType;
use App\Enums\SurveyStatus;
use App\Enums\SurveyType;
use App\Filament\Resources\ChecklistResource\Pages\ApproveChecklist;
use App\Filament\Resources\ChecklistResource\Pages\EditChecklist;
use App\Filament\Resources\ChecklistResource\Pages\ListChecklists;
use App\Filament\Resources\ChecklistResource\Pages\RespondToChecklist;
use App\Filament\Resources\SurveyResource\Pages\EditSurvey;
use App\Filament\Resources\SurveyResource\Pages\RespondToSurveyInternal;
use App\Filament\Resources\SurveyResource\Pages\ScoreSurvey;
use App\Models\Approval;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyAttachment;
use App\Models\SurveyQuestion;
use App\Models\TrustCenterAccessRequest;
use App\Models\User;
use App\Services\SurveyAttachmentSync;
use App\Services\VendorRiskScoringService;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\DataManager\Filament\Admin\Pages\Import;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\WorksWithChecklists;
use Tests\TestCase;

/**
 * An approval is for the checklist as it was approved: a change to the checklist or its answers
 * clears it, and it stays on record.
 */
class ChecklistApprovalClearedByEditsTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithChecklists;

    private const string WARNING = 'This checklist is approved. Saving changes clears the approval, and it has to be approved again.';

    private User $approver;

    private Survey $checklist;

    /** @var array<string, SurveyQuestion> */
    private array $questions;

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.default' => 'private']);
        Storage::fake('private');
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->allowMcp();

        $this->approver = $this->userWith('Update Checklists');
        $this->checklist = $this->checklist($this->approver);
        $this->checklist->update(['description' => '<p>Check <strong>every</strong> door</p>', 'due_date' => '2031-03-04', 'assigned_to_id' => $this->approver->id]);
        $this->questions = [];
        foreach (['text' => QuestionType::TEXT, 'choices' => QuestionType::MULTIPLE_CHOICE, 'file' => QuestionType::FILE, 'open' => QuestionType::TEXT] as $name => $type) {
            $this->questions[$name] = SurveyQuestion::create([
                'survey_template_id' => $this->checklist->survey_template_id, 'question_text' => $name, 'question_type' => $type,
                'allow_comments' => true, 'risk_weight' => 10, 'options' => [['label' => 'North'], ['label' => 'South']],
            ]);
        }
        $this->answer('text', 'All locked', 'Seen by Ann');
        $this->answer('choices', ['North', 'South']);
        Storage::disk('private')->put('checklist-attachments/photo.png', 'photo');
        SurveyAttachment::create([
            'survey_answer_id' => $this->answer('file', null)->id, 'file_name' => 'photo.png',
            'file_path' => 'checklist-attachments/photo.png', 'file_size' => 5,
        ]);
        $this->checklist->approveChecklist($this->approver, 'Ann Approver', 'Looks good');
    }

    /**
     * What a person changes, and where.
     *
     * @return array<string, array{Closure(self): mixed}>
     */
    public static function edits(): array
    {
        $edits = [];
        foreach ([
            'title' => fn (): array => ['title' => 'Q1 check.'],
            'description' => fn (): array => ['description' => '<p>Check every window</p>'],
            'status' => fn (): array => ['status' => 'in_progress'],
            'assignee' => fn (): array => ['assigned_to_id' => User::factory()->create()->id],
            'due date' => fn (): array => ['due_date' => '2031-03-05'],
            'no due date' => fn (): array => ['due_date' => null],
        ] as $name => $data) {
            $edits["{$name} in the API"] = [fn (self $test) => $test->update('api', $data())];
            $edits["{$name} in MCP"] = [fn (self $test) => $test->update('mcp', $data())];
            // The page has no assignee to change on a completed checklist.
            if ($name !== 'assignee') {
                $edits["{$name} on the edit page"] = [fn (self $test) => $test->update('web', $data())];
            }
        }

        return $edits + [
            'approver on the edit page' => [fn (self $test) => $test->update('web', ['approver_id' => User::factory()->create()->id])],
            'title on the survey page' => [fn (self $test) => $test->update('survey page', ['title' => 'Other'])],
            'title in an import' => [fn (self $test) => $test->import(['title' => 'Imported'])],
            'template in an import' => [fn (self $test) => $test->import(['survey_template_id' => $test->checklist(null)->survey_template_id])],
            'an answer' => [fn (self $test) => $test->respond(['text' => 'All locked.'])],
            'an answer removed' => [fn (self $test) => $test->respond(['text' => null])],
            'an answer added' => [fn (self $test) => $test->respond(['open' => 'Also this'])],
            'a choice removed' => [fn (self $test) => $test->respond(['choices' => ['North']])],
            'a comment' => [fn (self $test) => $test->respond([], ['text' => 'Seen by Bob'])],
            'a comment added' => [fn (self $test) => $test->respond([], ['open' => 'Not needed'])],
            'a file added' => [function (self $test): void {
                SurveyAttachment::query()->delete();
                $test->respond(['file' => [UploadedFile::fake()->create('new.pdf', 5)]]);
                $test->assertSame(1, SurveyAttachment::count());
            }],
            'a file replaced' => [fn (self $test) => $test->respond(['file' => [UploadedFile::fake()->create('new.pdf', 5)]])],
            'a file removed' => [fn (self $test) => $test->respond(['file' => []])],
            'an answer on the survey page' => [fn (self $test) => $test->respond(['text' => 'Other'], page: RespondToSurveyInternal::class)],
            'a copy of a file whose upload is removed' => [function (self $test): void {
                $other = $test->checklist($test->approver, SurveyStatus::IN_PROGRESS);
                $answer = SurveyAnswer::create(['survey_id' => $other->id, 'survey_question_id' => $test->questions['file']->id]);
                $upload = SurveyAttachment::create(['survey_answer_id' => $answer->id, 'file_name' => 'photo.png', 'file_path' => 'checklist-attachments/photo.png', 'file_size' => 5]);
                SurveyAttachment::whereKeyNot($upload->id)->update(['id' => $upload->id + 1]);
                SurveyAttachmentSync::sync($answer, [], [], 'checklist-attachments', null);
                $test->assertSame(0, SurveyAttachment::count());
            }],
            'the type in code' => [fn (self $test) => $test->checklist->update(['type' => SurveyType::QUESTIONNAIRE])],
            'an answer in code' => [fn () => SurveyAnswer::where('answer_value', 'like', '%locked%')->sole()->delete()],
        ];
    }

    /**
     * @param  Closure(self): mixed  $edit
     */
    #[Test]
    #[DataProvider('edits')]
    public function an_edit_clears_the_approval_and_keeps_it_on_record(Closure $edit): void
    {
        $this->freezeSecond();
        $edit($this);

        $checklist = $this->checklist->fresh();
        $this->assertFalse($checklist->isApproved());
        $this->assertNull($checklist->latestApproval);
        $this->assertStringStartsWith('Pending approval', $checklist->approval_status);
        $this->assertClearedApprovalIsOnRecord();
    }

    /**
     * @return array<string, array{Closure(self): mixed}>
     */
    public static function otherChanges(): array
    {
        return [
            'the edit page saved unchanged' => [fn (self $test) => $test->update('web', [])],
            'the survey edit page saved unchanged' => [fn (self $test) => $test->update('survey page', [])],
            'the same values in the API' => [fn (self $test) => $test->update('api', $test->sameValues())],
            'the same values in MCP' => [fn (self $test) => $test->update('mcp', $test->sameValues())],
            'the same values in an import' => [fn (self $test) => $test->import(['title' => 'Q1 check', 'due_date' => '2031-03-04'])],
            // This also adds an empty answer for a question without one.
            'the responses saved unchanged' => [fn (self $test) => $test->respond([])],
            'a score' => [function (self $test): void {
                $test->actingAs($test->userWith('Update Surveys', 'Read Surveys', 'List Surveys'));
                $answer = $test->checklist->answers()->where('survey_question_id', $test->questions['text']->id)->sole();
                Livewire::test(ScoreSurvey::class, ['record' => $test->checklist->id])
                    ->set("data.score_{$answer->id}", '100')->call('saveScoresOnly')->assertHasNoErrors();
                $test->assertSame(100, $answer->fresh()->manual_score);
                $test->assertNotNull(app(VendorRiskScoringService::class)->calculateSurveyScore($test->checklist));
            }],
            'values the system sets' => [fn (self $test) => $test->checklist->update(['completed_at' => now()->addDay(), 'access_token' => str_repeat('a', 64)])],
            'the job for recurring checklists' => [function (self $test): void {
                $test->checklist->template->update(['recurrence_frequency' => 'daily', 'recurrence_interval' => 1]);
                $test->artisan('checklists:generate-recurring')->assertSuccessful();
                $test->assertSame(2, Survey::count());
            }],
            'trash and restore' => [function (self $test): void {
                $test->actingAs($test->userWith('List Surveys', 'Delete Surveys'));
                $page = Livewire::test(ListChecklists::class);
                $page->callAction(TestAction::make(DeleteAction::class)->table($test->checklist));
                $test->assertTrue($test->checklist->fresh()->trashed());
                $page->filterTable('trashed', true)->callAction(TestAction::make(RestoreAction::class)->table($test->checklist));
                $test->assertFalse($test->checklist->fresh()->trashed());
            }],
            'the approver and assignee deleted' => [function (self $test): void {
                $test->approver->forceDelete();
                $test->assertNull($test->checklist->fresh()->approver_id);
                $test->assertNull($test->checklist->fresh()->assigned_to_id);
            }],
            'a question of the template' => [fn (self $test) => $test->questions['text']->update(['question_text' => 'Other'])],
        ];
    }

    /**
     * @param  Closure(self): mixed  $change
     */
    #[Test]
    #[DataProvider('otherChanges')]
    public function anything_else_leaves_the_approval(Closure $change): void
    {
        $change($this);

        $this->assertTrue($this->checklist->fresh()->isApproved());
        $this->assertSame('Ann Approver', $this->checklist->fresh()->latestApproval->signature);
        $this->assertNull(Approval::sole()->getAttribute('cleared_at'));
    }

    #[Test]
    #[TestWith([null, null])]
    #[TestWith(['', 'Check every door'])]
    #[TestWith([null, "<div>One</div>\n<p><b>Tom</b> &amp; Ann<br>Three</p>"])]
    public function a_page_saved_unchanged_leaves_the_approval_of_a_checklist_written_in_other_ways(?string $title, ?string $description): void
    {
        Survey::whereKey($this->checklist->id)->update(['title' => $title, 'description' => $description, 'due_date' => null]);
        // Older answers hold a single value in a list.
        SurveyAnswer::where('survey_question_id', $this->questions['text']->id)->update(['answer_value' => '["All locked"]', 'comment' => '']);

        $this->update('web', []);
        $this->respond([]);

        $this->assertTrue($this->checklist->fresh()->isApproved());
    }

    #[Test]
    public function the_approver_approves_a_changed_checklist_again_once(): void
    {
        $this->update('api', ['title' => 'Q1 check, corrected']);
        $approver = $this->approver->fresh();

        $this->assertFalse($this->callTool($this->userWith('Update Checklists'), ['action' => 'approve', 'id' => $this->checklist->id, 'data' => ['approval_signature' => 'No']])['success']);
        $approve = ['action' => 'approve', 'id' => $this->checklist->id, 'data' => ['approval_signature' => 'Ann again']];
        $this->assertTrue($this->callTool($approver, $approve)['success']);
        $this->assertSame('Checklist is already approved.', $this->callTool($approver, $approve)['error']);

        $this->assertSame('Ann again', $this->checklist->fresh()->latestApproval->signature);
        $this->assertSame(['Ann Approver', 'Ann again'], $this->checklist->approvals()->orderBy('id')->pluck('signature')->all());

        // A later change clears only the approval that still counts.
        $this->travel(1)->hours();
        $this->update('api', ['title' => 'Q1 check, corrected again']);
        $this->assertCount(2, $this->checklist->approvals()->pluck('cleared_at')->filter()->unique());
    }

    #[Test]
    public function every_reader_shows_that_the_approval_is_cleared(): void
    {
        $user = $this->userWith('Update Checklists', 'Update Surveys', 'Read Checklists', 'List Checklists', 'Read Surveys', 'List Surveys');

        $changed = $this->callTool($user, ['action' => 'update', 'id' => $this->checklist->id, 'data' => ['title' => 'Changed']]);
        $detail = $this->callTool($user, ['action' => 'get', 'id' => $this->checklist->id])['checklist'];
        $listed = $this->callTool($user, ['action' => 'list'])['checklists'][0];
        foreach ([$changed['checklist'], $detail, $listed] as $item) {
            $this->assertSame([false, null], [$item['is_approved'], $item['approved_at']]);
        }
        $this->assertNull($detail['approval_signature']);

        Sanctum::actingAs($user);
        $this->assertNull($this->getJson("/api/checklists/{$this->checklist->id}")->assertOk()->json('data.latest_approval'));
        $this->assertNull($this->getJson('/api/checklists')->assertOk()->json('data.0.latest_approval'));

        $this->actingAs($user, 'web');
        $page = Livewire::test(ListChecklists::class);
        $page->assertOk();
        $page->assertTableColumnStateSet('approval_status', 'No', $this->checklist);
    }

    #[Test]
    public function an_approval_made_just_before_a_change_is_saved_is_cleared_too(): void
    {
        Approval::query()->delete();
        $saving = false;
        Event::listen(function (TransactionBeginning $event) use (&$saving): void {
            if (! $saving) {
                $saving = true;
                $this->checklist->fresh()->approve($this->approver, 'Ann Approver', 'Looks good');
            }
        });

        SurveyAnswer::where('survey_question_id', $this->questions['text']->id)->sole()->update(['answer_value' => 'Other']);

        $this->assertTrue($saving);
        $this->assertClearedApprovalIsOnRecord();
    }

    #[Test]
    #[TestWith(['title'])]
    #[TestWith(['answer'])]
    #[TestWith(['attachment'])]
    #[TestWith(['template title'])]
    #[TestWith([null])]
    public function the_approver_signs_what_the_page_showed(?string $change): void
    {
        Approval::query()->delete();
        Survey::whereKey($this->checklist->id)->update(['title' => null]);
        $this->approver->givePermissionTo('List Surveys');
        $this->actingAs($this->approver->fresh());
        $page = Livewire::test(ApproveChecklist::class, ['record' => $this->checklist->id])->assertOk();

        match ($change) {
            'title' => $this->checklist->fresh()->update(['title' => 'Other']),
            'answer' => SurveyAnswer::where('survey_question_id', $this->questions['text']->id)->sole()->update(['answer_value' => 'Other']),
            'attachment' => SurveyAttachment::sole()->delete(),
            'template title' => $this->checklist->template->update(['title' => 'Other']),
            null => null,
        };
        $page->fillForm(['approval_signature' => 'Ann Approver'])->call('approve')->assertHasNoFormErrors();

        $this->assertSame($change === null, $this->checklist->fresh()->isApproved());

        if ($change === null) {
            return;
        }

        Livewire::test(ApproveChecklist::class, ['record' => $this->checklist->id])
            ->fillForm(['approval_signature' => 'Ann Approver'])
            ->call('approve');
        $this->assertTrue($this->checklist->fresh()->isApproved());
    }

    #[Test]
    public function a_change_is_not_saved_when_the_approval_cannot_be_cleared(): void
    {
        Event::listen(function (QueryExecuted $query): void {
            throw_if(preg_match('/^update .approvals./', $query->sql) === 1, new RuntimeException('No'));
        });
        $answer = SurveyAnswer::where('survey_question_id', $this->questions['text']->id)->sole();

        foreach (['title' => $this->checklist->fresh(), 'comment' => $answer, 'file_name' => SurveyAttachment::sole()] as $field => $record) {
            try {
                $record instanceof SurveyAttachment ? $record->delete() : $record->update([$field => 'Other']);
                $this->fail('The change was saved.');
            } catch (RuntimeException) {
                $this->assertDatabaseMissing($record->getTable(), ['id' => $record->id, $field => 'Other']);
                $this->assertModelExists($record);
            }
        }
    }

    #[Test]
    public function the_approval_of_another_survey_stays(): void
    {
        Survey::whereKey($this->checklist->id)->update(['type' => SurveyType::VENDOR_ASSESSMENT]);

        $this->update('survey page', ['title' => 'Changed']);
        $this->respond(['text' => 'Changed'], page: RespondToSurveyInternal::class);

        $this->assertSame('Changed', $this->checklist->fresh()->title);
        $this->assertTrue($this->checklist->fresh()->isApproved());
    }

    #[Test]
    public function an_access_request_is_approved_as_before(): void
    {
        $request = TrustCenterAccessRequest::create([
            'requester_name' => 'Rita', 'requester_email' => 'rita@example.com', 'requester_company' => 'Example', 'reason' => 'Review', 'status' => AccessRequestStatus::PENDING,
        ]);
        $this->assertFalse($request->isApproved());

        $request->approve($this->approver, 'Fine');
        $request->recordAccess();

        $this->assertTrue($request->fresh()->isApproved());
        $this->assertTrue($this->checklist->fresh()->isApproved());
    }

    #[Test]
    #[TestWith(['en', self::WARNING])]
    #[TestWith(['es', 'Esta lista de verificación está aprobada. Al guardar cambios se anula la aprobación y habrá que aprobarla de nuevo.'])]
    #[TestWith(['fr', 'Cette liste de contrôle est approuvée. Enregistrer des modifications annule l’approbation, et il faudra l’approuver à nouveau.'])]
    #[TestWith(['hr', 'Ovaj je kontrolni popis odobren. Spremanjem izmjena odobrenje se poništava i popis treba ponovno odobriti.'])]
    public function the_edit_and_respond_pages_warn_that_a_change_clears_the_approval(string $locale, string $warning): void
    {
        app()->setLocale($locale);
        $this->actingAs($this->userWith('List Surveys', 'Update Surveys', 'Update Checklists'));
        $pages = [EditChecklist::class, EditSurvey::class, RespondToChecklist::class, RespondToSurveyInternal::class];

        foreach ($pages as $page) {
            // An approved checklist opens on the respond pages if its status was changed before this rule.
            Survey::whereKey($this->checklist->id)->update(['status' => SurveyStatus::IN_PROGRESS]);
            Livewire::test($page, ['record' => $this->checklist->id])->assertOk()->assertSee($warning);
        }

        $this->checklist->fresh()->update(['title' => 'Changed']);
        foreach ($pages as $page) {
            Livewire::test($page, ['record' => $this->checklist->id])->assertOk()->assertDontSee($warning);
        }
    }

    #[Test]
    public function the_page_of_a_checklist_that_is_not_approved_any_more_says_so_after_the_save(): void
    {
        $this->actingAs($this->userWith('List Surveys', 'Update Surveys'));

        Livewire::test(EditChecklist::class, ['record' => $this->checklist->id])
            ->assertSee(self::WARNING)
            ->fillForm(['title' => 'Changed'])->call('save')->assertHasNoFormErrors()
            ->assertDontSee(self::WARNING);
    }

    private function assertClearedApprovalIsOnRecord(): void
    {
        $approval = Approval::sole();
        $this->assertSame(
            [$this->approver->id, $this->approver->name, 'Ann Approver', 'Looks good'],
            [$approval->approver_id, $approval->approver_name, $approval->signature, $approval->notes],
        );
        $this->assertNotNull($approval->approved_at);
        $this->assertNotNull($approval->cleared_at);
    }

    private function answer(string $question, mixed $value, ?string $comment = null): SurveyAnswer
    {
        return SurveyAnswer::create([
            'survey_id' => $this->checklist->id, 'survey_question_id' => $this->questions[$question]->id, 'answer_value' => $value, 'comment' => $comment,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function sameValues(): array
    {
        return [
            'title' => 'Q1 check', 'description' => '<p>Check <strong>every</strong> door</p>', 'status' => 'completed',
            'assigned_to_id' => $this->approver->id, 'due_date' => '2031-03-04',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function update(string $surface, array $data): void
    {
        if ($surface === 'api') {
            Sanctum::actingAs($this->userWith('Update Surveys'));
            $this->putJson("/api/checklists/{$this->checklist->id}", $data)->assertOk();
        } elseif ($surface === 'mcp') {
            $result = $this->callTool($this->userWith('Update Checklists', 'Update Surveys'), ['action' => 'update', 'id' => $this->checklist->id, 'data' => $data]);
            $this->assertTrue($result['success'], (string) json_encode($result));
        } else {
            $this->actingAs($this->userWith('List Surveys', 'Update Surveys'));
            $page = Livewire::test($surface === 'web' ? EditChecklist::class : EditSurvey::class, ['record' => $this->checklist->id])->assertOk();
            if ($data !== []) {
                $page->fillForm($data);
            }
            $page->call('save')->assertHasNoFormErrors();
        }
    }

    /**
     * Save a response page. An approved checklist can be open: its status could be changed without
     * clearing the approval in older versions.
     *
     * @param  array<string, mixed>  $answers
     * @param  array<string, string>  $comments
     * @param  class-string<RespondToChecklist|RespondToSurveyInternal>  $page
     */
    private function respond(array $answers, array $comments = [], string $page = RespondToChecklist::class): self
    {
        $this->actingAs($this->userWith('List Surveys', $page === RespondToChecklist::class ? 'Update Checklists' : 'Update Surveys'));
        Survey::whereKey($this->checklist->id)->update(['status' => SurveyStatus::IN_PROGRESS]);
        /** @var Testable $test */
        $test = Livewire::test($page, ['record' => $this->checklist->id])->assertOk();

        foreach ($answers as $question => $value) {
            $test->set("data.question_{$this->questions[$question]->id}", $value);
        }
        foreach ($comments as $question => $value) {
            $test->set("data.comment_{$this->questions[$question]->id}", $value);
        }
        $test->call('save')->assertHasNoErrors();

        return $this;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function import(array $values): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->userWith('Import Data'));
        $row = [
            'id' => $this->checklist->id, 'survey_template_id' => $this->checklist->survey_template_id, 'created_by_id' => $this->checklist->created_by_id,
            'status' => 'Completed', 'type' => 'internal_checklist', ...$values,
        ];

        $page = Livewire::test(Import::class);
        $page->assertOk();
        $page->set('entity_type', 'surveys');
        $page->set('upload_file', [UploadedFile::fake()->createWithContent('import.csv', implode(',', array_keys($row))."\n".implode(',', $row)."\n")]);
        $page->call('save');

        $this->assertSame([], $page->get('import_result')['errors'] ?? null);
    }
}
