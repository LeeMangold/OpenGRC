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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The survey, checklist and vendor survey response pages keep their file
 * answers in client-controlled form state. A respondent must not be able to
 * attach, or later delete, a file they did not upload.
 */
class SurveyAttachmentPathTamperingTest extends TestCase
{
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
}
