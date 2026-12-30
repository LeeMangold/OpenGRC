<?php

namespace Tests\Feature;

use App\Http\Controllers\API\BaseApiController;
use App\Http\Controllers\API\FileAttachmentController;
use App\Http\Controllers\API\UserController;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

/**
 * A search or sort on a name that is not a column is a database error for the caller. So is a value
 * for one: the models take any attribute that a controller hands them.
 */
class ApiColumnNamesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * What a controller takes without a column of that name, and what it does with it.
     */
    private const NOT_STORED_AS_SENT = [
        UserController::class => ['roles'], // Assigned through the permission tables.
        FileAttachmentController::class => ['file'], // Stored on disk, with its path in file_path.
    ];

    #[Test]
    public function every_field_the_api_searches_or_sorts_is_a_column(): void
    {
        $wrong = [];

        foreach ($this->controllers() as $class) {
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

    #[Test]
    public function every_field_the_api_takes_is_a_column(): void
    {
        $wrong = [];

        foreach ($this->controllers() as $class) {
            $table = (new ((new ReflectionProperty($class, 'modelClass'))->getValue(app($class))))->getTable();

            foreach (['validateStore', 'validateUpdate'] as $method) {
                $rules = $this->rulesOf($class, $method);
                $this->assertNotEmpty($rules, "$class::$method");

                foreach ($rules as $field => $rule) {
                    // Rules such as "tags.*" are about what is inside a value.
                    if (! str_contains($field, '.')
                        && $rule !== 'missing'
                        && ! in_array($field, self::NOT_STORED_AS_SENT[$class] ?? [], true)
                        && ! Schema::hasColumn($table, $field)) {
                        $wrong[] = class_basename($class)." $method: $field";
                    }
                }
            }
        }

        $this->assertSame([], $wrong, 'Not a column of the table');
    }

    /**
     * The rules that a controller hands to the validator.
     *
     * @param  class-string<BaseApiController>  $class
     * @return array<string, mixed>
     */
    private function rulesOf(string $class, string $method): array
    {
        $rules = [];
        $handedOver = new class extends RuntimeException {};

        Validator::resolver(function (mixed $translator, array $data, array $handed) use (&$rules, $handedOver): never {
            $rules = $handed;

            throw $handedOver;
        });

        $request = Request::create('/', 'POST');
        $request->setUserResolver(fn (): User => new User);
        $model = new ((new ReflectionProperty($class, 'modelClass'))->getValue(app($class)));

        try {
            (new ReflectionMethod($class, $method))->invoke(app($class), ...($method === 'validateStore' ? [$request] : [$request, $model]));
        } catch (RuntimeException $e) {
            if ($e !== $handedOver) {
                throw $e;
            }
        }

        return $rules;
    }

    /**
     * @return Collection<int, class-string<BaseApiController>>
     */
    private function controllers(): Collection
    {
        $controllers = collect(Route::getRoutes()->getRoutes())
            ->map(fn (RegisteredRoute $route): ?string => $route->getControllerClass())
            ->filter(fn (?string $class): bool => $class !== null && is_subclass_of($class, BaseApiController::class))
            ->unique()
            ->sort()
            ->values();

        $this->assertGreaterThanOrEqual(15, $controllers->count());

        return $controllers;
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
