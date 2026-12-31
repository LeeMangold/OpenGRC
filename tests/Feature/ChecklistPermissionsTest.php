<?php

namespace Tests\Feature;

use App\Enums\QuestionType;
use App\Enums\SurveyStatus;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Filament\Resources\ChecklistResource;
use App\Filament\Resources\ChecklistResource\Pages\CreateChecklist;
use App\Filament\Resources\ChecklistResource\Pages\EditChecklist;
use App\Filament\Resources\ChecklistResource\Pages\ListChecklists;
use App\Filament\Resources\ChecklistResource\Pages\ViewChecklist;
use App\Filament\Resources\ChecklistTemplateResource;
use App\Filament\Resources\ChecklistTemplateResource\Pages\CreateChecklistTemplate;
use App\Filament\Resources\ChecklistTemplateResource\Pages\EditChecklistTemplate;
use App\Filament\Resources\ChecklistTemplateResource\Pages\ListChecklistTemplates;
use App\Filament\Resources\ChecklistTemplateResource\Pages\ViewChecklistTemplate;
use App\Filament\Resources\ChecklistTemplateResource\RelationManagers\ChecklistsRelationManager;
use App\Filament\Resources\SurveyResource;
use App\Filament\Resources\SurveyResource\Pages\CreateSurvey;
use App\Filament\Resources\SurveyResource\Pages\EditSurvey;
use App\Filament\Resources\SurveyResource\Pages\ListSurveys;
use App\Filament\Resources\SurveyResource\Pages\RespondToSurveyInternal;
use App\Filament\Resources\SurveyResource\Pages\ScoreSurvey;
use App\Filament\Resources\SurveyResource\Pages\ViewSurvey;
use App\Filament\Resources\SurveyResource\RelationManagers\AnswersRelationManager;
use App\Filament\Resources\SurveyTemplateResource;
use App\Filament\Resources\SurveyTemplateResource\Pages\CreateSurveyTemplate;
use App\Filament\Resources\SurveyTemplateResource\Pages\EditSurveyTemplate;
use App\Filament\Resources\SurveyTemplateResource\Pages\ListSurveyTemplates;
use App\Filament\Resources\SurveyTemplateResource\Pages\ViewSurveyTemplate;
use App\Filament\Resources\SurveyTemplateResource\RelationManagers\SurveysRelationManager;
use App\Filament\Resources\VendorResource\Pages\ViewVendor;
use App\Filament\Resources\VendorResource\RelationManagers\SurveysRelationManager as VendorSurveysRelationManager;
use App\Filament\Widgets\SurveysTableWidget;
use App\Filament\Widgets\SurveyTemplatesTableWidget;
use App\Filament\Widgets\VendorStatsWidget;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\Vendor;
use App\Services\VendorRiskScoringService;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CallsFilamentActions;
use Tests\Support\WorksWithChecklists;
use Tests\TestCase;

/**
 * Checklists and surveys share a table, and so do their templates. Each kind is decided by its own
 * permissions alone, on every surface.
 */
class ChecklistPermissionsTest extends TestCase
{
    use CallsFilamentActions;
    use RefreshDatabase;
    use WorksWithChecklists;

    private const array VERBS = ['List', 'Create', 'Read', 'Update', 'Delete'];

    private Survey $checklist;

    private Survey $survey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFilamentActions();
        $this->allowMcp();

        $this->checklist = $this->checklist(null, SurveyStatus::DRAFT);
        $this->question($this->checklist->template);
        $this->survey = $this->vendorSurvey();
    }

    #[Test]
    #[TestWith(['checklists'])]
    #[TestWith(['surveys'])]
    public function the_pages_open_for_their_own_permissions_only(string $kind): void
    {
        [$own, $other, $resource, $record] = $this->kind($kind);
        $urls = [
            $resource::getUrl('index'), $resource::getUrl('create'), $resource::getUrl('view', ['record' => $record]), $resource::getUrl('edit', ['record' => $record]),
            $resource::getUrl($kind === 'checklists' ? 'respond' : 'respond-internal', ['record' => $record]),
        ];

        foreach ($urls as $url) {
            $this->actingAs($this->userWith(...$own));
            $this->get($url)->assertOk();

            $this->actingAs($this->userWith(...$other));
            $this->get($url)->assertForbidden();
        }
    }

    #[Test]
    #[TestWith(['checklists'])]
    #[TestWith(['surveys'])]
    public function the_template_pages_open_for_their_own_permissions_only(string $kind): void
    {
        [$own, $other, , , $resource, $template] = $this->kind($kind);

        foreach ([
            $resource::getUrl('index'), $resource::getUrl('create'), $resource::getUrl('view', ['record' => $template]), $resource::getUrl('edit', ['record' => $template]),
        ] as $url) {
            $this->actingAs($this->userWith(...$own));
            $this->get($url)->assertOk();

            $this->actingAs($this->userWith(...$other));
            $this->get($url)->assertForbidden();
        }
    }

    #[Test]
    public function the_two_kinds_of_permissions_of_a_checklist_and_its_template_are_separate(): void
    {
        $this->actingAs($this->userWith(...$this->permissions('Checklists')));
        $this->get(ChecklistResource::getUrl('index'))->assertOk()->assertDontSee(ChecklistTemplateResource::getUrl('index'));
        $this->get(ChecklistTemplateResource::getUrl('index'))->assertForbidden();

        $this->actingAs($this->userWith(...$this->permissions('ChecklistTemplates')));
        $this->get(ChecklistTemplateResource::getUrl('index'))->assertOk();
        $this->get(ChecklistTemplateResource::getUrl('view', ['record' => $this->checklist->template]))
            ->assertOk()
            ->assertDontSee(ChecklistResource::getUrl('create', ['template' => $this->checklist->survey_template_id]));
        Livewire::test(ListChecklistTemplates::class)->assertTableActionHidden('create_checklist', $this->checklist->template);
        $this->get(ChecklistResource::getUrl('index'))->assertForbidden();

        $this->actingAs($this->userWith(...$this->permissions('Checklists'), ...$this->permissions('ChecklistTemplates')));
        Livewire::test(ListChecklistTemplates::class)->assertTableActionVisible('create_checklist', $this->checklist->template);
    }

    #[Test]
    public function the_page_of_the_other_kind_does_not_find_the_record(): void
    {
        $this->actingAs($this->userWith(...$this->everyPermission()));
        $this->survey->update(['status' => SurveyStatus::COMPLETED]);

        foreach (['view', 'edit', 'respond-internal', 'score'] as $page) {
            $this->get(SurveyResource::getUrl($page, ['record' => $this->checklist]))->assertNotFound();
        }
        foreach (['view', 'edit', 'respond', 'approve'] as $page) {
            $this->get(ChecklistResource::getUrl($page, ['record' => $this->survey]))->assertNotFound();
        }
        foreach (['view', 'edit'] as $page) {
            $this->get(SurveyTemplateResource::getUrl($page, ['record' => $this->checklist->template]))->assertNotFound();
            $this->get(ChecklistTemplateResource::getUrl($page, ['record' => $this->survey->template]))->assertNotFound();
        }
    }

    /**
     * The lists open for everybody here, so the refusal comes from the action.
     *
     * @param  class-string  $component
     */
    #[Test]
    #[DataProvider('lists')]
    public function the_actions_of_a_list_need_the_permission_of_their_own_kind(string $component, string $entity, string $other): void
    {
        $record = match ($entity) {
            'Checklists' => $this->checklist,
            'Surveys' => $this->survey,
            // No checklist holds on to this one.
            'ChecklistTemplates' => $this->template(SurveyType::INTERNAL_CHECKLIST),
            default => $this->template(SurveyType::QUESTIONNAIRE),
        };
        $restore = str_contains($entity, 'Checklist') ? 'Update' : 'Delete';
        $list = "List {$entity}";
        $cases = [
            [DeleteAction::class, 'Delete', fn () => $this->assertSoftDeleted($record)],
            [RestoreAction::class, $restore, function () use ($record): void {
                $this->assertNotSoftDeleted($record);
                $record->fresh()->delete();
            }],
            [ForceDeleteAction::class, 'Delete', fn () => $this->assertModelMissing($record)],
        ];

        foreach ($cases as [$action, $verb, $succeeded]) {
            foreach ([[...$this->permissions($other), $list], [$list, "{$verb} {$entity}"]] as $allowed => $permissions) {
                $this->actingAs($this->userWith(...array_unique($permissions)));
                $page = Livewire::test($component)->assertOk();
                $page->filterTable('trashed', $action === DeleteAction::class ? null : true);
                $before = $this->databaseFingerprint();

                $this->forceAction($page, TestAction::make($action)->table($record));

                $allowed ? $succeeded() : $this->assertDatabaseUnchanged($before);
            }
        }
    }

    /**
     * @return array<string, array{class-string, string, string}>
     */
    public static function lists(): array
    {
        return [
            'checklists' => [ListChecklists::class, 'Checklists', 'Surveys'],
            'surveys' => [ListSurveys::class, 'Surveys', 'Checklists'],
            'checklist templates' => [ListChecklistTemplates::class, 'ChecklistTemplates', 'SurveyTemplates'],
            'survey templates' => [ListSurveyTemplates::class, 'SurveyTemplates', 'ChecklistTemplates'],
        ];
    }

    #[Test]
    public function the_checklists_of_a_template_follow_the_checklist_permissions(): void
    {
        $owner = ['ownerRecord' => $this->checklist->template, 'pageClass' => ViewChecklistTemplate::class];
        $create = TestAction::make(CreateAction::class)->table();
        $delete = TestAction::make(DeleteBulkAction::class)->table()->bulk();
        $data = ['survey_template_id' => $this->checklist->survey_template_id, 'title' => 'New', 'assigned_to_id' => User::factory()->create()->id, 'status' => SurveyStatus::DRAFT->value];

        $this->actingAs($this->userWith(...$this->permissions('Surveys', 'SurveyTemplates', 'ChecklistTemplates')));
        $this->assertFalse(ChecklistsRelationManager::canViewForRecord($this->checklist->template, ViewChecklistTemplate::class));
        Livewire::test(ChecklistsRelationManager::class, $owner)->assertForbidden();

        // The list opens here, so the refusal comes from the action.
        $this->actingAs($this->userWith('List Checklists', ...$this->permissions('Surveys', 'SurveyTemplates', 'ChecklistTemplates')));
        $before = $this->databaseFingerprint();
        $this->forceAction(Livewire::test(ChecklistsRelationManager::class, $owner)->assertOk(), $create, $data);
        $this->forceAction(Livewire::test(ChecklistsRelationManager::class, $owner), $delete, selected: [$this->checklist]);
        $this->assertDatabaseUnchanged($before);

        $this->actingAs($this->userWith(...$this->permissions('Checklists')));
        $this->assertTrue(ChecklistsRelationManager::canViewForRecord($this->checklist->template, ViewChecklistTemplate::class));
        Livewire::test(ChecklistsRelationManager::class, $owner)->callAction($create, $data)->assertHasNoFormErrors();
        $this->assertSame(SurveyType::INTERNAL_CHECKLIST, Survey::firstWhere('title', 'New')?->type);
        Livewire::test(ChecklistsRelationManager::class, $owner)->selectTableRecords([$this->checklist->id])->callAction($delete);
        $this->assertSoftDeleted($this->checklist);
    }

    #[Test]
    public function the_survey_lists_and_counts_leave_checklists_out(): void
    {
        $this->actingAs($this->userWith(...$this->permissions('Surveys', 'SurveyTemplates')));
        // Possible in older versions, which let a survey page make a checklist.
        $stray = Survey::create(['survey_template_id' => $this->survey->survey_template_id, 'title' => 'Stray', 'created_by_id' => $this->survey->created_by_id, 'type' => SurveyType::INTERNAL_CHECKLIST]);
        foreach ([SurveyStatus::SENT, SurveyStatus::COMPLETED] as $status) {
            $stray->replicate(['access_token'])->fill(['status' => $status])->save();
        }

        foreach ([[ListSurveys::class, []], [SurveysTableWidget::class, []], [SurveysRelationManager::class, ['ownerRecord' => $this->survey->template, 'pageClass' => ViewSurveyTemplate::class]]] as [$component, $parameters]) {
            Livewire::test($component, $parameters)->loadTable()
                ->assertCanSeeTableRecords([$this->survey])
                ->assertCanNotSeeTableRecords([$this->checklist, $stray]);
        }
        foreach ([ListSurveyTemplates::class, SurveyTemplatesTableWidget::class] as $component) {
            Livewire::test($component)->loadTable()
                ->assertCanSeeTableRecords([$this->survey->template])
                ->assertCanNotSeeTableRecords([$this->checklist->template]);
        }
        foreach ([ListSurveys::class => 'survey_template_id', SurveysTableWidget::class => 'template_id'] as $component => $filter) {
            $select = Livewire::test($component)->instance()->getTableFiltersForm()->getFlatFields(withHidden: true)["{$filter}.value"];
            $this->assertInstanceOf(Select::class, $select);
            $this->assertSame([$this->survey->survey_template_id], array_keys($select->getOptions()));
        }

        Livewire::test(VendorStatsWidget::class)->assertSeeInOrder([__('Vendor Surveys'), '1', __(':pending awaiting response, :completed completed', ['pending' => 0, 'completed' => 0])]);
    }

    #[Test]
    public function the_global_search_finds_only_what_the_user_may_list(): void
    {
        $this->checklist->update(['title' => 'Findable checklist']);
        $this->checklist->template->update(['title' => 'Findable checklist template']);
        $this->survey->update(['title' => 'Findable survey']);
        $this->survey->template->update(['title' => 'Findable survey template']);

        $titles = function (string ...$permissions): array {
            $this->actingAs($this->userWith(...$permissions));

            return Filament::getGlobalSearchProvider()?->getResults('Findable')?->getCategories()
                ->flatMap(fn ($results) => collect($results)->map(fn ($result): string => (string) $result->title))->unique()->sort()->values()->all() ?? [];
        };

        $this->assertSame(['Findable survey', 'Findable survey template'], $titles(...$this->permissions('Surveys', 'SurveyTemplates')));
        $this->assertSame(['Findable checklist', 'Findable checklist template'], $titles(...$this->permissions('Checklists', 'ChecklistTemplates')));
    }

    #[Test]
    public function a_survey_page_makes_no_checklist_and_uses_no_checklist_template(): void
    {
        $this->actingAs($this->userWith(...$this->permissions('Surveys', 'SurveyTemplates')));

        Livewire::test(CreateSurvey::class)
            ->assertFormFieldExists('survey_template_id', fn (Select $field): bool => array_keys($field->getOptions()) === [$this->survey->survey_template_id])
            ->fillForm(['survey_template_id' => $this->checklist->survey_template_id, 'title' => 'New', 'type' => SurveyType::INTERNAL_CHECKLIST->value])
            ->call('create')
            ->assertHasFormErrors(['survey_template_id', 'type']);
        Livewire::test(CreateSurveyTemplate::class)
            ->fillForm(['title' => 'New', 'type' => SurveyType::INTERNAL_CHECKLIST->value])
            ->call('create')
            ->assertHasFormErrors(['type']);
        Livewire::test(EditSurveyTemplate::class, ['record' => $this->survey->survey_template_id])
            ->fillForm(['type' => SurveyType::INTERNAL_CHECKLIST->value])
            ->call('save')
            ->assertHasFormErrors(['type']);
        $this->assertSame(SurveyType::QUESTIONNAIRE, $this->survey->template->fresh()->type);

        Livewire::test(CreateSurvey::class)
            ->fillForm(['survey_template_id' => $this->survey->survey_template_id, 'title' => 'New', 'type' => SurveyType::QUESTIONNAIRE->value])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame(SurveyType::QUESTIONNAIRE, Survey::firstWhere('title', 'New')?->type);
    }

    /**
     * The server sets the kind and the creator of a record when it is made. The pages do not change them.
     *
     * @param  class-string  $component
     */
    #[Test]
    #[TestWith([EditChecklist::class, 'checklists', false])]
    #[TestWith([EditChecklistTemplate::class, 'checklists', true])]
    #[TestWith([EditSurvey::class, 'surveys', false])]
    #[TestWith([EditSurveyTemplate::class, 'surveys', true])]
    public function an_edit_page_keeps_the_kind_and_the_creator_of_the_record(string $component, string $kind, bool $isTemplate): void
    {
        [$own, , , $record, , $template] = $this->kind($kind);
        $record = $isTemplate ? $template : $record;
        $record->update($isTemplate ? [] : ['assigned_to_id' => User::factory()->create()->id]);
        $editor = $this->userWith(...$own);
        $this->actingAs($editor);

        $page = Livewire::test($component, ['record' => $record->id])->fillForm(['title' => 'Renamed'])->set('data.created_by_id', $editor->id);
        if ($kind === 'checklists') {
            $page->set('data.type', SurveyType::QUESTIONNAIRE->value);
        }
        $page->call('save')->assertHasNoFormErrors();

        $saved = $record->fresh();
        $this->assertSame(['Renamed', $record->type, $record->created_by_id], [$saved?->title, $saved?->type, $saved?->created_by_id]);
    }

    #[Test]
    public function every_way_to_make_a_checklist_or_a_template_sets_the_kind_and_the_creator(): void
    {
        $maker = $this->userWith(...$this->permissions('Checklists', 'ChecklistTemplates'));
        $someone = User::factory()->create();
        $forged = ['data.type' => SurveyType::QUESTIONNAIRE->value, 'data.created_by_id' => $someone->id];
        $data = ['survey_template_id' => $this->checklist->survey_template_id, 'title' => 'New', 'assigned_to_id' => $someone->id, 'status' => SurveyStatus::DRAFT->value];
        $this->actingAs($maker);

        Livewire::test(CreateChecklist::class)->fillForm($data)->set($forged)->call('create')->assertHasNoFormErrors();
        Livewire::test(CreateChecklistTemplate::class)->fillForm(['title' => 'New template'])->set($forged)->call('create')->assertHasNoFormErrors();
        Livewire::test(ListChecklistTemplates::class)->callAction(TestAction::make('duplicate')->table($this->checklist->template));
        Livewire::test(ChecklistsRelationManager::class, ['ownerRecord' => $this->checklist->template, 'pageClass' => ViewChecklistTemplate::class])
            ->callAction(TestAction::make(CreateAction::class)->table(), [...$data, 'title' => 'New here'])->assertHasNoFormErrors();

        $made = [...Survey::where('created_by_id', $maker->id)->get(), ...SurveyTemplate::where('created_by_id', $maker->id)->get()];
        $this->assertSame(['New', 'New here', 'New template', 'Quarterly check (Copy)'], array_column($made, 'title'));
        $this->assertSame([SurveyType::INTERNAL_CHECKLIST], array_values(array_unique(array_column($made, 'type'), SORT_REGULAR)));
    }

    #[Test]
    public function the_surveys_of_a_vendor_leave_checklists_out(): void
    {
        $vendor = Vendor::factory()->create();
        $scored = ['vendor_id' => $vendor->id, 'risk_score_calculated_at' => now()->subDay()];
        $this->survey->update([...$scored, 'type' => SurveyType::VENDOR_ASSESSMENT, 'risk_score' => 10]);
        $this->checklist->update([...$scored, 'risk_score' => 90, 'risk_score_calculated_at' => now()]);
        $user = $this->userWith('Read Vendors', 'List Vendors', ...$this->permissions('Surveys'));

        $this->actingAs($user);
        Livewire::test(VendorSurveysRelationManager::class, ['ownerRecord' => $vendor, 'pageClass' => ViewVendor::class])->loadTable()
            ->assertCanSeeTableRecords([$this->survey])
            ->assertCanNotSeeTableRecords([$this->checklist]);

        $result = $this->callTool($user, ['action' => 'get', 'id' => $vendor->id], 'ManageVendor');
        $this->assertStringContainsString('"Survey"', (string) json_encode($result));
        $this->assertStringNotContainsString('Q1 check', (string) json_encode($result));

        $this->assertSame(10, app(VendorRiskScoringService::class)->calculateVendorScore($vendor));
        $this->assertSame(SurveyType::VENDOR_ASSESSMENT, $vendor->surveys()->create(['survey_template_id' => $this->survey->survey_template_id, 'created_by_id' => $user->id])->fresh()?->type);
    }

    /**
     * Older versions let a page make a survey from a checklist template, or a checklist from a survey template.
     */
    #[Test]
    public function a_template_counts_only_the_records_of_its_own_kind(): void
    {
        $this->checklist->replicate(['access_token'])->fill(['type' => SurveyType::QUESTIONNAIRE])->save();
        $this->survey->replicate(['access_token'])->fill(['type' => SurveyType::INTERNAL_CHECKLIST])->save();
        $user = $this->userWith(...$this->everyPermission());

        $this->actingAs($user);
        foreach ([[ListChecklistTemplates::class, $this->checklist], [ListSurveyTemplates::class, $this->survey], [SurveyTemplatesTableWidget::class, $this->survey]] as [$component, $record]) {
            Livewire::test($component)->loadTable()->assertTableColumnStateSet('surveys_count', 1, $record->template);
        }

        foreach ([['action' => 'list'], ['action' => 'get', 'id' => $this->checklist->survey_template_id], ['action' => 'update', 'id' => $this->checklist->survey_template_id, 'data' => ['description' => 'Changed']]] as $arguments) {
            $result = $this->callTool($user, $arguments, 'ManageChecklistTemplate');
            $this->assertSame(1, ($result['checklist_template'] ?? $result['checklist_templates'][0])['checklists_count'], $arguments['action']);
        }
    }

    /**
     * A page that was open before the survey became a checklist, such as by an import.
     */
    #[Test]
    #[TestWith([RespondToSurveyInternal::class, 'question', 'save', SurveyStatus::IN_PROGRESS])]
    #[TestWith([ScoreSurvey::class, 'score', 'saveScoresOnly', SurveyStatus::COMPLETED])]
    public function an_open_survey_page_does_not_save_a_checklist(string $component, string $field, string $method, SurveyStatus $status): void
    {
        $question = $this->survey->template->questions()->sole();
        $question->update(['question_type' => QuestionType::TEXT, 'risk_weight' => 50]);
        $answer = SurveyAnswer::create(['survey_id' => $this->survey->id, 'survey_question_id' => $question->id, 'answer_value' => 'before']);
        $this->survey->update(['status' => $status]);
        [$key, $value] = $field === 'score' ? ["score_{$answer->id}", '100'] : ["question_{$question->id}", 'after'];
        $this->actingAs($this->userWith(...$this->permissions('Surveys')));
        $page = Livewire::test($component, ['record' => $this->survey->id])->assertOk()->set("data.{$key}", $value);

        Survey::whereKey($this->survey->id)->update(['type' => SurveyType::INTERNAL_CHECKLIST]);
        $before = $this->databaseFingerprint();
        try {
            $page->call($method);
        } catch (ModelNotFoundException) {
            // The page looks for surveys only.
        }
        $this->assertDatabaseUnchanged($before);

        Survey::whereKey($this->survey->id)->update(['type' => SurveyType::QUESTIONNAIRE]);
        Livewire::test($component, ['record' => $this->survey->id])->set("data.{$key}", $value)->call($method);
        $this->assertNotSame($before['survey_answers'], $this->databaseFingerprint()['survey_answers']);
    }

    #[Test]
    public function the_answers_of_a_checklist_are_not_scored_with_the_survey_permissions(): void
    {
        $answer = SurveyAnswer::create(['survey_id' => $this->checklist->id, 'survey_question_id' => $this->checklist->template->questions()->sole()->id, 'answer_value' => 'yes']);
        $score = TestAction::make('score_answer')->table($answer);
        $this->checklist->update(['status' => SurveyStatus::COMPLETED]);
        $this->checklist->template->questions()->update(['question_type' => QuestionType::TEXT, 'risk_weight' => 50]);

        $this->actingAs($this->userWith(...$this->permissions('Surveys')));
        $before = $this->databaseFingerprint();
        $this->forceAction(Livewire::test(AnswersRelationManager::class, ['ownerRecord' => $this->checklist, 'pageClass' => ViewSurvey::class]), $score, ['manual_score' => 80]);
        $this->assertDatabaseUnchanged($before);

        $this->actingAs($this->userWith(...$this->permissions('Checklists')));
        Livewire::test(AnswersRelationManager::class, ['ownerRecord' => $this->checklist, 'pageClass' => ViewSurvey::class])->callAction($score, ['manual_score' => 80]);
        $this->assertEquals(80, $answer->fresh()->manual_score);
    }

    #[Test]
    #[DataProvider('requests')]
    public function the_api_asks_for_the_checklist_permissions(string $method, string $path, string $permission, int $status): void
    {
        $path = strtr($path, ['{checklist}' => $this->checklist->id, '{template}' => $this->template(SurveyType::INTERNAL_CHECKLIST)->id]);
        $data = ['survey_template_id' => $this->checklist->survey_template_id, 'title' => 'Changed'];
        $everythingElse = array_diff($this->everyPermission(), [$permission]);

        foreach ([$this->permissions('Surveys', 'SurveyTemplates'), $everythingElse] as $permissions) {
            Sanctum::actingAs($this->userWith(...$permissions));
            $before = $this->databaseFingerprint();
            $this->json($method, $path, $data)->assertForbidden();
            $this->assertDatabaseUnchanged($before);
        }

        Sanctum::actingAs($this->userWith($permission));
        $this->json($method, $path, $data)->assertStatus($status);
    }

    /**
     * @return array<string, array{string, string, string, int}>
     */
    public static function requests(): array
    {
        $requests = [];

        foreach (['/api/checklists' => ['{checklist}', 'Checklists'], '/api/checklist-templates' => ['{template}', 'ChecklistTemplates']] as $path => [$id, $entity]) {
            $requests += [
                "list {$entity}" => ['GET', $path, "List {$entity}", 200],
                "create {$entity}" => ['POST', $path, "Create {$entity}", 201],
                "read {$entity}" => ['GET', "{$path}/{$id}", "Read {$entity}", 200],
                "update {$entity}" => ['PUT', "{$path}/{$id}", "Update {$entity}", 200],
                "delete {$entity}" => ['DELETE', "{$path}/{$id}", "Delete {$entity}", 204],
            ];
        }

        return $requests;
    }

    #[Test]
    public function mcp_asks_for_the_checklist_permissions(): void
    {
        $surveyor = $this->userWith(...$this->permissions('Surveys', 'SurveyTemplates'));
        $checker = $this->userWith(...$this->permissions('Checklists', 'ChecklistTemplates'));

        foreach ([
            ['ManageChecklist', $this->checklist->id, ['survey_template_id' => $this->checklist->survey_template_id, 'title' => 'New']],
            ['ManageChecklistTemplate', $this->template(SurveyType::INTERNAL_CHECKLIST)->id, ['title' => 'New']],
        ] as [$tool, $id, $new]) {
            foreach ([
                ['action' => 'list'],
                ['action' => 'get', 'id' => $id],
                ['action' => 'create', 'data' => $new],
                ['action' => 'update', 'id' => $id, 'data' => ['title' => 'Changed']],
                ['action' => 'delete', 'id' => $id, 'confirm' => true],
            ] as $arguments) {
                $before = $this->databaseFingerprint();
                $refused = $this->callTool($surveyor, $arguments, $tool);
                $this->assertFalse($refused['success'], (string) json_encode($refused));
                $this->assertStringStartsWith('You do not have permission', $refused['error']);
                $this->assertSame([], array_diff(array_keys(array_diff_assoc($this->databaseFingerprint(), $before)), ['oauth_access_tokens']));

                $allowed = $this->callTool($checker, $arguments, $tool);
                $this->assertTrue($allowed['success'], (string) json_encode($allowed));
            }
        }
    }

    /**
     * What stands for a survey in general, or for one that is being made, is a survey.
     */
    #[Test]
    public function a_survey_without_a_type_is_a_survey(): void
    {
        $surveyor = Gate::forUser($this->userWith('List Surveys', 'Read Surveys', 'Read SurveyTemplates'));
        $checker = Gate::forUser($this->userWith('List Checklists', 'Read Checklists', 'Read ChecklistTemplates'));

        foreach ([['viewAny', Survey::class], ['view', new Survey], ['view', new SurveyTemplate]] as [$ability, $subject]) {
            $this->assertTrue($surveyor->allows($ability, $subject));
            $this->assertFalse($checker->allows($ability, $subject));
        }
    }

    #[Test]
    public function the_links_on_a_checklist_page_are_for_those_who_may_follow_them(): void
    {
        $this->actingAs($this->userWith('List Checklists', 'Read Checklists'));
        Livewire::test(ViewChecklist::class, ['record' => $this->checklist->id])->assertOk()->assertActionHidden('complete_checklist');
        Livewire::test(ListChecklists::class)->assertActionHidden(TestAction::make('complete_checklist')->table($this->checklist));

        $this->actingAs($this->userWith('List Checklists', 'Read Checklists', 'Update Checklists'));
        Livewire::test(ViewChecklist::class, ['record' => $this->checklist->id])->assertOk()->assertActionVisible('complete_checklist');
        Livewire::test(ListChecklists::class)->assertActionVisible(TestAction::make('complete_checklist')->table($this->checklist));
    }

    /**
     * @return array{list<string>, list<string>, class-string, Survey, class-string, SurveyTemplate} own and other permissions, and the pages and records of this kind
     */
    private function kind(string $kind): array
    {
        $checklists = $this->permissions('Checklists', 'ChecklistTemplates');
        $surveys = $this->permissions('Surveys', 'SurveyTemplates');

        return $kind === 'checklists'
            ? [$checklists, $surveys, ChecklistResource::class, $this->checklist, ChecklistTemplateResource::class, $this->checklist->template]
            : [$surveys, $checklists, SurveyResource::class, $this->survey, SurveyTemplateResource::class, $this->survey->template];
    }

    /**
     * @return list<string>
     */
    private function permissions(string ...$entities): array
    {
        $permissions = [];

        foreach ($entities as $entity) {
            foreach (self::VERBS as $verb) {
                $permissions[] = "{$verb} {$entity}";
            }
        }

        return $permissions;
    }

    /**
     * @return list<string>
     */
    private function everyPermission(): array
    {
        return $this->permissions('Checklists', 'ChecklistTemplates', 'Surveys', 'SurveyTemplates');
    }

    private function template(SurveyType $type): SurveyTemplate
    {
        return SurveyTemplate::create(['title' => 'Template', 'status' => SurveyTemplateStatus::ACTIVE, 'type' => $type, 'created_by_id' => User::factory()->create()->id]);
    }

    private function vendorSurvey(): Survey
    {
        $template = $this->template(SurveyType::QUESTIONNAIRE);
        $this->question($template);

        return Survey::create(['survey_template_id' => $template->id, 'title' => 'Survey', 'status' => SurveyStatus::DRAFT, 'type' => SurveyType::QUESTIONNAIRE, 'created_by_id' => $template->created_by_id]);
    }
}
