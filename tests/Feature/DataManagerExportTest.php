<?php

namespace Tests\Feature;

use App\Enums\AccessRequestStatus;
use App\Enums\SurveyType;
use App\Enums\VendorDocumentStatus;
use App\Enums\VendorDocumentType;
use App\Filament\Resources\SurveyResource\Pages\EditSurvey;
use App\Models\Audit;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\PolicyException;
use App\Models\Risk;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\TrustCenterAccessRequest;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use Database\Seeders\ChecklistPermissionSeeder;
use Database\Seeders\PolicyExceptionPermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use League\Csv\Reader;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\DataManager\Database\Seeders\DataManagerPermissionSeeder;
use Modules\DataManager\Filament\Admin\Pages\Export;
use Modules\DataManager\Filament\Admin\Pages\Import;
use Modules\DataManager\Services\EntityRegistry;
use Modules\DataManager\Services\ExportAccess;
use Modules\DataManager\Services\ExportService;
use Modules\DataManager\Services\SchemaInspector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An export contains what its user can already list and read, and nothing else.
 */
class DataManagerExportTest extends TestCase
{
    use RefreshDatabase;

    private const CHECKLISTS = ['List Checklists', 'Read Checklists'];

    private const CHECKLIST_TEMPLATES = ['List ChecklistTemplates', 'Read ChecklistTemplates'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /**
     * Each entity with the list and read permission that decides about it.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function entities(): array
    {
        $entities = [
            'surveys' => 'Surveys',
            'survey_templates' => 'SurveyTemplates',
            // Neither has a policy: the template and the policy they belong to decide.
            'survey_questions' => 'SurveyTemplates',
            'policy_exceptions' => 'Policies',
            // Its policy asks for the permissions on surveys.
            'vendor_documents' => 'Surveys',
            'policies' => 'Policies',
            'standards' => 'Standards',
            'controls' => 'Controls',
            'implementations' => 'Implementations',
            'audits' => 'Audits',
            'audit_items' => 'AuditItems',
            'risks' => 'Risks',
            'programs' => 'Programs',
            'vendors' => 'Vendors',
            'applications' => 'Applications',
            'assets' => 'Assets',
            'data_requests' => 'DataRequests',
            'file_attachments' => 'FileAttachments',
        ];

        return collect($entities)
            ->map(fn (string $permission, string $entity): array => [$entity, "List {$permission}", "Read {$permission}"])
            ->all();
    }

    #[Test]
    #[DataProvider('entities')]
    public function an_entity_needs_the_list_and_the_read_permission(string $entity, string $list, string $read): void
    {
        self::records();

        foreach ([[], [$list], [$read]] as $permissions) {
            $user = $this->actingWith(['Export Data', ...$permissions]);
            $page = $this->page();
            $this->assertNotContains($entity, $this->offeredEntities($page));

            // The browser can still ask for it.
            $page->set('entity_type', $entity);
            $page->assertSet('record_count', null);
            $page->assertDontSee('records available for export');
            $this->assertSame([], $this->optionsOf($page, 'selected_fields'));
            $this->assertSame([], $this->optionsOf($page, 'selected_relationships'));
            $page->set('selected_fields', ['id'])->call('save');
            $page->assertHasErrors('entity_type');
            $page->assertNoFileDownloaded();

            $service = app(ExportService::class);
            $this->assertRefused(fn () => $service->export($user, $entity, ['id']));
            $this->assertRefused(fn () => $service->getRecordCount($user, $entity));
        }

        $user = $this->actingWith(['Export Data', $list, $read]);
        $this->assertContains($entity, $this->offeredEntities($this->page()));
        $this->assertStringStartsWith('id', app(ExportService::class)->export($user, $entity, ['id']));

        // Only somebody who may export gets a file.
        $user = $this->actingWith([$list, $read]);
        Livewire::test(Export::class)->assertForbidden();
        $this->assertRefused(fn () => app(ExportService::class)->export($user, $entity, ['id']));
    }

    #[Test]
    public function every_registered_entity_has_a_rule(): void
    {
        $registered = app(EntityRegistry::class)->keys();

        // A new entity needs a policy, or the model that covers it in EntityRegistry, and its permissions above.
        $this->assertEqualsCanonicalizing($registered, array_keys(self::entities()));
        $this->assertSame([], app(ExportAccess::class)->entityKeys($this->actingWith(['Export Data'])));
        $this->assertSame($registered, app(ExportAccess::class)->entityKeys($this->superAdmin()));
    }

    #[Test]
    public function an_entity_without_a_rule_is_exported_by_nobody(): void
    {
        $registry = app(EntityRegistry::class);
        $registry->register('unruled', DataManagerExportTestModel::class, 'Core GRC');

        $this->assertNotContains('unruled', app(ExportAccess::class)->entityKeys($this->superAdmin()));
        $this->assertRefused(fn () => app(ExportService::class)->export($this->superAdmin(), 'unruled', ['id']));
        $this->assertRefused(fn () => app(ExportService::class)->export($this->superAdmin(), 'unknown', ['id']));
    }

    #[Test]
    public function an_export_without_a_user_is_refused(): void
    {
        $this->assertRefused(fn () => app(ExportService::class)->export(null, 'risks', ['id']));
        $this->assertRefused(fn () => app(ExportService::class)->getRecordCount(null, 'risks'));
        $this->assertSame([], app(ExportAccess::class)->relationships(null, 'risks'));
    }

    #[Test]
    public function the_seeded_regular_user_exports_what_the_role_can_read(): void
    {
        $this->seed([RolePermissionSeeder::class, PolicyExceptionPermissionSeeder::class, ChecklistPermissionSeeder::class, DataManagerPermissionSeeder::class]);
        self::records();
        $user = User::factory()->create()->assignRole('Regular User');
        $this->actingAs($user);
        $this->assertTrue($user->can('Export Data'));

        $page = $this->page();
        $offered = $this->offeredEntities($page);
        $this->assertContains('risks', $offered);
        $this->assertSame([], array_intersect(['surveys', 'survey_templates', 'survey_questions', 'vendor_documents'], $offered));

        $page->set('entity_type', 'surveys')->assertSet('record_count', null);
        $page->set('selected_fields', ['id', 'respondent_email'])->call('save');
        $page->assertHasErrors('entity_type');
        $page->assertNoFileDownloaded();

        $risk = Risk::factory()->create(['name' => 'Readable']);
        $rows = $this->download('risks', ['id', 'name'], count: Risk::count());
        $this->assertContains(['id' => (string) $risk->id, 'name' => 'Readable'], $rows);
    }

    #[Test]
    public function a_super_admin_exports_everything(): void
    {
        $records = self::records();
        $this->actingAs($this->superAdmin());

        $ids = fn (array $rows): array => array_map(intval(...), array_column($rows, 'id'));
        $this->assertSame([$records['survey']->id, $records['checklist']->id], $ids($this->download('surveys', ['id'], count: 2)));
        $this->assertContains($records['checklistTemplate']->id, $ids($this->download('survey_templates', ['id'])));
        $this->assertContains($records['checklistQuestion']->id, $ids($this->download('survey_questions', ['id'])));
    }

    #[Test]
    public function checklists_are_exported_with_their_own_permissions(): void
    {
        ['survey' => $survey, 'checklist' => $checklist] = self::records();
        $permissions = ['Export Data', 'List Surveys', 'Read Surveys'];

        foreach ([[], ['List Checklists'], ['Read Checklists'], self::CHECKLIST_TEMPLATES] as $others) {
            $this->actingWith([...$permissions, ...$others]);
            $this->assertSame([
                ['id' => (string) $survey->id, 'title' => 'Vendor review', 'respondent_email' => 'respondent@example.com'],
            ], $this->download('surveys', ['id', 'title', 'respondent_email'], count: 1));
        }

        $this->actingWith([...$permissions, ...self::CHECKLISTS]);
        $this->assertSame(
            [(string) $survey->id, (string) $checklist->id],
            array_column($this->download('surveys', ['id'], count: 2), 'id')
        );
    }

    #[Test]
    public function checklist_templates_and_their_questions_are_exported_with_their_own_permissions(): void
    {
        $records = self::records();
        $entities = [
            'survey_templates' => [$records['template'], $records['checklistTemplate']],
            'survey_questions' => [$records['question'], $records['checklistQuestion']],
        ];
        $permissions = ['Export Data', 'List SurveyTemplates', 'Read SurveyTemplates'];

        foreach ($entities as $entity => [$forSurveys, $forChecklists]) {
            $model = $forSurveys::class;
            $all = $model::count();
            $hidden = $entity === 'survey_templates' ? 1 : 2;

            foreach ([[], ['List ChecklistTemplates'], ['Read ChecklistTemplates'], self::CHECKLISTS] as $others) {
                $this->actingWith([...$permissions, ...$others]);
                $ids = array_column($this->download($entity, ['id'], count: $all - $hidden), 'id');
                $this->assertContains((string) $forSurveys->id, $ids);
                $this->assertNotContains((string) $forChecklists->id, $ids);
                $this->assertCount($all - $hidden, $ids);
            }

            $this->actingWith([...$permissions, ...self::CHECKLIST_TEMPLATES]);
            $ids = array_column($this->download($entity, ['id'], count: $all), 'id');
            $this->assertContains((string) $forChecklists->id, $ids);
            $this->assertCount($all, $ids);
        }
    }

    #[Test]
    public function a_record_its_policy_refuses_is_left_out(): void
    {
        [$allowed, $refused] = Risk::factory()->count(2)->create();
        Gate::policy(Risk::class, DataManagerExportTestPolicy::class);
        DataManagerExportTestPolicy::$refusedId = $refused->id;

        $this->actingWith(['Export Data']);

        $this->assertSame([['id' => (string) $allowed->id]], $this->download('risks', ['id']));
    }

    #[Test]
    public function the_token_of_a_survey_is_not_exported(): void
    {
        ['survey' => $survey] = self::records();
        $user = $this->actingWith(['Export Data', 'List Surveys', 'Read Surveys']);

        $page = $this->page()->set('entity_type', 'surveys');
        $this->assertArrayHasKey('respondent_email', $this->optionsOf($page, 'selected_fields'));
        $this->assertArrayNotHasKey('access_token', $this->optionsOf($page, 'selected_fields'));
        $page->set('selected_fields', ['id', 'access_token'])->call('save');
        $page->assertHasErrors('selected_fields.1');
        $page->assertNoFileDownloaded();

        $this->assertRefused(fn () => app(ExportService::class)->export($user, 'surveys', ['id', 'access_token']), InvalidArgumentException::class);
        $all = array_keys(app(SchemaInspector::class)->getExportableFields(Survey::class, true));
        $this->assertStringNotContainsString($survey->access_token, app(ExportService::class)->export($user, 'surveys', $all));
    }

    #[Test]
    public function no_entity_offers_a_credential(): void
    {
        $inspector = app(SchemaInspector::class);
        $found = [];

        foreach (app(EntityRegistry::class)->all() as $entity => ['model' => $model]) {
            $columns = array_keys([...$inspector->getExportableFields($model, true), ...$inspector->getImportableFields($model)]);

            foreach (preg_grep('/token|secret|password|credential|_key$/', $columns) as $column) {
                $found[] = "{$entity}.{$column}";
            }
        }

        // The licence of a product somebody bought, which opens nothing here.
        $this->assertSame(['assets.license_key'], $found);
    }

    #[Test]
    public function an_import_does_not_offer_the_token(): void
    {
        $this->actingWith(['Import Data', 'Update Surveys']);

        $page = Livewire::test(Import::class);
        $page->assertOk();
        $page->set('entity_type', 'surveys');
        $this->assertArrayHasKey('respondent_email', $page->get('db_fields'));
        $this->assertArrayNotHasKey('access_token', $page->get('db_fields'));

        $template = base64_decode($page->call('downloadTemplate')->effects['download']['content']);
        $this->assertStringContainsString('respondent_email', $template);
        $this->assertStringNotContainsString('access_token', $template);
    }

    #[Test]
    public function related_ids_need_permission_to_list_the_related_records(): void
    {
        $risk = Risk::factory()->create();
        $implementation = Implementation::factory()->create();
        $risk->implementations()->attach($implementation);
        $permissions = ['Export Data', 'List Risks', 'Read Risks'];

        $user = $this->actingWith($permissions);
        $page = $this->page()->set('entity_type', 'risks');
        $this->assertSame([], $this->optionsOf($page, 'selected_relationships'));
        $page->set('selected_fields', ['id'])->set('selected_relationships', ['implementations'])->call('save');
        $page->assertHasErrors('selected_relationships.0');
        $page->assertNoFileDownloaded();
        $this->assertRefused(fn () => app(ExportService::class)->export($user, 'risks', ['id'], ['implementations']), InvalidArgumentException::class);

        // Nor do they come with an entity the user may not export.
        $user = $this->actingWith(['Export Data', 'List Implementations']);
        $this->assertSame([], app(ExportAccess::class)->relationships($user, 'risks'));
        $this->assertSame([], $this->optionsOf($this->page()->set('entity_type', 'risks'), 'selected_relationships'));

        $this->actingWith([...$permissions, 'List Implementations']);
        $this->assertSame(
            [['id' => (string) $risk->id, 'implementations_ids' => (string) $implementation->id]],
            $this->download('risks', ['id'], ['implementations'])
        );
    }

    #[Test]
    public function the_members_of_an_audit_need_permission_to_list_users(): void
    {
        $audit = Audit::factory()->create();
        $member = User::factory()->create();
        $audit->members()->attach($member);
        $permissions = ['Export Data', 'List Audits', 'Read Audits'];

        $this->actingWith($permissions);
        $this->assertSame([], $this->optionsOf($this->page()->set('entity_type', 'audits'), 'selected_relationships'));

        $this->actingWith([...$permissions, 'Manage Users']);
        $this->assertSame(
            [['id' => (string) $audit->id, 'members_ids' => (string) $member->id]],
            $this->download('audits', ['id'], ['members'])
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function forgedRelationships(): array
    {
        return [
            'another kind of relation' => ['surveys', 'createdBy'],
            'nested' => ['risks', 'implementations.controls'],
            'a method that is no relation' => ['risks', 'delete'],
            'unknown' => ['risks', 'nothing'],
        ];
    }

    #[Test]
    #[DataProvider('forgedRelationships')]
    public function a_relationship_that_is_not_offered_is_refused(string $entity, string $relationship): void
    {
        self::records();
        $risk = Risk::factory()->create();
        $user = $this->actingWith([
            'Export Data', 'Manage Users', 'List Surveys', 'Read Surveys', 'List Risks', 'Read Risks', 'List Implementations', 'List Controls',
        ]);

        $page = $this->page()->set('entity_type', $entity);
        $page->set('selected_fields', ['id'])->set('selected_relationships', [$relationship])->call('save');
        $page->assertHasErrors('selected_relationships.0');
        $page->assertNoFileDownloaded();

        $this->assertRefused(fn () => app(ExportService::class)->export($user, $entity, ['id'], [$relationship]), InvalidArgumentException::class);
        $this->assertModelExists($risk);
    }

    #[Test]
    public function the_token_is_not_part_of_a_serialized_record(): void
    {
        ['survey' => $survey, 'checklist' => $checklist] = self::records();
        $request = TrustCenterAccessRequest::create([
            'requester_name' => 'Somebody', 'requester_email' => 'somebody@example.com', 'requester_company' => 'Company',
            'nda_agreed' => true, 'status' => AccessRequestStatus::PENDING,
        ]);
        $request->approve(User::factory()->create());

        foreach ([$survey, $checklist, $request] as $record) {
            $this->assertNotEmpty($record->fresh()->access_token);
            $this->assertArrayNotHasKey('access_token', $record->fresh()->toArray());
        }

        $user = $this->actingWith([...self::CHECKLISTS, 'Update Checklists', 'List Surveys', 'Read Surveys', 'Update Surveys']);
        $api = $user->createToken('test')->plainTextToken;

        foreach (['/api/checklists', "/api/checklists/{$checklist->id}"] as $url) {
            $response = $this->withToken($api)->getJson($url)->assertOk();
            $this->assertStringContainsString('Weekly check', $response->content());
            $this->assertStringNotContainsString('access_token', $response->content());
            $this->assertStringNotContainsString($checklist->access_token, $response->content());
        }

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $page = Livewire::test(EditSurvey::class, ['record' => $survey->id]);
        $page->assertOk();
        $this->assertStringNotContainsString($survey->access_token, json_encode($page->snapshot, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function the_migration_replaces_the_tokens_of_surveys(): void
    {
        ['survey' => $survey, 'checklist' => $trashed] = self::records();
        $without = self::survey($survey->template, SurveyType::VENDOR_ASSESSMENT, 'Without');
        $trashed->delete();
        DB::table('surveys')->update(['updated_at' => '2026-01-02 03:04:05']);
        DB::table('surveys')->where('id', $without->id)->update(['access_token' => null]);
        $before = DB::table('surveys')->orderBy('id')->get()->keyBy('id');

        (require database_path('migrations/2026_12_30_000300_replace_survey_access_tokens.php'))->up();

        $after = DB::table('surveys')->orderBy('id')->get()->keyBy('id');
        $this->assertCount(3, $after);

        foreach ($after as $id => $row) {
            if ($id === $without->id) {
                $this->assertNull($row->access_token);
            } else {
                $this->assertSame(64, strlen($row->access_token));
                $this->assertNotSame($before[$id]->access_token, $row->access_token);
            }

            $this->assertEquals(
                collect((array) $before[$id])->except('access_token'),
                collect((array) $row)->except('access_token')
            );
        }

        $this->assertNotSame($after[$survey->id]->access_token, $after[$trashed->id]->access_token);
        $this->get('/survey/'.$before[$survey->id]->access_token)->assertNotFound();
        $this->get('/survey/'.$after[$survey->id]->access_token)->assertRedirect();
    }

    /**
     * @param  list<string>  $permissions
     */
    private function actingWith(array $permissions): User
    {
        $user = User::factory()->create()->givePermissionTo($permissions);
        $this->actingAs($user);

        return $user;
    }

    private function superAdmin(): User
    {
        $this->seed(RolePermissionSeeder::class);

        return User::factory()->create()->assignRole('Super Admin');
    }

    private function page(): Testable
    {
        $page = Livewire::test(Export::class);
        $page->assertOk();

        return $page;
    }

    /**
     * @return list<string>
     */
    private function offeredEntities(Testable $page): array
    {
        return array_merge(...array_map(array_keys(...), array_values($this->optionsOf($page, 'entity_type'))));
    }

    /**
     * @return array<string, mixed>
     */
    private function optionsOf(Testable $page, string $field): array
    {
        return $page->instance()->getSchema('form')->getFlatFields()[$field]->getOptions();
    }

    /**
     * The rows of the file the page gives for these choices.
     *
     * @param  list<string>  $fields
     * @param  list<string>  $relationships
     * @return list<array<string, string>>
     */
    private function download(string $entity, array $fields, array $relationships = [], ?int $count = null): array
    {
        $page = $this->page();
        $page->set('entity_type', $entity);

        if ($count !== null) {
            $page->assertSet('record_count', $count);
        }

        $page->set('selected_fields', $fields)->set('selected_relationships', $relationships)->call('save');
        $page->assertHasNoErrors();
        $page->assertFileDownloaded();
        $this->assertStringStartsWith("{$entity}_export_", $page->effects['download']['name']);
        $csv = base64_decode($page->effects['download']['content']);

        return array_values(iterator_to_array(Reader::createFromString($csv)->setHeaderOffset(0)->getRecords()));
    }

    /**
     * @param  class-string<\Throwable>  $exception
     */
    private function assertRefused(callable $export, string $exception = AuthorizationException::class): void
    {
        try {
            $export();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exception, $e);

            return;
        }

        $this->fail('The export was not refused.');
    }

    /**
     * A survey and a checklist, each with a template and questions, and a record that belongs to a
     * vendor and to a policy.
     *
     * @return array<string, Model>
     */
    private static function records(): array
    {
        $template = self::template(SurveyType::VENDOR_ASSESSMENT);
        $checklistTemplate = self::template(SurveyType::INTERNAL_CHECKLIST);
        $question = fn (SurveyTemplate $template): Model => $template->questions()->create(['question_text' => 'Is it?', 'question_type' => 'text']);
        $survey = self::survey($template, SurveyType::VENDOR_ASSESSMENT, 'Vendor review');

        VendorDocument::create([
            'vendor_id' => $survey->vendor_id, 'document_type' => VendorDocumentType::OTHER, 'name' => 'SOC 2',
            'file_path' => 'vendor-documents/soc2.pdf', 'file_name' => 'soc2.pdf', 'status' => VendorDocumentStatus::PENDING,
        ]);
        PolicyException::factory()->create(['policy_id' => Policy::factory()->create()->id]);

        $trashed = self::template(SurveyType::INTERNAL_CHECKLIST);
        $question($trashed);
        $trashed->delete();

        return [
            'survey' => $survey,
            'checklist' => self::survey($checklistTemplate, SurveyType::INTERNAL_CHECKLIST, 'Weekly check'),
            'template' => $template,
            'checklistTemplate' => $checklistTemplate,
            'question' => $question($template),
            'checklistQuestion' => $question($checklistTemplate),
        ];
    }

    private static function template(SurveyType $type): SurveyTemplate
    {
        return SurveyTemplate::create([
            'title' => 'Template', 'status' => 'active', 'type' => $type, 'created_by_id' => User::factory()->create()->id,
        ]);
    }

    private static function survey(SurveyTemplate $template, SurveyType $type, string $title): Survey
    {
        return Survey::create([
            'survey_template_id' => $template->id,
            'title' => $title,
            'type' => $type,
            'vendor_id' => Vendor::factory()->create()->id,
            'respondent_email' => 'respondent@example.com',
            'created_by_id' => User::factory()->create()->id,
        ]);
    }
}

class DataManagerExportTestModel extends Model
{
    protected $table = 'risks';
}

class DataManagerExportTestPolicy
{
    public static ?int $refusedId = null;

    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Risk $risk): bool
    {
        return $risk->id !== self::$refusedId;
    }
}
