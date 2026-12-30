<?php

namespace Tests\Feature;

use App\Enums\QuestionType;
use App\Enums\SurveyStatus;
use App\Enums\SurveyType;
use App\Filament\Resources\ChecklistResource\Pages\RespondToChecklist;
use App\Filament\Resources\SurveyResource\Pages\RespondToSurveyInternal;
use App\Filament\Vendor\Resources\SurveyResource\Pages\RespondToSurvey;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyAttachment;
use App\Models\SurveyQuestion;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorUser;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\Support\IgnoresCaseLikeMySql;
use Tests\TestCase;

/**
 * The survey, checklist and vendor survey response pages keep their file
 * answers in client-controlled form state. A respondent must not be able to
 * attach, or later delete, a file they did not upload.
 */
class SurveyAttachmentPathTamperingTest extends TestCase
{
    use IgnoresCaseLikeMySql;
    use RefreshDatabase;

    private const SECRET = 'policies/secret.pdf';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Notification::fake();
        Mail::fake();

        config(['filesystems.default' => 'private']);
        Storage::fake('private');
        Storage::disk('private')->put(self::SECRET, 'board minutes');
    }

    /**
     * @param  list<string>  $permissions
     */
    protected function userWith(array $permissions): User
    {
        $role = Role::create(['name' => 'Only '.Str::random(8), 'guard_name' => 'web'])
            ->givePermissionTo($permissions);

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * @return array{Survey, SurveyQuestion}
     */
    protected function surveyWithFileQuestion(SurveyType $type = SurveyType::VENDOR_ASSESSMENT, array $attributes = []): array
    {
        $creator = User::factory()->create();
        $template = SurveyTemplate::create(['title' => 'Review', 'created_by_id' => $creator->id, 'type' => $type]);
        $question = SurveyQuestion::create([
            'survey_template_id' => $template->id,
            'question_text' => 'Upload evidence',
            'question_type' => QuestionType::FILE,
        ]);
        $survey = Survey::create([
            'survey_template_id' => $template->id,
            'title' => 'Review',
            'created_by_id' => $creator->id,
            'type' => $type,
            'status' => SurveyStatus::IN_PROGRESS,
            ...$attributes,
        ]);

        return [$survey, $question];
    }

    protected function surveyResponder(): User
    {
        $user = $this->userWith(['List Surveys', 'Read Surveys', 'Update Surveys']);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->actingAs($user);

        return $user;
    }

    #[Test]
    public function saving_a_forged_path_attaches_nothing(): void
    {
        [$survey, $question] = $this->surveyWithFileQuestion();
        $this->surveyResponder();

        Livewire::test(RespondToSurveyInternal::class, ['record' => $survey->id])
            ->set("data.question_{$question->id}", ['forged' => self::SECRET])
            ->call('save');

        $this->assertFalse(SurveyAttachment::where('file_path', self::SECRET)->exists());
        Storage::disk('private')->assertExists(self::SECRET);
    }

    #[Test]
    public function submitting_a_forged_path_is_rejected(): void
    {
        [$survey, $question] = $this->surveyWithFileQuestion();
        $this->surveyResponder();

        Livewire::test(RespondToSurveyInternal::class, ['record' => $survey->id])
            ->set("data.question_{$question->id}", ['forged' => self::SECRET])
            ->call('submit')
            ->assertHasErrors("data.question_{$question->id}");

        $this->assertFalse(SurveyAttachment::where('file_path', self::SECRET)->exists());
        Storage::disk('private')->assertExists(self::SECRET);
    }

    #[Test]
    public function removing_a_forged_attachment_deletes_no_file(): void
    {
        // A row naming a file outside the upload folder, as older code allowed.
        [$survey, $question] = $this->surveyWithFileQuestion();
        $answer = SurveyAnswer::create(['survey_id' => $survey->id, 'survey_question_id' => $question->id]);
        SurveyAttachment::create(['survey_answer_id' => $answer->id, 'file_name' => 'secret.pdf', 'file_path' => self::SECRET]);
        $this->surveyResponder();

        Livewire::test(RespondToSurveyInternal::class, ['record' => $survey->id])
            ->set("data.question_{$question->id}", [])
            ->call('save');

        $this->assertFalse(SurveyAttachment::where('file_path', self::SECRET)->exists());
        Storage::disk('private')->assertExists(self::SECRET);
    }

    #[Test]
    public function removing_a_copied_row_keeps_the_file_its_original_row_names(): void
    {
        // Victim's upload in their own survey, then a copy of the same path on
        // the attacker's answer (possible before answer paths were checked).
        [$victimSurvey, $victimQuestion] = $this->surveyWithFileQuestion();
        $victimAnswer = SurveyAnswer::create(['survey_id' => $victimSurvey->id, 'survey_question_id' => $victimQuestion->id]);
        $path = 'survey-attachments/01HXYZvictim.pdf';
        Storage::disk('private')->put($path, 'victim evidence');
        SurveyAttachment::create(['survey_answer_id' => $victimAnswer->id, 'file_name' => 'victim.pdf', 'file_path' => $path]);

        [$survey, $question] = $this->surveyWithFileQuestion();
        $answer = SurveyAnswer::create(['survey_id' => $survey->id, 'survey_question_id' => $question->id]);
        $copy = SurveyAttachment::create(['survey_answer_id' => $answer->id, 'file_name' => 'victim.pdf', 'file_path' => $path]);
        $this->surveyResponder();

        Livewire::test(RespondToSurveyInternal::class, ['record' => $survey->id])
            ->set("data.question_{$question->id}", [])
            ->call('save');

        $this->assertFalse(SurveyAttachment::whereKey($copy->id)->exists());
        Storage::disk('private')->assertExists($path);
        $this->assertSame(1, SurveyAttachment::where('file_path', $path)->count());
    }

    #[Test]
    public function removing_the_original_row_removes_its_copies_and_the_file(): void
    {
        // The owner's upload, then a copy of its path on another answer (possible
        // before answer paths were checked). The owner then removes the file.
        [$ownerSurvey, $ownerQuestion] = $this->surveyWithFileQuestion();
        $ownerAnswer = SurveyAnswer::create(['survey_id' => $ownerSurvey->id, 'survey_question_id' => $ownerQuestion->id]);
        $path = 'survey-attachments/01HXYZowner.pdf';
        Storage::disk('private')->put($path, 'owner evidence');
        SurveyAttachment::create(['survey_answer_id' => $ownerAnswer->id, 'file_name' => 'owner.pdf', 'file_path' => $path]);

        [$otherSurvey, $otherQuestion] = $this->surveyWithFileQuestion();
        $otherAnswer = SurveyAnswer::create(['survey_id' => $otherSurvey->id, 'survey_question_id' => $otherQuestion->id]);
        $copy = SurveyAttachment::create(['survey_answer_id' => $otherAnswer->id, 'file_name' => 'owner.pdf', 'file_path' => $path]);
        $this->surveyResponder();

        Livewire::test(RespondToSurveyInternal::class, ['record' => $ownerSurvey->id])
            ->set("data.question_{$ownerQuestion->id}", [])
            ->call('save');

        // No copy is left to become the earliest row and inherit access.
        $this->assertFalse(SurveyAttachment::whereKey($copy->id)->exists());
        $this->assertSame(0, SurveyAttachment::where('file_path', $path)->count());
        Storage::disk('private')->assertMissing($path);
    }

    #[Test]
    #[DataProvider('responsePages')]
    public function removing_a_file_keeps_the_rows_and_files_that_differ_only_by_case(string $kind): void
    {
        $this->ignoreCaseOf('survey_attachments', 'file_path');
        [$page, $field, $attachment] = $this->pageWithAttachment($kind);
        $otherPath = str_replace('01HXYZold.pdf', '01hxyzOLD.pdf', $attachment->file_path);
        Storage::disk('private')->put($otherPath, 'other evidence');
        [$otherSurvey, $otherQuestion] = $this->surveyWithFileQuestion();
        $otherAnswer = SurveyAnswer::create(['survey_id' => $otherSurvey->id, 'survey_question_id' => $otherQuestion->id]);
        $other = SurveyAttachment::create(['survey_answer_id' => $otherAnswer->id, 'file_name' => 'other.pdf', 'file_path' => $otherPath]);

        $page->set($field, [])->call('save')->assertHasNoErrors();

        $this->assertSame([$other->id], SurveyAttachment::pluck('id')->all());
        Storage::disk('private')->assertMissing($attachment->file_path);
        Storage::disk('private')->assertExists($otherPath);
    }

    #[Test]
    public function a_real_upload_is_attached_and_removing_it_deletes_the_file(): void
    {
        [$survey, $question] = $this->surveyWithFileQuestion();
        $this->surveyResponder();

        Livewire::test(RespondToSurveyInternal::class, ['record' => $survey->id])
            ->set("data.question_{$question->id}", [UploadedFile::fake()->create('soc2.pdf', 10, 'application/pdf')])
            ->call('submit')
            ->assertHasNoErrors();

        $attachment = SurveyAttachment::sole();
        $this->assertStringStartsWith('survey-attachments/', $attachment->file_path);
        Storage::disk('private')->assertExists($attachment->file_path);

        // Reopen and remove it: the uploaded file goes with the row.
        $survey->refresh()->update(['status' => SurveyStatus::IN_PROGRESS]);

        $page = Livewire::test(RespondToSurveyInternal::class, ['record' => $survey->id]);
        $this->assertSame([$attachment->file_path], array_values($page->get("data.question_{$question->id}")));
        $page
            ->set("data.question_{$question->id}", [])
            ->call('save');

        $this->assertFalse(SurveyAttachment::whereKey($attachment->id)->exists());
        Storage::disk('private')->assertMissing($attachment->file_path);
    }

    #[Test]
    public function checklist_page_rejects_a_forged_path(): void
    {
        [$survey, $question] = $this->surveyWithFileQuestion(SurveyType::INTERNAL_CHECKLIST);
        $this->actingAs($this->userWith(['List Checklists', 'Read Checklists', 'Update Checklists', 'List Surveys']));
        Filament::setCurrentPanel(Filament::getPanel('app'));

        $page = Livewire::test(RespondToChecklist::class, ['record' => $survey->id]);
        $page->set("data.question_{$question->id}", ['forged' => self::SECRET])->call('save');
        $page->set("data.question_{$question->id}", ['forged' => self::SECRET])->call('submit');

        $this->assertFalse(SurveyAttachment::where('file_path', self::SECRET)->exists());
        Storage::disk('private')->assertExists(self::SECRET);
    }

    #[Test]
    public function vendor_survey_page_rejects_a_forged_path(): void
    {
        $vendor = Vendor::factory()->create();
        $vendorUser = VendorUser::create([
            'vendor_id' => $vendor->id,
            'name' => 'Vendor Contact',
            'email' => 'contact@vendor.test',
            'password' => 'password-123456',
        ]);
        [$survey, $question] = $this->surveyWithFileQuestion(attributes: ['vendor_id' => $vendor->id]);

        Filament::setCurrentPanel(Filament::getPanel('vendor'));
        $this->actingAs($vendorUser, 'vendor');

        $page = Livewire::test(RespondToSurvey::class, ['record' => $survey->id]);
        $page->set("data.question_{$question->id}", ['forged' => self::SECRET])->call('save');
        $page->set("data.question_{$question->id}", ['forged' => self::SECRET])->call('submit');

        $this->assertFalse(SurveyAttachment::where('file_path', self::SECRET)->exists());
        Storage::disk('private')->assertExists(self::SECRET);
    }

    /**
     * The three response pages, each with a question that already has one file.
     *
     * @return array<string, array{string}>
     */
    public static function responsePages(): array
    {
        return ['internal survey' => ['survey'], 'checklist' => ['checklist'], 'vendor portal' => ['vendor']];
    }

    /**
     * @return array{Testable, string, SurveyAttachment, SurveyAnswer}
     */
    protected function pageWithAttachment(string $kind): array
    {
        $vendor = Vendor::factory()->create();
        [$survey, $question] = $this->surveyWithFileQuestion(
            $kind === 'checklist' ? SurveyType::INTERNAL_CHECKLIST : SurveyType::VENDOR_ASSESSMENT,
            $kind === 'vendor' ? ['vendor_id' => $vendor->id] : [],
        );
        $answer = SurveyAnswer::create(['survey_id' => $survey->id, 'survey_question_id' => $question->id]);
        $path = ($kind === 'checklist' ? 'checklist-attachments' : 'survey-attachments').'/01HXYZold.pdf';
        Storage::disk('private')->put($path, 'old evidence');
        $attachment = SurveyAttachment::create(['survey_answer_id' => $answer->id, 'file_name' => 'old.pdf', 'file_path' => $path]);

        return [$this->responsePage($kind, $survey, $vendor), "data.question_{$question->id}", $attachment, $answer];
    }

    protected function responsePage(string $kind, Survey $survey, Vendor $vendor): Testable
    {
        if ($kind === 'vendor') {
            Filament::setCurrentPanel(Filament::getPanel('vendor'));
            $this->actingAs(VendorUser::firstOrCreate(['email' => 'contact@vendor.test'], [
                'vendor_id' => $vendor->id,
                'name' => 'Vendor Contact',
                'password' => 'password-123456',
            ]), 'vendor');

            return Livewire::test(RespondToSurvey::class, ['record' => $survey->id]);
        }

        if ($kind === 'checklist') {
            $this->actingAs($this->userWith(['List Checklists', 'Read Checklists', 'Update Checklists', 'List Surveys']));
            Filament::setCurrentPanel(Filament::getPanel('app'));

            return Livewire::test(RespondToChecklist::class, ['record' => $survey->id]);
        }

        $this->surveyResponder();

        return Livewire::test(RespondToSurveyInternal::class, ['record' => $survey->id]);
    }

    #[Test]
    #[DataProvider('responsePages')]
    public function saving_progress_stores_a_replacement_upload(string $kind): void
    {
        [$page, $field, $old, $answer] = $this->pageWithAttachment($kind);

        $page->set($field, [UploadedFile::fake()->create('new.pdf', 10, 'application/pdf')])
            ->call('save')
            ->assertHasNoErrors();

        $new = SurveyAttachment::where('survey_answer_id', $answer->id)->sole();
        $this->assertNotSame($old->id, $new->id);
        $this->assertStringStartsWith(dirname($old->file_path).'/', $new->file_path);
        Storage::disk('private')->assertExists($new->file_path);
        Storage::disk('private')->assertMissing($old->file_path);

        // Saving again keeps the file that was just stored.
        $page->call('save')->assertHasNoErrors();
        $this->assertSame($new->id, SurveyAttachment::where('survey_answer_id', $answer->id)->sole()->id);
        Storage::disk('private')->assertExists($new->file_path);
    }

    #[Test]
    #[DataProvider('responsePages')]
    public function saving_progress_keeps_the_old_file_when_the_replacement_is_refused(string $kind): void
    {
        [$page, $field, $old, $answer] = $this->pageWithAttachment($kind);

        // Over the field's 10 MB limit.
        $page->set($field, [UploadedFile::fake()->create('huge.pdf', 11000, 'application/pdf')])
            ->call('save')
            ->assertHasErrors($field);

        $this->assertSame($old->id, SurveyAttachment::where('survey_answer_id', $answer->id)->sole()->id);
        Storage::disk('private')->assertExists($old->file_path);
        $this->assertCount(1, Storage::disk('private')->files(dirname($old->file_path)));
    }

    #[Test]
    #[DataProvider('responsePages')]
    public function saving_progress_keeps_the_old_file_when_the_disk_does_not_store_the_replacement(string $kind): void
    {
        [$page, $field, $old, $answer] = $this->pageWithAttachment($kind);
        $page->set($field, [UploadedFile::fake()->create('new.pdf', 10, 'application/pdf')]);

        $disk = $this->breakWrites();

        $page->call('save')->assertHasErrors($field);

        $this->assertSame($old->id, SurveyAttachment::where('survey_answer_id', $answer->id)->sole()->id);
        $disk->assertExists($old->file_path);
        $this->assertSame([$old->file_path], array_values($page->get($field)));
    }

    /**
     * The disks are configured not to throw, so a failed write is silent.
     *
     * @param  string  $only  fail only for files whose content has this text
     * @return FilesystemAdapter the working disk
     */
    protected function breakWrites(string $only = ''): FilesystemAdapter
    {
        $disk = Storage::disk('private');
        $this->assertInstanceOf(FilesystemAdapter::class, $disk);
        Storage::set('private', new class($disk, $only) extends FilesystemAdapter
        {
            public function __construct(FilesystemAdapter $disk, private string $only)
            {
                parent::__construct($disk->getDriver(), $disk->getAdapter(), $disk->getConfig());
            }

            public function put($path, $contents, $options = [])
            {
                $contents = is_resource($contents) ? (string) stream_get_contents($contents) : $contents;

                return $this->only !== '' && ! str_contains($contents, $this->only) && parent::put($path, $contents, $options);
            }
        });

        return $disk;
    }

    #[Test]
    #[DataProvider('responsePages')]
    public function submitting_keeps_the_old_file_when_the_disk_does_not_store_the_replacement(string $kind): void
    {
        [$page, $field, $old, $answer] = $this->pageWithAttachment($kind);
        $answer->update(['comment' => 'Before']);
        $page->set(str_replace('question_', 'comment_', $field), 'After')
            ->set($field, [UploadedFile::fake()->create('new.pdf', 10, 'application/pdf')]);
        $disk = $this->breakWrites();

        $page->call('submit')->assertHasErrors($field)->assertNoRedirect();

        $this->assertSame(SurveyStatus::IN_PROGRESS, $answer->survey->fresh()->status);
        $this->assertSame('Before', $answer->fresh()->comment);
        $this->assertSame($old->id, SurveyAttachment::where('survey_answer_id', $answer->id)->sole()->id);
        $disk->assertExists($old->file_path);
        $this->assertSame([$old->file_path], array_values($page->get($field)));

        // Once the disk works, the same page submits the replacement.
        Storage::set('private', $disk);
        $page->set($field, [UploadedFile::fake()->create('new.pdf', 10, 'application/pdf')])
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertSame(SurveyStatus::COMPLETED, $answer->survey->fresh()->status);
        $this->assertSame('After', $answer->fresh()->comment);
        $new = SurveyAttachment::where('survey_answer_id', $answer->id)->sole();
        $this->assertNotSame($old->file_path, $new->file_path);
        $disk->assertExists($new->file_path);
        $disk->assertMissing($old->file_path);
    }

    /**
     * An upload that was stored beside a failed one is attached to nothing yet,
     * so it could not be submitted again: it is asked for again too.
     */
    #[Test]
    #[DataProvider('responsePages')]
    public function submitting_attaches_nothing_when_one_of_two_uploads_is_not_stored(string $kind): void
    {
        [, $field, $old, $answer] = $this->pageWithAttachment($kind);
        $second = SurveyQuestion::create([
            'survey_template_id' => $answer->survey->survey_template_id,
            'question_text' => 'Upload more',
            'question_type' => QuestionType::FILE,
        ]);
        $page = $this->responsePage($kind, $answer->survey, $answer->survey->vendor ?? Vendor::factory()->create());
        $page->set($field, [UploadedFile::fake()->createWithContent('good.pdf', 'good')])
            ->set("data.question_{$second->id}", [UploadedFile::fake()->createWithContent('bad.pdf', 'bad')]);
        $disk = $this->breakWrites('bad');

        $page->call('submit')->assertHasErrors([$field, "data.question_{$second->id}"]);

        $this->assertSame(SurveyStatus::IN_PROGRESS, $answer->survey->fresh()->status);
        $this->assertSame($old->id, SurveyAttachment::sole()->id);
        $this->assertSame([$old->file_path], $disk->files(dirname($old->file_path)));
        $this->assertSame([$old->file_path], array_values($page->get($field)));
        $this->assertSame([], $page->get("data.question_{$second->id}"));
    }

    #[Test]
    #[DataProvider('responsePages')]
    public function saving_progress_with_an_emptied_field_removes_the_file(string $kind): void
    {
        [$page, $field, $old, $answer] = $this->pageWithAttachment($kind);

        $page->set($field, [])->call('save')->assertHasNoErrors();

        $this->assertFalse(SurveyAttachment::where('survey_answer_id', $answer->id)->exists());
        Storage::disk('private')->assertMissing($old->file_path);
    }

    /**
     * A draft is saved without the form's own validation, but its comment still has to fit.
     */
    #[Test]
    #[DataProvider('responsePages')]
    public function saving_progress_refuses_a_comment_that_is_too_long(string $kind): void
    {
        [$page, $field, $old, $answer] = $this->pageWithAttachment($kind);
        $comment = str_replace('question_', 'comment_', $field);

        $page->set($comment, str_repeat('a', 65536))->set($field, [])->call('save')->assertHasErrors([$comment => 'max']);
        $this->assertNull($answer->fresh()->comment);
        Storage::disk('private')->assertExists($old->file_path);

        $page->set($comment, 'Fits')->call('save')->assertHasNoErrors();
        $this->assertSame('Fits', $answer->fresh()->comment);
    }

    #[Test]
    #[DataProvider('responsePages')]
    public function a_copied_row_does_not_make_its_path_acceptable(string $kind): void
    {
        [$page, $field, $original, $ownAnswer] = $this->pageWithAttachment($kind);
        // An older answer elsewhere uploaded the file; this answer holds a copy.
        $victimPath = dirname($original->file_path).'/01HXYZvictim.pdf';
        Storage::disk('private')->put($victimPath, 'victim evidence');
        [$victimSurvey, $victimQuestion] = $this->surveyWithFileQuestion();
        $victimAnswer = SurveyAnswer::create(['survey_id' => $victimSurvey->id, 'survey_question_id' => $victimQuestion->id]);
        $victim = SurveyAttachment::create(['survey_answer_id' => $victimAnswer->id, 'file_name' => 'victim.pdf', 'file_path' => $victimPath]);
        $copy = SurveyAttachment::create(['survey_answer_id' => $ownAnswer->id, 'file_name' => 'victim.pdf', 'file_path' => $victimPath]);

        $page->set($field, ['forged' => $victimPath])->call('submit')->assertHasErrors($field);
        $this->assertNotSame(SurveyStatus::COMPLETED, $ownAnswer->survey->fresh()->status);

        // The answer's own original file is still accepted, and submitting it
        // drops the copy without touching the victim's row or file.
        $page->set($field, ['own' => $original->file_path])->call('submit')->assertHasNoErrors();
        $this->assertSame(SurveyStatus::COMPLETED, $ownAnswer->survey->fresh()->status);
        $this->assertFalse(SurveyAttachment::whereKey($copy->id)->exists());
        $this->assertTrue(SurveyAttachment::whereKey($victim->id)->exists());
        Storage::disk('private')->assertExists([$victimPath, $original->file_path]);
    }

    #[Test]
    #[DataProvider('responsePages')]
    public function a_survey_holding_a_copied_row_can_still_be_submitted(string $kind): void
    {
        $vendor = Vendor::factory()->create();
        [$victimSurvey, $victimQuestion] = $this->surveyWithFileQuestion();
        $victimAnswer = SurveyAnswer::create(['survey_id' => $victimSurvey->id, 'survey_question_id' => $victimQuestion->id]);
        $path = 'survey-attachments/01HXYZvictim.pdf';
        Storage::disk('private')->put($path, 'victim evidence');
        SurveyAttachment::create(['survey_answer_id' => $victimAnswer->id, 'file_name' => 'victim.pdf', 'file_path' => $path]);

        [$survey, $question] = $this->surveyWithFileQuestion(
            $kind === 'checklist' ? SurveyType::INTERNAL_CHECKLIST : SurveyType::VENDOR_ASSESSMENT,
            $kind === 'vendor' ? ['vendor_id' => $vendor->id] : [],
        );
        $answer = SurveyAnswer::create(['survey_id' => $survey->id, 'survey_question_id' => $question->id]);
        SurveyAttachment::create(['survey_answer_id' => $answer->id, 'file_name' => 'victim.pdf', 'file_path' => $path]);

        $page = $this->responsePage($kind, $survey, $vendor);
        $this->assertSame([], $page->get("data.question_{$question->id}"));
        $page->call('submit')->assertHasNoErrors();

        $this->assertSame(SurveyStatus::COMPLETED, $survey->fresh()->status);
        $this->assertFalse(SurveyAttachment::where('survey_answer_id', $answer->id)->exists());
        Storage::disk('private')->assertExists($path);
    }
}
