<?php

namespace Tests\Feature;

use App\Http\Controllers\API\BaseApiController;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Tests\TestCase;

/**
 * A search or sort on a name that is not a column is a database error for the caller.
 */
class ApiColumnNamesTest extends TestCase
{
    use RefreshDatabase;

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
            $model = new ($read('modelClass'));

            foreach (['searchableFields', 'sortableFields'] as $list) {
                foreach ($read($list) as $field) {
                    // Only a search follows a dotted name to the column of a relation.
                    $table = $list === 'searchableFields' ? $this->tableOf($model, $field) : $model->getTable();

                    if ($table === null || ! Schema::hasColumn($table, Str::afterLast($field, '.'))) {
                        $wrong[] = class_basename($class)." $list: $field";
                    }
                }
            }
        }

        $this->assertSame([], $wrong, 'Not a column of the table');
    }

    /**
     * The table that a name such as "standard.name" ends in, or null when it has no such relation.
     */
    private function tableOf(Model $model, string $field): ?string
    {
        foreach (array_slice(explode('.', $field), 0, -1) as $name) {
            $relation = method_exists($model, $name) ? $model->{$name}() : null;

            if (! $relation instanceof Relation) {
                return null;
            }

            $model = $relation->getRelated();
        }

        return $model->getTable();
    }
}
