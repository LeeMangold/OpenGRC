<?php

namespace Tests\Feature;

use App\Enums\QuestionType;
use App\Enums\ResponseStatus;
use App\Enums\RiskImpact;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Filament\Resources\ChecklistTemplateResource\Pages\CreateChecklistTemplate;
use App\Filament\Resources\ChecklistTemplateResource\Pages\EditChecklistTemplate;
use App\Filament\Resources\DataRequestResponseResource\Pages\EditDataRequestResponse;
use App\Filament\Resources\SurveyTemplateResource\Pages\CreateSurveyTemplate;
use App\Filament\Resources\SurveyTemplateResource\Pages\EditSurveyTemplate;
use App\Models\DataRequestResponse;
use App\Models\DataRequestResponsePolicy;
use App\Models\FileAttachment;
use App\Models\Policy;
use App\Models\SurveyQuestion;
use App\Models\SurveyTemplate;
use App\Models\User;
use Closure;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

use function Livewire\on;

/**
 * Saving a page that was opened earlier leaves alone what other people did in the meantime.
 */
class StaleRepeaterSaveTest extends TestCase
{
    use RefreshDatabase;

    private User $requestee;

    private DataRequestResponse $response;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        config(['filesystems.default' => 'private']);
        Storage::fake('private');

        $this->requestee = User::factory()->create();
        $this->requestee->givePermissionTo('List DataRequestResponses', 'Read DataRequestResponses');
        $this->response = DataRequestResponse::factory()->create(['requestee_id' => $this->requestee->id, 'status' => ResponseStatus::PENDING]);
    }

    private function attach(string $name, ?DataRequestResponse $response = null): FileAttachment
    {
        $response ??= $this->response;
        Storage::disk('private')->put("data-request-attachments/{$name}.pdf", $name);

        return $response->attachments()->create([
            'audit_id' => $response->dataRequest->audit_id,
            'file_path' => "data-request-attachments/{$name}.pdf",
            'file_name' => "{$name}.pdf",
            'description' => $name,
        ]);
    }

    private function attachPolicy(string $description): DataRequestResponsePolicy
    {
        return $this->response->policyAttachments()->create(['policy_id' => Policy::factory()->create()->id, 'description' => $description]);
    }

    private function add(string $repeater, string $name): Model
    {
        return $repeater === 'attachments' ? $this->attach($name) : $this->attachPolicy($name);
    }

    private function editPage(): Testable
    {
        return Livewire::actingAs($this->requestee)->test(EditDataRequestResponse::class, ['record' => $this->response->getRouteKey()])->assertOk();
    }

    /**
     * @param  list<string>  $expected
     */
    private function assertEvidence(array $expected, string $repeater = 'attachments'): void
    {
        $this->assertSame($expected, $this->response->{$repeater}()->orderBy('id')->pluck('description')->all());
    }

    private function assertPageShowsWhatIsStored(Testable $page, string $repeater = 'attachments'): void
    {
        $stored = $this->response->{$repeater}()->orderBy('id')->pluck('id')->map(fn (int $id): string => "record-{$id}")->all();

        $this->assertEqualsCanonicalizing($stored, array_keys($page->get("data.{$repeater}")));
        $this->assertEqualsCanonicalizing($stored, $page->get('shownRecords')["data.{$repeater}"]);
    }

    #[Test]
    #[TestWith(['attachments', true])]
    #[TestWith(['attachments', false])]
    #[TestWith(['policyAttachments', true])]
    #[TestWith(['policyAttachments', false])]
    public function a_save_keeps_evidence_that_was_added_after_the_page_was_opened(string $repeater, bool $hasOwn): void
    {
        $hasOwn && $this->add($repeater, 'Own');
        $page = $this->editPage();
        $this->add($repeater, 'Theirs');

        $page->call('save', false)->assertHasNoErrors();

        $this->assertEvidence($hasOwn ? ['Own', 'Theirs'] : ['Theirs'], $repeater);
        $this->assertPageShowsWhatIsStored($page, $repeater);

        // The page shows the other record now, so it can be removed.
        $page->set("data.{$repeater}", [])->call('save', false)->assertHasNoErrors();
        $this->assertEvidence([], $repeater);
    }

    #[Test]
    #[TestWith(['attachments'])]
    #[TestWith(['policyAttachments'])]
    public function a_save_deletes_only_what_was_removed_on_the_page(string $repeater): void
    {
        $removed = $this->add($repeater, 'Removed');
        $this->add($repeater, 'Kept');
        $page = $this->editPage();
        $this->add($repeater, 'Theirs');

        $page->callAction(TestAction::make('delete')->schemaComponent($repeater)->arguments(['item' => "record-{$removed->getKey()}"]))
            ->call('save', false)
            ->assertHasNoErrors();

        $this->assertEvidence(['Kept', 'Theirs'], $repeater);
        $this->assertPageShowsWhatIsStored($page, $repeater);
    }

    #[Test]
    public function submitting_keeps_evidence_that_was_added_after_the_page_was_opened(): void
    {
        $page = $this->editPage();
        $this->attach('Theirs');

        $page->fillForm(['response' => '<p>Done.</p>'])
            ->callAction(TestAction::make('submit')->schemaComponent('form-actions', schema: 'content'))
            ->assertHasNoErrors();

        $this->assertSame(ResponseStatus::RESPONDED, $this->response->fresh()->status);
        $this->assertEvidence(['Theirs']);
    }

    #[Test]
    public function a_file_is_added_and_removed_in_saves_of_the_same_page(): void
    {
        $page = $this->editPage()
            ->set('data.attachments.new', ['description' => 'Mine', 'file_path' => []])
            ->set('data.attachments.new.file_path', [UploadedFile::fake()->create('mine.pdf', 10, 'application/pdf')])
            ->call('save', false)
            ->assertHasNoErrors();
        $this->assertEvidence(['Mine']);
        $this->assertPageShowsWhatIsStored($page);
        $mine = $this->response->attachments()->sole();
        $this->assertSame([$this->response->dataRequest->audit_id, $this->requestee->id], [$mine->audit_id, $mine->uploaded_by]);

        $page->call('save', false)->assertHasNoErrors();
        $this->assertEvidence(['Mine']);
        $this->assertTrue($mine->is($this->response->attachments()->sole()));

        $this->attach('Theirs');
        $page->set('data.attachments', [])->call('save', false)->assertHasNoErrors();
        $this->assertEvidence(['Theirs']);
        $this->assertPageShowsWhatIsStored($page);
    }

    #[Test]
    #[TestWith(['attachments'])]
    #[TestWith(['policyAttachments'])]
    public function a_save_does_not_bring_back_evidence_that_someone_else_removed(string $repeater): void
    {
        $removed = $this->add($repeater, 'Removed');
        $kept = $this->add($repeater, 'Kept');
        $page = $this->editPage();
        $removed->delete();

        $page->set("data.{$repeater}.record-{$removed->getKey()}.description", 'Changed on the old page')
            ->set("data.{$repeater}.record-{$kept->getKey()}.description", 'Changed')
            ->set('data.response', '<p>New text</p>')
            ->call('save', false)
            ->assertHasNoErrors();

        $this->assertEvidence(['Changed'], $repeater);
        $this->assertSame('<p>New text</p>', $this->response->fresh()->response);
        $this->assertPageShowsWhatIsStored($page, $repeater);
    }

    #[Test]
    public function submitting_does_not_bring_back_evidence_that_someone_else_removed(): void
    {
        $removed = $this->attach('Removed');
        $page = $this->editPage();
        $removed->delete();

        $page->fillForm(['response' => '<p>Done.</p>'])
            ->callAction(TestAction::make('submit')->schemaComponent('form-actions', schema: 'content'))
            ->assertHasNoErrors();

        $this->assertSame(ResponseStatus::RESPONDED, $this->response->fresh()->status);
        $this->assertEvidence([]);
    }

    #[Test]
    public function a_save_without_changes_keeps_an_acceptance_of_evidence_the_page_does_not_show(): void
    {
        $this->attach('Own');
        $page = $this->editPage();
        $this->attach('Theirs');
        $this->response->fresh()->update(['status' => ResponseStatus::ACCEPTED]);

        $page->call('save', false)->assertHasNoErrors();

        $this->assertEvidence(['Own', 'Theirs']);
        $this->assertSame(ResponseStatus::ACCEPTED, $this->response->fresh()->status);
    }

    #[Test]
    public function a_forged_item_does_not_reach_the_evidence_of_another_response(): void
    {
        $other = DataRequestResponse::factory()->create();
        $foreign = $this->attach('Foreign', $other);
        $before = $foreign->fresh()->getAttributes();
        $own = $this->attach('Own');

        $page = $this->editPage()
            ->set("data.attachments.record-{$foreign->id}", ['description' => 'Forged', 'file_path' => [$foreign->file_path]])
            ->call('save', false);
        $this->assertStringNotContainsString($foreign->file_path, json_encode($page->get('data')));

        // Leaving it out again does not delete it either.
        $page->set('data.attachments', [])->call('save', false)->assertHasNoErrors();

        $this->assertEquals($before, $foreign->fresh()->getAttributes());
        $this->assertNull($own->fresh());
        $this->assertEvidence([]);
    }

    /**
     * Open a page as an older version sent it to the browser, without the list of shown records.
     *
     * @param  Closure(): Testable  $open
     */
    private function openedBeforeTheUpgrade(Closure $open): Testable
    {
        $stop = on('dehydrate', function (Component $component): void {
            $component->shownRecords = [];
        });
        $page = $open();
        $stop();
        $this->assertSame([], $page->get('shownRecords'));

        return $page;
    }

    #[Test]
    #[TestWith(['attachments'])]
    #[TestWith(['policyAttachments'])]
    public function a_page_from_before_the_upgrade_leaves_all_evidence_as_it_is(string $repeater): void
    {
        $own = $this->add($repeater, 'Own');
        $removed = $this->add($repeater, 'Removed');
        $page = $this->openedBeforeTheUpgrade(fn (): Testable => $this->editPage());
        $theirs = $this->add($repeater, 'Theirs');
        $removed->delete();
        $before = [$own->fresh()->getAttributes(), $theirs->fresh()->getAttributes()];

        $page->set("data.{$repeater}.record-{$own->getKey()}.description", 'Changed')
            ->set('data.response', '<p>New text</p>')
            ->call('save', false)
            ->assertHasNoErrors();

        $this->assertSame('<p>New text</p>', $this->response->fresh()->response);
        $this->assertEvidence(['Own', 'Theirs'], $repeater);
        $this->assertEquals($before, [$own->fresh()->getAttributes(), $theirs->fresh()->getAttributes()]);
        $this->assertPageShowsWhatIsStored($page, $repeater);

        // The page shows all of it now.
        $page->set("data.{$repeater}", [])->call('save', false)->assertHasNoErrors();
        $this->assertEvidence([], $repeater);
    }

    #[Test]
    public function a_save_that_fails_later_keeps_the_removed_evidence_and_its_file(): void
    {
        $attachment = $this->attach('Own');
        $page = $this->editPage()->set('data.attachments', [])->set('data.response', '<p>New text</p>');
        $fails = true;
        DataRequestResponse::updating(function () use (&$fails): void {
            throw_if($fails, new RuntimeException('The save failed.'));
        });

        $this->assertThrows(fn () => $page->call('save', false), RuntimeException::class, 'The save failed.');

        $this->assertEvidence(['Own']);
        Storage::disk('private')->assertExists($attachment->file_path);

        $fails = false;
        $this->editPage()->set('data.attachments', [])->set('data.response', '<p>New text</p>')->call('save', false)->assertHasNoErrors();

        $this->assertEvidence([]);
        $this->assertSame('<p>New text</p>', $this->response->fresh()->response);
        Storage::disk('private')->assertMissing($attachment->file_path);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function a_policy_that_is_attached_already_is_not_attached_again(bool $onThePage): void
    {
        $policy = Policy::factory()->create();
        $page = $this->editPage();
        $onThePage || $this->response->policyAttachments()->create(['policy_id' => $policy->id, 'description' => 'First']);

        $page->set('data.policyAttachments', [
            ...($onThePage ? ['a' => ['policy_id' => $policy->id, 'description' => 'First']] : []),
            'b' => ['policy_id' => $policy->id, 'description' => 'Again'],
            'c' => ['policy_id' => Policy::factory()->create()->id, 'description' => 'Another'],
        ])->set('data.response', '<p>New text</p>')->call('save', false)->assertHasNoErrors();

        $this->assertEvidence(['First', 'Another'], 'policyAttachments');
        $this->assertSame('<p>New text</p>', $this->response->fresh()->response);
        $this->assertPageShowsWhatIsStored($page, 'policyAttachments');
    }

    #[Test]
    public function an_item_does_not_change_to_a_policy_that_is_attached_already(): void
    {
        $own = $this->add('policyAttachments', 'Own');
        $page = $this->editPage();
        $theirs = $this->add('policyAttachments', 'Theirs');

        $page->set("data.policyAttachments.record-{$own->getKey()}.policy_id", $theirs->policy_id)
            ->set('data.response', '<p>New text</p>')
            ->call('save', false)
            ->assertHasNoErrors();

        $this->assertSame($own->policy_id, $own->fresh()->policy_id);
        $this->assertEvidence(['Own', 'Theirs'], 'policyAttachments');
        $this->assertSame('<p>New text</p>', $this->response->fresh()->response);
        $this->assertPageShowsWhatIsStored($page, 'policyAttachments');

        $free = Policy::factory()->create();
        $page->set("data.policyAttachments.record-{$own->getKey()}.policy_id", $free->id)->call('save', false)->assertHasNoErrors();
        $this->assertSame($free->id, $own->fresh()->policy_id);
    }

    #[Test]
    public function the_browser_cannot_change_the_list_of_shown_records(): void
    {
        $page = $this->editPage();
        $theirs = $this->attach('Theirs');

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $page->set('shownRecords', ['data.attachments' => ["record-{$theirs->id}"]]);
    }

    /**
     * @param  class-string<EditSurveyTemplate|EditChecklistTemplate>  $page
     */
    #[Test]
    #[TestWith([EditSurveyTemplate::class, SurveyType::VENDOR_ASSESSMENT])]
    #[TestWith([EditChecklistTemplate::class, SurveyType::INTERNAL_CHECKLIST])]
    public function a_stale_template_page_keeps_the_questions_of_other_people(string $page, SurveyType $type): void
    {
        $editor = $this->templateUser('Update', $type);
        $template = SurveyTemplate::create(['title' => 'Template', 'status' => SurveyTemplateStatus::DRAFT, 'type' => $type, 'created_by_id' => $editor->id]);
        $add = fn (string $text, int $order): SurveyQuestion => $template->questions()->create(['question_text' => $text, 'question_type' => QuestionType::TEXT, 'sort_order' => $order]);
        [$first, $removedHere, $removedThere] = [$add('First', 1), $add('Removed here', 2), $add('Removed there', 3)];

        $livewire = Livewire::actingAs($editor)->test($page, ['record' => $template->getRouteKey()])->assertOk();
        $theirs = $add('Theirs', 2);
        $removedThere->delete();

        $items = $livewire->get('data.questions');
        $new = [...$items["record-{$first->id}"], 'question_text' => 'New'];
        unset($items["record-{$removedHere->id}"]);
        $livewire->set('data.questions', ['new' => $new, ...$items])->call('save', false)->assertHasNoErrors();

        // Questions the page did not show come after the ones it put in order.
        $order = fn (): array => $template->questions()->get()->pluck('sort_order', 'question_text')->all();
        $this->assertSame(['New' => 1, 'First' => 2, 'Theirs' => 3], $order());

        $livewire->call('save', false)->assertHasNoErrors();
        $this->assertSame(['New' => 1, 'First' => 2, 'Theirs' => 3], $order());

        $items = $livewire->get('data.questions');
        unset($items["record-{$theirs->id}"]);
        $livewire->set('data.questions', $items)->call('save', false)->assertHasNoErrors();
        $this->assertSame(['New' => 1, 'First' => 2], $order());
    }

    /**
     * @param  class-string<EditSurveyTemplate|EditChecklistTemplate>  $page
     */
    #[Test]
    #[TestWith([EditSurveyTemplate::class, SurveyType::VENDOR_ASSESSMENT])]
    #[TestWith([EditChecklistTemplate::class, SurveyType::INTERNAL_CHECKLIST])]
    public function a_template_page_loses_no_questions_when_it_is_old_or_its_save_fails(string $page, SurveyType $type): void
    {
        $editor = $this->templateUser('Update', $type);
        $template = SurveyTemplate::create(['title' => 'Template', 'status' => SurveyTemplateStatus::DRAFT, 'type' => $type, 'created_by_id' => $editor->id]);
        $add = fn (string $text, int $order): SurveyQuestion => $template->questions()->create(['question_text' => $text, 'question_type' => QuestionType::TEXT, 'sort_order' => $order]);
        $questions = fn (): array => $template->questions()->toBase()->get()->all();
        $open = fn (): Testable => Livewire::actingAs($editor)->test($page, ['record' => $template->getRouteKey()])->assertOk();
        $add('First', 1);

        $livewire = $this->openedBeforeTheUpgrade($open);
        $add('Theirs', 2);
        $before = $questions();
        $livewire->set('data.title', 'Renamed')->call('save', false)->assertHasNoErrors();
        $this->assertSame('Renamed', $template->fresh()->title);
        $this->assertEquals($before, $questions());

        SurveyTemplate::updating(fn () => throw new RuntimeException('The save failed.'));
        $livewire = $open()->set('data.questions', [])->set('data.title', 'Renamed again');
        $this->assertThrows(fn () => $livewire->call('save', false), RuntimeException::class, 'The save failed.');
        $this->assertEquals($before, $questions());
    }

    /**
     * @param  class-string<CreateSurveyTemplate|CreateChecklistTemplate>  $page
     */
    #[Test]
    #[TestWith([CreateSurveyTemplate::class, SurveyType::VENDOR_ASSESSMENT])]
    #[TestWith([CreateChecklistTemplate::class, SurveyType::INTERNAL_CHECKLIST])]
    public function a_template_is_created_with_its_questions(string $page, SurveyType $type): void
    {
        $this->actingAs($this->templateUser('Create', $type));
        $item = ['question_type' => QuestionType::TEXT->value, 'is_required' => true, 'allow_comments' => true, 'risk_weight' => 0, 'risk_impact' => RiskImpact::NEUTRAL->value];

        Livewire::test($page)
            ->fillForm(['title' => 'Template'])
            ->set('data.questions', [
                'a' => [...$item, 'question_text' => 'First'],
                'b' => [...$item, 'question_text' => 'Second'],
            ])
            ->call('create')
            ->assertHasNoErrors();

        $this->assertSame(['First' => 1, 'Second' => 2], SurveyTemplate::sole()->questions()->pluck('sort_order', 'question_text')->all());
    }

    private function templateUser(string $verb, SurveyType $type): User
    {
        $entity = $type === SurveyType::INTERNAL_CHECKLIST ? 'ChecklistTemplates' : 'SurveyTemplates';
        $user = User::factory()->create();
        $user->givePermissionTo("List {$entity}", "Read {$entity}", "{$verb} {$entity}");

        return $user;
    }
}
