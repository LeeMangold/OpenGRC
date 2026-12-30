<?php

namespace Tests\Feature;

use App\Enums\QuestionType;
use App\Enums\SurveyStatus;
use App\Enums\SurveyType;
use App\Filament\Resources\ChecklistResource;
use App\Filament\Resources\ChecklistResource\Pages\RespondToChecklist;
use App\Filament\Resources\SurveyResource;
use App\Filament\Resources\SurveyResource\Pages\RespondToSurveyInternal;
use App\Filament\Vendor\Resources\SurveyResource as VendorSurveyResource;
use App\Filament\Vendor\Resources\SurveyResource\Pages\RespondToSurvey;
use App\Models\Approval;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyAttachment;
use App\Models\SurveyQuestion;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorUser;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The three pages that answer a survey or checklist: one that was opened before someone else finished
 * the record must not change it, a save happens as a whole or not at all, and only what the form asks for is saved.
 */
class StaleAnswerPageTest extends TestCase
{
    use RefreshDatabase;

    private const array TITLES = [
        'survey' => 'Survey cannot be modified',
        'checklist' => 'Cannot Modify',
        'vendor' => 'Survey cannot be modified',
    ];

    private Survey $survey;

    private User $creator;

    private VendorUser $contact;

    /** @var array<string, SurveyQuestion> */
    private array $questions;

    private string $oldFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['filesystems.default' => 'private']);
        Storage::fake('private');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function actions(): array
    {
        $actions = [];

        foreach (array_keys(self::TITLES) as $kind) {
            foreach (['save', 'submit'] as $action) {
                $actions["{$action} of the {$kind} page"] = [$kind, $action];
            }
        }

        return $actions;
    }

    private function openPage(string $kind): Testable
    {
        $type = $kind === 'checklist' ? SurveyType::INTERNAL_CHECKLIST : SurveyType::VENDOR_ASSESSMENT;
        $folder = $kind === 'checklist' ? 'checklist-attachments' : 'survey-attachments';
        $this->creator = User::factory()->create();
        $template = SurveyTemplate::create(['title' => 'Review', 'created_by_id' => $this->creator->id, 'type' => $type]);
        $vendor = Vendor::factory()->create();
        $this->survey = Survey::create([
            'survey_template_id' => $template->id, 'title' => 'Review', 'type' => $type, 'status' => SurveyStatus::SENT,
            'created_by_id' => $this->creator->id, 'approver_id' => $this->creator->id, 'vendor_id' => $kind === 'checklist' ? null : $vendor->id,
        ]);
        $this->questions = [];

        foreach (['text' => QuestionType::TEXT, 'file' => QuestionType::FILE, 'last' => QuestionType::TEXT] as $name => $questionType) {
            $this->questions[$name] = SurveyQuestion::create([
                'survey_template_id' => $template->id, 'question_text' => $name, 'question_type' => $questionType,
                'allow_comments' => true, 'risk_weight' => 0,
            ]);
        }

        $this->answer('text', ['answer_value' => 'First', 'comment' => 'Seen']);
        $this->oldFile = "{$folder}/01HXYZold.pdf";
        Storage::disk('private')->put($this->oldFile, 'old evidence');
        SurveyAttachment::create(['survey_answer_id' => $this->answer('file', [])->id, 'file_name' => 'old.pdf', 'file_path' => $this->oldFile]);

        if ($kind === 'vendor') {
            Filament::setCurrentPanel('vendor');
            $this->contact = VendorUser::create(['email' => 'contact@vendor.test', 'vendor_id' => $vendor->id, 'name' => 'Contact', 'password' => 'password-123456']);
            $this->actingAs($this->contact, 'vendor');
        } else {
            Filament::setCurrentPanel('app');
            $this->actingAs($this->userWith($kind === 'checklist' ? 'Update Checklists' : 'Update Surveys'));
        }

        return Livewire::test(match ($kind) {
            'survey' => RespondToSurveyInternal::class,
            'checklist' => RespondToChecklist::class,
            'vendor' => RespondToSurvey::class,
        }, ['record' => $this->survey->id])->assertOk()->assertNoRedirect();
    }

    private function userWith(string $permission): User
    {
        // The page itself needs the list permission of its resource.
        $permissions = [$permission, 'List Surveys', 'List Checklists'];

        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'web');
        }

        return User::factory()->create()->givePermissionTo($permissions);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function answer(string $question, array $values): SurveyAnswer
    {
        return SurveyAnswer::updateOrCreate(['survey_id' => $this->survey->id, 'survey_question_id' => $this->questions[$question]->id], $values);
    }

    private function fillPage(Testable $page, bool $withUpload = true): Testable
    {
        return $page->set("data.question_{$this->questions['text']->id}", 'Overwritten')
            ->set("data.comment_{$this->questions['text']->id}", 'Overwritten')
            ->set("data.question_{$this->questions['last']->id}", 'Added')
            ->set("data.question_{$this->questions['file']->id}", $withUpload ? [UploadedFile::fake()->create('new.pdf', 10, 'application/pdf')] : []);
    }

    /**
     * Someone else completes the record.
     */
    private function finish(): void
    {
        $this->answer('text', ['answer_value' => 'Final', 'comment' => 'Final']);
        $this->survey->fresh()->update(['status' => SurveyStatus::COMPLETED, 'completed_at' => '2031-02-03 04:05:06']);

        if ($this->survey->isChecklist()) {
            $this->survey->fresh()->approve($this->creator, 'Ann Approver', 'Looks good');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        return [
            'survey' => (array) DB::table('surveys')->where('id', $this->survey->id)->first(),
            'answers' => DB::table('survey_answers')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'attachments' => DB::table('survey_attachments')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'approvals' => DB::table((new Approval)->getTable())->get()->map(fn (object $row): array => (array) $row)->all(),
            'files' => Storage::disk('private')->allFiles(),
        ];
    }

    private function assertRefused(Testable $page, string $kind): void
    {
        $resource = ['survey' => SurveyResource::class, 'checklist' => ChecklistResource::class, 'vendor' => VendorSurveyResource::class][$kind];

        $page->assertNotified(self::TITLES[$kind])->assertRedirect($resource::getUrl('view', ['record' => $this->survey]));
    }

    #[Test]
    #[DataProvider('actions')]
    public function a_page_left_open_changes_nothing_after_someone_else_finished(string $kind, string $action): void
    {
        $page = $this->fillPage($this->openPage($kind));
        // Someone who cannot save any more does not have to correct the form first.
        $page->set("data.comment_{$this->questions['last']->id}", str_repeat('a', 2001));
        $this->finish();
        $before = $this->stored();

        $page->call($action)->assertHasNoErrors();

        $this->assertRefused($page, $kind);
        $this->assertSame($before, $this->stored());
        $this->assertSame('completed', $before['survey']['status']);
        $this->assertCount($kind === 'checklist' ? 1 : 0, $before['approvals']);
    }

    #[Test]
    #[DataProvider('actions')]
    public function a_record_finished_while_the_page_saves_stays_as_it_is(string $kind, string $action): void
    {
        $page = $this->fillPage($this->openPage($kind));
        $before = null;
        Event::listen(function (TransactionBeginning $event) use (&$before): void {
            if ($before === null) {
                $before = [];
                $this->finish();
                $before = [...$this->stored(), 'files' => [$this->oldFile]];
            }
        });

        $page->call($action);

        $this->assertNotNull($before);
        $this->assertRefused($page, $kind);
        $this->assertSame($before, $this->stored());
    }

    /**
     * @return array<string, array{string, string, Closure(): array<string, mixed>, int}>
     */
    public static function changesWhileSaving(): array
    {
        $changes = [];

        foreach (['save', 'submit'] as $action) {
            $changes["another vendor, {$action}"] = ['vendor', $action, fn (): array => ['vendor_id' => Vendor::factory()->create()->id], 403];
            $changes["no checklist any more, {$action}"] = ['checklist', $action, fn (): array => ['type' => SurveyType::QUESTIONNAIRE->value], 404];
        }

        return $changes;
    }

    /**
     * @param  Closure(): array<string, mixed>  $change
     */
    #[Test]
    #[DataProvider('changesWhileSaving')]
    public function a_record_that_leaves_the_page_while_it_saves_stays_as_it_is(string $kind, string $action, Closure $change, int $status): void
    {
        $page = $this->fillPage($this->openPage($kind));
        $values = $change();
        $before = null;
        Event::listen(function (TransactionBeginning $event) use (&$before, $values): void {
            if ($before === null) {
                $before = $this->stored();
                DB::table('surveys')->update($values);
            }
        });

        try {
            $page->call($action)->assertStatus($status);
        } catch (ModelNotFoundException) {
            // Livewire only turns this into a response outside of tests.
            $this->assertSame(404, $status);
        }

        // The change was made in the transaction, so it is gone too.
        $this->assertSame([...$before, 'files' => [$this->oldFile]], $this->stored());
    }

    #[Test]
    #[DataProvider('actions')]
    public function everything_is_saved_in_one_transaction_that_first_locks_the_record(string $kind, string $action): void
    {
        $page = $this->fillPage($this->openPage($kind));
        $outside = DB::transactionLevel();
        $transactions = [];
        Event::listen(function (TransactionBeginning $event) use (&$transactions, $outside): void {
            if (DB::transactionLevel() === $outside + 1) {
                $transactions[] = [];
            }
        });
        DB::listen(function (QueryExecuted $query) use (&$transactions, $outside): void {
            $sql = str_replace(['"', '`'], '', $query->sql);

            if (DB::transactionLevel() > $outside && ! str_starts_with(strtolower($sql), 'savepoint')) {
                $transactions[array_key_last($transactions)][] = $sql;
            }

            // Only the score is saved later.
            if (preg_match('/^(insert into|update|delete from) (surveys|survey_\w+) /', $sql) === 1 && ! str_contains($sql, 'risk_score')) {
                $this->assertGreaterThan($outside, DB::transactionLevel(), $sql);
            }
        });

        $page->call($action)->assertHasNoErrors();

        $writing = array_values(array_filter($transactions, fn (array $queries): bool => preg_grep('/^(insert into|update) survey/', $queries) !== [] && preg_grep('/risk_score/', $queries) === []));
        $this->assertCount(1, $writing);
        $this->assertStringStartsWith('select * from surveys where ', $writing[0][0]);

        // SQLite has no row locks.
        if (DB::getDriverName() !== 'sqlite') {
            $this->assertStringEndsWith('for update', $writing[0][0]);
        }
    }

    #[Test]
    #[DataProvider('actions')]
    public function a_save_that_fails_halfway_changes_nothing(string $kind, string $action): void
    {
        $page = $this->fillPage($this->openPage($kind));
        $before = $this->stored();
        SurveyAnswer::saving(function (SurveyAnswer $answer): void {
            if ($answer->survey_question_id === $this->questions['last']->id) {
                throw new RuntimeException('The database is gone');
            }
        });

        try {
            $page->call($action);
            $this->fail('The answers were saved.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The database is gone', $exception->getMessage());
        }

        $this->assertSame($before, $this->stored());
    }

    #[Test]
    #[DataProvider('actions')]
    public function an_open_record_is_saved_with_its_files(string $kind, string $action): void
    {
        $page = $this->fillPage($this->openPage($kind));

        $page->call($action)->assertHasNoErrors();

        $this->assertSame($action === 'save' ? SurveyStatus::IN_PROGRESS : SurveyStatus::COMPLETED, $this->survey->fresh()->status);
        $this->assertSame(['Overwritten', 'Overwritten'], [$this->answer('text', [])->answer_value, $this->answer('text', [])->comment]);
        $this->assertSame('Added', $this->answer('last', [])->answer_value);
        $this->assertSame([SurveyAttachment::sole()->file_path], Storage::disk('private')->allFiles());
        $this->assertNotSame($this->oldFile, SurveyAttachment::sole()->file_path);
        $this->assertSame($kind === 'vendor' ? null : auth()->id(), SurveyAttachment::sole()->uploaded_by);
    }

    /**
     * The form has no field for it, but the client can send one.
     */
    #[Test]
    #[DataProvider('actions')]
    public function a_comment_on_a_question_without_comments_is_ignored(string $kind, string $action): void
    {
        $page = $this->openPage($kind);
        SurveyQuestion::query()->update(['allow_comments' => false]);

        foreach ($this->questions as $question) {
            $page->set("data.comment_{$question->id}", 'Sent anyway');
        }

        $page->call($action)->assertHasNoErrors();

        // One that was written when the question still had comments stays.
        $this->assertSame(['Seen', null, null], array_map(fn (string $name): ?string => $this->answer($name, [])->comment, ['text', 'file', 'last']));
    }

    /**
     * An older record can name the same file.
     */
    #[Test]
    #[DataProvider('actions')]
    public function a_replaced_file_that_another_record_names_stays(string $kind, string $action): void
    {
        $page = $this->fillPage($this->openPage($kind), withUpload: false);
        $document = $this->survey->vendor_id === null ? null : DB::table('vendor_documents')->insertGetId([
            'vendor_id' => $this->survey->vendor_id, 'name' => 'Old', 'document_type' => 'other', 'file_path' => $this->oldFile, 'file_name' => 'old.pdf', 'status' => 'pending',
        ]);

        $page->call($action)->assertHasNoErrors();

        $this->assertSame(0, SurveyAttachment::count());
        $this->assertSame($document === null ? [] : [$this->oldFile], Storage::disk('private')->allFiles());
    }

    #[Test]
    public function the_sender_hears_of_a_submitted_survey_after_it_is_saved(): void
    {
        $page = $this->openPage('vendor');
        $outside = DB::transactionLevel();
        $levels = [];
        Event::listen(function (NotificationSending $event) use (&$levels): void {
            $levels[] = [$event->notifiable->is($this->creator), DB::transactionLevel()];
        });

        $page->call('submit')->assertHasNoErrors();

        $this->assertSame([[true, $outside]], $levels);
    }
}
