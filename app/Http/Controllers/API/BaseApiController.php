<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\RelationAuthorizer;
use App\Validation\RecordRules;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
     * What to ask the policy about when there is no record yet, to list or create. Override it when
     * the endpoint serves one kind of record of a model, with a policy of its own.
     *
     * @return Model|class-string<Model>
     */
    protected function authorizationSubject(): Model|string
    {
        return $this->modelClass;
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', $this->authorizationSubject());

        foreach (['search', 'sort', 'direction', 'page', 'per_page', 'no_pagination'] as $parameter) {
            if (is_array($request->input($parameter))) {
                $this->rejectParameter($parameter, "The {$parameter} parameter must be a single value.");
            }
        }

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
        $perPage = max(1, min((int) $request->input('per_page', 15), 100));

        if ($request->boolean('no_pagination')) {
            $resources = $query->get();
            $this->relationAuthorizer($request)->dropUndeclaredMorphs($resources, $relations);

            return response()->json([
                'data' => $resources,
            ], JsonResponse::HTTP_OK);
        }

        $resources = $query->paginate($perPage);
        $this->relationAuthorizer($request)->dropUndeclaredMorphs($resources->getCollection(), $relations);

        return response()->json($resources, JsonResponse::HTTP_OK);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', $this->authorizationSubject());

        $validatedData = $this->validateStore($request);

        $resource = $this->createRecord($request, $validatedData);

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
        // Locked, so the record is still what the checks saw when it is saved.
        return DB::transaction(fn (): JsonResponse => $this->updateRecord($request, $this->baseQuery()->lockForUpdate()->findOrFail($id)));
    }

    private function updateRecord(Request $request, Model $resource): JsonResponse
    {

        // A copy, so relations the policy loads do not end up in the output.
        $this->authorizeUpdate($resource->withoutRelations());

        $validatedData = $this->validateUpdate($request, $resource);

        // The policy judges the record where it is now. Ask again about where it would end up,
        // so nobody can move a record to a parent they have no say over.
        $changed = $resource->withoutRelations();
        $changed->setRawAttributes([...$resource->getAttributes(), ...$validatedData]);
        $this->authorizeUpdate($changed);

        $this->saveChanges($resource, $validatedData);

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

        // The model refuses to delete a record that others still need.
        if ($resource->delete() === false) {
            return response()->json([
                'message' => 'This record cannot be deleted, because other records still use it',
            ], JsonResponse::HTTP_CONFLICT);
        }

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
     * Whether the caller may update the record. Asked about the record as it is, and again about
     * the record as it would be. Override it if another ability also allows the update.
     *
     * @throws AuthorizationException
     */
    protected function authorizeUpdate(Model $record): void
    {
        $this->authorize('update', $record);
    }

    /**
     * Save a new record. Override it if more than the validated data is needed.
     *
     * @param  array<string, mixed>  $validatedData
     */
    protected function createRecord(Request $request, array $validatedData): Model
    {
        return $this->modelClass::create($validatedData);
    }

    /**
     * Save a change, by the rules of the model if it has them. Runs in the transaction of the update.
     * Override it if more than the validated data is needed.
     *
     * @param  array<string, mixed>  $validatedData
     */
    protected function saveChanges(Model $resource, array $validatedData): void
    {
        $rules = RecordRules::of($this->modelClass);

        $rules === null ? $resource->update($validatedData) : $rules->save($resource, $validatedData);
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
     * any polymorphic relation that resolved to an undeclared type. A caller who may write
     * the record but not read it gets no relations back.
     *
     * @param  array<int, string>  $defaults
     *
     * @throws AuthorizationException
     */
    protected function loadAuthorizedRelations(Request $request, Model $resource, array $defaults, bool $acceptRequested = false): void
    {
        if (! $request->user()?->can('view', $resource)) {
            return;
        }

        $relations = $this->authorizedRelations($request, $defaults, $acceptRequested);

        if ($relations !== []) {
            $resource->load($relations);
            $this->relationAuthorizer($request)->dropUndeclaredMorphs([$resource], $relations);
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
        $authorizer = $this->relationAuthorizer($request);
        $fields = [];

        foreach ($this->searchableFields as $field) {
            if (str_contains($field, '.')) {
                [$result] = $authorizer->check(substr($field, 0, (int) strrpos($field, '.')));

                if ($result !== 'allowed') {
                    continue;
                }
            }

            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * The rule deciding which relations of this controller's model the caller may load.
     */
    private function relationAuthorizer(Request $request): RelationAuthorizer
    {
        $user = $request->user();

        return new RelationAuthorizer(
            $user instanceof User ? $user : null,
            $this->modelClass,
            $this->morphTargets,
            $this->parentAuthorizedRelations,
            static::USER_DISPLAY_COLUMNS,
        );
    }

    /**
     * The relation paths to eager-load for this request. Every eager load in the API goes
     * through here.
     *
     * Each path is walked segment by segment and the caller must be able to viewAny the
     * model at every step, unless the parent record's own check covers it (see
     * RelationAuthorizer). A default relation is cut back silently to the part the caller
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
        $authorizer = $this->relationAuthorizer($request);
        $relations = $authorizer->permitted($defaults);

        if ($acceptRequested && $request->has('with')) {
            foreach ($this->requestedRelations($request) as $path) {
                [$result, , $constraint] = $authorizer->check($path);

                if ($result === 'invalid') {
                    $this->rejectWith("The relation '{$path}' can't be loaded.");
                }

                if ($result === 'denied') {
                    throw new AuthorizationException("You are not authorized to load the relation '{$path}'.");
                }

                $relations[$path] = $constraint;
            }
        }

        return RelationAuthorizer::eagerLoads($relations);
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
     * @throws HttpResponseException
     */
    private function rejectWith(string $message): never
    {
        $this->rejectParameter('with', $message);
    }

    /**
     * @throws HttpResponseException
     */
    private function rejectParameter(string $parameter, string $message): never
    {
        throw new HttpResponseException(response()->json([
            'message' => $message,
            'errors' => [$parameter => [$message]],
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
     * Validate data for store operation, by the rules of the model if it has them.
     * Override this method in child controllers for custom validation.
     */
    protected function validateStore(Request $request): array
    {
        return RecordRules::of($this->modelClass)?->validate($request->all(), $request->user()) ?? $request->all();
    }

    /**
     * Validate data for update operation, by the rules of the model if it has them.
     * Override this method in child controllers for custom validation.
     */
    protected function validateUpdate(Request $request, Model $resource): array
    {
        return RecordRules::of($this->modelClass)?->validate($request->all(), $request->user(), $resource) ?? $request->all();
    }
}
