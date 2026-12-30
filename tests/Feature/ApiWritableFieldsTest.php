<?php

namespace Tests\Feature;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Http\Controllers\API\BaseApiController;
use App\Models\Application;
use App\Models\Asset;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\DataRequestResponse;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\Program;
use App\Models\Risk;
use App\Models\Standard;
use App\Models\User;
use App\Models\Vendor;
use BackedEnum;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * What the API accepts has to reach the column of that name, and what the column cannot hold has
 * to be refused with a message on the field.
 */
class ApiWritableFieldsTest extends TestCase
{
    use RefreshDatabase;

    /** Four bytes each, so 20000 of them are too many for a TEXT column but not for max:65535. */
    private const WIDE_TEXT_LENGTH = 20000;

    protected function setUp(): void
    {
        parent::setUp();

        // A test sends more requests than one user may in a minute.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function entities(): array
    {
        $names = ['standards', 'controls', 'risks', 'vendors', 'applications', 'assets', 'audits', 'programs', 'implementations', 'policies'];

        return array_combine($names, array_map(fn (string $name): array => [$name], $names));
    }

    #[Test]
    #[DataProvider('entities')]
    public function the_required_fields_are_enough_to_create_a_record(string $entity): void
    {
        [$modelClass, $permission, $minimal] = $this->definition($entity);
        $this->actAsUserWith("Create $permission");

        $id = $this->postJson("/api/$entity", $minimal)->assertCreated()->json('data.id');

        $this->assertStored($minimal, $modelClass::findOrFail($id));

        foreach (array_keys($minimal) as $field) {
            $this->postJson("/api/$entity", Arr::except($minimal, $field))->assertStatus(422)->assertJsonValidationErrorFor($field);
        }

        $this->assertSame(1, $modelClass::query()->whereKeyNot($this->existing($entity))->count());
    }

    #[Test]
    #[DataProvider('entities')]
    public function every_accepted_field_is_stored_on_create_and_on_update(string $entity): void
    {
        [$modelClass, $permission, , $full, $changed] = $this->definition($entity);
        $full = $this->managedBy($this->actAsUserWith("Create $permission", "Update $permission", "Read $permission"), $entity, $full);

        $this->assertSame([], array_diff(array_keys($full), array_keys($changed)), 'A field without a changed value');

        $id = $this->postJson("/api/$entity", $full)->assertCreated()->json('data.id');
        $this->assertStored($full, $modelClass::findOrFail($id));
        $this->putJson("/api/$entity/$id", $this->getJson("/api/$entity/$id")->assertOk()->json('data'))->assertOk();
        $this->assertStored($full, $modelClass::findOrFail($id));

        foreach ($changed as $field => $value) {
            $this->assertNotEquals($full[$field], $value, "$field does not change");
            $this->putJson("/api/$entity/$id", [$field => $value])->assertOk();
            $this->assertStored([...$full, ...Arr::only($changed, $field)], $modelClass::findOrFail($id));
            $full[$field] = $value;
        }

        // Sending a record back as it is changes nothing.
        $this->putJson("/api/$entity/$id", $this->getJson("/api/$entity/$id")->assertOk()->json('data'))->assertOk();
        $this->assertStored($full, $modelClass::findOrFail($id));
    }

    #[Test]
    #[DataProvider('entities')]
    public function a_value_that_cannot_be_stored_is_refused(string $entity): void
    {
        [$modelClass, $permission, $minimal, $full, , $refused] = $this->definition($entity);
        $full = $this->managedBy($this->actAsUserWith("Create $permission", "Update $permission"), $entity, $full);
        $id = $this->postJson("/api/$entity", $full)->assertCreated()->json('data.id');
        $count = $modelClass::count();

        foreach ($refused as $field => $values) {
            // No column takes a list, and tags take one of texts.
            foreach ([...$values, [['x']]] as $value) {
                $this->assertRefused('POST', "/api/$entity", [...$minimal, $field => $value], $field);
                $this->assertRefused('PUT', "/api/$entity/$id", [$field => $value], $field);
            }
        }

        $this->assertSame($count, $modelClass::count());
        $this->assertStored($full, $modelClass::findOrFail($id));
    }

    #[Test]
    #[DataProvider('entities')]
    public function changing_and_creating_a_record_take_their_own_permissions(string $entity): void
    {
        [$modelClass, $permission, $minimal] = $this->definition($entity);
        $record = $modelClass::create($minimal);
        $count = $modelClass::count();
        $before = $record->fresh()->getAttributes();

        $this->actAsUserWith("List $permission", "Read $permission", "Update $permission", "Delete $permission");
        $this->postJson("/api/$entity", $minimal)->assertForbidden();

        $this->actAsUserWith("List $permission", "Read $permission", "Create $permission", "Delete $permission");
        $this->putJson("/api/$entity/{$record->getKey()}", $minimal)->assertForbidden();

        $this->assertSame($count, $modelClass::count());
        $this->assertSame($before, $record->fresh()->getAttributes());
    }

    #[Test]
    public function a_name_that_never_matched_a_column_is_refused(): void
    {
        $old = [
            'standards' => ['title'],
            'controls' => ['identifier', 'status'],
            'risks' => ['title', 'mitigation', 'likelihood', 'impact', 'risk_level', 'risk_owner_id'],
            'vendors' => ['website', 'risk_level'],
            'applications' => ['application_owner_id', 'version'],
            'assets' => ['description', 'asset_type', 'asset_owner_id', 'location', 'status'],
        ];

        foreach ($old as $entity => $fields) {
            [$modelClass, $permission, $minimal] = $this->definition($entity);
            $this->actAsUserWith("Create $permission", "Update $permission");
            $record = $modelClass::create($minimal);

            foreach ($fields as $field) {
                $this->assertRefused('POST', "/api/$entity", [...$minimal, $field => 'x'], $field);
                $this->assertRefused('PUT', "/api/$entity/{$record->getKey()}", [$field => 'x'], $field);
            }
        }
    }

    #[Test]
    public function a_value_that_the_server_sets_is_not_taken_from_the_caller(): void
    {
        $server = [
            'risks' => ['inherent_risk' => 25, 'residual_risk' => 25],
            'vendors' => ['logo' => 'vendor-logos/x.png', 'risk_score' => 99, 'risk_score_calculated_at' => '2020-01-01'],
            'applications' => ['logo' => 'application-logos/x.png'],
            'assets' => ['image_url' => 'assets/x.png', 'created_by' => 999, 'updated_by' => 999],
            'policies' => ['document_path' => 'policies/x.pdf', 'created_by' => 999],
        ];

        foreach ($server as $entity => $values) {
            [$modelClass, $permission, $minimal] = $this->definition($entity);
            $this->actAsUserWith("Create $permission", "Update $permission");

            $id = $this->postJson("/api/$entity", [...$minimal, ...$values, 'id' => 4711])->assertCreated()->json('data.id');
            $this->putJson("/api/$entity/$id", [...$values, 'id' => 4711])->assertOk();
            $stored = $modelClass::findOrFail($id);

            $this->assertNotSame(4711, $id);
            foreach ($values as $field => $value) {
                $this->assertNotEquals($value, $stored->getRawOriginal($field), "$entity.$field");
            }
        }
    }

    #[Test]
    public function the_scores_of_a_risk_follow_from_its_likelihood_and_impact(): void
    {
        $this->actAsUserWith('Create Risks', 'Update Risks');
        $scores = fn (int $id): array => array_values(array_map(intval(...), Risk::findOrFail($id)->only(['inherent_risk', 'residual_risk'])));

        $id = $this->postJson('/api/risks', ['code' => 'R-1', 'name' => 'Fire'])->assertCreated()->json('data.id');
        $this->assertSame([9, 9], $scores($id));

        $id = $this->postJson('/api/risks', ['code' => 'R-2', 'name' => 'Flood', 'inherent_likelihood' => 5, 'residual_impact' => 1])->assertCreated()->json('data.id');
        $this->assertSame([15, 3], $scores($id));

        $this->putJson("/api/risks/$id", ['inherent_impact' => 4])->assertOk()->assertJsonPath('data.inherent_risk', 20);
        $this->assertSame([20, 3], $scores($id));

        $this->putJson("/api/risks/$id", ['residual_likelihood' => 2, 'residual_impact' => 5])->assertOk();
        $this->assertSame([20, 10], $scores($id));

        // A score that was stored some other way stays until something it depends on changes.
        Risk::whereKey($id)->update(['inherent_risk' => 7]);
        $this->putJson("/api/risks/$id", ['name' => 'High water'])->assertOk();
        $this->assertSame([7, 10], $scores($id));
    }

    #[Test]
    public function a_code_in_the_trash_is_still_taken(): void
    {
        foreach (['standards' => 'code', 'controls' => 'code', 'implementations' => 'code', 'policies' => 'code', 'assets' => 'asset_tag'] as $entity => $field) {
            [$modelClass, $permission, $minimal] = $this->definition($entity);
            $this->actAsUserWith("Create $permission", "Update $permission");
            $modelClass::create([...$minimal, $field => 'TAKEN'])->delete();
            $record = $modelClass::create([...$minimal, $field => 'FREE']);

            $this->assertRefused('POST', "/api/$entity", [...$minimal, $field => 'TAKEN'], $field);
            $this->assertRefused('PUT', "/api/$entity/{$record->getKey()}", [$field => 'TAKEN'], $field);
            $this->putJson("/api/$entity/{$record->getKey()}", [$field => 'FREE'])->assertOk();
        }
    }

    #[Test]
    public function a_reference_to_something_in_the_trash_can_stay_but_not_be_chosen(): void
    {
        $references = [
            'controls' => ['standard_id' => fn (): Standard => Standard::factory()->create(), 'control_owner_id' => fn (): User => User::factory()->create()],
            'vendors' => ['vendor_manager_id' => fn (): User => User::factory()->create()],
            'applications' => ['vendor_id' => fn (): Vendor => Vendor::factory()->create(), 'owner_id' => fn (): User => User::factory()->create()],
            'assets' => [
                'asset_type_id' => fn (): Taxonomy => $this->term(),
                'parent_asset_id' => fn (): Asset => Asset::create(['asset_tag' => uniqid(), 'name' => 'Rack']),
                'assigned_to_user_id' => fn (): User => User::factory()->create(),
            ],
            'audits' => ['sid' => fn (): Standard => Standard::factory()->create(), 'manager_id' => fn (): User => User::factory()->create()],
            'programs' => ['program_manager_id' => fn (): User => User::factory()->create()],
            'implementations' => ['implementation_owner_id' => fn (): User => User::factory()->create()],
            'policies' => ['department_id' => fn (): Taxonomy => $this->term(), 'owner_id' => fn (): User => User::factory()->create()],
        ];

        foreach ($references as $entity => $targets) {
            [$modelClass, $permission, $minimal] = $this->definition($entity);
            $this->actAsUserWith("Create $permission", "Update $permission");

            foreach ($targets as $field => $make) {
                $kept = $make();
                $other = $make();
                $record = $modelClass::create([...$minimal, ...$this->uniqueValue($entity), $field => $kept->getKey()]);
                $kept->delete();
                $other->delete();

                $this->putJson("/api/$entity/{$record->getKey()}", [$field => $kept->getKey()])->assertOk();
                $this->assertRefused('PUT', "/api/$entity/{$record->getKey()}", [$field => $other->getKey()], $field);
                $this->assertRefused('POST', "/api/$entity", [...$minimal, $field => $kept->getKey()], $field);
                $this->assertEquals($kept->getKey(), $record->fresh()->getAttribute($field));
            }
        }
    }

    #[Test]
    public function an_asset_is_not_its_own_parent_and_its_warranty_ends_after_it_starts(): void
    {
        $this->actAsUserWith('Create Assets', 'Update Assets');
        $asset = Asset::create(['asset_tag' => 'A-1', 'name' => 'Laptop', 'warranty_start_date' => '2025-01-01']);

        foreach ([$asset->id, "+{$asset->id}"] as $id) {
            $this->assertRefused('PUT', "/api/assets/{$asset->id}", ['parent_asset_id' => $id], 'parent_asset_id');
        }

        $this->assertRefused('PUT', "/api/assets/{$asset->id}", ['warranty_end_date' => '2025-01-01'], 'warranty_end_date');
        $this->assertRefused('POST', '/api/assets', ['asset_tag' => 'A-2', 'name' => 'Laptop', 'warranty_start_date' => '2025-01-01', 'warranty_end_date' => '2024-01-01'], 'warranty_end_date');
        $this->putJson("/api/assets/{$asset->id}", ['warranty_end_date' => '2025-01-02'])->assertOk();
        $this->assertRefused('PUT', "/api/assets/{$asset->id}", ['warranty_start_date' => '2025-01-02'], 'warranty_end_date');
        $this->putJson("/api/assets/{$asset->id}", ['warranty_start_date' => null])->assertOk();
    }

    #[Test]
    public function the_text_of_a_response_has_to_fit_its_column(): void
    {
        $user = $this->actAsUserWith('Update DataRequestResponses', 'Read DataRequestResponses');
        $response = DataRequestResponse::factory()->create(['requestee_id' => $user->id, 'response' => 'Before', 'status' => 'Pending']);
        $url = "/api/data-request-responses/{$response->id}";

        foreach ($this->tooLargeHtml() as $text) {
            $this->assertRefused('PUT', $url, ['response' => $text], 'response');
        }

        $this->putJson($url, ['response' => 'After'])->assertOk();
        $this->assertSame('After', $response->fresh()->response);
    }

    #[Test]
    public function a_user_only_takes_a_role_that_users_can_have(): void
    {
        $this->actAsUserWith('Create Users', 'Update Users');
        $user = User::factory()->create();
        Role::create(['name' => 'Portal role', 'guard_name' => 'portal']);
        Role::create(['name' => 'Reader', 'guard_name' => 'web']);

        foreach (['Portal role', 'Nobody', ['Reader'], 7] as $role) {
            $this->assertRefused('PUT', "/api/users/{$user->id}", ['roles' => ['Reader', $role]], 'roles');
        }

        $this->assertSame([], $user->fresh()->getRoleNames()->all());
        $this->putJson("/api/users/{$user->id}", ['roles' => ['Reader']])->assertOk();
        $this->assertSame(['Reader'], $user->fresh()->getRoleNames()->all());
    }

    #[Test]
    public function only_a_record_that_is_kept_after_deletion_has_a_restore_route(): void
    {
        $controllers = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route): bool => $route->getActionMethod() === 'restore' && is_subclass_of($route->getControllerClass(), BaseApiController::class))
            ->map(fn ($route): string => $route->getControllerClass());

        $this->assertNotEmpty($controllers);
        $this->actAsUserWith('Update Audits', 'Update AuditItems', 'Update Programs', 'Update Risks');

        foreach (['audits' => Audit::class, 'audit-items' => AuditItem::class, 'programs' => Program::class, 'risks' => Risk::class] as $path => $modelClass) {
            $this->postJson("/api/$path/{$modelClass::factory()->create()->getKey()}/restore")->assertNotFound();
        }

        foreach ($controllers as $class) {
            $modelClass = (new ReflectionProperty($class, 'modelClass'))->getValue(app($class));
            $this->assertContains(SoftDeletes::class, class_uses_recursive($modelClass), "$class cannot restore a record");
        }
    }

    /**
     * The model, the name in its permissions, a body with only the required fields, a body with
     * every field, other values for all of them, and values that each field refuses.
     *
     * @return array{class-string<Model>, string, array<string, mixed>, array<string, mixed>, array<string, mixed>, array<string, list<mixed>>}
     */
    private function definition(string $entity): array
    {
        $user = fn (): int => User::factory()->create()->id;
        $required = fn (int $max): array => [null, '', 7, str_repeat('x', $max + 1)];
        $optional = fn (int $max): array => [7, str_repeat('x', $max + 1)];
        $enum = [null, '', 'Nope', 7];
        $reference = [999999, 'x', 1.5];
        $requiredReference = [null, ...$reference];
        $date = ['x', '+10000-01-01', '0999-12-31', 20310115];
        $time = ['x', '2040-01-01', '1960-01-01', 20310115];

        return match ($entity) {
            'standards' => [Standard::class, 'Standards',
                $minimal = ['code' => 'S-1', 'name' => 'Standard', 'description' => 'Text', 'authority' => 'Body'],
                [...$minimal, 'reference_url' => 'https://example.com/a', 'status' => 'In Scope'],
                ['code' => 'S-2', 'name' => 'Other', 'description' => 'Other text', 'authority' => 'Other body', 'reference_url' => null, 'status' => 'Not in Scope'],
                ['code' => $required(255), 'name' => $required(255), 'description' => $required(65535), 'authority' => $required(255), 'reference_url' => ['x', 'https://example.com/'.str_repeat('x', 255)], 'status' => $enum],
            ],
            'controls' => [Control::class, 'Controls',
                $minimal = ['standard_id' => Standard::factory()->create()->id, 'code' => 'C-1', 'title' => 'Control', 'description' => 'Text'],
                [...$minimal, 'discussion' => 'Talk', 'test' => 'Try', 'type' => 'Technical', 'category' => 'Detective', 'enforcement' => 'Optional', 'effectiveness' => 'Effective', 'applicability' => 'Applicable', 'control_owner_id' => $user()],
                ['standard_id' => Standard::factory()->create()->id, 'code' => 'C-2', 'title' => str_repeat('t', 1024), 'description' => 'Other', 'discussion' => null, 'test' => null, 'type' => 'Physical', 'category' => 'Recovery', 'enforcement' => 'Addressable', 'effectiveness' => 'Not Effective', 'applicability' => 'Not Applicable', 'control_owner_id' => null],
                ['standard_id' => $requiredReference, 'code' => $required(255), 'title' => $required(1024), 'description' => $required(65535), 'discussion' => $optional(65535), 'test' => $optional(65535), 'type' => $enum, 'category' => $enum, 'enforcement' => $enum, 'effectiveness' => $enum, 'applicability' => $enum, 'control_owner_id' => $reference],
            ],
            'risks' => [Risk::class, 'Risks',
                $minimal = ['code' => 'R-1', 'name' => 'Risk'],
                [...$minimal, 'description' => 'Text', 'status' => 'Assessed', 'inherent_likelihood' => 5, 'inherent_impact' => 4, 'residual_likelihood' => 2, 'residual_impact' => 1, 'is_active' => false],
                ['code' => 'R-2', 'name' => 'Other', 'description' => null, 'status' => 'Closed', 'inherent_likelihood' => 1, 'inherent_impact' => 2, 'residual_likelihood' => 4, 'residual_impact' => 5, 'is_active' => true],
                ['code' => $required(255), 'name' => $required(255), 'description' => [7, ...$this->tooLargeText()], 'status' => $enum, ...array_fill_keys(['inherent_likelihood', 'inherent_impact', 'residual_likelihood', 'residual_impact'], [null, 0, 6, 1.5, 'High']), 'is_active' => [null, 'x', 2]],
            ],
            'vendors' => [Vendor::class, 'Vendors',
                $minimal = ['name' => 'Vendor', 'vendor_manager_id' => $user()],
                [...$minimal, 'description' => 'Text', 'url' => 'https://example.com', 'contact_name' => 'Ann', 'contact_email' => 'ann@example.com', 'contact_phone' => '555', 'address' => 'Street 1', 'status' => 'Accepted', 'risk_rating' => 'Very Low', 'notes' => 'Note'],
                ['name' => 'Other', 'vendor_manager_id' => $user(), 'description' => null, 'url' => null, 'contact_name' => null, 'contact_email' => null, 'contact_phone' => null, 'address' => null, 'status' => 'Terminated', 'risk_rating' => 'Critical', 'notes' => null],
                ['name' => $required(255), 'vendor_manager_id' => $requiredReference, 'description' => $optional(65535), 'url' => ['x', 'https://example.com/'.str_repeat('x', 512)], 'contact_name' => $optional(255), 'contact_email' => ['x', str_repeat('x', 250).'@example.com'], 'contact_phone' => $optional(255), 'address' => [7, ...$this->tooLargeText()], 'status' => $enum, 'risk_rating' => $enum, 'notes' => $optional(65535)],
            ],
            'applications' => [Application::class, 'Applications',
                $minimal = ['name' => 'App', 'owner_id' => $user(), 'vendor_id' => Vendor::factory()->create()->id],
                [...$minimal, 'type' => 'SaaS', 'status' => 'Limited', 'description' => 'Text', 'url' => 'https://example.com', 'notes' => 'Note'],
                ['name' => 'Other', 'owner_id' => $user(), 'vendor_id' => Vendor::factory()->create()->id, 'type' => 'Desktop', 'status' => 'Expired', 'description' => null, 'url' => null, 'notes' => null],
                ['name' => $required(255), 'owner_id' => $requiredReference, 'vendor_id' => $requiredReference, 'type' => $enum, 'status' => $enum, 'description' => $optional(65535), 'url' => ['x', 'https://example.com/'.str_repeat('x', 512)], 'notes' => $optional(65535)],
            ],
            'assets' => $this->assetDefinition($required, $optional, $reference, $date, $time),
            'audits' => [Audit::class, 'Audits',
                $minimal = ['title' => 'Audit', 'audit_type' => 'standards', 'start_date' => '2025-01-01', 'end_date' => '2025-06-01'],
                [...$minimal, 'description' => 'Text', 'status' => 'In Progress', 'manager_id' => $user(), 'program_id' => Program::factory()->create()->id, 'sid' => Standard::factory()->create()->id],
                ['title' => 'Other', 'audit_type' => 'program', 'start_date' => '2025-02-01', 'end_date' => '2025-07-01', 'description' => null, 'status' => 'Completed', 'manager_id' => null, 'program_id' => null, 'sid' => null],
                ['title' => $required(255), 'audit_type' => $enum, 'start_date' => [null, ...$date], 'end_date' => [null, ...$date], 'description' => [7], 'status' => $enum, 'manager_id' => $reference, 'program_id' => $reference, 'sid' => $reference],
            ],
            'programs' => [Program::class, 'Programs',
                $minimal = ['name' => 'Program', 'scope_status' => 'In Scope'],
                [...$minimal, 'description' => 'Text', 'program_manager_id' => $user()],
                ['name' => 'Other', 'scope_status' => 'Pending Review', 'description' => null, 'program_manager_id' => null],
                ['name' => $required(255), 'scope_status' => $enum, 'description' => [7], 'program_manager_id' => $reference],
            ],
            'implementations' => [Implementation::class, 'Implementations',
                $minimal = ['title' => 'Implementation'],
                [...$minimal, 'code' => 'I-1', 'details' => 'Text', 'notes' => 'Note', 'test_procedure' => 'Try', 'status' => 'Implemented', 'effectiveness' => 'Effective', 'implementation_owner_id' => $user()],
                ['title' => 'Other', 'code' => 'I-2', 'details' => null, 'notes' => null, 'test_procedure' => null, 'status' => 'Not Implemented', 'effectiveness' => 'Not Effective', 'implementation_owner_id' => null],
                ['title' => $required(255), 'code' => $optional(255), ...array_fill_keys(['details', 'notes', 'test_procedure'], [7, ...$this->tooLargeHtml()]), 'status' => $enum, 'effectiveness' => $enum, 'implementation_owner_id' => $reference],
            ],
            'policies' => [Policy::class, 'Policies',
                $minimal = ['code' => 'P-1', 'name' => 'Policy'],
                [...$minimal, 'document_type' => 'standard', 'policy_scope' => 'All', 'purpose' => 'Why', 'body' => 'Text', 'scope_id' => $this->term()->id, 'department_id' => $this->term()->id, 'status_id' => $this->term()->id, 'owner_id' => $user(), 'effective_date' => '2025-01-01', 'retired_date' => '2026-01-01', 'revision_history' => [['version' => '1', 'date' => '2025-01-01', 'author' => 'Ann', 'changes' => 'First']]],
                ['code' => 'P-2', 'name' => 'Other', 'document_type' => 'procedure', 'policy_scope' => null, 'purpose' => null, 'body' => null, 'scope_id' => null, 'department_id' => null, 'status_id' => null, 'owner_id' => null, 'effective_date' => null, 'retired_date' => null, 'revision_history' => null],
                ['code' => $required(255), 'name' => $required(255), 'document_type' => $enum, 'policy_scope' => [7], 'purpose' => [7], 'body' => [7], 'scope_id' => $reference, 'department_id' => $reference, 'status_id' => $reference, 'owner_id' => $reference, 'effective_date' => $date, 'retired_date' => $date],
            ],
            default => throw new LogicException($entity),
        };
    }

    /**
     * @param  Closure(int): list<mixed>  $required
     * @param  Closure(int): list<mixed>  $optional
     * @param  list<mixed>  $reference
     * @param  list<mixed>  $date
     * @param  list<mixed>  $time
     * @return array{class-string<Model>, string, array<string, mixed>, array<string, mixed>, array<string, mixed>, array<string, list<mixed>>}
     */
    private function assetDefinition(Closure $required, Closure $optional, array $reference, array $date, array $time): array
    {
        $texts = [
            'serial_number', 'manufacturer', 'model', 'processor', 'storage_type', 'graphics_card', 'mac_address', 'ip_address', 'hostname', 'operating_system', 'os_version',
            'building', 'floor', 'room', 'cloud_provider', 'purchase_order_number', 'invoice_number', 'depreciation_method', 'warranty_type', 'warranty_provider',
            'support_contract_number', 'disposal_method', 'license_type', 'endpoint_agent_id', 'alternative_name',
        ];
        $counts = ['ram_gb', 'storage_capacity_gb', 'expected_life_years', 'license_seats'];
        $amounts = ['purchase_price', 'current_value', 'residual_value', 'cost_per_hour'];
        $dates = [
            'purchase_date', 'warranty_start_date', 'support_expiry_date', 'received_date', 'deployment_date', 'last_audit_date', 'next_audit_date', 'retirement_date', 'disposal_date', 'license_expiry_date',
        ];
        $times = ['assigned_at', 'last_maintenance_date', 'next_maintenance_date', 'last_security_scan'];
        $terms = [
            'asset_type_id', 'category_id', 'status_id', 'location_id', 'department_id', 'supplier_id', 'condition_id', 'compliance_status_id', 'data_classification_id', 'asset_exposure_id', 'asset_criticality_id',
        ];
        $switches = ['encryption_enabled', 'antivirus_installed', 'is_active'];
        $nullable = [
            ...$texts, ...$counts, ...$amounts, 'depreciation_rate', 'screen_size', ...$dates, 'warranty_end_date', ...$times, ...$terms,
            'assigned_to_user_id', 'parent_asset_id', 'maintenance_notes', 'notes', 'license_key', 'tags',
        ];
        $minimal = ['asset_tag' => 'A-1', 'name' => 'Asset'];

        return [Asset::class, 'Assets', $minimal,
            [
                ...$minimal,
                // Each its own value, so none can end up in the column of another.
                ...array_combine($texts, array_map(fn (string $field): string => "$field value", $texts)),
                ...array_combine($counts, range(1, count($counts))),
                ...array_combine($amounts, ['99999999.99', '-0.50', '12.30', '7.00']),
                'depreciation_rate' => '999.99',
                'screen_size' => '99.99',
                ...array_combine($dates, array_map(fn (int $day): string => sprintf('2025-01-%02d', $day), range(1, count($dates)))),
                'warranty_end_date' => '2026-01-01',
                ...array_combine($times, array_map(fn (int $hour): string => sprintf('2025-01-01 %02d:30:00', $hour), range(1, count($times)))),
                ...array_combine($terms, array_map(fn (): int => $this->term()->id, $terms)),
                ...array_fill_keys($switches, false),
                'assigned_to_user_id' => User::factory()->create()->id,
                'parent_asset_id' => Asset::create(['asset_tag' => uniqid(), 'name' => 'Rack'])->id,
                'maintenance_notes' => 'Oil',
                'notes' => 'Note',
                'license_key' => str_repeat('é', 8000),
                'tags' => ['a', 'b'],
            ],
            ['asset_tag' => 'A-2', 'name' => 'Other', ...array_fill_keys($switches, true), ...array_fill_keys($nullable, null)],
            [
                'asset_tag' => $required(255),
                'name' => $required(255),
                ...array_fill_keys($texts, $optional(255)),
                ...array_fill_keys($counts, [-1, 2147483648, 1.5, 'x']),
                ...array_fill_keys($amounts, [100000000, -100000000, 1.234, '1e3', 'x']),
                'depreciation_rate' => [1000, 1.234, 'x'],
                'screen_size' => [100, -1, 'x'],
                ...array_fill_keys([...$dates, 'warranty_end_date'], $date),
                ...array_fill_keys($times, $time),
                ...array_fill_keys([...$terms, 'assigned_to_user_id', 'parent_asset_id'], $reference),
                ...array_fill_keys($switches, [null, 'x', 2]),
                ...array_fill_keys(['maintenance_notes', 'notes'], [7, ...$this->tooLargeText()]),
                'license_key' => $optional(8000),
                'tags' => ['x', ['a' => 'b']],
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private function tooLargeText(): array
    {
        return [str_repeat('x', 65536), str_repeat("\u{1F512}", self::WIDE_TEXT_LENGTH)];
    }

    /**
     * The last one only grows too large when it is written as HTML.
     *
     * @return list<string>
     */
    private function tooLargeHtml(): array
    {
        return [...$this->tooLargeText(), str_repeat('& ', 20000)];
    }

    /**
     * Only its manager gives an audit another status.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function managedBy(User $user, string $entity, array $values): array
    {
        return $entity === 'audits' ? [...$values, 'manager_id' => $user->id] : $values;
    }

    private function term(): Taxonomy
    {
        return Taxonomy::create(['name' => uniqid('Term '), 'type' => 'test']);
    }

    /**
     * @return list<int>
     */
    private function existing(string $entity): array
    {
        return $entity === 'assets' ? Asset::where('name', 'Rack')->pluck('id')->all() : [];
    }

    /**
     * @return array<string, string>
     */
    private function uniqueValue(string $entity): array
    {
        return match ($entity) {
            'assets' => ['asset_tag' => uniqid()],
            'controls', 'policies' => ['code' => uniqid()],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function assertRefused(string $method, string $url, array $body, string $field): void
    {
        $response = $this->json($method, $url, $body);
        $message = "$method $url $field: ".mb_substr((string) json_encode($body[$field] ?? null), 0, 60);

        $this->assertSame(422, $response->status(), $message);
        $this->assertNotEmpty(
            array_filter(array_keys($response->json('errors')), fn (string $key): bool => $key === $field || str_starts_with($key, "$field.")),
            $message,
        );
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    private function assertStored(array $expected, Model $record): void
    {
        foreach ($expected as $field => $value) {
            $stored = $record->getAttribute($field);

            if (is_array($value)) {
                // A database may return the keys inside a JSON value in another order.
                $this->assertEquals($value, $stored, $record::class.' '.$field);

                continue;
            }

            $stored = match (true) {
                $stored instanceof BackedEnum => $stored->value,
                $stored instanceof DateTimeInterface => $stored->format(strlen((string) $value) > 10 ? 'Y-m-d H:i:s' : 'Y-m-d'),
                default => $stored,
            };

            $this->assertSame(is_int($value) ? (string) $value : $value, is_int($value) ? (string) (int) $stored : $stored, $record::class.' '.$field);
        }
    }

    private function actAsUserWith(string ...$permissions): User
    {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        Sanctum::actingAs($user);

        return $user;
    }
}
