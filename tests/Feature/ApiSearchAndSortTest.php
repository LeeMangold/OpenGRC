<?php

namespace Tests\Feature;

use App\Enums\SurveyType;
use App\Http\Controllers\API\BaseApiController;
use App\Models\Asset;
use App\Models\Control;
use App\Models\Risk;
use App\Models\Standard;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\Vendor;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Searching and sorting a list with the names of the documentation, as a caller
 * who may list that one type of record.
 */
class ApiSearchAndSortTest extends TestCase
{
    use RefreshDatabase;

    private const string TERM = 'Quasar';

    /**
     * The permission and a way to make a record for each list, the columns a
     * search looks in, the names it can be sorted by, and values of some of
     * them in order.
     *
     * @return array<string, array{string, string, Closure(array<string, mixed>): Model, list<string>, list<string>, array<string, list<mixed>>}>
     */
    public static function lists(): array
    {
        return [
            'assets' => [
                'assets', 'List Assets',
                fn (array $values): Model => Asset::create(['name' => 'Laptop', 'asset_tag' => fake()->unique()->uuid(), ...$values]),
                ['name', 'asset_tag', 'serial_number', 'notes'],
                ['id', 'name', 'asset_type_id', 'created_at', 'updated_at'],
                ['name' => ['A', 'B', 'C']],
            ],
            'checklists' => [
                'checklists', 'List Checklists',
                fn (array $values): Model => Survey::create([
                    'survey_template_id' => SurveyTemplate::create(['title' => 'Review', 'type' => SurveyType::INTERNAL_CHECKLIST, 'created_by_id' => User::factory()->create()->id])->id,
                    'type' => SurveyType::INTERNAL_CHECKLIST, 'title' => 'Review', 'created_by_id' => User::factory()->create()->id, ...$values,
                ]),
                ['title', 'description'],
                ['id', 'title', 'status', 'due_date', 'completed_at', 'created_at', 'updated_at'],
                ['due_date' => ['2031-01-01', '2031-02-01', '2031-03-01']],
            ],
            'controls' => [
                'controls', 'List Controls',
                fn (array $values): Model => Control::factory()->create(['title' => 'Control', 'code' => 'X', 'description' => 'Text', ...$values]),
                ['code', 'title', 'description'],
                ['id', 'code', 'title', 'effectiveness', 'created_at', 'updated_at'],
                ['code' => ['AC-1', 'AC-2', 'AC-3']],
            ],
            'risks' => [
                'risks', 'List Risks',
                fn (array $values): Model => Risk::factory()->create(['name' => 'Risk', 'description' => 'Text', ...$values]),
                ['code', 'name', 'description'],
                ['id', 'code', 'name', 'status', 'inherent_likelihood', 'inherent_impact', 'inherent_risk', 'residual_likelihood', 'residual_impact', 'residual_risk', 'created_at', 'updated_at'],
                ['name' => ['A', 'B', 'C'], 'code' => ['R-1', 'R-2', 'R-3'], 'residual_risk' => [4, 9, 16], 'inherent_likelihood' => [1, 2, 3]],
            ],
            'standards' => [
                'standards', 'List Standards',
                fn (array $values): Model => Standard::factory()->create(['name' => 'Standard', 'code' => 'X', 'description' => 'Text', ...$values]),
                ['code', 'name', 'description'],
                ['id', 'code', 'name', 'status', 'created_at', 'updated_at'],
                ['name' => ['A', 'B', 'C']],
            ],
            'vendors' => [
                'vendors', 'List Vendors',
                fn (array $values): Model => Vendor::factory()->create(['name' => 'Vendor', 'description' => 'Text', ...$values]),
                ['name', 'description', 'contact_name', 'contact_email'],
                ['id', 'name', 'risk_rating', 'risk_score', 'created_at', 'updated_at'],
                // MySQL sorts the ratings by their place in the enum, SQLite by name. These two are in the same order in both.
                ['risk_score' => [10, 20, 30], 'risk_rating' => ['Low', 'Medium']],
            ],
        ];
    }

    /**
     * @return array<string, array{string, string, Closure(array<string, mixed>): Model, list<string>}>
     */
    public static function searches(): array
    {
        return array_map(fn (array $list): array => array_slice($list, 0, 4), self::lists());
    }

    /**
     * @param  Closure(array<string, mixed>): Model  $make
     * @param  list<string>  $searched
     */
    #[Test]
    #[DataProvider('searches')]
    public function a_search_finds_the_records_that_match(string $path, string $permission, Closure $make, array $searched): void
    {
        $token = $this->tokenOfAUserWith($permission);
        $make([]);
        $matches = array_map(fn (string $column): int => $make([$column => 'The '.self::TERM.' one'])->getKey(), $searched);

        $response = $this->list($token, $path, ['search' => self::TERM, 'sort' => 'id', 'direction' => 'asc']);

        $this->assertSame($matches, $response->json('data.*.id'));
    }

    /**
     * @param  Closure(array<string, mixed>): Model  $make
     * @param  list<string>  $searched
     * @param  list<string>  $sortable
     * @param  array<string, list<mixed>>  $sorted
     */
    #[Test]
    #[DataProvider('lists')]
    public function a_list_is_in_the_order_that_was_asked_for(string $path, string $permission, Closure $make, array $searched, array $sortable, array $sorted): void
    {
        $token = $this->tokenOfAUserWith($permission);

        foreach ($sorted as $column => $values) {
            // Not made in order, so the default order is wrong in one direction or in both.
            $ids = [];
            foreach (array_unique([1, ...array_keys($values)]) as $place) {
                $ids[$place] = $make([$column => $values[$place]])->getKey();
            }
            ksort($ids);
            $expected = array_values($ids);

            foreach (['asc' => $expected, 'desc' => array_reverse($expected)] as $direction => $order) {
                $listed = $this->list($token, $path, ['sort' => $column, 'direction' => $direction, 'per_page' => 100])->json('data.*.id');
                $this->assertSame($order, array_values(array_intersect($listed, $expected)), "{$column} {$direction}");
            }
        }

        // A name that is not in this list is ignored without an error.
        $this->assertSame($sortable, $this->sortableFields($path));

        foreach ($sortable as $field) {
            $this->assertNotEmpty($this->list($token, $path, ['sort' => $field])->json('data'), $field);
        }
    }

    /**
     * @return list<string>
     */
    private function sortableFields(string $path): array
    {
        $route = collect(Route::getRoutes()->getRoutes())->firstOrFail(fn (RegisteredRoute $route): bool => $route->uri() === "api/{$path}");
        $class = (string) $route->getControllerClass();

        return (new ReflectionProperty($class, 'sortableFields'))->getValue(app($class));
    }

    /**
     * @param  list<string>  $permissions
     */
    #[Test]
    #[TestWith([['List Controls', 'List Standards'], 2])]
    #[TestWith([['List Controls'], 0])]
    public function a_control_is_found_by_its_standard_by_a_caller_who_may_list_standards(array $permissions, int $found): void
    {
        $controls = [
            Control::factory()->create(['standard_id' => Standard::factory()->create(['name' => 'The '.self::TERM.' standard'])->id])->id,
            Control::factory()->create(['standard_id' => Standard::factory()->create(['code' => self::TERM])->id])->id,
        ];
        Control::factory()->create();

        $response = $this->list($this->tokenOfAUserWith(...$permissions), 'controls', ['search' => self::TERM, 'sort' => 'id', 'direction' => 'asc']);

        $this->assertSame(array_slice($controls, 0, $found), $response->json('data.*.id'));
    }

    #[Test]
    #[TestWith(['search'])]
    #[TestWith(['sort'])]
    #[TestWith(['direction'])]
    #[TestWith(['page'])]
    #[TestWith(['per_page'])]
    #[TestWith(['no_pagination'])]
    public function a_list_in_place_of_one_value_is_refused(string $parameter): void
    {
        $token = $this->tokenOfAUserWith(...Permission::where('guard_name', 'web')->pluck('name'));
        $paths = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RegisteredRoute $route): bool => is_subclass_of((string) $route->getControllerClass(), BaseApiController::class) && $route->getActionMethod() === 'index')
            ->map(fn (RegisteredRoute $route): string => $route->uri());
        $this->assertGreaterThanOrEqual(15, $paths->count());

        foreach ($paths as $path) {
            foreach (["{$parameter}[]=id", "{$parameter}[a][b]=id"] as $query) {
                $response = $this->withToken($token)->getJson("/{$path}?{$query}");
                $this->assertSame([422, [$parameter]], [$response->status(), array_keys($response->json('errors') ?? [])], "{$path}?{$query}");
            }
        }
    }

    #[Test]
    #[TestWith(['-5', 1])]
    #[TestWith(['0', 1])]
    #[TestWith(['2', 2])]
    #[TestWith(['1000', 100])]
    public function a_page_has_between_one_and_a_hundred_records(string $asked, int $perPage): void
    {
        $this->list($this->tokenOfAUserWith('List Standards'), 'standards', ['per_page' => $asked])->assertJsonPath('per_page', $perPage);
    }

    #[Test]
    public function a_caller_who_may_not_see_the_list_is_refused_before_the_parameters_are_looked_at(): void
    {
        $this->withToken($this->tokenOfAUserWith('List Assets'))->getJson('/api/standards?search[]=id')->assertForbidden();
    }

    private function tokenOfAUserWith(string ...$permissions): string
    {
        $user = User::factory()->create();
        $user->givePermissionTo(array_map(fn (string $name) => Permission::findByName($name, 'web'), $permissions));

        return $user->createToken('test')->plainTextToken;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function list(string $token, string $path, array $query): TestResponse
    {
        return $this->withToken($token)->getJson("/api/{$path}?".http_build_query($query))->assertOk();
    }
}
