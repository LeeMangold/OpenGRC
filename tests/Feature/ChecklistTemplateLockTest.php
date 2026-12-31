<?php

namespace Tests\Feature;

use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Filament\Resources\ChecklistResource\Pages\CreateChecklist;
use App\Filament\Resources\ChecklistResource\Pages\EditChecklist;
use App\Filament\Resources\ChecklistTemplateResource\Pages\EditChecklistTemplate;
use App\Filament\Resources\ChecklistTemplateResource\Pages\ListChecklistTemplates;
use App\Filament\Resources\ChecklistTemplateResource\Pages\ViewChecklistTemplate;
use App\Filament\Resources\ChecklistTemplateResource\RelationManagers\ChecklistsRelationManager;
use App\Filament\Resources\SurveyResource;
use App\Filament\Resources\SurveyResource\Pages\CreateSurvey;
use App\Filament\Resources\SurveyTemplateResource\Pages\EditSurveyTemplate;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyQuestion;
use App\Models\SurveyTemplate;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\WorksWithChecklists;
use Tests\TestCase;

/**
 * The questions of a template that has checklists stay as they are, on every page and over the API.
 */
class ChecklistTemplateLockTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithChecklists;

    private Survey $checklist;

    private SurveyTemplate $template;

    private SurveyQuestion $question;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->approver = $this->userWith('Update Checklists');
        $this->checklist = $this->checklist($this->approver);
        $this->template = $this->checklist->template;
        $this->question = $this->question($this->template);
        SurveyAnswer::create(['survey_id' => $this->checklist->id, 'survey_question_id' => $this->question->id, 'answer_value' => true]);
        $this->checklist->fresh()->approve($this->approver, 'Ann Approver');
    }

    #[Test]
    public function the_template_page_does_not_change_the_questions_of_a_checklist(): void
    {
        $this->actingAs($this->userWith('List ChecklistTemplates', 'Read ChecklistTemplates', 'Update ChecklistTemplates'));

        Livewire::test(EditChecklistTemplate::class, ['record' => $this->template->id])
            ->assertOk()
            ->fillForm(['title' => 'New title', 'questions' => []])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('New title', $this->template->fresh()->title);
        $this->assertSame(SurveyType::INTERNAL_CHECKLIST, $this->template->fresh()->type);
        $this->assertModelExists($this->question);
        $this->assertSame(1, $this->checklist->answers()->count());
        $this->assertTrue($this->checklist->fresh()->isApproved());
    }

    #[Test]
    public function a_signed_checklist_in_the_trash_keeps_its_answers(): void
    {
        $this->checklist->delete();
        $this->actingAs($this->userWith('List ChecklistTemplates', 'Read ChecklistTemplates', 'Update ChecklistTemplates'));

        Livewire::test(EditChecklistTemplate::class, ['record' => $this->template->id])
            ->fillForm(['questions' => []])
            ->call('save');

        $this->checklist->restore();
        $this->assertSame(1, $this->checklist->answers()->count());
        $this->assertTrue($this->checklist->fresh()->isApproved());
    }

    #[Test]
    public function a_checklist_in_the_trash_counts_while_its_approval_does(): void
    {
        $this->checklist->delete();
        $this->assertTrue($this->template->isLocked());

        $this->checklist->approvals()->update(['cleared_at' => now()]);
        $this->assertFalse($this->template->isLocked());

        $this->checklist->restore();
        $this->assertTrue($this->template->isLocked());
    }

    #[Test]
    public function a_deleted_template_is_not_offered_for_a_new_checklist_or_survey(): void
    {
        $this->actingAs($this->userWith('List Checklists', 'Create Checklists', 'Update Checklists', 'List Surveys', 'Create Surveys'));
        $surveyTemplate = SurveyTemplate::create(['title' => 'Vendor', 'status' => SurveyTemplateStatus::ACTIVE, 'type' => SurveyType::QUESTIONNAIRE, 'created_by_id' => $this->approver->id]);
        $this->template->update(['status' => SurveyTemplateStatus::ACTIVE]);

        foreach ([CreateSurvey::class => $surveyTemplate, CreateChecklist::class => $this->template] as $page => $template) {
            $deleted = SurveyTemplate::create(['title' => 'Deleted', 'status' => SurveyTemplateStatus::ACTIVE, 'type' => $template->type, 'created_by_id' => $this->approver->id]);
            $deleted->delete();

            Livewire::test($page)
                ->assertOk()
                ->assertFormFieldExists('survey_template_id', fn (Select $field): bool => array_keys($field->getOptions()) === [$template->id])
                ->fillForm(['survey_template_id' => $deleted->id, 'title' => 'New'])
                ->call('create')
                ->assertHasFormErrors(['survey_template_id']);
        }

        // The page of a checklist still names the template that it was made from.
        $this->checklist->update(['survey_template_id' => $deleted->id]);
        Livewire::test(EditChecklist::class, ['record' => $this->checklist->id])
            ->assertFormFieldExists('survey_template_id', fn (Select $field): bool => $field->getOptionLabel() === 'Deleted');
    }

    #[Test]
    public function the_survey_template_page_still_changes_other_questions(): void
    {
        $this->checklist->forceDelete();
        $this->template->update(['type' => SurveyType::QUESTIONNAIRE]);
        $this->actingAs($this->userWith('List SurveyTemplates', 'Read SurveyTemplates', 'Update SurveyTemplates'));

        Livewire::test(EditSurveyTemplate::class, ['record' => $this->template->id])
            ->fillForm(['questions' => []])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertModelMissing($this->question);
    }

    #[Test]
    public function a_template_with_checklists_is_not_deleted(): void
    {
        foreach ([$this->userWith('List ChecklistTemplates', 'Delete ChecklistTemplates'), $this->superAdmin()] as $user) {
            Sanctum::actingAs($user);
            $this->deleteJson("/api/checklist-templates/{$this->template->id}")->assertConflict();

            $this->actingAs($user, 'web');
            Livewire::test(ListChecklistTemplates::class)
                ->assertOk()
                ->assertActionHidden(TestAction::make('delete')->table($this->template))
                ->selectTableRecords([$this->template->id])
                ->assertActionHidden(TestAction::make(DeleteBulkAction::class)->table()->bulk());

            $this->assertNotSoftDeleted($this->template);
        }

        // A signed checklist can come back from the trash, so it goes on holding the template.
        $this->checklist->delete();
        $this->deleteJson("/api/checklist-templates/{$this->template->id}")->assertConflict();

        $this->checklist->approvals()->update(['cleared_at' => now()]);
        $this->deleteJson("/api/checklist-templates/{$this->template->id}")->assertNoContent();
        $this->assertSoftDeleted($this->template);
    }

    #[Test]
    public function a_survey_keeps_its_questions_when_the_template_is_deleted(): void
    {
        $template = SurveyTemplate::create(['title' => 'Vendor', 'status' => SurveyTemplateStatus::ACTIVE, 'type' => SurveyType::VENDOR_ASSESSMENT, 'created_by_id' => $this->approver->id]);
        $this->question($template);
        $survey = Survey::create(['survey_template_id' => $template->id, 'type' => SurveyType::VENDOR_ASSESSMENT, 'created_by_id' => $this->approver->id]);
        $template->delete();

        $this->actingAs($this->userWith('List Surveys', 'Read Surveys', 'Update Surveys'));
        $this->get(SurveyResource::getUrl('respond-internal', ['record' => $survey]))
            ->assertOk()
            ->assertSee('Is the door locked?');
    }

    #[Test]
    public function the_template_page_shows_which_checklists_are_approved(): void
    {
        $this->actingAs($this->userWith('List ChecklistTemplates', 'Read ChecklistTemplates', 'List Checklists', 'Read Checklists'));
        $component = Livewire::test(ChecklistsRelationManager::class, ['ownerRecord' => $this->template, 'pageClass' => ViewChecklistTemplate::class]);

        $component->assertTableColumnStateSet('approved_at', true, $this->checklist);

        $this->checklist->fresh()->update(['title' => 'Changed']);
        $component->call('$refresh')->assertTableColumnStateSet('approved_at', false, $this->checklist->fresh());
    }
}
