<?php

namespace Tests\Feature\Mcp;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Enums\SurveyStatus;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Mcp\EntityConfig;
use App\Mcp\Servers\OpenGrcServer;
use App\Models\Application;
use App\Models\Asset;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\Program;
use App\Models\Risk;
use App\Models\Standard;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\Vendor;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Tool;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\CallsMcpTools;
use Tests\TestCase;

/**
 * Over MCP a user who is not a Super Admin does exactly what their permissions allow: every action
 * of every tool is called with only the permissions it needs, and with every permission but one of
 * those.
 */
class McpPermissionTest extends TestCase
{
    use CallsMcpTools;
    use RefreshDatabase;

    /** The model of each tool. */
    private const MODELS = [
        'ManageApplication' => Application::class,
        'ManageAsset' => Asset::class,
        'ManageAudit' => Audit::class,
        'ManageAuditItem' => AuditItem::class,
        'ManageChecklist' => Survey::class,
        'ManageChecklistTemplate' => SurveyTemplate::class,
        'ManageControl' => Control::class,
        'ManageImplementation' => Implementation::class,
        'ManagePolicy' => Policy::class,
        'ManageProgram' => Program::class,
        'ManageRisk' => Risk::class,
        'ManageStandard' => Standard::class,
        'ManageTaxonomy' => Taxonomy::class,
        'ManageVendor' => Vendor::class,
    ];

    /** Written by the request itself, before a tool runs. */
    private const REQUEST_TABLES = ['cache', 'cache_locks', 'sessions', 'jobs', 'oauth_access_tokens'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMcp();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tools(): array
    {
        return array_combine(array_keys(self::MODELS), array_map(fn (string $tool): array => [$tool], array_keys(self::MODELS)));
    }

    #[Test]
    public function every_action_of_every_registered_tool_is_covered(): void
    {
        $registered = [];
        foreach ((new ReflectionClass(OpenGrcServer::class))->getDefaultProperties()['tools'] as $class) {
            /** @var Tool $tool */
            $tool = app($class);
            $registered[$tool->name()] = $tool->toArray()['inputSchema']['properties']['action']['enum'];
        }

        $user = User::factory()->create();
        $covered = array_map(fn (string $tool): array => array_keys($this->cases($tool, $user)), array_combine(array_keys(self::MODELS), array_keys(self::MODELS)));

        $this->assertEqualsCanonicalizing($registered, $covered);
        ksort($registered);
        $this->assertSame(array_keys($covered), array_keys($registered));
    }

    #[Test]
    #[DataProvider('tools')]
    public function an_action_needs_only_its_own_permission(string $tool): void
    {
        $user = $this->userWithPermissions([]);

        foreach ($this->cases($tool, $user) as $action => [$permissions, $arguments, $effect]) {
            $user->syncPermissions($permissions);

            $result = $this->callTool($user, $tool, ['action' => $action, ...$arguments]);

            $this->assertTrue($effect($result), "$tool $action: ".json_encode($result));
        }
    }

    #[Test]
    #[DataProvider('tools')]
    public function an_action_without_its_permission_is_refused(string $tool): void
    {
        $user = $this->userWithPermissions([]);
        $all = Permission::where('guard_name', 'web')->pluck('name');

        foreach ($this->cases($tool, $user) as $action => [$permissions, $arguments]) {
            foreach ($permissions as $missing) {
                $user->syncPermissions($all->reject(fn (string $name): bool => $name === $missing));
                $before = $this->storedData();

                $result = $this->callTool($user, $tool, ['action' => $action, ...$arguments], succeeds: false);

                $this->assertSame($missing, $result['required_permission'] ?? null, "$tool $action: ".json_encode($result));
                $this->assertSame(['success', 'error', 'required_permission'], array_keys($result));
                $this->assertSame($before, $this->storedData(), "$tool $action without $missing");
            }
        }
    }

    /**
     * A policy may say more than the name of a permission, as it does for audit items.
     */
    #[Test]
    #[DataProvider('tools')]
    public function an_action_asks_the_policy_of_the_record(string $tool): void
    {
        $user = $this->userWithPermissions(Permission::where('guard_name', 'web')->pluck('name')->all());
        $cases = $this->cases($tool, $user);
        // Approving has its own rule, Survey::approvalRefusal(), on every surface.
        unset($cases['approve']);
        Gate::policy(self::MODELS[$tool], RefusesEverythingPolicy::class);

        foreach ($cases as $action => [, $arguments]) {
            $before = $this->storedData();

            $result = $this->callTool($user, $tool, ['action' => $action, ...$arguments], succeeds: false);

            $this->assertStringContainsString('do not have permission', $result['error'], "$tool $action");
            $this->assertSame($before, $this->storedData(), "$tool $action");
        }
    }

    /**
     * The message of a database error holds the query and its values.
     */
    #[Test]
    #[DataProvider('tools')]
    public function a_failure_is_logged_and_not_shown(string $tool): void
    {
        $user = $this->userWithPermissions(Permission::where('guard_name', 'web')->pluck('name')->all());
        $table = (new (self::MODELS[$tool]))->getTable();
        $failing = null;
        DB::connection()->beforeExecuting(function (string $query) use (&$failing): void {
            if ($failing !== null && preg_match($failing, $query)) {
                throw new RuntimeException('Secret in a query');
            }
        });
        config(['app.debug' => false]);

        foreach ($this->cases($tool, $user) as $action => [, $arguments]) {
            $exceptions = Exceptions::fake();
            $writes = in_array($action, ['create', 'update', 'delete', 'approve'], true);
            $failing = sprintf('/^(%s)\b.*["`]%s["`]/s', $writes ? 'insert|update|delete' : 'select', $action === 'approve' ? 'approvals' : $table);

            $response = $this->callMcp($user, 'tools/call', ['name' => $tool, 'arguments' => ['action' => $action, ...$arguments]]);
            $failing = null;

            $exceptions->assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Secret in a query');
            $this->assertStringNotContainsString('Secret', (string) $response->getContent(), "$tool $action");
            if ($writes) {
                $this->assertStringContainsString('logged for an administrator', (string) $response->json('result.content.0.text'), "$tool $action");
            }
        }
    }

    #[Test]
    #[DataProvider('tools')]
    public function a_refused_deletion_is_not_reported_as_done(string $tool): void
    {
        $user = $this->userWithPermissions(Permission::where('guard_name', 'web')->pluck('name')->all());
        [, $arguments] = $this->cases($tool, $user)['delete'];
        self::MODELS[$tool]::deleting(fn (): bool => false);

        $result = $this->callTool($user, $tool, ['action' => 'delete', ...$arguments], succeeds: false);

        $this->assertStringContainsString('cannot be deleted', $result['error']);
        $this->assertNotNull(self::MODELS[$tool]::find($arguments['id']));
    }

    #[Test]
    public function a_checklist_template_that_has_checklists_is_not_deleted(): void
    {
        $template = $this->template(SurveyTemplateStatus::ACTIVE);
        $this->checklist($template, []);
        $user = $this->userWithPermissions(['Delete ChecklistTemplates', 'Delete SurveyTemplates']);

        $result = $this->callTool($user, 'ManageChecklistTemplate', ['action' => 'delete', 'id' => $template->id, 'confirm' => true], succeeds: false);

        $this->assertStringContainsString('cannot be deleted', $result['error']);
        $this->assertNotNull($template->fresh());
    }

    #[Test]
    public function a_writer_who_may_not_read_a_checklist_gets_no_related_records(): void
    {
        $assignee = User::factory()->create();
        $template = $this->template(SurveyTemplateStatus::ACTIVE);
        $template->update(['default_assignee_id' => $assignee->id]);
        $checklist = $this->checklist($template, ['assigned_to_id' => $assignee->id]);
        $write = ['Update Checklists', 'Update Surveys', 'Update ChecklistTemplates', 'Update SurveyTemplates'];

        foreach ([[[], null], [['Read Surveys', 'Read SurveyTemplates'], $assignee->name]] as [$read, $name]) {
            $user = $this->userWithPermissions([...$write, ...$read]);
            $changed = $this->callTool($user, 'ManageChecklist', ['action' => 'update', 'id' => $checklist->id, 'data' => ['title' => 'Changed']])['checklist'];
            $changedTemplate = $this->callTool($user, 'ManageChecklistTemplate', ['action' => 'update', 'id' => $template->id, 'data' => ['title' => 'Changed']])['checklist_template'];

            $this->assertSame($name, $changed['assigned_to']['name'] ?? null);
            $this->assertSame($name === null, $changed['template'] === null);
            $this->assertSame($name, $changedTemplate['default_assignee']['name'] ?? null);
        }
    }

    #[Test]
    public function a_permission_on_another_guard_counts_for_nothing_and_is_kept(): void
    {
        $role = Role::create(['name' => 'Made for MCP', 'guard_name' => 'api']);
        $role->givePermissionTo(Permission::create(['name' => 'List Risks', 'guard_name' => 'api']));
        $user = $this->userWithPermissions([]);
        $user->roles()->attach($role);

        $this->assertSame('List Risks', $this->callTool($user, 'ManageRisk', ['action' => 'list'], succeeds: false)['required_permission']);
        $this->assertTrue($user->fresh()->roles->contains($role));

        // Any other role is still given to the user, and taken from them, next to it.
        $user->assignRole('Regular User');
        $this->callTool($user, 'ManageRisk', ['action' => 'list']);
        $user->removeRole('Regular User');
        $this->assertTrue($user->fresh()->roles->contains($role));
    }

    #[Test]
    public function a_super_admin_does_everything(): void
    {
        $user = $this->userWithPermissions([]);
        $user->assignRole('Super Admin');

        foreach ($this->cases('ManageRisk', $user) as $action => [, $arguments, $effect]) {
            $this->assertTrue($effect($this->callTool($user, 'ManageRisk', ['action' => $action, ...$arguments])), $action);
        }
    }

    /**
     * Any user may have a prompt, because it holds no data. One that reads records has to check who
     * asks, and needs a test of that here.
     */
    #[Test]
    public function every_registered_prompt_is_text_without_records(): void
    {
        $arguments = [
            'gap-analysis' => ['standard' => 'NIST 800-53'],
            'risk-assessment' => ['risk_description' => 'Ransomware'],
            'policy-draft' => ['policy_topic' => 'Passwords'],
            'audit-preparation' => ['audit_type' => 'internal', 'audit_id' => (string) Audit::factory()->create(['title' => 'Hidden audit'])->id],
            'compliance-summary' => ['frameworks' => 'SOC 2'],
        ];
        $registered = array_map(function (string $class): string {
            /** @var Prompt $prompt */
            $prompt = app($class);

            return $prompt->name();
        }, (new ReflectionClass(OpenGrcServer::class))->getDefaultProperties()['prompts']);
        $this->assertSame(array_keys($arguments), $registered);

        $records = [...array_map(fn (string $model): string => (new $model)->getTable(), array_values(self::MODELS)), 'data_requests', 'data_request_responses', 'file_attachments'];
        $user = $this->userWithPermissions([]);

        foreach ($arguments as $name => $values) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            // A prompt is answered as a stream, and only runs once that is read.
            $text = $this->callMcp($user, 'prompts/get', ['name' => $name, 'arguments' => $values])->streamedContent();
            $queries = strtr(implode("\n", array_column(DB::getQueryLog(), 'query')), '`', '"');
            DB::disableQueryLog();

            $this->assertStringContainsString('"messages"', $text);
            $this->assertStringNotContainsString('Hidden audit', $text);
            foreach ($records as $table) {
                $this->assertStringNotContainsString("\"$table\"", $queries, "$name reads $table");
            }
        }
    }

    #[Test]
    public function an_item_of_an_audit_is_only_changed_by_the_team_of_that_audit(): void
    {
        $all = Permission::where('guard_name', 'web')->pluck('name')->all();
        $cases = $this->cases('ManageAuditItem', User::factory()->create());
        $outsider = $this->userWithPermissions($all);

        foreach (['create', 'update', 'delete'] as $action) {
            $before = $this->storedData();

            $result = $this->callTool($outsider, 'ManageAuditItem', ['action' => $action, ...$cases[$action][1]], succeeds: false);

            $this->assertStringContainsString('do not have permission', $result['error'], $action);
            $this->assertSame($before, $this->storedData(), $action);
        }
    }

    /**
     * For each action of a tool: the permissions it needs, its arguments, and whether it did what it says.
     *
     * @return array<string, array{list<string>, array<string, mixed>, Closure(array<string, mixed>): bool}>
     */
    private function cases(string $tool, User $user): array
    {
        $owner = User::factory()->create()->id;

        return match ($tool) {
            'ManageApplication' => $this->entityCases(Application::class, ['name' => 'New', 'owner_id' => $owner, 'vendor_id' => Vendor::factory()->create()->id], ['name' => 'Changed']),
            'ManageAsset' => $this->entityCases(Asset::class, ['asset_tag' => 'NEW', 'name' => 'New'], ['name' => 'Changed'], fn (): array => ['asset_tag' => uniqid(), 'name' => 'Laptop']),
            'ManageAudit' => $this->entityCases(Audit::class, ['title' => 'New', 'audit_type' => 'standards', 'start_date' => '2030-01-01', 'end_date' => '2030-02-01'], ['title' => 'Changed']),
            'ManageAuditItem' => $this->entityCases(
                AuditItem::class,
                ['audit_id' => Audit::factory()->create(['manager_id' => $user->id])->id, 'auditable_type' => Control::class, 'auditable_id' => Control::factory()->create()->id],
                ['auditor_notes' => 'Changed'],
                fn (): array => ['audit_id' => Audit::factory()->create(['manager_id' => $user->id])->id],
            ),
            'ManageControl' => $this->entityCases(Control::class, ['standard_id' => Standard::factory()->create()->id, 'code' => 'NEW', 'title' => 'New', 'description' => 'Text'], ['title' => 'Changed']),
            'ManageImplementation' => $this->entityCases(Implementation::class, ['title' => 'New'], ['title' => 'Changed']),
            'ManagePolicy' => $this->entityCases(Policy::class, ['name' => 'New'], ['name' => 'Changed']),
            'ManageProgram' => $this->entityCases(Program::class, ['name' => 'New', 'scope_status' => 'In Scope'], ['name' => 'Changed']),
            'ManageRisk' => $this->entityCases(Risk::class, ['code' => 'NEW', 'name' => 'New'], ['name' => 'Changed']),
            'ManageStandard' => $this->entityCases(Standard::class, ['code' => 'NEW', 'name' => 'New', 'description' => 'Text', 'authority' => 'Body'], ['name' => 'Changed']),
            'ManageVendor' => $this->entityCases(Vendor::class, ['name' => 'New', 'vendor_manager_id' => $owner], ['name' => 'Changed']),
            'ManageChecklist' => $this->checklistCases($user),
            'ManageChecklistTemplate' => $this->checklistTemplateCases(),
            'ManageTaxonomy' => $this->taxonomyCases(),
            default => throw new LogicException($tool),
        };
    }

    /**
     * @param  class-string<Model>  $model
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $change
     * @param  (Closure(): array<string, mixed>)|null  $attributes
     * @return array<string, array{list<string>, array<string, mixed>, Closure(array<string, mixed>): bool}>
     */
    private function entityCases(string $model, array $new, array $change, ?Closure $attributes = null): array
    {
        $names = Str::plural(class_basename($model));
        $plural = Str::snake($names);
        [$read, $changed, $deleted] = array_map(fn (): Model => $model::factory()->create($attributes === null ? [] : $attributes()), range(1, 3));

        return [
            'list' => [["List $names"], [], fn (array $result): bool => in_array($read->getKey(), array_column($result[$plural], 'id'), true)],
            'get' => [["Read $names"], ['id' => $read->getKey()], fn (array $result): bool => $result[Str::singular($plural)]['id'] === $read->getKey()],
            'create' => [["Create $names"], ['data' => $new], fn (): bool => $model::query()->where($new)->count() === 1],
            'update' => [["Update $names"], ['id' => $changed->getKey(), 'data' => $change], fn (): bool => $model::query()->whereKey($changed->getKey())->where($change)->exists()],
            'delete' => [["Delete $names"], ['id' => $deleted->getKey(), 'confirm' => true], fn (): bool => $model::query()->find($deleted->getKey()) === null],
        ];
    }

    /**
     * The web pages and the API ask for the permissions on surveys, because a checklist is one.
     *
     * @return array<string, array{list<string>, array<string, mixed>, Closure(array<string, mixed>): bool}>
     */
    private function checklistCases(User $user): array
    {
        $template = $this->template(SurveyTemplateStatus::ACTIVE);
        [$read, $changed, $deleted, $approved] = array_map(fn (): Survey => $this->checklist($template, ['approver_id' => $user->id]), range(1, 4));

        return [
            'list' => [['List Checklists', 'List Surveys'], [], fn (array $result): bool => in_array($read->id, array_column($result['checklists'], 'id'), true)],
            'get' => [['Read Checklists', 'Read Surveys'], ['id' => $read->id], fn (array $result): bool => $result['checklist']['id'] === $read->id],
            'create' => [['Create Checklists', 'Create Surveys'], ['data' => ['survey_template_id' => $template->id, 'title' => 'New']], fn (): bool => Survey::checklists()->where('title', 'New')->count() === 1],
            'update' => [['Update Checklists', 'Update Surveys'], ['id' => $changed->id, 'data' => ['title' => 'Changed']], fn (): bool => $changed->fresh()?->title === 'Changed'],
            'delete' => [['Delete Checklists', 'Delete Surveys'], ['id' => $deleted->id, 'confirm' => true], fn (): bool => Survey::find($deleted->id) === null],
            'approve' => [['Update Checklists'], ['id' => $approved->id, 'data' => ['approval_signature' => 'Ann']], fn (): bool => (bool) $approved->fresh()?->isApproved()],
        ];
    }

    /**
     * @return array<string, array{list<string>, array<string, mixed>, Closure(array<string, mixed>): bool}>
     */
    private function checklistTemplateCases(): array
    {
        [$read, $changed, $deleted] = array_map(fn (): SurveyTemplate => $this->template(SurveyTemplateStatus::DRAFT), range(1, 3));

        return [
            'list' => [['List ChecklistTemplates', 'List SurveyTemplates'], [], fn (array $result): bool => in_array($read->id, array_column($result['checklist_templates'], 'id'), true)],
            'get' => [['Read ChecklistTemplates', 'Read SurveyTemplates'], ['id' => $read->id], fn (array $result): bool => $result['checklist_template']['id'] === $read->id],
            'create' => [['Create ChecklistTemplates', 'Create SurveyTemplates'], ['data' => ['title' => 'New']], fn (): bool => SurveyTemplate::checklists()->where('title', 'New')->count() === 1],
            'update' => [['Update ChecklistTemplates', 'Update SurveyTemplates'], ['id' => $changed->id, 'data' => ['title' => 'Changed']], fn (): bool => $changed->fresh()?->title === 'Changed'],
            'delete' => [['Delete ChecklistTemplates', 'Delete SurveyTemplates'], ['id' => $deleted->id, 'confirm' => true], fn (): bool => SurveyTemplate::find($deleted->id) === null],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function checklist(SurveyTemplate $template, array $attributes): Survey
    {
        return Survey::create([
            'survey_template_id' => $template->id, 'type' => SurveyType::INTERNAL_CHECKLIST, 'title' => 'Checklist',
            'status' => SurveyStatus::COMPLETED, 'created_by_id' => $template->created_by_id, ...$attributes,
        ]);
    }

    private function template(SurveyTemplateStatus $status): SurveyTemplate
    {
        return SurveyTemplate::create([
            'title' => 'Weekly', 'type' => SurveyType::INTERNAL_CHECKLIST, 'status' => $status, 'created_by_id' => User::factory()->create()->id,
        ]);
    }

    /**
     * @return array<string, array{list<string>, array<string, mixed>, Closure(array<string, mixed>): bool}>
     */
    private function taxonomyCases(): array
    {
        $type = Taxonomy::create(['name' => 'Colour', 'slug' => uniqid('colour-'), 'type' => 'colour']);
        [$read, $changed, $deleted] = array_map(
            fn (string $name): Taxonomy => Taxonomy::create(['name' => $name, 'slug' => uniqid('term-'), 'type' => 'colour', 'parent_id' => $type->id]),
            ['Red', 'Green', 'Blue'],
        );

        return [
            'list_types' => [['List Taxonomy'], [], fn (array $result): bool => in_array($type->id, array_column($result['taxonomy_types'], 'id'), true)],
            'list_terms' => [['List Taxonomy'], ['type' => $type->slug], fn (array $result): bool => in_array($read->id, array_column($result['terms'], 'id'), true)],
            'get' => [['Read Taxonomy'], ['id' => $read->id], fn (array $result): bool => $result['term']['id'] === $read->id],
            'create' => [['Create Taxonomy'], ['type' => $type->slug, 'data' => ['name' => 'Yellow']], fn (): bool => Taxonomy::where(['name' => 'Yellow', 'type' => 'colour', 'parent_id' => $type->id])->count() === 1],
            'update' => [['Update Taxonomy'], ['id' => $changed->id, 'data' => ['description' => 'Changed']], fn (): bool => $changed->fresh()?->description === 'Changed'],
            'delete' => [['Delete Taxonomy'], ['id' => $deleted->id, 'confirm' => true], fn (): bool => Taxonomy::find($deleted->id) === null],
        ];
    }

    /**
     * What every table holds, except the ones that any request writes to.
     *
     * @return array<string, string>
     */
    private function storedData(): array
    {
        $data = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (! in_array($table, self::REQUEST_TABLES, true)) {
                $data[$table] = md5((string) json_encode(DB::table($table)->get()));
            }
        }

        $this->assertArrayHasKey((new Risk)->getTable(), $data);

        return $data;
    }

    protected function tearDown(): void
    {
        EntityConfig::clearCache();

        parent::tearDown();
    }
}

/** Refuses every ability, because it has none. */
class RefusesEverythingPolicy
{
    #[Test]
    public function a_role_named_super_admin_for_another_guard_gives_nothing(): void
    {
        $user = User::factory()->create(['password_reset_required' => false]);
        $user->roles()->attach(Role::create(['name' => 'Super Admin', 'guard_name' => 'api']));

        $this->assertFalse($user->fresh()->isSuperAdmin());
        $this->assertFalse($user->fresh()->can('List Risks'));
    }
}
