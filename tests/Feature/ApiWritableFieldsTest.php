<?php

namespace Tests\Feature;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Http\Controllers\API\BaseApiController;
use App\Models\Asset;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\DataRequestResponse;
use App\Models\Program;
use App\Models\Risk;
use App\Models\Standard;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\DescribesWritableFields;
use Tests\TestCase;

/**
 * What the API accepts has to reach the column of that name, and what the column cannot hold has
 * to be refused with a message on the field.
 */
class ApiWritableFieldsTest extends TestCase
{
    use DescribesWritableFields;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Completing an audit stores its report.
        Storage::fake(config('filesystems.default'));
        // A test sends more requests than one user may in a minute.
        $this->withoutMiddleware(ThrottleRequests::class);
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
