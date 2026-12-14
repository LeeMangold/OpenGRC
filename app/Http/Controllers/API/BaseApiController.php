<?php

namespace App\Http\Controllers\API;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Http\Controllers\Controller;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use ReflectionMethod;

abstract class BaseApiController extends Controller
{
    /**
     * The model class for this controller
     */
    protected string $modelClass;

    /**
     * The resource name for messages (e.g., 'Audits', 'Controls')
     */
    protected string $resourceName;

    /**
     * Relations to eager load on index
     */
    protected array $indexRelations = [];

    /**
     * Relations to eager load on show
     */
    protected array $showRelations = [];

    /**
     * Relation paths a caller may request on show via ?with=.
     * Anything not listed is refused with 422.
     *
     * @var list<string>
     */
    protected array $allowedWith = [];

    /**
     * The possible target models of each polymorphic (MorphTo) relation, keyed by the
     * dotted relation path that ends in the MorphTo segment. A MorphTo relation with no
     * entry here is never loaded, because its related model can't be resolved statically.
     *
     * @var array<string, list<class-string<Model>>>
     */
    protected array $morphTargets = [];

    /**
     * Relation paths that are part of the record itself (owned children with no policy of
     * their own, such as a checklist's questions and answers). Anyone who may view the
     * record may load them, without viewAny on the related model.
     *
     * @var list<string>
     */
    protected array $parentAuthorizedRelations = [];

    /**
     * The only user columns exposed when a single user is shown as part of a record
     * (owner, manager, assignee...) to a caller who can't list users.
     *
     * @var list<string>
     */
    protected const USER_DISPLAY_COLUMNS = ['id', 'name', 'email'];

    /**
     * Fields that can be searched
     */
    protected array $searchableFields = [];

    /**
     * Fields that can be sorted
     */
    protected array $sortableFields = ['id', 'created_at', 'updated_at'];

    /**
     * Default sort field
     */
    protected string $defaultSortField = 'created_at';

    /**
     * Default sort direction
     */
    protected string $defaultSortDirection = 'desc';

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', $this->modelClass);

        $query = $this->baseQuery();

        // Eager load relationships
        $relations = $this->authorizedRelations($request, $this->indexRelations);
        if (! empty($relations)) {
            $query->with($relations);
        }

        // Allow custom query modifications
        $query = $this->applyIndexFilters($query, $request);

        // Search
        if ($request->has('search') && ! empty($this->searchableFields)) {
            $search = $request->input('search');
            $searchableFields = $this->searchableFields($request);
            $query->where(function ($q) use ($search, $searchableFields) {
                foreach ($searchableFields as $field) {
                    if (str_contains($field, '.')) {
                        // Handle relationship fields
                        $parts = explode('.', $field);
                        $column = array_pop($parts);
                        $relation = implode('.', $parts);
                        $q->orWhereHas($relation, function ($subQuery) use ($column, $search) {
                            $subQuery->where($column, 'like', "%{$search}%");
                        });
                    } else {
                        $q->orWhere($field, 'like', "%{$search}%");
                    }
                }
            });
        }

        // Sorting
        $sortField = $request->input('sort', $this->defaultSortField);
        $sortDirection = $request->input('direction', $this->defaultSortDirection);

        if (in_array($sortField, $this->sortableFields) && in_array(strtolower($sortDirection), ['asc', 'desc'])) {
            $query->orderBy($sortField, $sortDirection);
        }

        // Pagination
        $perPage = min($request->input('per_page', 15), 100);

        if ($request->boolean('no_pagination')) {
            $resources = $query->get();
            $this->dropUndeclaredMorphs($resources, $relations);

            return response()->json([
                'data' => $resources,
            ], JsonResponse::HTTP_OK);
        }

        $resources = $query->paginate($perPage);
        $this->dropUndeclaredMorphs($resources->getCollection(), $relations);

        return response()->json($resources, JsonResponse::HTTP_OK);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', $this->modelClass);

        $validatedData = $this->validateStore($request);

        $resource = $this->modelClass::create($validatedData);

        // Load relationships if specified
        $this->loadAuthorizedRelations($request, $resource, $this->showRelations);

        return response()->json([
            'message' => $this->resourceName.' created successfully',
            'data' => $resource,
        ], JsonResponse::HTTP_CREATED);
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $resource = $this->baseQuery()->findOrFail($id);

        $this->authorize('view', $resource);

        // Default relations plus any requested via ?with=, each authorized for the caller
        $this->loadAuthorizedRelations($request, $resource, $this->showRelations, acceptRequested: true);

        return response()->json([
            'data' => $resource,
        ], JsonResponse::HTTP_OK);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $resource = $this->baseQuery()->findOrFail($id);

        $this->authorize('update', $resource);

        $validatedData = $this->validateUpdate($request, $resource);

        $resource->update($validatedData);

        // Refresh and load relationships
        $resource->refresh();
        $this->loadAuthorizedRelations($request, $resource, $this->showRelations);

        return response()->json([
            'message' => $this->resourceName.' updated successfully',
            'data' => $resource,
        ], JsonResponse::HTTP_OK);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(int $id): JsonResponse
    {
        $resource = $this->baseQuery()->findOrFail($id);

        $this->authorize('delete', $resource);

        $resource->delete();

        return response()->json([
            'message' => $this->resourceName.' deleted successfully',
        ], JsonResponse::HTTP_NO_CONTENT);
    }

    /**
     * Restore a soft-deleted resource.
     */
    public function restore(int $id): JsonResponse
    {
        $resource = $this->modelClass::withTrashed()->findOrFail($id);

        $this->authorize('restore', $resource);

        if (! $resource->trashed()) {
            return response()->json([
                'message' => 'Resource is not deleted',
            ], JsonResponse::HTTP_BAD_REQUEST);
        }

        $resource->restore();

        return response()->json([
            'message' => $this->resourceName.' restored successfully',
            'data' => $resource,
        ], JsonResponse::HTTP_OK);
    }

    /**
     * The query every record lookup and listing starts from. Override it to restrict a
     * controller to a subset of its model's rows (e.g. one survey type).
     *
     * @return Builder<Model>
     */
    protected function baseQuery(): Builder
    {
        return $this->modelClass::query();
    }

    /**
     * Load the authorized relations onto a record (see authorizedRelations()), then drop
     * any polymorphic relation that resolved to an undeclared type.
     *
     * @param  array<int, string>  $defaults
     *
     * @throws AuthorizationException
     */
    protected function loadAuthorizedRelations(Request $request, Model $resource, array $defaults, bool $acceptRequested = false): void
    {
        $relations = $this->authorizedRelations($request, $defaults, $acceptRequested);

        if ($relations !== []) {
            $resource->load($relations);
            $this->dropUndeclaredMorphs([$resource], $relations);
        }
    }

    /**
     * The searchable fields this caller may search on. A field on a related model is
     * skipped unless the caller may load that relation (same rule as eager loading), so a
     * search can't reveal whether a hidden record matches.
     *
     * @return list<string>
     */
    protected function searchableFields(Request $request): array
    {
        $user = $request->user();
        $user = $user instanceof User ? $user : null;

        $fields = [];

        foreach ($this->searchableFields as $field) {
            if (str_contains($field, '.')) {
                [$result] = $this->checkRelationPath($user, substr($field, 0, (int) strrpos($field, '.')));

                if ($result !== 'allowed') {
                    continue;
                }
            }

            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * Unset every loaded polymorphic relation whose model is not one of the declared
     * $morphTargets for its path. Authorization checked viewAny on the declared targets
     * only, so a row whose stored type is anything else must never be serialized.
     *
     * @param  iterable<Model>  $models
     * @param  array<int|string, string|Closure>  $relations  as returned by authorizedRelations()
     */
    protected function dropUndeclaredMorphs(iterable $models, array $relations): void
    {
        $loaded = [];
        foreach ($relations as $key => $value) {
            $loaded[] = is_int($key) ? (string) $value : $key;
        }

        foreach ($this->morphTargets as $morphPath => $targets) {
            if (! in_array($morphPath, $loaded, true)) {
                continue;
            }

            $segments = explode('.', $morphPath);
            $morph = (string) array_pop($segments);

            $parents = [];
            foreach ($models as $model) {
                $parents[] = $model;
            }

            foreach ($segments as $segment) {
                $next = [];
                foreach ($parents as $parent) {
                    $related = $parent->relationLoaded($segment) ? $parent->getRelation($segment) : null;

                    if ($related instanceof Model) {
                        $next[] = $related;
                    } elseif (is_iterable($related)) {
                        foreach ($related as $child) {
                            $next[] = $child;
                        }
                    }
                }
                $parents = $next;
            }

            foreach ($parents as $parent) {
                if (! $parent->relationLoaded($morph)) {
                    continue;
                }

                $related = $parent->getRelation($morph);
                $declared = false;
                foreach ($targets as $target) {
                    $declared = $declared || $related instanceof $target;
                }

                if ($related !== null && ! $declared) {
                    $parent->setRelation($morph, null);
                }
            }
        }
    }

    /**
     * The relation paths to eager-load for this request. Every eager load in the API goes
     * through here.
     *
     * Each path is walked segment by segment and the caller must be able to viewAny the
     * model at every step, unless the parent record's own check covers it (see
     * parentAuthorizesSegment()). A default relation is cut back silently to the part the caller
     * may see: the first segment they can't see is dropped with its dotted descendants,
     * and the segments before it still load. Relations named in ?with= (only when
     * $acceptRequested) must be listed in $allowedWith: a malformed or unknown name is a
     * 422 and an unauthorized one a 403.
     *
     * @param  array<int, string>  $defaults
     * @return array<int|string, string|Closure> relation paths, or path => load constraint
     *
     * @throws AuthorizationException
     */
    protected function authorizedRelations(Request $request, array $defaults, bool $acceptRequested = false): array
    {
        $user = $request->user();
        $user = $user instanceof User ? $user : null;

        $relations = [];

        foreach ($defaults as $path) {
            [, $permittedPath, $constraint] = $this->checkRelationPath($user, $path);

            if ($permittedPath !== '') {
                $relations[$permittedPath] = $constraint;
            }
        }

        if ($acceptRequested && $request->has('with')) {
            foreach ($this->requestedRelations($request) as $path) {
                [$result, , $constraint] = $this->checkRelationPath($user, $path);

                if ($result === 'invalid') {
                    $this->rejectWith("The relation '{$path}' can't be loaded.");
                }

                if ($result === 'denied') {
                    throw new AuthorizationException("You are not authorized to load the relation '{$path}'.");
                }

                $relations[$path] = $constraint;
            }
        }

        $load = [];
        foreach ($relations as $path => $constraint) {
            if ($constraint === null) {
                $load[] = $path;
            } else {
                $load[$path] = $constraint;
            }
        }

        return $load;
    }

    /**
     * Parse ?with= into a list of relation paths, refusing anything malformed or not in
     * $allowedWith with a 422 before any relation method is called.
     *
     * @return list<string>
     */
    private function requestedRelations(Request $request): array
    {
        $with = $request->input('with');

        if (! is_string($with)) {
            $this->rejectWith('The with parameter must be a comma-separated list of relation names.');
        }

        $paths = [];

        foreach (explode(',', $with) as $path) {
            $path = trim($path);

            if ($path === '') {
                continue;
            }

            if (! preg_match('/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)*$/D', $path)
                || ! in_array($path, $this->allowedWith, true)) {
                $this->rejectWith("The relation '{$path}' is not available on this resource.");
            }

            $paths[] = $path;
        }

        return $paths;
    }

    /**
     * Walk a dotted relation path from this controller's model and check the caller can
     * viewAny the related model at every segment.
     *
     * Returns the outcome for the whole path, the longest leading part of it the caller
     * may load ('' when not even the first segment is allowed), and the constraint to
     * eager-load the whole path with, if any.
     *
     * @return array{'allowed'|'denied'|'invalid', string, Closure|null}
     */
    private function checkRelationPath(?User $user, string $path): array
    {
        $model = new $this->modelClass;
        $segments = explode('.', $path);
        $allowed = [];
        $denied = false;
        $constraint = null;

        foreach ($segments as $index => $segment) {
            if (! method_exists($model, $segment)) {
                return ['invalid', implode('.', $allowed), null];
            }

            $method = new ReflectionMethod($model, $segment);
            if (! $method->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters() > 0) {
                return ['invalid', implode('.', $allowed), null];
            }

            $relation = $model->{$segment}();
            if (! $relation instanceof Relation) {
                return ['invalid', implode('.', $allowed), null];
            }

            if ($relation instanceof MorphTo) {
                $targets = $this->morphTargets[implode('.', [...array_slice($segments, 0, $index), $segment])] ?? [];

                // Targets are undeclared, or the path continues past a polymorphic relation.
                $permitted = $targets !== [] && $index === count($segments) - 1;
                foreach ($targets as $target) {
                    $permitted = $permitted && $this->canViewAny($user, $target);
                }

                if (! $permitted) {
                    return ['denied', implode('.', $allowed), null];
                }

                // Never extend the loadable prefix past a segment that was already denied.
                if (! $denied) {
                    $allowed[] = $segment;
                }

                continue;
            }

            $related = $relation->getRelated();
            $isLast = $index === count($segments) - 1;
            [$byParent, $segmentConstraint] = $this->parentAuthorizesSegment(
                implode('.', array_slice($segments, 0, $index + 1)), $relation, $isLast
            );

            if (! $denied && $this->canViewAny($user, $related::class)) {
                $allowed[] = $segment;
            } elseif (! $denied && $byParent) {
                $allowed[] = $segment;
                $constraint = $isLast ? $segmentConstraint : null;
            } else {
                // Keep walking so a later invalid segment still reports as invalid.
                $denied = true;
            }

            $model = $related;
        }

        return $denied
            ? ['denied', implode('.', $allowed), null]
            : ['allowed', implode('.', $allowed), $constraint];
    }

    /**
     * Whether the parent record having passed its own check is enough to load this
     * segment, for a caller who can't viewAny the related model. This is the one place
     * that decides it:
     *
     * - a path listed in $parentAuthorizedRelations (owned children of the record);
     * - as the last segment, a BelongsTo to a single User (owner, manager, assignee...),
     *   loaded with USER_DISPLAY_COLUMNS only;
     * - as the last segment, a BelongsTo to a Taxonomy term (status, scope, department...).
     *
     * Many-user relations (members, roles, permissions...) are not covered and still need
     * viewAny.
     *
     * @param  Relation<Model, Model, mixed>  $relation
     * @return array{bool, Closure|null} whether the parent authorizes it, and the load constraint
     */
    private function parentAuthorizesSegment(string $path, Relation $relation, bool $isLast): array
    {
        if (in_array($path, $this->parentAuthorizedRelations, true)) {
            return [true, null];
        }

        if (! $isLast || ! $relation instanceof BelongsTo) {
            return [false, null];
        }

        $related = $relation->getRelated();

        if ($related instanceof User) {
            $columns = $related->qualifyColumns(static::USER_DISPLAY_COLUMNS);

            return [true, function (Relation $query) use ($columns): void {
                $query->select($columns);
            }];
        }

        if ($related instanceof Taxonomy) {
            return [true, null];
        }

        return [false, null];
    }

    /**
     * @param  class-string  $modelClass
     */
    private function canViewAny(?User $user, string $modelClass): bool
    {
        return $user !== null && Gate::forUser($user)->allows('viewAny', $modelClass);
    }

    /**
     * @throws HttpResponseException
     */
    private function rejectWith(string $message): never
    {
        throw new HttpResponseException(response()->json([
            'message' => $message,
            'errors' => ['with' => [$message]],
        ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Apply custom filters to the index query.
     * Override this method in child controllers for custom filtering logic.
     */
    protected function applyIndexFilters($query, Request $request)
    {
        return $query;
    }

    /**
     * Validate data for store operation.
     * Override this method in child controllers for custom validation.
     */
    protected function validateStore(Request $request): array
    {
        return $request->all();
    }

    /**
     * Validate data for update operation.
     * Override this method in child controllers for custom validation.
     */
    protected function validateUpdate(Request $request, Model $resource): array
    {
        return $request->all();
    }
}
