<?php

namespace Tests\Feature;

use App\Enums\SurveyStatus;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Enums\VendorDocumentStatus;
use App\Enums\VendorDocumentType;
use App\Models\Application;
use App\Models\Asset;
use App\Models\Audit;
use App\Models\Control;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\PolicyException;
use App\Models\Program;
use App\Models\Risk;
use App\Models\Standard;
use App\Models\Survey;
use App\Models\SurveyQuestion;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Services\LockedTemplateImportGuard;
use Closure;
use Database\Seeders\ChecklistPermissionSeeder;
use Database\Seeders\PolicyExceptionPermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use League\Csv\Reader;
use League\Csv\Writer;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\DataManager\Database\Seeders\DataManagerPermissionSeeder;
use Modules\DataManager\Filament\Admin\Pages\Import;
use Modules\DataManager\Services\EntityRegistry;
use Modules\DataManager\Services\ExportService;
use Modules\DataManager\Services\ImportAccess;
use Modules\DataManager\Services\ImportService;
use Modules\DataManager\Services\SchemaInspector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\WorksWithChecklists;
use Tests\TestCase;

/**
 * An import adds and changes what its user can add and change elsewhere, and nothing else.
 */
class DataImportAccessTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithChecklists;

    private const KIND_REFUSED = 'The survey template was not found, or it is not for this type of survey.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /**
     * Each entity with the permissions that let a user import it: one of them is enough.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function entities(): array
    {
        $entities = [
            'surveys' => ['Create Surveys', 'Update Surveys', 'Create Checklists', 'Update Checklists'],
            'survey_templates' => ['Create SurveyTemplates', 'Update SurveyTemplates', 'Create ChecklistTemplates', 'Update ChecklistTemplates'],
            // Neither has a policy: adding one changes the template or the policy it belongs to.
            'survey_questions' => ['Update SurveyTemplates', 'Update ChecklistTemplates'],
            'policy_exceptions' => ['Update Policies'],
            // Its policy asks for the permissions on surveys.
            'vendor_documents' => ['Create Surveys', 'Update Surveys'],
        ];

        foreach ([
            'policies' => 'Policies', 'standards' => 'Standards', 'controls' => 'Controls', 'implementations' => 'Implementations',
            'audits' => 'Audits', 'audit_items' => 'AuditItems', 'risks' => 'Risks', 'programs' => 'Programs', 'vendors' => 'Vendors',
            'applications' => 'Applications', 'assets' => 'Assets', 'data_requests' => 'DataRequests', 'file_attachments' => 'FileAttachments',
        ] as $entity => $name) {
            $entities[$entity] = ["Create {$name}", "Update {$name}"];
        }

        return collect($entities)->map(fn (array $permissions, string $entity): array => [$entity, $permissions])->all();
    }

    /**
     * @param  list<string>  $permissions
     */
    #[Test]
    #[DataProvider('entities')]
    public function an_entity_is_offered_to_whoever_may_add_or_change_its_records(string $entity, array $permissions): void
    {
        // Reading, listing and deleting are not enough, and neither is anything for another entity.
        $others = collect(self::entities())
            ->flatMap(fn (array $other): array => $other[1])
            ->merge(collect($permissions)->flatMap(fn (string $permission): array => array_map(
                fn (string $action): string => str_replace(['Create', 'Update'], $action, $permission), ['List', 'Read', 'Delete'],
            )))
            ->unique()->diff($permissions)->values()->all();
        $this->actingAs($this->userWith('Import Data', ...$others));

        $page = $this->page();
        $this->assertNotContains($entity, $this->offeredEntities($page));

        // The browser can still ask for it.
        $page->set('entity_type', $entity);
        $this->assertSame([], $page->get('db_fields'));

        foreach ($permissions as $permission) {
            $this->actingAs($this->userWith('Import Data', $permission));
            $page = $this->page();
            $this->assertContains($entity, $this->offeredEntities($page));
            $this->assertNotSame([], $page->set('entity_type', $entity)->get('db_fields'));
        }

        // Only somebody who may import gets that far.
        $user = $this->userWith(...$permissions);
        $this->actingAs($user);
        Livewire::test(Import::class)->assertForbidden();
        $this->assertFalse(app(ImportAccess::class)->allows($user, $entity));
    }

    #[Test]
    public function every_registered_entity_has_a_rule(): void
    {
        $registered = app(EntityRegistry::class)->keys();

        $this->assertEqualsCanonicalizing($registered, array_keys(self::entities()));
        $this->assertSame([], app(ImportAccess::class)->entityKeys($this->userWith('Import Data')));
        $this->assertSame([], app(ImportAccess::class)->entityKeys(null));
        $this->assertSame($registered, app(ImportAccess::class)->entityKeys($this->superAdmin()));

        app(EntityRegistry::class)->register('unruled', DataImportAccessTestModel::class, 'Core GRC');
        $this->assertNotContains('unruled', app(ImportAccess::class)->entityKeys($this->superAdmin()));
    }

    /**
     * As on an installation that was there before each of these permissions.
     */
    #[Test]
    public function the_seeded_security_admin_imports_every_entity(): void
    {
        $this->seed([RolePermissionSeeder::class, PolicyExceptionPermissionSeeder::class, ChecklistPermissionSeeder::class, DataManagerPermissionSeeder::class]);
        // The migrations with the permissions for surveys gave them to the role when it existed.
        Role::findByName('Security Admin', 'web')->givePermissionTo(Permission::where('category', 'Surveys')->get());
        $user = User::factory()->create()->assignRole('Security Admin');

        $this->assertSame([], array_diff(app(EntityRegistry::class)->keys(), app(ImportAccess::class)->entityKeys($user)));
    }

    /**
     * The entity, the file and the mapping come from the browser.
     */
    #[Test]
    public function an_entity_that_is_not_offered_is_not_imported(): void
    {
        $this->actingAs($this->userWith('Import Data', 'Create Risks', 'Update Risks', 'List Standards', 'Read Standards'));
        $rows = [self::standardRow('STD-1', 'New')];

        $page = $this->upload('standards', $rows);
        $page->set('column_mapping', array_keys($rows[0]));
        $page->call('save');

        $page->assertNotified('Import failed');
        $page->assertSee('You are not allowed to import this data.');
        $this->assertSame(0, $page->get('import_result')['success_count']);
        $this->assertSame(0, Standard::count());

        // The choice of the page is not used for another entity later on.
        $page = $this->upload('risks', $rows);
        $page->set('entity_type', 'risks')->set('entity_type', 'standards');
        $page->call('save');
        $this->assertSame(0, Standard::count());
    }

    #[Test]
    public function the_service_itself_refuses_an_entity(): void
    {
        // The file is deleted with the object.
        $upload = UploadedFile::fake()->createWithContent('import.csv', $this->csv([self::standardRow('STD-1', 'New')]));
        $file = $upload->getPathname();
        $mapping = array_keys(self::standardRow('STD-1', 'New'));

        // Somebody else is signed in: only the user that is passed counts.
        $this->actingAs($this->superAdmin());

        foreach ([null, $this->userWith('Import Data'), $this->userWith('Create Standards', 'Update Standards')] as $user) {
            foreach (['standards', 'unknown'] as $entity) {
                try {
                    app(ImportService::class)->import($user, $entity, $file, $mapping);
                    $this->fail('The import was not refused.');
                } catch (AuthorizationException $e) {
                    $this->assertSame('You are not allowed to import this data.', $e->getMessage());
                }
            }
        }
        $this->assertSame(0, Standard::count());

        $result = app(ImportService::class)->import($this->userWith('Import Data', 'Create Standards'), 'standards', $file, $mapping);
        $this->assertImported($result->toArray());
        $this->assertSame('New', Standard::sole()->name);
    }

    /**
     * An entity, its name in the messages, a record of it, a text column, the values that make a row a new record,
     * and the permissions to create and to update it.
     *
     * @return array<string, array{string, string, Closure(self): Model, string, array<string, mixed>, string, string}>
     */
    public static function records(): array
    {
        $new = ['code' => 'NEW-1'];

        return [
            'standard' => ['standards', 'standards', fn () => Standard::factory()->create(), 'description', $new, 'Create Standards', 'Update Standards'],
            'control' => ['controls', 'controls', fn () => Control::factory()->create(), 'description', $new, 'Create Controls', 'Update Controls'],
            'implementation' => ['implementations', 'implementations', fn () => Implementation::factory()->create(), 'details', $new, 'Create Implementations', 'Update Implementations'],
            'policy' => ['policies', 'policies', fn () => Policy::factory()->create(), 'purpose', $new, 'Create Policies', 'Update Policies'],
            'audit' => ['audits', 'audits', fn () => Audit::factory()->create(), 'description', [], 'Create Audits', 'Update Audits'],
            'risk' => ['risks', 'risks', fn () => Risk::factory()->create(), 'description', $new, 'Create Risks', 'Update Risks'],
            'program' => ['programs', 'programs', fn () => Program::factory()->create(), 'description', ['name' => 'New'], 'Create Programs', 'Update Programs'],
            'vendor' => ['vendors', 'vendors', fn () => Vendor::factory()->create(), 'description', ['name' => 'New'], 'Create Vendors', 'Update Vendors'],
            'application' => ['applications', 'applications', fn () => Application::factory()->create(), 'description', ['name' => 'New'], 'Create Applications', 'Update Applications'],
            'asset' => ['assets', 'assets', fn () => Asset::factory()->create(['name' => 'Laptop', 'asset_tag' => 'TAG-1', 'serial_number' => 'SN-1']), 'notes', ['name' => 'New', 'asset_tag' => 'NEW-1', 'serial_number' => 'NEW-1'], 'Create Assets', 'Update Assets'],
            'vendor document' => ['vendor_documents', 'vendor documents', fn () => self::document(), 'description', ['name' => 'New', 'file_path' => 'vendor-documents/new.pdf'], 'Create Surveys', 'Update Surveys'],
            'survey' => ['surveys', 'surveys', fn () => self::survey(SurveyType::QUESTIONNAIRE), 'description', [], 'Create Surveys', 'Update Surveys'],
            'checklist' => ['surveys', 'checklists', fn () => self::survey(SurveyType::INTERNAL_CHECKLIST), 'description', [], 'Create Checklists', 'Update Checklists'],
            'survey template' => ['survey_templates', 'survey templates', fn () => self::template(SurveyType::VENDOR_ASSESSMENT), 'description', [], 'Create SurveyTemplates', 'Update SurveyTemplates'],
            'checklist template' => ['survey_templates', 'checklist templates', fn () => self::template(SurveyType::INTERNAL_CHECKLIST), 'description', [], 'Create ChecklistTemplates', 'Update ChecklistTemplates'],
        ];
    }

    /**
     * @param  Closure(self): Model  $make
     * @param  array<string, mixed>  $new
     */
    #[Test]
    #[DataProvider('records')]
    public function a_new_record_takes_the_permission_to_create_it(string $entity, string $name, Closure $make, string $column, array $new, string $create, string $update): void
    {
        $record = $make($this);
        $row = [...$this->exported($entity, $record), 'id' => '', ...$new, $column => 'Imported'];
        $count = $record::query()->count();

        $this->actingAs($this->userWith('Import Data', $update, ...$this->otherKind($create)));
        $this->assertRefused($this->import($entity, [$row]), "You cannot add {$name}.");
        $this->assertSame($count, $record::query()->count());
        $this->assertFalse($record::query()->where($column, 'Imported')->exists());

        $this->actingAs($this->userWith('Import Data', $create));
        $this->assertImported($this->import($entity, [$row]));
        $this->assertSame($count + 1, $record::query()->count());
        $this->assertSame('Imported', $record::query()->latest('id')->firstOrFail()->getAttribute($column));
    }

    /**
     * @param  Closure(self): Model  $make
     * @param  array<string, mixed>  $new
     */
    #[Test]
    #[DataProvider('records')]
    public function a_changed_record_takes_the_permission_to_update_it(string $entity, string $name, Closure $make, string $column, array $new, string $create, string $update): void
    {
        $record = $make($this);
        $before = $record->fresh()->getAttributes();
        $row = [...$this->exported($entity, $record), $column => 'Changed'];

        $this->actingAs($this->userWith('Import Data', $create, ...$this->otherKind($update)));
        $this->assertRefused($this->import($entity, [$row]), "You cannot change {$name}.");
        $this->assertSame($before, $record->fresh()->getAttributes());

        $this->actingAs($this->userWith('Import Data', $update));
        $this->assertImported($this->import($entity, [$row]));
        $this->assertSame('Changed', $record->fresh()->getAttribute($column));
    }

    /**
     * The code, the id and the bin of records the user may not change are not described.
     */
    #[Test]
    public function a_refused_row_does_not_say_what_other_records_have(): void
    {
        $standard = Standard::factory()->create(['code' => 'STD-1']);
        Standard::factory()->count(2)->create(['code' => 'STD-2']);
        $deleted = Standard::factory()->create(['code' => 'STD-3']);
        $deleted->delete();
        $this->actingAs($this->userWith('Import Data', 'Create Standards'));

        foreach ([['STD-9', $standard->id], ['STD-2', null], ['STD-3', $deleted->id]] as [$code, $id]) {
            $this->assertRefused($this->import('standards', [['id' => $id, ...self::standardRow($code, 'After')]]), 'You cannot change standards.');
        }
        $this->assertFalse(Standard::where('name', 'After')->exists());
    }

    /**
     * @return array<string, array{SurveyType, string, string}>
     */
    public static function templates(): array
    {
        return [
            'survey template' => [SurveyType::VENDOR_ASSESSMENT, 'Update SurveyTemplates', 'Update ChecklistTemplates'],
            'checklist template' => [SurveyType::INTERNAL_CHECKLIST, 'Update ChecklistTemplates', 'Update SurveyTemplates'],
        ];
    }

    #[Test]
    #[DataProvider('templates')]
    public function questions_follow_their_template(SurveyType $type, string $permission, string $other): void
    {
        $question = $this->question(self::template($type));
        $before = $question->fresh()->getAttributes();
        $row = [...$this->exported('survey_questions', $question), 'question_text' => 'Changed'];
        $creates = ['Create SurveyTemplates', 'Create ChecklistTemplates'];

        $this->actingAs($this->userWith('Import Data', $other, ...$creates));
        $this->assertRefused($this->import('survey_questions', [$row]), 'You cannot change survey questions');
        $this->assertRefused($this->import('survey_questions', [[...$row, 'id' => '']]), 'You cannot add survey questions');
        $this->assertSame($before, $question->fresh()->getAttributes());
        $this->assertSame(1, SurveyQuestion::count());

        $this->actingAs($this->userWith('Import Data', $permission));
        $this->assertImported($this->import('survey_questions', [$row]));
        $this->assertSame('Changed', $question->fresh()->question_text);
        $this->assertImported($this->import('survey_questions', [[...$row, 'id' => '']]));
        $this->assertSame(2, SurveyQuestion::count());
    }

    #[Test]
    #[TestWith([SurveyType::VENDOR_ASSESSMENT, SurveyType::INTERNAL_CHECKLIST])]
    #[TestWith([SurveyType::INTERNAL_CHECKLIST, SurveyType::VENDOR_ASSESSMENT])]
    public function moving_a_question_takes_both_templates(SurveyType $from, SurveyType $to): void
    {
        $question = $this->question(self::template($from));
        $before = $question->fresh()->getAttributes();
        $target = self::template($to);
        $row = [...$this->exported('survey_questions', $question), 'survey_template_id' => $target->id];

        foreach (['Update SurveyTemplates', 'Update ChecklistTemplates'] as $permission) {
            $this->actingAs($this->userWith('Import Data', $permission));
            $this->assertRefused($this->import('survey_questions', [$row]), 'You cannot change survey questions');
            $this->assertSame($before, $question->fresh()->getAttributes());
        }

        $this->actingAs($this->userWith('Import Data', 'Update SurveyTemplates', 'Update ChecklistTemplates'));
        $this->assertImported($this->import('survey_questions', [$row]));
        $this->assertSame($target->id, $question->fresh()->survey_template_id);
    }

    /**
     * A template that does not exist gets the same answer as one the user may not change.
     */
    #[Test]
    public function a_question_needs_a_template_that_exists(): void
    {
        $question = $this->question(self::template(SurveyType::VENDOR_ASSESSMENT));
        $checklistTemplate = self::template(SurveyType::INTERNAL_CHECKLIST);
        $row = $this->exported('survey_questions', $question);
        $this->actingAs($this->userWith('Import Data', 'Update SurveyTemplates'));

        $answers = [];
        foreach ([4711, $checklistTemplate->id] as $template) {
            $result = $this->import('survey_questions', [[...$row, 'id' => '', 'survey_template_id' => $template]]);
            $answers[] = $result['errors'];
            $this->assertRefused($result, 'You cannot add survey questions');
        }

        $this->assertSame($answers[0], $answers[1]);
        $this->assertSame(1, SurveyQuestion::count());
    }

    /**
     * As on the page of the policy.
     */
    #[Test]
    public function exceptions_follow_their_policy(): void
    {
        $exception = PolicyException::factory()->create(['policy_id' => Policy::factory()->create()->id, 'description' => 'Before']);
        $row = [...$this->exported('policy_exceptions', $exception), 'description' => 'Changed'];
        $new = [...$row, 'id' => '', 'name' => 'New'];

        // A policy can be created without the right to change it afterwards.
        $this->actingAs($this->userWith('Import Data', 'Create Policies', 'List Policies', 'Read Policies', 'Create PolicyExceptions', 'Update PolicyExceptions'));
        $page = $this->upload('policy_exceptions', [$row]);
        $page->set('column_mapping', array_keys($row));
        $page->call('save');
        $page->assertSee('You are not allowed to import this data.');
        $this->assertSame('Before', $exception->fresh()->description);

        $this->actingAs($this->userWith('Import Data', 'Update Policies'));
        $this->assertImported($this->import('policy_exceptions', [$row]));
        $this->assertImported($this->import('policy_exceptions', [$new]));
        $this->assertSame('Changed', $exception->fresh()->description);
        $this->assertSame(2, PolicyException::count());

        $this->assertRefused($this->import('policy_exceptions', [[...$new, 'policy_id' => 4711]]), 'You cannot add policy exceptions');
        $this->assertRefused($this->import('policy_exceptions', [[...$row, 'policy_id' => 4711]]), 'You cannot change policy exceptions');
        $this->assertSame($exception->policy_id, $exception->fresh()->policy_id);
    }

    /**
     * The checklists made from a template are answers to its questions, also for a Super Admin.
     */
    #[Test]
    public function the_questions_of_a_template_with_checklists_stay_as_they_are(): void
    {
        $template = $this->checklist(null, SurveyStatus::DRAFT)->template;
        $question = $this->question($template);
        $before = $question->fresh()->getAttributes();
        $free = $this->question(self::template(SurveyType::INTERNAL_CHECKLIST));
        $row = $this->exported('survey_questions', $question);
        $freeRow = $this->exported('survey_questions', $free);

        foreach ([$this->superAdmin(), $this->userWith('Import Data', 'Update ChecklistTemplates')] as $user) {
            $this->actingAs($user);
            $rows = [
                'changed' => [...$row, 'question_text' => 'Is it open?'],
                'added' => [...$row, 'id' => ''],
                'moved away' => [...$row, 'survey_template_id' => $free->survey_template_id],
                'moved in' => [...$freeRow, 'survey_template_id' => $template->id],
            ];

            foreach ($rows as $case => $values) {
                $this->assertRefused($this->import('survey_questions', [$values]), 'checklists have already been created from this template', $case);
            }
            $this->assertSame($before, $question->fresh()->getAttributes());
            $this->assertSame(1, $template->questions()->count());

            // An export of all questions can still be imported again.
            $this->assertImported($this->import('survey_questions', [$row, [...$freeRow, 'question_text' => 'Changed']]), 2);
            $this->assertSame('Changed', $free->fresh()->question_text);
        }
    }

    /**
     * Under MySQL a plain read inside the import does not see what others have committed since it
     * began. A locking read does, and it makes a new checklist wait for the import. SQLite has no
     * such locks, so this looks at the statements that MySQL would get.
     */
    #[Test]
    public function the_template_of_a_changed_question_is_read_with_a_lock_on_mysql(): void
    {
        $template = $this->checklist(null, SurveyStatus::DRAFT)->template;
        $question = $this->question($template);
        // The import read the question before somebody else moved it to the template.
        $read = (clone $question)->forceFill(['survey_template_id' => self::template(SurveyType::QUESTIONNAIRE)->id])->syncOriginal();

        $connection = new class(fn () => null) extends MySqlConnection
        {
            /** @var list<string> */
            public array $selects = [];

            /** @var array<string, mixed> */
            public array $template = [];

            /** @var array<string, mixed> */
            public array $question = [];

            public int $other = 0;

            public function getServerVersion(): string
            {
                return '8.4.0';
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
            {
                $this->selects[] = $query;

                return match (true) {
                    str_contains($query, 'exists(') => [(object) ['exists' => 1]],
                    str_contains($query, 'from `survey_questions`') => [(object) $this->question],
                    // The templates that are not for checklists.
                    str_contains($query, '`type` != ?') => [(object) ['id' => $this->other]],
                    default => preg_match("/in \\([^)]*\\b{$this->template['id']}\\b/", $query) === 1 ? [(object) $this->template] : [],
                };
            }
        };
        $connection->template = $template->getAttributes();
        $connection->question = $question->getAttributes();
        $connection->other = $read->survey_template_id;

        $connections = Model::getConnectionResolver();
        Model::setConnectionResolver(new ConnectionResolver(['mysql' => $connection]));
        Model::getConnectionResolver()->setDefaultConnection('mysql');

        try {
            app(LockedTemplateImportGuard::class)->check(SurveyQuestion::class, ['question_text' => 'Is it open?'], $read->setConnection(null));
            $this->fail('The question can be changed.');
        } catch (InvalidArgumentException) {
            $this->assertCount(4, $connection->selects);
            [$current, $others, $templates, $checklists] = $connection->selects;
            $this->assertStringEndsWith('for update', $current);
            // Imports of other surveys do not wait for each other.
            $this->assertStringNotContainsString('for update', $others);
            $this->assertStringContainsString(" in ({$template->id})", $templates);
            $this->assertStringEndsWith('for update', $templates);
            // The approvals are read by a query of their own, which needs its own lock.
            $this->assertStringContainsString('from `approvals`', $checklists);
            $this->assertSame(2, substr_count($checklists, 'for update'), $checklists);
        } finally {
            Model::setConnectionResolver($connections);
        }
    }

    /**
     * @return array<string, array{SurveyType, SurveyType, list<string>}>
     */
    public static function kinds(): array
    {
        return [
            'survey' => [SurveyType::VENDOR_ASSESSMENT, SurveyType::INTERNAL_CHECKLIST, ['Create Surveys', 'Update Surveys']],
            'questionnaire' => [SurveyType::QUESTIONNAIRE, SurveyType::INTERNAL_CHECKLIST, ['Create Surveys', 'Update Surveys']],
            'checklist' => [SurveyType::INTERNAL_CHECKLIST, SurveyType::QUESTIONNAIRE, ['Create Checklists', 'Update Checklists']],
        ];
    }

    /**
     * @param  list<string>  $permissions
     */
    #[Test]
    #[DataProvider('kinds')]
    public function a_new_survey_takes_a_template_of_its_own_kind(SurveyType $type, SurveyType $other, array $permissions): void
    {
        $row = [...$this->exported('surveys', self::survey($type)), 'id' => ''];
        $own = self::template($type);
        $wrong = self::template($other);

        foreach ([$this->superAdmin(), $this->userWith('Import Data', ...$permissions)] as $user) {
            $this->actingAs($user);
            $before = Survey::withTrashed()->count();

            $refused = $this->import('surveys', [[...$row, 'survey_template_id' => $wrong->id]]);
            $this->assertRefused($refused, self::KIND_REFUSED);
            // The answer does not say whether there is such a template.
            $unknown = $this->import('surveys', [[...$row, 'survey_template_id' => 999999]]);
            $this->assertSame($refused['errors'], $unknown['errors']);
            $this->assertSame($before, Survey::withTrashed()->count());

            $locks = [];
            DB::listen(function (QueryExecuted $query) use (&$locks): void {
                $locks[] = $query->sql;
            });
            $this->assertImported($this->import('surveys', [[...$row, 'survey_template_id' => $own->id]]));
            // SQLite has no locks on rows.
            if (DB::getDriverName() === 'mysql') {
                $this->assertNotEmpty(preg_grep('/^select \* from `survey_templates` .* (for share|lock in share mode)$/', $locks));
            }
            $this->assertSame($before + 1, Survey::withTrashed()->count());
        }
    }

    /**
     * @param  list<string>  $permissions
     */
    #[Test]
    #[DataProvider('kinds')]
    public function a_survey_moves_only_to_a_template_of_its_own_kind(SurveyType $type, SurveyType $other, array $permissions): void
    {
        $survey = self::survey($type);
        $wrong = self::template($other);

        foreach ([$this->superAdmin(), $this->userWith('Import Data', ...$permissions)] as $user) {
            $this->actingAs($user);
            $row = $this->exported('surveys', $survey->fresh());
            $before = $survey->fresh()->getAttributes();

            $this->assertRefused($this->import('surveys', [[...$row, 'survey_template_id' => $wrong->id]]), self::KIND_REFUSED);
            $this->assertSame($before, $survey->fresh()->getAttributes());

            $own = self::template($type);
            $this->assertImported($this->import('surveys', [[...$row, 'survey_template_id' => $own->id]]));
            $this->assertSame($own->id, $survey->fresh()->survey_template_id);
        }
    }

    /**
     * @param  list<string>  $permissions
     */
    #[Test]
    #[DataProvider('kinds')]
    public function a_survey_that_has_a_template_of_the_other_kind_can_be_imported_again(SurveyType $type, SurveyType $other, array $permissions): void
    {
        $survey = self::survey($type);
        $survey->update(['survey_template_id' => self::template($other)->id]);
        $this->actingAs($this->userWith('Import Data', ...$permissions));
        $row = $this->exported('surveys', $survey->fresh());

        $this->assertImported($this->import('surveys', [$row]));
        $this->assertImported($this->import('surveys', [[...$row, 'title' => 'Changed']]));
        $this->assertSame('Changed', $survey->fresh()->title);

        // Another template of the other kind is a change.
        $this->assertRefused($this->import('surveys', [[...$row, 'survey_template_id' => self::template($other)->id]]), self::KIND_REFUSED);
        // It can be put right.
        $own = self::template($type);
        $this->assertImported($this->import('surveys', [[...$row, 'survey_template_id' => $own->id]]));
        $this->assertSame($own->id, $survey->fresh()->survey_template_id);
    }

    /**
     * @return list<string>
     */
    private function otherKind(string $permission): array
    {
        // Surveys and checklists share a table, but the permission for one is not that for the other.
        return match (true) {
            str_ends_with($permission, 'ChecklistTemplates') => [str_replace('Checklist', 'Survey', $permission)],
            str_ends_with($permission, 'SurveyTemplates') => [str_replace('Survey', 'Checklist', $permission)],
            str_ends_with($permission, 'Checklists') => [str_replace('Checklists', 'Surveys', $permission)],
            str_ends_with($permission, 'Surveys') => [str_replace('Surveys', 'Checklists', $permission)],
            default => [],
        };
    }

    private function page(): Testable
    {
        $page = Livewire::test(Import::class);
        $page->assertOk();

        return $page;
    }

    /**
     * @return list<string>
     */
    private function offeredEntities(Testable $page): array
    {
        $options = $page->instance()->getSchema('form')->getFlatFields()['entity_type']->getOptions();

        return array_merge(...array_map(array_keys(...), array_values($options)));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function csv(array $rows): string
    {
        $csv = Writer::createFromString();
        $csv->insertOne(array_keys($rows[0]));
        $csv->insertAll(array_map(array_values(...), $rows));

        return $csv->toString();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function upload(string $entity, array $rows): Testable
    {
        $page = $this->page();
        $page->set('entity_type', $entity);
        $page->set('upload_file', [UploadedFile::fake()->createWithContent('import.csv', $this->csv($rows))]);

        return $page;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function import(string $entity, array $rows): array
    {
        $result = $this->upload($entity, $rows)->call('save')->get('import_result');
        $this->assertIsArray($result);

        return $result;
    }

    /**
     * The record as the export page writes it, every column included.
     *
     * @return array<string, string>
     */
    private function exported(string $entity, Model $record): array
    {
        $columns = array_keys(app(SchemaInspector::class)->getExportableFields($record::class, true));
        $csv = app(ExportService::class)->export($this->superAdmin(), $entity, $columns);
        $rows = iterator_to_array(Reader::createFromString($csv)->setHeaderOffset(0)->getRecords());

        return collect($rows)->firstOrFail('id', (string) $record->getKey());
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function assertRefused(array $result, string $message, string $case = ''): void
    {
        $this->assertSame(0, $result['success_count'], $case);
        $this->assertSame(1, $result['error_count'], $case);
        $this->assertStringContainsString($message, (string) reset($result['errors']), $case);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function assertImported(array $result, int $rows = 1): void
    {
        $this->assertSame([], $result['errors']);
        $this->assertSame($rows, $result['success_count']);
        $this->assertFalse($result['rolled_back']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function standardRow(string $code, string $name): array
    {
        return ['code' => $code, 'name' => $name, 'authority' => 'Somebody', 'description' => 'Text', 'status' => 'Draft'];
    }

    private static function template(SurveyType $type): SurveyTemplate
    {
        return SurveyTemplate::create([
            'title' => 'Template', 'status' => SurveyTemplateStatus::ACTIVE, 'type' => $type, 'created_by_id' => User::factory()->create()->id,
        ]);
    }

    private static function survey(SurveyType $type): Survey
    {
        return Survey::create([
            'survey_template_id' => self::template($type)->id, 'title' => 'Review', 'type' => $type, 'status' => SurveyStatus::DRAFT,
            'created_by_id' => User::factory()->create()->id,
        ]);
    }

    private static function document(): VendorDocument
    {
        return VendorDocument::create([
            'vendor_id' => Vendor::factory()->create()->id, 'document_type' => VendorDocumentType::OTHER, 'name' => 'SOC 2',
            'file_path' => 'vendor-documents/soc2.pdf', 'file_name' => 'soc2.pdf', 'status' => VendorDocumentStatus::PENDING,
        ]);
    }
}

class DataImportAccessTestModel extends Model
{
    protected $table = 'risks';
}
