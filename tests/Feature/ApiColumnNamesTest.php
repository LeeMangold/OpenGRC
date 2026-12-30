<?php

namespace Tests\Feature;

use App\Http\Controllers\API\AssetController;
use App\Http\Controllers\API\BaseApiController;
use App\Http\Controllers\API\ChecklistController;
use App\Http\Controllers\API\ControlController;
use App\Http\Controllers\API\RiskController;
use App\Http\Controllers\API\StandardController;
use App\Http\Controllers\API\VendorController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Tests\TestCase;

/**
 * A search or sort on a name that is not a column is a database error for the caller.
 */
class ApiColumnNamesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Names that are wrong today. Remove an entry together with its fix.
     */
    private const KNOWN = [
        AssetController::class => ['searchableFields' => ['description'], 'sortableFields' => ['asset_type']],
        ChecklistController::class => ['sortableFields' => ['approved_at']],
        ControlController::class => ['searchableFields' => ['identifier'], 'sortableFields' => ['identifier', 'status']],
        RiskController::class => ['searchableFields' => ['title', 'mitigation'], 'sortableFields' => ['title', 'likelihood', 'impact', 'risk_level']],
        StandardController::class => ['searchableFields' => ['title'], 'sortableFields' => ['title']],
        VendorController::class => ['sortableFields' => ['risk_level']],
    ];

    #[Test]
    public function every_field_the_api_searches_or_sorts_is_a_column(): void
    {
        $controllers = collect(Route::getRoutes()->getRoutes())
            ->map(fn (RegisteredRoute $route): ?string => $route->getControllerClass())
            ->filter(fn (?string $class): bool => $class !== null && is_subclass_of($class, BaseApiController::class))
            ->unique()
            ->sort()
            ->values();

        $this->assertGreaterThanOrEqual(15, $controllers->count());

        $wrong = [];

        foreach ($controllers as $class) {
            $controller = app($class);
            $read = fn (string $property): mixed => (new ReflectionProperty($class, $property))->getValue($controller);
            $columns = Schema::getColumnListing((new ($read('modelClass')))->getTable());

            foreach (['searchableFields', 'sortableFields'] as $list) {
                // A dotted name is a column of a relation.
                $fields = array_filter($read($list), fn (string $field): bool => ! str_contains($field, '.'));

                if ($unknown = array_values(array_diff($fields, $columns))) {
                    $wrong[$class][$list] = $unknown;
                }
            }
        }

        $this->assertSame([], $this->names($wrong, self::KNOWN), 'Not a column of the table');
        $this->assertSame([], $this->names(self::KNOWN, $wrong), 'Correct by now, remove it from KNOWN');
    }

    /**
     * What the first list has and the second has not.
     *
     * @param  array<class-string, array<string, list<string>>>  $list
     * @param  array<class-string, array<string, list<string>>>  $other
     * @return list<string>
     */
    private function names(array $list, array $other): array
    {
        $names = [];

        foreach ($list as $class => $properties) {
            foreach ($properties as $property => $fields) {
                foreach (array_diff($fields, $other[$class][$property] ?? []) as $field) {
                    $names[] = class_basename($class)." $property: $field";
                }
            }
        }

        return $names;
    }
}
