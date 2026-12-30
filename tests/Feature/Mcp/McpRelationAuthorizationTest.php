<?php

namespace Tests\Feature\Mcp;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Enums\MitigationType;
use App\Enums\QuestionType;
use App\Enums\SurveyStatus;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Mcp\EntityConfig;
use App\Models\Application;
use App\Models\Asset;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\PolicyException;
use App\Models\Risk;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyQuestion;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorUser;
use Database\Seeders\ChecklistPermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\PersonalAccessTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Relations the MCP tools load and print must be authorized against the caller, not
 * only the parent record: the same rule the REST API applies.
 *
 * Every call is a POST to the MCP route with a Passport bearer token. Permission checks
 * behind that route resolve on the `api` guard, so the callers here hold their
 * permissions on it.
 */
class McpRelationAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var array{string, string}|null
     */
    private static ?array $passportKeys = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (self::$passportKeys === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048]);
            $this->assertNotFalse($key);
            openssl_pkey_export($key, $private);
            $details = openssl_pkey_get_details($key);
            $this->assertIsArray($details);
            self::$passportKeys = [(string) $private, (string) $details['key']];
        }

        config([
            'passport.private_key' => self::$passportKeys[0],
            'passport.public_key' => self::$passportKeys[1],
        ]);

        $this->seed(RolePermissionSeeder::class);
        $this->seed(ChecklistPermissionSeeder::class);
        app(ClientRepository::class)->createPersonalAccessGrantClient('MCP tests', 'users');
        setting(['mcp.enabled' => true]);
    }

    /**
     * A non-admin holding exactly these permissions.
     *
     * @param  list<string>  $permissions
     */
    private function userWithPermissions(array $permissions): User
    {
        $role = Role::create(['name' => 'MCP test role '.uniqid(), 'guard_name' => 'api']);

        foreach ($permissions as $permission) {
            // Only names the application seeds, so a typo can't pass as a refusal.
            $this->assertDatabaseHas('permissions', ['name' => $permission, 'guard_name' => 'web']);
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'api']));
        }

        $user = User::factory()->create(['password_reset_required' => false]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function callTool(User $user, string $tool, array $arguments, bool $succeeds = true): array
    {
        $token = app(PersonalAccessTokenFactory::class)
            ->make($user->id, 'test', ['mcp:use'], 'users')
            ->accessToken;
        auth()->forgetGuards();

        $response = $this->withToken($token)->postJson('/mcp/opengrc', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ]);

        $response->assertOk();
        $result = json_decode((string) $response->json('result.content.0.text'), true);
        $this->assertIsArray($result, (string) $response->getContent());
        $this->assertSame($succeeds, $result['success'] ?? null, (string) $response->getContent());

        return $result;
    }

    private function implementationWithHiddenRisk(): Implementation
    {
        $implementation = Implementation::factory()->create([
            'implementation_owner_id' => User::factory()->create(['name' => 'Owner Name', 'email' => 'owner@example.com'])->id,
        ]);
        $implementation->risks()->attach(Risk::factory()->create(['name' => 'Hidden risk']));

        return $implementation;
    }

    #[Test]
    #[TestWith([0, false])]
    #[TestWith([99999999999, false])]
    #[TestWith([2, true])]
    public function a_checklist_template_update_checks_the_recurrence_interval(int $interval, bool $accepted): void
    {
        $template = SurveyTemplate::create(['title' => 'Weekly', 'type' => SurveyType::INTERNAL_CHECKLIST, 'recurrence_interval' => 1, 'created_by_id' => User::factory()->create()->id]);

        $this->callTool($this->userWithPermissions(['Update ChecklistTemplates', 'Update SurveyTemplates']), 'ManageChecklistTemplate', [
            'action' => 'update',
            'id' => $template->id,
            'data' => ['recurrence_interval' => $interval],
        ], $accepted);

        $this->assertSame($accepted ? $interval : 1, $template->fresh()->recurrence_interval);
    }

    #[Test]
    public function mcp_dates_have_to_fit(): void
    {
        $user = $this->userWithPermissions(['Create Policies', 'Update Policies', 'Read Policies', 'Create Surveys', 'Update Surveys', 'Create Checklists', 'Update Checklists']);
        $policy = Policy::factory()->create(['effective_date' => '2030-01-15']);
        $template = SurveyTemplate::create(['title' => 'Weekly', 'type' => SurveyType::INTERNAL_CHECKLIST, 'status' => SurveyTemplateStatus::ACTIVE, 'created_by_id' => $user->id]);
        $checklist = Survey::create(['survey_template_id' => $template->id, 'type' => SurveyType::INTERNAL_CHECKLIST, 'title' => 'Checklist', 'due_date' => '2030-01-15', 'created_by_id' => $user->id]);

        foreach (['+10000-01-01' => false, '2050-06-01' => true] as $date => $accepted) {
            $before = [Policy::count(), Survey::count()];
            $results = [
                $this->callTool($user, 'ManagePolicy', ['action' => 'create', 'data' => ['code' => 'POL-NEW', 'name' => 'New', 'effective_date' => $date]], $accepted),
                $this->callTool($user, 'ManagePolicy', ['action' => 'update', 'id' => $policy->id, 'data' => ['effective_date' => $date]], $accepted),
                $this->callTool($user, 'ManageChecklist', ['action' => 'create', 'data' => ['survey_template_id' => $template->id, 'due_date' => $date]], $accepted),
                $this->callTool($user, 'ManageChecklist', ['action' => 'update', 'id' => $checklist->id, 'data' => ['due_date' => $date]], $accepted),
            ];

            if (! $accepted) {
                $this->assertSame(array_fill(0, 4, 'Validation failed'), array_column($results, 'error'));
            }

            $this->assertSame($accepted ? [$before[0] + 1, $before[1] + 1] : $before, [Policy::count(), Survey::count()]);
            $this->assertSame($accepted ? $date : '2030-01-15', $policy->fresh()->effective_date->toDateString());
            $this->assertSame($accepted ? $date : '2030-01-15', $checklist->fresh()->due_date->toDateString());
        }
    }

    #[Test]
    #[TestWith(['ManageAsset', Asset::class, 'assigned_at', '2050-06-01'])]
    #[TestWith(['ManageAsset', Asset::class, 'purchase_date', '0999-12-31'])]
    #[TestWith(['ManageAudit', Audit::class, 'start_date', '0999-12-31'])]
    public function mcp_uses_the_range_of_the_column(string $tool, string $model, string $field, string $date): void
    {
        $user = $this->userWithPermissions(['Update Assets', 'Update Audits']);
        $record = $model::factory()->create($model === Audit::class ? ['manager_id' => $user->id] : ['asset_tag' => 'A-1', 'name' => 'Laptop']);

        $update = fn (string $value, bool $accepted): array => $this->callTool($user, $tool, ['action' => 'update', 'id' => $record->id, 'data' => [$field => $value]], $accepted);

        $this->assertSame('Validation failed', $update($date, false)['error']);
        $update('2031-01-15', true);
        $this->assertStringStartsWith('2031-01-15', (string) $record->fresh()->{$field});
    }

    #[Test]
    public function an_audit_date_is_stored_and_shown_as_a_date(): void
    {
        $user = $this->userWithPermissions(['Update Audits', 'Read Audits', 'List Audits']);
        $audit = Audit::factory()->create(['manager_id' => $user->id, 'start_date' => '2030-01-15', 'end_date' => '2030-02-15']);

        $this->callTool($user, 'ManageAudit', ['action' => 'update', 'id' => $audit->id, 'data' => ['start_date' => 'January 15, 2031', 'end_date' => '2031-02-15']]);
        $this->assertDatabaseHas('audits', ['id' => $audit->id, 'start_date' => '2031-01-15', 'end_date' => '2031-02-15']);

        $get = $this->callTool($user, 'ManageAudit', ['action' => 'get', 'id' => $audit->id])['audit'];
        $list = $this->callTool($user, 'ManageAudit', ['action' => 'list'])['audits'][0];
        $this->assertSame(['2031-01-15', '2031-02-15'], [$get['start_date'], $get['end_date']]);
        $this->assertSame('2031-01-15', $list['start_date']);
    }

    #[Test]
    public function get_omits_a_relation_the_caller_cannot_list(): void
    {
        $implementation = $this->implementationWithHiddenRisk();

        $result = $this->callTool($this->userWithPermissions(['Read Implementations']), 'ManageImplementation', [
            'action' => 'get', 'id' => $implementation->id,
        ]);

        $this->assertSame($implementation->id, $result['implementation']['id']);
        $this->assertArrayNotHasKey('risks', $result['implementation']);
        $this->assertStringNotContainsString('Hidden risk', (string) json_encode($result));
    }

    #[Test]
    public function get_includes_a_relation_the_caller_can_list(): void
    {
        $implementation = $this->implementationWithHiddenRisk();

        $result = $this->callTool($this->userWithPermissions(['Read Implementations', 'List Risks']), 'ManageImplementation', [
            'action' => 'get', 'id' => $implementation->id,
        ]);

        $this->assertSame('Hidden risk', $result['implementation']['risks'][0]['name']);
        $this->assertArrayNotHasKey('vendors', $result['implementation']);
    }

    #[Test]
    public function list_omits_counts_and_parents_the_caller_cannot_list(): void
    {
        $this->implementationWithHiddenRisk();
        Application::factory()->create(['vendor_id' => Vendor::factory()->create(['name' => 'Hidden vendor'])->id]);

        $user = $this->userWithPermissions(['List Implementations', 'List Applications']);
        $implementations = $this->callTool($user, 'ManageImplementation', ['action' => 'list']);
        $applications = $this->callTool($user, 'ManageApplication', ['action' => 'list']);

        $this->assertCount(1, $implementations['implementations']);
        $this->assertArrayNotHasKey('risks_count', $implementations['implementations'][0]);
        $this->assertSame(0, $implementations['implementations'][0]['applications_count']);
        $this->assertCount(1, $applications['applications']);
        $this->assertArrayNotHasKey('vendor', $applications['applications'][0]);
        $this->assertStringNotContainsString('Hidden vendor', (string) json_encode($applications));
    }

    #[Test]
    public function list_includes_counts_and_parents_the_caller_can_list(): void
    {
        $this->implementationWithHiddenRisk();
        Application::factory()->create(['vendor_id' => Vendor::factory()->create(['name' => 'Known vendor'])->id]);

        $user = $this->userWithPermissions(['List Implementations', 'List Applications', 'List Risks', 'List Vendors']);

        $implementations = $this->callTool($user, 'ManageImplementation', ['action' => 'list']);
        $this->assertSame(1, $implementations['implementations'][0]['risks_count']);

        $applications = $this->callTool($user, 'ManageApplication', ['action' => 'list']);
        $this->assertSame('Known vendor', $applications['applications'][0]['vendor']['name']);
    }

    /**
     * @return array<string, array{list<string>, bool}>
     */
    public static function writersWithAndWithoutRisks(): array
    {
        return [
            'cannot list risks' => [['Read Implementations', 'Create Implementations', 'Update Implementations'], false],
            'can list risks' => [['Read Implementations', 'Create Implementations', 'Update Implementations', 'List Risks'], true],
            'cannot read implementations' => [['Create Implementations', 'Update Implementations', 'List Risks'], false],
        ];
    }

    /**
     * @param  list<string>  $permissions
     */
    #[Test]
    #[DataProvider('writersWithAndWithoutRisks')]
    public function create_and_update_only_load_relations_the_caller_can_list(array $permissions, bool $loadsRisks): void
    {
        $implementation = $this->implementationWithHiddenRisk();
        $user = $this->userWithPermissions($permissions);

        foreach ([
            ['action' => 'create', 'data' => ['code' => 'IMP-NEW', 'title' => 'New', 'details' => 'New', 'status' => 'Not Implemented']],
            ['action' => 'update', 'id' => $implementation->id, 'data' => ['title' => 'Renamed']],
        ] as $arguments) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $result = $this->callTool($user, 'ManageImplementation', $arguments);
            $riskQueries = array_filter(
                array_column(DB::getQueryLog(), 'query'),
                fn (string $query): bool => str_contains(strtr($query, '`', '"'), 'from "risks"'),
            );
            DB::disableQueryLog();

            $this->assertSame($loadsRisks, $riskQueries !== [], $arguments['action']);
            $this->assertStringNotContainsString('Hidden risk', (string) json_encode($result));
        }

        $this->assertDatabaseHas('implementations', ['code' => 'IMP-NEW', 'title' => 'New']);
        $this->assertDatabaseHas('implementations', ['id' => $implementation->id, 'title' => 'Renamed']);
    }

    #[Test]
    public function owner_and_taxonomy_terms_are_part_of_the_record(): void
    {
        $owner = User::factory()->create(['name' => 'Policy Owner', 'email' => 'owner@example.com']);
        $status = Taxonomy::create(['type' => 'policy-status', 'name' => 'Draft', 'slug' => 'draft']);
        $policy = Policy::factory()->create(['owner_id' => $owner->id, 'status_id' => $status->id]);

        $user = $this->userWithPermissions(['List Policies', 'Read Policies']);
        $detail = $this->callTool($user, 'ManagePolicy', ['action' => 'get', 'id' => $policy->id])['policy'];
        $listed = $this->callTool($user, 'ManagePolicy', ['action' => 'list'])['policies'][0];

        foreach ([$detail, $listed] as $item) {
            $this->assertSame(['id' => $owner->id, 'name' => 'Policy Owner'], $item['owner']);
            $this->assertSame(['id' => $status->id, 'name' => 'Draft'], $item['status']);
        }
    }

    #[Test]
    public function mitigations_and_exceptions_are_part_of_their_record(): void
    {
        $risk = Risk::factory()->create();
        $risk->mitigations()->create(['description' => 'Offsite backups', 'strategy' => MitigationType::MITIGATE]);
        $policy = Policy::factory()->create();
        PolicyException::factory()->create(['policy_id' => $policy->id, 'name' => 'Legacy server']);

        $user = $this->userWithPermissions(['List Risks', 'Read Risks', 'List Policies', 'Read Policies']);
        $detail = $this->callTool($user, 'ManageRisk', ['action' => 'get', 'id' => $risk->id]);
        $list = $this->callTool($user, 'ManageRisk', ['action' => 'list']);
        $this->assertCount(1, $detail['risk']['mitigations']);
        $this->assertSame(1, $list['risks'][0]['mitigations_count']);

        $detail = $this->callTool($user, 'ManagePolicy', ['action' => 'get', 'id' => $policy->id]);
        $this->assertCount(1, $detail['policy']['exceptions']);
    }

    #[Test]
    public function a_list_of_users_needs_permission_to_list_users(): void
    {
        $audit = Audit::factory()->create();
        $audit->members()->attach(User::factory()->create(['name' => 'Hidden member']));

        $reader = $this->userWithPermissions(['List Audits', 'Read Audits']);
        $detail = $this->callTool($reader, 'ManageAudit', ['action' => 'get', 'id' => $audit->id]);
        $list = $this->callTool($reader, 'ManageAudit', ['action' => 'list']);
        $this->assertStringNotContainsString('Hidden member', (string) json_encode($detail));
        $this->assertArrayNotHasKey('members_count', $list['audits'][0]);

        $manager = $this->userWithPermissions(['List Audits', 'Read Audits', 'Manage Users']);
        $detail = $this->callTool($manager, 'ManageAudit', ['action' => 'get', 'id' => $audit->id]);
        $list = $this->callTool($manager, 'ManageAudit', ['action' => 'list']);
        $this->assertSame('Hidden member', $detail['audit']['members'][0]['name']);
        $this->assertSame(1, $list['audits'][0]['members_count']);
    }

    #[Test]
    public function an_audit_items_subject_needs_every_possible_type_to_be_listable(): void
    {
        $item = AuditItem::factory()->create();
        $arguments = ['action' => 'get', 'id' => $item->id];

        $partial = $this->callTool($this->userWithPermissions(['Read AuditItems', 'List Controls']), 'ManageAuditItem', $arguments);
        $this->assertArrayNotHasKey('auditable', $partial['audit_item']);

        $full = $this->callTool(
            $this->userWithPermissions(['Read AuditItems', 'List Controls', 'List Implementations']), 'ManageAuditItem', $arguments
        );
        $this->assertSame($item->auditable_id, $full['audit_item']['auditable']['id']);
    }

    #[Test]
    public function an_audit_item_pointing_at_an_undeclared_type_never_prints_it(): void
    {
        $risk = Risk::factory()->create(['name' => 'Hidden risk']);
        $itemId = DB::table('audit_items')->insertGetId([
            'audit_id' => Audit::factory()->create()->id,
            'auditable_type' => Risk::class,
            'auditable_id' => $risk->id,
            'status' => 'Not Started',
            'effectiveness' => 'Not Assessed',
            'applicability' => 'Unknown',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = $this->callTool(
            $this->userWithPermissions(['Read AuditItems', 'List Controls', 'List Implementations']),
            'ManageAuditItem',
            ['action' => 'get', 'id' => $itemId],
        );

        $this->assertSame($itemId, $result['audit_item']['id']);
        $this->assertStringNotContainsString('Hidden risk', (string) json_encode($result));

        // A model may also name a polymorphic relation for its list view.
        $config = EntityConfig::get('audit_item');
        $cache = new \ReflectionProperty(EntityConfig::class, 'cache');
        $cache->setValue(null, ['audit_item' => [...(array) $config, 'list_relations' => ['auditable']]]);

        try {
            $list = $this->callTool(
                $this->userWithPermissions(['List AuditItems', 'List Controls', 'List Implementations']),
                'ManageAuditItem',
                ['action' => 'list'],
            );
        } finally {
            EntityConfig::clearCache();
        }

        $this->assertSame($itemId, $list['audit_items'][0]['id']);
        $this->assertArrayNotHasKey('auditable', $list['audit_items'][0]);
        $this->assertStringNotContainsString('Hidden risk', (string) json_encode($list));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function entityTypes(): array
    {
        return collect(['application', 'asset', 'audit', 'audit_item', 'control', 'implementation', 'policy', 'program', 'risk', 'standard', 'vendor'])
            ->mapWithKeys(fn (string $type): array => [$type => [$type]])
            ->all();
    }

    #[Test]
    public function the_entity_sweep_covers_every_entity(): void
    {
        $this->assertSame(array_keys(self::entityTypes()), EntityConfig::types());
    }

    /**
     * A caller holding only the parent's own permissions sees no relation or count beyond
     * the owner-like users and taxonomy terms that are part of the record.
     */
    #[Test]
    #[DataProvider('entityTypes')]
    public function a_caller_with_only_the_parent_permission_sees_no_other_relation(string $type): void
    {
        $config = EntityConfig::get($type);
        $this->assertNotNull($config);
        $model = new $config['model'];
        $record = $type === 'asset'
            ? Asset::factory()->create(['asset_tag' => 'AST-1', 'name' => 'Laptop'])
            : $config['model']::factory()->create();
        $plural = Str::plural(class_basename($config['model']));
        $tool = 'Manage'.class_basename($config['model']);

        $user = $this->userWithPermissions(["List {$plural}", "Read {$plural}"]);
        $detail = $this->callTool($user, $tool, ['action' => 'get', 'id' => $record->id])[Str::singular($config['plural'])];
        $list = $this->callTool($user, $tool, ['action' => 'list'])[$config['plural']];
        $this->assertNotEmpty($list);

        $checked = 0;
        foreach ([[$detail, $config['detail_relations'], ''], [$list[0], $config['list_relations'], ''], [$list[0], $config['list_counts'], '_count']] as [$output, $relations, $suffix]) {
            foreach ($relations as $name) {
                $relation = $model->{$name}();
                $related = $relation->getRelated()::class;
                // The vendor permissions also govern a vendor's portal accounts (VendorUserPolicy).
                if ($related === $config['model'] || $related === VendorUser::class || in_array($name, $config['owned_relations'] ?? [], true) || ($relation instanceof BelongsTo && in_array($related, [User::class, Taxonomy::class], true))) {
                    continue;
                }

                $this->assertArrayNotHasKey(Str::snake($name).$suffix, $output, "{$type}: {$name}{$suffix}");
                $checked++;
            }
        }
        $this->assertGreaterThan(0, $checked);
    }

    /**
     * @return array{SurveyTemplate, Survey, User}
     */
    private function approvedChecklist(): array
    {
        $approver = User::factory()->create(['name' => 'Approver Name']);
        $template = SurveyTemplate::create([
            'title' => 'Quarterly check',
            'status' => SurveyTemplateStatus::ACTIVE,
            'type' => SurveyType::INTERNAL_CHECKLIST,
            'created_by_id' => User::factory()->create(['name' => 'Creator Name'])->id,
            'default_assignee_id' => User::factory()->create(['name' => 'Default Assignee'])->id,
        ]);
        $question = SurveyQuestion::create([
            'survey_template_id' => $template->id,
            'question_text' => 'Is the door locked?',
            'question_type' => QuestionType::BOOLEAN,
            'sort_order' => 1,
        ]);
        $checklist = Survey::create([
            'survey_template_id' => $template->id,
            'title' => 'Q1 check',
            'status' => SurveyStatus::COMPLETED,
            'type' => SurveyType::INTERNAL_CHECKLIST,
            'created_by_id' => $template->created_by_id,
            'assigned_to_id' => $template->default_assignee_id,
            'approver_id' => $approver->id,
        ]);
        SurveyAnswer::create([
            'survey_id' => $checklist->id,
            'survey_question_id' => $question->id,
            'answer_value' => ['yes'],
        ]);

        return [$template, $checklist, $approver];
    }

    #[Test]
    public function a_checklist_shows_its_people_template_and_answers_to_a_checklist_reader(): void
    {
        [$template, $checklist, $approver] = $this->approvedChecklist();
        $user = $this->userWithPermissions(['List Checklists', 'Read Checklists']);

        $listed = $this->callTool($user, 'ManageChecklist', ['action' => 'list'])['checklists'][0];
        $detail = $this->callTool($user, 'ManageChecklist', ['action' => 'get', 'id' => $checklist->id])['checklist'];

        foreach ([$listed, $detail] as $item) {
            $this->assertSame(['id' => $approver->id, 'name' => 'Approver Name'], $item['approver']);
            $this->assertSame(['id' => $checklist->assigned_to_id, 'name' => 'Default Assignee'], $item['assigned_to']);
            $this->assertSame(['id' => $template->id, 'title' => 'Quarterly check'], $item['template']);
        }
        $this->assertSame('Creator Name', $detail['created_by']['name']);
        $this->assertSame(['yes'], $detail['questions'][0]['answer']);
    }

    #[Test]
    public function a_checklist_template_counts_its_checklists_only_for_a_caller_who_can_list_them(): void
    {
        [$template] = $this->approvedChecklist();

        foreach ([[[], null], [['List Surveys'], 1]] as [$extra, $count]) {
            $user = $this->userWithPermissions(['List ChecklistTemplates', 'Read ChecklistTemplates', 'Update ChecklistTemplates', ...$extra]);

            $listed = $this->callTool($user, 'ManageChecklistTemplate', ['action' => 'list'])['checklist_templates'][0];
            $detail = $this->callTool($user, 'ManageChecklistTemplate', ['action' => 'get', 'id' => $template->id])['checklist_template'];
            $updated = $this->callTool($user, 'ManageChecklistTemplate', [
                'action' => 'update', 'id' => $template->id, 'data' => ['description' => 'Changed'],
            ])['checklist_template'];

            $this->assertSame($count, $listed['checklists_count'] ?? null);
            $this->assertSame($count, $detail['checklists_count'] ?? null);
            $this->assertSame($count !== null, array_key_exists('checklists_count', $updated));
            $this->assertSame('Default Assignee', $listed['default_assignee']['name']);
            $this->assertSame('Creator Name', $detail['created_by']['name']);
            $this->assertCount(1, $detail['questions']);
        }
    }

    #[Test]
    public function a_checklist_made_from_another_kind_of_template_is_not_reachable(): void
    {
        [$template, $checklist] = $this->approvedChecklist();
        $template->update(['type' => SurveyType::VENDOR_ASSESSMENT, 'title' => 'Vendor questions']);
        $user = $this->userWithPermissions(['List Checklists', 'Read Checklists', 'Update Checklists', 'Delete Checklists']);

        $this->assertSame([], $this->callTool($user, 'ManageChecklist', ['action' => 'list'])['checklists']);

        foreach ([
            ['action' => 'get'],
            ['action' => 'update', 'data' => ['title' => 'Changed']],
            ['action' => 'approve', 'data' => ['approval_signature' => 'Me']],
            ['action' => 'delete', 'confirm' => true],
        ] as $arguments) {
            $result = $this->callTool($user, 'ManageChecklist', ['id' => $checklist->id, ...$arguments], succeeds: false);

            $this->assertSame("Checklist with ID {$checklist->id} not found.", $result['error']);
        }

        $this->assertSame('Q1 check', $checklist->fresh()?->title);
    }
}
