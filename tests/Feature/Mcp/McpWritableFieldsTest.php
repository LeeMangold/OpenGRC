<?php

namespace Tests\Feature\Mcp;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Enums\SurveyType;
use App\Mcp\EntityConfig;
use App\Models\Application;
use App\Models\Asset;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\Policy;
use App\Models\Risk;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\Vendor;
use App\Validation\RecordRules;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CallsMcpTools;
use Tests\Support\DescribesWritableFields;
use Tests\TestCase;

/**
 * The MCP tools take the values that the REST API takes, see ApiWritableFieldsTest, and refuse the
 * same ones.
 */
class McpWritableFieldsTest extends TestCase
{
    use CallsMcpTools;
    use DescribesWritableFields;
    use RefreshDatabase;

    private const TOOLS = [
        'standards' => 'ManageStandard',
        'controls' => 'ManageControl',
        'risks' => 'ManageRisk',
        'vendors' => 'ManageVendor',
        'applications' => 'ManageApplication',
        'assets' => 'ManageAsset',
        'audits' => 'ManageAudit',
        'programs' => 'ManageProgram',
        'implementations' => 'ManageImplementation',
        'policies' => 'ManagePolicy',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMcp(seeded: false);
        // Completing an audit stores its report.
        Storage::fake(config('filesystems.default'));
        // A test sends more requests than one user may in a minute.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    protected function tearDown(): void
    {
        EntityConfig::clearCache();

        parent::tearDown();
    }

    #[Test]
    public function every_tool_writes_by_the_rules_of_the_api(): void
    {
        foreach (EntityConfig::types() as $type) {
            $config = EntityConfig::get($type);
            $fields = RecordRules::of($config['model'])?->fields();

            $this->assertNotEmpty($fields, $type);
            $this->assertSame(array_keys($fields), $config['update_fields']);
            $this->assertSame(array_keys($fields), array_keys($config['create_fields']));
        }
    }

    #[Test]
    #[DataProvider('entities')]
    public function the_required_fields_are_enough_to_create_a_record(string $entity): void
    {
        [$modelClass, $permission, $minimal] = $this->definition($entity);
        $user = $this->userWithPermissions(["Create $permission"]);

        // The code of a policy is made up when there is none.
        foreach (array_keys(Arr::except($minimal, $entity === 'policies' ? 'code' : [])) as $field) {
            $this->assertRefused($this->create($user, $entity, ['id' => 1, ...Arr::except($minimal, $field)], false), $field);
        }

        $this->create($user, $entity, $minimal);

        $this->assertStored($minimal, $modelClass::query()->whereKeyNot($this->existing($entity))->sole());
    }

    #[Test]
    #[DataProvider('entities')]
    public function every_accepted_field_is_stored_on_create_and_on_update(string $entity): void
    {
        [$modelClass, $permission, , $full, $changed] = $this->definition($entity);
        $user = $this->userWithPermissions(["Create $permission", "Update $permission"]);
        $full = $this->managedBy($user, $entity, $full);

        $this->create($user, $entity, $full);
        $record = $modelClass::query()->whereKeyNot($this->existing($entity))->sole();
        $this->assertStored($full, $record);

        foreach ($changed as $field => $value) {
            $this->change($user, $entity, $record, [$field => $value]);
            $full[$field] = $value;
            $this->assertStored($full, $record->refresh());
        }
    }

    #[Test]
    #[DataProvider('entities')]
    public function a_value_that_cannot_be_stored_is_refused(string $entity): void
    {
        [$modelClass, $permission, $minimal, $full, , $refused] = $this->definition($entity);
        $user = $this->userWithPermissions(["Create $permission", "Update $permission"]);
        $record = $modelClass::create($full = $this->managedBy($user, $entity, $full));
        $minimal = array_replace($minimal, array_intersect_key(['code' => 'NEW', 'asset_tag' => 'NEW'], $minimal));
        $count = $modelClass::count();

        // No column takes a list, and tags take one of texts.
        $refused = array_map(fn (array $values): array => [...$values, [['x']]], $refused);

        foreach (range(0, max(array_map(count(...), $refused)) - 1) as $i) {
            $values = array_map(fn (array $values): mixed => $values[$i], array_filter($refused, fn (array $values): bool => array_key_exists($i, $values)));
            $creating = $values;

            if ($entity === 'policies' && in_array($creating['code'] ?? null, [null, ''], true)) {
                unset($creating['code']);
            }

            $this->assertRefused($this->create($user, $entity, [...$minimal, ...$creating], false), ...array_keys($creating));
            $this->assertRefused($this->change($user, $entity, $record, $values, false), ...array_keys($values));
        }

        $this->assertSame($count, $modelClass::count());
        $this->assertStored($full, $record->refresh());
    }

    #[Test]
    #[TestWith(['risks', 'title'])]
    #[TestWith(['controls', 'status'])]
    #[TestWith(['vendors', 'website'])]
    #[TestWith(['applications', 'version'])]
    #[TestWith(['assets', 'location'])]
    public function a_name_that_never_matched_a_column_is_refused(string $entity, string $field): void
    {
        [$modelClass, $permission, $minimal] = $this->definition($entity);
        $user = $this->userWithPermissions(["Update $permission"]);

        $this->assertRefused($this->change($user, $entity, $modelClass::create($minimal), [$field => 'x'], false), $field);
    }

    #[Test]
    #[TestWith(['risks', ['inherent_risk' => 25, 'residual_risk' => 25]])]
    #[TestWith(['vendors', ['logo' => 'vendor-logos/x.png', 'risk_score' => 99, 'risk_score_calculated_at' => '2020-01-01']])]
    #[TestWith(['applications', ['logo' => 'application-logos/x.png']])]
    #[TestWith(['assets', ['image_url' => 'assets/x.png', 'created_by' => 999, 'updated_by' => 999]])]
    #[TestWith(['policies', ['document_path' => 'policies/x.pdf', 'created_by' => 999]])]
    public function a_value_that_the_server_sets_is_not_taken_from_the_caller(string $entity, array $server): void
    {
        [$modelClass, $permission, $minimal] = $this->definition($entity);
        $user = $this->userWithPermissions(["Create $permission", "Update $permission"]);

        $this->create($user, $entity, [...$minimal, ...$server, 'id' => 4711]);
        $record = $modelClass::query()->whereKeyNot($this->existing($entity))->sole();
        $this->change($user, $entity, $record, [...$server, 'name' => 'Changed', 'id' => 4711]);
        $record->refresh();

        $this->assertSame('Changed', $record->getAttribute('name'));
        $this->assertNotSame(4711, $record->getKey());
        foreach ($server as $field => $value) {
            $this->assertNotEquals($value, $record->getRawOriginal($field), $field);
        }

        $result = $this->change($user, $entity, $record, $server, false);
        $this->assertStringStartsWith('No valid fields to update.', $result['error']);
        $this->assertArrayNotHasKey('validation_errors', $result);
    }

    #[Test]
    public function the_scores_of_a_risk_follow_from_its_likelihood_and_impact(): void
    {
        $user = $this->userWithPermissions(['Create Risks', 'Update Risks']);

        $created = $this->create($user, 'risks', ['code' => 'R-1', 'name' => 'Flood', 'inherent_likelihood' => 5, 'residual_impact' => 1])['risk'];
        $this->assertEquals([15, 3], [$created['inherent_risk'], $created['residual_risk']]);

        $changed = $this->change($user, 'risks', $risk = Risk::sole(), ['inherent_impact' => 4]);
        $this->assertSame(['inherent_impact'], $changed['updated_fields']);
        $this->assertEquals([20, 3], array_values($risk->refresh()->only(['inherent_risk', 'residual_risk'])));
    }

    #[Test]
    public function a_code_is_taken_also_by_a_record_in_the_trash(): void
    {
        foreach (['standards' => 'code', 'controls' => 'code', 'implementations' => 'code', 'policies' => 'code', 'assets' => 'asset_tag'] as $entity => $field) {
            [$modelClass, $permission, $minimal] = $this->definition($entity);
            $user = $this->userWithPermissions(["Create $permission", "Update $permission"]);
            $modelClass::create([...$minimal, $field => 'TRASHED'])->delete();
            $modelClass::create([...$minimal, $field => 'USED']);
            $record = $modelClass::create([...$minimal, $field => 'FREE']);

            $this->assertRefused($this->create($user, $entity, [...$minimal, $field => 'TRASHED'], false), $field);
            $this->assertRefused($this->change($user, $entity, $record, [$field => 'TRASHED'], false), $field);
            $this->change($user, $entity, $record, [$field => 'FREE']);

            foreach ([$this->create($user, $entity, [...$minimal, $field => 'USED'], false), $this->change($user, $entity, $record, [$field => 'USED'], false)] as $result) {
                $this->assertMatchesRegularExpression('/already (exists|been taken)/', (string) json_encode($result), $entity);
            }

            $this->assertSame('FREE', $record->refresh()->getAttribute($field));
        }
    }

    #[Test]
    public function a_reference_to_something_in_the_trash_can_stay_but_not_be_chosen(): void
    {
        $user = $this->userWithPermissions(['Create Applications', 'Update Applications']);
        [$kept, $other] = Vendor::factory()->count(2)->create()->all();
        $application = Application::factory()->create(['vendor_id' => $kept->id]);
        $kept->delete();
        $other->delete();

        $this->change($user, 'applications', $application, ['name' => 'Changed', 'vendor_id' => $kept->id]);
        $this->assertRefused($this->change($user, 'applications', $application, ['vendor_id' => $other->id], false), 'vendor_id');
        $this->assertRefused($this->create($user, 'applications', ['name' => 'New', 'owner_id' => $user->id, 'vendor_id' => $kept->id], false), 'vendor_id');

        $this->assertSame($kept->id, $application->refresh()->vendor_id);
    }

    #[Test]
    public function an_asset_is_not_its_own_parent_and_its_warranty_ends_after_it_starts(): void
    {
        $user = $this->userWithPermissions(['Update Assets']);
        $asset = Asset::create(['asset_tag' => 'A-1', 'name' => 'Laptop', 'warranty_start_date' => '2025-01-01']);

        $this->assertRefused($this->change($user, 'assets', $asset, ['parent_asset_id' => $asset->id], false), 'parent_asset_id');
        $this->assertRefused($this->change($user, 'assets', $asset, ['warranty_end_date' => '2025-01-01'], false), 'warranty_end_date');
        $this->change($user, 'assets', $asset, ['warranty_end_date' => '2025-01-02']);
    }

    #[Test]
    public function empty_text_clears_a_field_and_spaces_around_text_are_dropped(): void
    {
        $user = $this->userWithPermissions(['Update Vendors']);
        $vendor = Vendor::factory()->create(['notes' => 'Note', 'description' => 'Text']);

        $this->change($user, 'vendors', $vendor, ['notes' => '', 'description' => "  \n", 'name' => '  Acme ']);

        $this->assertSame([null, null, 'Acme'], array_values($vendor->refresh()->only(['notes', 'description', 'name'])));
    }

    #[Test]
    public function only_its_manager_changes_the_status_of_an_audit(): void
    {
        $manager = $this->userWithPermissions(['Create Audits', 'Update Audits']);
        $other = $this->userWithPermissions(['Create Audits', 'Update Audits']);
        $audit = Audit::factory()->create(['manager_id' => $manager->id, 'status' => 'Not Started']);
        $new = ['title' => 'New', 'audit_type' => 'standards', 'start_date' => '2030-01-01', 'end_date' => '2030-02-01', 'status' => 'In Progress'];

        foreach ([
            $this->change($other, 'audits', $audit, ['title' => 'Changed', 'status' => 'In Progress'], false),
            $this->create($other, 'audits', [...$new, 'manager_id' => $manager->id], false),
            $this->create($other, 'audits', $new, false),
        ] as $result) {
            $this->assertStringContainsString('do not have permission', $result['error']);
        }
        $this->assertSame(1, Audit::count());
        $this->assertNotSame('Changed', $audit->refresh()->title);

        // The status it already has is no change.
        $this->change($other, 'audits', $audit, ['title' => 'Changed', 'status' => 'Not Started']);
        $this->change($manager, 'audits', $audit, ['status' => 'In Progress']);
        $this->assertSame(['Changed', 'In Progress'], [$audit->refresh()->title, $audit->status->value]);
        $this->create($manager, 'audits', [...$new, 'manager_id' => $manager->id]);
        $this->assertSame('In Progress', Audit::where('title', 'New')->sole()->status->value);
    }

    #[Test]
    public function an_audit_item_names_something_that_can_be_audited(): void
    {
        $user = $this->userWithPermissions(['Create AuditItems', 'Update AuditItems']);
        $audit = Audit::factory()->create(['manager_id' => $user->id]);
        $new = ['audit_id' => $audit->id, 'auditable_type' => Control::class, 'auditable_id' => Control::factory()->create()->id];
        $trashed = Control::factory()->create();
        $trashed->delete();
        $refused = [
            'auditable_type' => [null, 'App\Models\User', 'x'],
            'auditable_id' => [null, 999999, $trashed->id, 'x'],
            'status' => [null, 'Nope'],
            'effectiveness' => ['Nope'],
            'applicability' => ['Nope'],
            'user_id' => [999999],
            'auditor_notes' => [str_repeat('x', 65536)],
            'notes' => ['Old name'],
        ];

        $this->create($user, 'audit_items', $new);
        $item = AuditItem::sole();
        $before = $item->getAttributes();

        foreach ($refused as $field => $values) {
            foreach ($values as $value) {
                $this->assertRefused($this->create($user, 'audit_items', [...$new, $field => $value], false), $field);
                $this->assertRefused($this->change($user, 'audit_items', $item, [$field => $value], false), $field);
            }
        }

        $this->assertSame($before, AuditItem::sole()->getAttributes());
    }

    #[Test]
    public function a_policy_gets_the_next_code_and_the_draft_status(): void
    {
        $draft = Taxonomy::where('slug', 'policy-status')->sole()->children()->where('name', 'Draft')->sole();
        Policy::factory()->create(['code' => 'POL-007'])->delete();
        $user = $this->userWithPermissions(['Create Policies']);

        $this->assertSame('POL-008', $this->create($user, 'policies', ['name' => 'First', 'code' => ' '])['policy']['code']);
        $this->assertSame('OWN-1', $this->create($user, 'policies', ['name' => 'Second', 'code' => 'OWN-1'])['policy']['code']);
        $this->assertSame([$draft->id, $draft->id], Policy::pluck('status_id')->all());
    }

    #[Test]
    public function a_taxonomy_term_fits_its_columns(): void
    {
        $user = $this->userWithPermissions(['Create Taxonomy', 'Update Taxonomy']);
        $type = Taxonomy::create(['name' => 'Colour', 'slug' => 'colour', 'type' => 'colour']);
        $term = Taxonomy::create(['name' => 'Red', 'slug' => 'red', 'type' => 'colour', 'parent_id' => $type->id]);
        Taxonomy::create(['name' => 'Gone', 'slug' => 'gone', 'type' => 'colour', 'parent_id' => $type->id])->delete();
        $create = fn (array $data, bool $succeeds = false): array => $this->callTool($user, 'ManageTaxonomy', ['action' => 'create', 'type' => 'colour', 'data' => $data], $succeeds);
        $update = fn (Taxonomy $record, array $data, bool $succeeds = false): array => $this->callTool($user, 'ManageTaxonomy', ['action' => 'update', 'id' => $record->id, 'data' => $data], $succeeds);
        $before = $term->fresh()->getAttributes();

        $refused = [
            // The slug of a name can be shorter than the name, or longer: "ß" takes two letters.
            'name' => [null, ' ', ['x'], str_repeat('x', 256), 'x'.str_repeat('!', 255), str_repeat('ß', 200)],
            'description' => [['x'], str_repeat('x', 1001)],
            'sort_order' => [null, -1, 2147483648, 'x'],
        ];
        foreach ($refused as $field => $values) {
            foreach ($values as $value) {
                $this->assertRefused($create(['name' => 'New', $field => $value]), $field);
                $this->assertRefused($update($term, [$field => $value]), $field);
            }
        }
        foreach ([['x'], str_repeat('x', 256), 'red', 'gone'] as $slug) {
            $this->assertRefused($create(['name' => 'New', 'slug' => $slug]), 'slug');
        }
        $this->assertStringContainsString('already exists', $create(['name' => 'Red'])['error']);

        $this->assertSame($before, $term->fresh()->getAttributes());
        $this->assertSame(1, $type->children()->count());

        $create(['name' => 'Yellow', 'slug' => '', 'description' => ''], true);
        $this->assertSame(['yellow', 'colour', null], array_values(Taxonomy::where('name', 'Yellow')->sole()->only(['slug', 'type', 'description'])));
        $update($term, ['sort_order' => 3, 'type' => 'other', 'parent_id' => null], true);
        $this->assertSame([3, 'colour', $type->id], array_values($term->fresh()->only(['sort_order', 'type', 'parent_id'])));

        // A name whose slug belongs to a term in the trash gets another slug.
        $this->assertSame('gone-1', $create(['name' => 'Gone'], true)['term']['slug']);
        $other = Taxonomy::create(['name' => 'Other', 'type' => 'colour', 'parent_id' => $type->id]);
        Taxonomy::create(['name' => 'Lost', 'slug' => 'lost', 'type' => 'colour', 'parent_id' => $type->id])->delete();
        $this->assertSame('lost-1', $update($other, ['name' => 'Lost'], true)['term']['slug']);

        Taxonomy::create(['name' => 'Taste', 'slug' => 'taste', 'type' => 'taste']);
        $this->assertRefused($update($type, ['name' => 'Taste']), 'name');
    }

    #[Test]
    public function a_changed_checklist_template_says_how_many_checklists_it_has(): void
    {
        $user = $this->userWithPermissions(['Update ChecklistTemplates', 'Update SurveyTemplates', 'Read ChecklistTemplates', 'Read SurveyTemplates', 'List Surveys', 'Read Surveys', 'List Checklists', 'Read Checklists']);
        $template = SurveyTemplate::create(['title' => 'Doors', 'type' => SurveyType::INTERNAL_CHECKLIST, 'created_by_id' => $user->id]);
        Survey::create(['survey_template_id' => $template->id, 'type' => SurveyType::INTERNAL_CHECKLIST, 'created_by_id' => $user->id]);

        $result = $this->callTool($user, 'ManageChecklistTemplate', ['action' => 'update', 'id' => $template->id, 'data' => ['title' => 'Windows']]);

        $this->assertSame(1, $result['checklist_template']['checklists_count']);
    }

    #[Test]
    #[TestWith(['asset-supplier'])]
    #[TestWith(['department'])]
    public function a_taxonomy_that_the_application_needs_is_kept(string $slug): void
    {
        $user = $this->userWithPermissions(['Update Taxonomy', 'Delete Taxonomy']);
        $type = Taxonomy::where('slug', $slug)->first() ?? Taxonomy::create(['name' => $slug, 'slug' => $slug, 'type' => 'test']);

        $this->assertTrue($this->callTool($user, 'ManageTaxonomy', ['action' => 'delete', 'id' => $type->id, 'confirm' => true], false)['is_protected']);
        // As on the web page, it can have another name and keeps its slug.
        $this->callTool($user, 'ManageTaxonomy', ['action' => 'update', 'id' => $type->id, 'data' => ['name' => 'Other name']]);
        $this->assertSame(['Other name', $slug], [$type->fresh()?->name, $type->fresh()?->slug]);
    }

    #[Test]
    public function terms_are_only_suggested_to_a_caller_who_may_list_them(): void
    {
        $type = Taxonomy::create(['name' => 'Colour', 'slug' => 'colour', 'type' => 'colour']);
        Taxonomy::create(['name' => 'Red', 'slug' => 'red', 'type' => 'colour', 'parent_id' => $type->id]);
        $get = fn (array $permissions): array => $this->callTool($this->userWithPermissions($permissions), 'ManageTaxonomy', ['action' => 'get', 'type' => 'colour', 'name' => 'Blue'], false);

        $this->assertArrayNotHasKey('available_terms', $get(['Read Taxonomy']));
        $this->assertSame(['Red'], $get(['Read Taxonomy', 'List Taxonomy'])['available_terms']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function create(User $user, string $entity, array $data, bool $succeeds = true): array
    {
        return $this->callTool($user, self::TOOLS[$entity] ?? 'ManageAuditItem', ['action' => 'create', 'data' => $data], $succeeds);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function change(User $user, string $entity, Model $record, array $data, bool $succeeds = true): array
    {
        return $this->callTool($user, self::TOOLS[$entity] ?? 'ManageAuditItem', ['action' => 'update', 'id' => $record->getKey(), 'data' => $data], $succeeds);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function assertRefused(array $result, string ...$fields): void
    {
        $this->assertSame('Validation failed', $result['error'], (string) json_encode($result));

        foreach ($fields as $field) {
            $this->assertNotEmpty(
                array_filter(array_keys($result['validation_errors']), fn (string $key): bool => $key === "data.$field" || str_starts_with($key, "data.$field.")),
                "$field: ".json_encode($result),
            );
        }
    }
}
