<?php

namespace Tests\Feature;

use App\Enums\QuestionType;
use App\Enums\RecurrenceFrequency;
use App\Enums\SurveyStatus;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Filament\Resources\ChecklistResource\Pages\ApproveChecklist;
use App\Filament\Resources\ChecklistResource\Pages\ListChecklists;
use App\Filament\Resources\ChecklistResource\Pages\RespondToChecklist;
use App\Filament\Resources\ChecklistTemplateResource;
use App\Filament\Resources\ChecklistTemplateResource\Pages\ListChecklistTemplates;
use App\Filament\Resources\SurveyResource\Pages\ListSurveys;
use App\Filament\Resources\SurveyResource\Pages\RespondToSurveyInternal;
use App\Filament\Resources\SurveyResource\Pages\ScoreSurvey;
use App\Filament\Resources\SurveyResource\Pages\ViewSurvey;
use App\Filament\Resources\SurveyResource\RelationManagers\AnswersRelationManager;
use App\Filament\Resources\SurveyTemplateResource;
use App\Filament\Resources\SurveyTemplateResource\Pages\ListSurveyTemplates;
use App\Filament\Widgets\SurveysTableWidget;
use App\Filament\Widgets\SurveyTemplatesTableWidget;
use App\Mail\SurveyInvitationMail;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyQuestion;
use App\Models\SurveyTemplate;
use App\Models\User;
use Closure;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\ActionCase;
use Tests\Support\CallsFilamentActions;
use Tests\TestCase;

class SurveyActionAuthorizationTest extends TestCase
{
    use CallsFilamentActions;
    use RefreshDatabase;

    private const array READ_SURVEYS = ['List Surveys', 'Read Surveys', 'List SurveyTemplates', 'Read SurveyTemplates'];

    private const array READ_CHECKLISTS = [
        'List Checklists', 'Read Checklists', 'List ChecklistTemplates', 'Read ChecklistTemplates', ...self::READ_SURVEYS,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFilamentActions();
    }

    /**
     * @return array<string, array{Closure(): ActionCase}>
     */
    public static function actions(): array
    {
        $cases = [];

        foreach (['survey' => ListSurveys::class, 'survey widget' => SurveysTableWidget::class] as $where => $component) {
            $cases["$where send_invitation"] = [fn (): ActionCase => self::onSurvey(
                $component, 'send_invitation', SurveyStatus::DRAFT, 'Update Surveys',
                function (Survey $survey): void {
                    Mail::assertSent(SurveyInvitationMail::class);
                    self::assertSame(SurveyStatus::SENT, $survey->status);
                },
            )];
            $cases["$where resend_invitation"] = [fn (): ActionCase => self::onSurvey(
                $component, 'resend_invitation', SurveyStatus::SENT, 'Update Surveys',
                fn () => Mail::assertSent(SurveyInvitationMail::class),
            )];
            $cases["$where delete"] = [fn (): ActionCase => self::onSurvey(
                $component, 'delete', SurveyStatus::DRAFT, 'Delete Surveys',
                fn (?Survey $survey) => self::assertNull($survey),
            )];
            $cases["$where bulk delete"] = [function () use ($component): ActionCase {
                $survey = self::survey(SurveyStatus::DRAFT);

                return self::bulkDelete($component, $survey, 'Delete Surveys', self::READ_SURVEYS);
            }];
        }

        return [
            ...$cases,
            'survey mark_complete' => [fn (): ActionCase => self::onSurvey(
                ListSurveys::class, 'mark_complete', SurveyStatus::IN_PROGRESS, 'Update Surveys',
                fn (Survey $survey) => self::assertSame(SurveyStatus::COMPLETED, $survey->status),
            )],
            'survey recalculate_score' => [fn (): ActionCase => self::onSurvey(
                ListSurveys::class, 'recalculate_score', SurveyStatus::COMPLETED, 'Update Surveys',
                fn (Survey $survey) => self::assertNotNull($survey->risk_score_calculated_at),
            )],
            'survey page mark_complete' => [function (): ActionCase {
                $survey = self::survey(SurveyStatus::IN_PROGRESS);

                return new ActionCase(
                    ViewSurvey::class, 'mark_complete', ['Update Surveys'],
                    fn () => self::assertSame(SurveyStatus::COMPLETED, $survey->fresh()->status),
                    ['record' => $survey->id], access: self::READ_SURVEYS,
                );
            }],
            'answer score_answer' => [function (): ActionCase {
                $survey = self::survey(SurveyStatus::PENDING_SCORING);
                $answer = $survey->answers()->sole();

                return new ActionCase(
                    AnswersRelationManager::class, TestAction::make('score_answer')->table($answer), ['Update Surveys'],
                    fn () => self::assertSame(80, $answer->fresh()->manual_score),
                    ['ownerRecord' => $survey, 'pageClass' => ViewSurvey::class], ['manual_score' => 80], access: self::READ_SURVEYS,
                );
            }],
            'survey template widget delete' => [function (): ActionCase {
                $template = self::template();

                return new ActionCase(
                    SurveyTemplatesTableWidget::class, TestAction::make('delete')->table($template), ['Delete SurveyTemplates'],
                    fn () => self::assertTrue($template->fresh()->trashed()), access: self::READ_SURVEYS,
                );
            }],
            'survey template bulk delete' => [fn (): ActionCase => self::bulkDelete(ListSurveyTemplates::class, self::template(), 'Delete SurveyTemplates', self::READ_SURVEYS)],
            'survey template widget bulk delete' => [fn (): ActionCase => self::bulkDelete(SurveyTemplatesTableWidget::class, self::template(), 'Delete SurveyTemplates', self::READ_SURVEYS)],
            'checklist mark_complete' => [function (): ActionCase {
                $checklist = self::survey(SurveyStatus::IN_PROGRESS, SurveyType::INTERNAL_CHECKLIST);

                return new ActionCase(
                    ListChecklists::class, TestAction::make('mark_complete')->table($checklist), ['Update Checklists'],
                    fn () => self::assertSame(SurveyStatus::COMPLETED, $checklist->fresh()->status), access: self::READ_CHECKLISTS,
                );
            }],
            'checklist bulk delete' => [fn (): ActionCase => self::bulkDelete(
                ListChecklists::class, self::survey(SurveyStatus::DRAFT, SurveyType::INTERNAL_CHECKLIST), 'Delete Checklists', self::READ_CHECKLISTS,
            )],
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

    /**
     * @param  class-string  $component
     */
    #[Test]
    #[DataProvider('templateLists')]
    public function duplicating_a_template_is_for_people_who_may_create_one(string $component, SurveyType $type): void
    {
        $duplicate = TestAction::make('duplicate')->table(self::template($type));

        $this->actingAs($this->regularUser(self::READ_CHECKLISTS));
        Livewire::test($component)->assertOk()->assertActionHidden($duplicate);

        $this->actingAs($this->regularUser([...self::READ_CHECKLISTS, self::createPermission($type)]));
        Livewire::test($component)->assertOk()->assertActionVisible($duplicate);
    }

    #[Test]
    #[DataProvider('templateLists')]
    public function duplicating_a_template_copies_it_and_its_questions(string $component, SurveyType $type): void
    {
        $user = $this->regularUser([...self::READ_CHECKLISTS, self::createPermission($type)]);
        $this->actingAs($user);
        $template = self::template($type);
        $template->update([
            'recurrence_frequency' => RecurrenceFrequency::DAILY,
            'last_checklist_generated_at' => now()->subDay(),
            'next_checklist_due_at' => now()->addDay(),
        ]);

        // The longest title that fits, the longest one that has to be shortened, and one that is short.
        foreach ([[str_repeat('é', 248), str_repeat('é', 248).' (Copy)'], [str_repeat('é', 255), str_repeat('é', 248).' (Copy)'], ['Template', 'Template (Copy)']] as [$title, $expected]) {
            $template->update(['title' => $title]);
            $page = Livewire::test($component)->callAction(TestAction::make('duplicate')->table($template));

            $copy = SurveyTemplate::latest('id')->firstOrFail();
            $page->assertRedirect(($type === SurveyType::INTERNAL_CHECKLIST ? ChecklistTemplateResource::class : SurveyTemplateResource::class)::getUrl('edit', ['record' => $copy]));
            $this->assertNotSame($template->id, $copy->id);
            $this->assertSame($expected, $copy->title);
            $this->assertSame([SurveyTemplateStatus::DRAFT, $type, $user->id], [$copy->status, $copy->type, $copy->created_by_id]);
            $this->assertSame(RecurrenceFrequency::DAILY, $copy->recurrence_frequency);
            $this->assertNull($copy->last_checklist_generated_at);
            $this->assertNull($copy->next_checklist_due_at);
            $this->assertSame([['Explain', 50]], $copy->questions->map(fn (SurveyQuestion $question): array => [$question->question_text, $question->risk_weight])->all());
        }

        $this->assertSame([SurveyTemplateStatus::ACTIVE, 'Template', 1], [$template->fresh()->status, $template->fresh()->title, $template->questions()->count()]);
        $this->assertNotNull($template->fresh()->next_checklist_due_at);
    }

    #[Test]
    public function a_copy_of_a_template_in_the_trash_is_not_in_the_trash(): void
    {
        $template = self::template();
        $template->delete();
        $this->actingAs($this->regularUser([...self::READ_CHECKLISTS, 'Create SurveyTemplates']));

        Livewire::test(ListSurveyTemplates::class)
            ->filterTable('trashed', true)
            ->callAction(TestAction::make('duplicate')->table($template));

        $this->assertSame(['Template (Copy)'], SurveyTemplate::pluck('title')->all());
    }

    #[Test]
    #[DataProvider('templateLists')]
    public function a_template_is_copied_with_all_its_questions_or_not_at_all(string $component, SurveyType $type): void
    {
        $template = self::template($type);
        $this->actingAs($this->regularUser([...self::READ_CHECKLISTS, self::createPermission($type)]));
        SurveyQuestion::creating(fn () => throw new RuntimeException('The database went away.'));

        try {
            Livewire::test($component)->callAction(TestAction::make('duplicate')->table($template));
            $this->fail('The error was not reported.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The database went away.', $exception->getMessage());
        }

        $this->assertSame([$template->id], SurveyTemplate::pluck('id')->all());
    }

    private static function createPermission(SurveyType $type): string
    {
        return $type === SurveyType::INTERNAL_CHECKLIST ? 'Create ChecklistTemplates' : 'Create SurveyTemplates';
    }

    /**
     * @return array<string, array{class-string, SurveyType}>
     */
    public static function templateLists(): array
    {
        return [
            'survey templates' => [ListSurveyTemplates::class, SurveyType::VENDOR_ASSESSMENT],
            'survey template widget' => [SurveyTemplatesTableWidget::class, SurveyType::VENDOR_ASSESSMENT],
            'checklist templates' => [ListChecklistTemplates::class, SurveyType::INTERNAL_CHECKLIST],
        ];
    }

    #[Test]
    #[DataProvider('pagesThatShowSurveys')]
    public function a_working_vendor_link_is_only_shown_to_somebody_who_may_send_it(string $component, bool $needsRecord): void
    {
        $survey = self::survey(SurveyStatus::SENT);
        $parameters = $needsRecord ? ['record' => $survey->id] : [];

        $this->actingAs($this->regularUser(self::READ_SURVEYS));
        $this->assertSeesLink(false, $survey, $component, $parameters);

        $this->actingAs($this->regularUser([...self::READ_SURVEYS, 'Update Surveys']));
        $this->assertSeesLink(true, $survey, $component, $parameters);
    }

    /**
     * @return array<string, array{class-string, bool}>
     */
    public static function pagesThatShowSurveys(): array
    {
        return [
            'survey list' => [ListSurveys::class, false],
            'survey widget' => [SurveysTableWidget::class, false],
            'survey page' => [ViewSurvey::class, true],
        ];
    }

    #[Test]
    #[DataProvider('scoringMethods')]
    public function scoring_a_survey_needs_update(string $method): void
    {
        $survey = self::survey(SurveyStatus::PENDING_SCORING);
        $field = 'score_'.$survey->answers()->sole()->id;

        $this->actingAs($this->regularUser(self::READ_SURVEYS));
        Livewire::test(ScoreSurvey::class, ['record' => $survey->id])->assertForbidden();

        $scorer = $this->regularUser([...self::READ_SURVEYS, 'Update Surveys']);
        $this->actingAs($scorer);
        $page = Livewire::test(ScoreSurvey::class, ['record' => $survey->id])->assertOk();
        $page->set("data.$field", '100');

        $scorer->revokePermissionTo('Update Surveys');
        $this->actingAs($scorer->fresh());
        $this->assertMethodRefused($page, $method);

        $scorer->givePermissionTo('Update Surveys');
        $this->actingAs($scorer->fresh());
        $page = Livewire::test(ScoreSurvey::class, ['record' => $survey->id])->assertOk();
        $page->set("data.$field", '100')->call($method);
        $this->assertSame(100, $survey->answers()->sole()->manual_score);
    }

    /**
     * The page stays open for hours, and the survey can be opened for answers again in the meantime.
     */
    #[Test]
    #[DataProvider('scoringMethods')]
    public function a_survey_that_was_opened_again_is_not_scored(string $method): void
    {
        $survey = self::survey(SurveyStatus::PENDING_SCORING);
        $field = 'score_'.$survey->answers()->sole()->id;
        $this->actingAs($this->regularUser([...self::READ_SURVEYS, 'Update Surveys']));
        $page = Livewire::test(ScoreSurvey::class, ['record' => $survey->id])->assertOk();
        Survey::whereKey($survey->id)->update(['status' => SurveyStatus::IN_PROGRESS]);

        $page->set("data.$field", '100')->call($method)
            ->assertNotified('Survey not ready for scoring')
            ->assertRedirect();

        $this->assertSame(40, $survey->answers()->sole()->manual_score);
        $this->assertSame(SurveyStatus::IN_PROGRESS, $survey->fresh()->status);
        $this->assertSame($survey->risk_score, $survey->fresh()->risk_score);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function scoringMethods(): array
    {
        return ['save' => ['saveScoresOnly'], 'complete' => ['completeAssessment'], 'recalculate' => ['saveAndCalculate']];
    }

    #[Test]
    #[DataProvider('answeringPages')]
    public function answering_needs_update_on_every_request(string $component, SurveyType $type, string $permission, string $method): void
    {
        $survey = self::survey(SurveyStatus::DRAFT, $type);
        $user = $this->regularUser([...self::READ_CHECKLISTS, $permission]);
        $this->actingAs($user);
        $page = Livewire::test($component, ['record' => $survey->id])->assertOk();

        $user->revokePermissionTo($permission);
        $this->actingAs($user->fresh());
        $this->assertMethodRefused($page, $method);

        $user->givePermissionTo($permission);
        $this->actingAs($user->fresh());
        Livewire::test($component, ['record' => $survey->id])->assertOk()->call($method);
        $this->assertNotSame(SurveyStatus::DRAFT, $survey->fresh()->status);
    }

    #[Test]
    #[DataProvider('answeringPages')]
    public function the_buttons_work_for_somebody_who_may_answer(string $component, SurveyType $type, string $permission, string $method): void
    {
        $this->actingAs($this->regularUser([...self::READ_CHECKLISTS, $permission]));
        $html = Livewire::test($component, ['record' => self::survey(SurveyStatus::DRAFT, $type)->id])->assertOk()->html();

        $this->assertSame(1, preg_match('/<button[^>]*wire:click="'.$method.'"[^>]*>/', $html, $button), 'The button is missing.');
        $this->assertStringNotContainsString('disabled="disabled"', $button[0]);
    }

    /**
     * @return array<string, array{class-string, SurveyType, string, string}>
     */
    public static function answeringPages(): array
    {
        return [
            'survey save' => [RespondToSurveyInternal::class, SurveyType::VENDOR_ASSESSMENT, 'Update Surveys', 'save'],
            'survey submit' => [RespondToSurveyInternal::class, SurveyType::VENDOR_ASSESSMENT, 'Update Surveys', 'submit'],
            'checklist save' => [RespondToChecklist::class, SurveyType::INTERNAL_CHECKLIST, 'Update Checklists', 'save'],
            'checklist submit' => [RespondToChecklist::class, SurveyType::INTERNAL_CHECKLIST, 'Update Checklists', 'submit'],
        ];
    }

    #[Test]
    public function checklist_pages_do_not_open_vendor_surveys(): void
    {
        $user = $this->regularUser([...self::READ_CHECKLISTS, 'Update Checklists']);
        $survey = self::survey(SurveyStatus::DRAFT);
        $survey->update(['approver_id' => $user->id]);
        $this->actingAs($user);

        $this->get("/app/checklists/{$survey->id}/respond")->assertNotFound();
        $this->get("/app/checklists/{$survey->id}/approve")->assertNotFound();
    }

    #[Test]
    public function approving_a_checklist_is_rechecked_when_the_signature_arrives(): void
    {
        $approver = $this->regularUser([...self::READ_CHECKLISTS, 'Update Checklists']);
        $checklist = self::survey(SurveyStatus::COMPLETED, SurveyType::INTERNAL_CHECKLIST);
        $checklist->update(['approver_id' => $approver->id]);
        $this->actingAs($approver);
        $open = fn (): Testable => Livewire::test(ApproveChecklist::class, ['record' => $checklist->id])
            ->assertOk()
            ->set('data.approval_signature', $approver->name);

        $page = $open();
        $approver->revokePermissionTo('Update Checklists');
        $this->actingAs($approver->fresh());
        $this->assertMethodRefused($page, 'approve');

        $approver->givePermissionTo('Update Checklists');
        $this->actingAs($approver->fresh());

        // Reopened after the approver loaded the page.
        $page = $open();
        $checklist->update(['status' => SurveyStatus::IN_PROGRESS]);
        $this->assertMethodRefused($page, 'approve');

        $checklist->update(['status' => SurveyStatus::COMPLETED]);
        $open()->call('approve');
        $this->assertTrue($checklist->fresh()->isApproved());

        $this->assertSame(1, $checklist->approvals()->count());
    }

    protected function assertMethodRefused(Testable $page, string $method): void
    {
        $before = $this->databaseFingerprint();

        $page->call($method);

        $this->assertDatabaseUnchanged($before);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    protected function assertSeesLink(bool $expected, Survey $survey, string $component, array $parameters): void
    {
        $page = Livewire::test($component, $parameters);
        $page->assertOk();

        if ($component === ViewSurvey::class) {
            $this->assertSame($expected, str_contains($page->html(), "/survey/{$survey->id}/respond?expires="));

            return;
        }

        // The tables put the link into this action: into its button or into its modal.
        $action = TestAction::make('copy_link')->table($survey);
        $expected ? $page->assertActionVisible($action) : $page->assertActionHidden($action);
    }

    protected static function template(SurveyType $type = SurveyType::VENDOR_ASSESSMENT): SurveyTemplate
    {
        $template = SurveyTemplate::create([
            'title' => 'Template', 'status' => SurveyTemplateStatus::ACTIVE, 'type' => $type, 'created_by_id' => User::factory()->create()->id,
        ]);
        SurveyQuestion::create([
            'survey_template_id' => $template->id,
            'question_text' => 'Explain',
            'question_type' => QuestionType::LONG_TEXT,
            'is_required' => false,
            'sort_order' => 1,
            'risk_weight' => 50,
        ]);

        return $template;
    }

    protected static function survey(SurveyStatus $status, SurveyType $type = SurveyType::VENDOR_ASSESSMENT): Survey
    {
        $template = self::template($type);
        $survey = Survey::create([
            'survey_template_id' => $template->id,
            'title' => 'Survey',
            'status' => $status,
            'type' => $type,
            'created_by_id' => $template->created_by_id,
            'respondent_email' => 'respondent@example.com',
        ]);
        SurveyAnswer::create([
            'survey_id' => $survey->id,
            'survey_question_id' => $template->questions()->sole()->id,
            'answer_value' => 'Because',
            'manual_score' => 40,
        ]);

        return $survey->fresh();
    }

    /**
     * @param  Closure(?Survey): void  $succeeded
     */
    protected static function onSurvey(string $component, string $action, SurveyStatus $status, string $permission, Closure $succeeded): ActionCase
    {
        $survey = self::survey($status);

        return new ActionCase(
            $component, TestAction::make($action)->table($survey), [$permission],
            fn () => $succeeded(Survey::find($survey->id)), access: self::READ_SURVEYS,
        );
    }

    /**
     * @param  array<string>  $access
     */
    protected static function bulkDelete(string $component, Model $record, string $permission, array $access): ActionCase
    {
        return new ActionCase(
            $component, TestAction::make('delete')->table()->bulk(), [$permission],
            fn () => self::assertNull($record->newQuery()->find($record->getKey())),
            selected: [$record], access: $access,
        );
    }
}
