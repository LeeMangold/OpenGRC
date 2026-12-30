<?php

namespace App\Mcp\Tools;

use Aliziodev\LaravelTaxonomy\Exceptions\DuplicateSlugException;
use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Mcp\Traits\ReadsEmptyText;
use App\Mcp\Traits\ReportsFailures;
use App\Models\User;
use App\Support\ColumnRange;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * Tool for managing Taxonomy types and terms.
 *
 * Provides operations to:
 * - List taxonomy types (root taxonomies like "Department", "Scope", "Policy Status")
 * - List terms within a taxonomy type (e.g., all departments)
 * - Get a specific term by ID or by name within a type
 * - Create, update, and delete taxonomy terms
 *
 * This is essential for LLMs to discover valid values for taxonomy fields
 * (like department_id, scope_id, status_id) when creating/updating entities.
 */
class ManageTaxonomyTool extends Tool
{
    use ReadsEmptyText;
    use ReportsFailures;

    protected string $name = 'ManageTaxonomy';

    protected string $title = 'Taxonomies';

    protected string $description = 'Manage taxonomy types and terms: list_types, list_terms, get, create, update, delete.';

    /**
     * Protected system taxonomy slugs that cannot be deleted.
     */
    protected const PROTECTED_TAXONOMY_SLUGS = [
        'scope',
        'department',
        'policy-status',
        'asset-type',
        'asset-status',
        'asset-condition',
        'compliance-status',
        'data-classification',
        'asset-category',
        'asset-location',
        'asset-supplier',
    ];

    /**
     * What each action asks TaxonomyPolicy, and the permission that the policy wants for it.
     */
    private const ACTION_ABILITIES = [
        'list_types' => ['viewAny', 'List Taxonomy'],
        'list_terms' => ['viewAny', 'List Taxonomy'],
        'get' => ['view', 'Read Taxonomy'],
        'create' => ['create', 'Create Taxonomy'],
        'update' => ['update', 'Update Taxonomy'],
        'delete' => ['delete', 'Delete Taxonomy'],
    ];

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'action' => 'required|string|in:list_types,list_terms,get,create,update,delete',
            'id' => 'nullable|integer',
            'type' => 'nullable|string',
            'name' => 'nullable|string',
            'data' => 'nullable|array',
            'confirm' => 'nullable|boolean',
        ]);

        $user = $request->user();
        if (! $user instanceof User) {
            return $this->errorResponse('Authentication required.');
        }

        $action = $validated['action'];
        [$ability, $permission] = self::ACTION_ABILITIES[$action];

        if (Gate::forUser($user)->denies($ability, Taxonomy::class)) {
            return $this->errorResponse("You do not have permission for the {$action} action on taxonomies.", [
                'required_permission' => $permission,
            ]);
        }

        if (isset($validated['data'])) {
            $validated['data'] = $this->withoutEmptyText($validated['data']);
        }

        try {
            return match ($action) {
                'list_types' => $this->handleListTypes(),
                'list_terms' => $this->handleListTerms($validated),
                'get' => $this->handleGet($validated, $user),
                'create' => $this->handleCreate($validated),
                'update' => $this->handleUpdate($validated),
                'delete' => $this->handleDelete($validated),
            };
        } catch (ValidationException $e) {
            return $this->errorResponse('Validation failed', [
                'validation_errors' => Arr::prependKeysWith($e->errors(), 'data.'),
            ]);
        } catch (Throwable $e) {
            return $this->failed("The {$action} action on taxonomies failed", $e);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validateTerm(array $data, ?Taxonomy $term = null): array
    {
        return validator($data, [
            'name' => [
                ...($term === null ? ['required'] : ['sometimes', 'required']),
                'string',
                'max:255',
                // The slug that is made of the name can be longer than the name.
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && strlen(Str::slug($value)) > 255) {
                        $fail('validation.max.string')->translate(['max' => 255]);
                    }
                },
                // The name of a taxonomy type is unique, as on the web page.
                ...($term !== null && $term->parent_id === null ? [Rule::unique('taxonomies', 'name')->ignore($term->id)->withoutTrashed()] : []),
            ],
            ...($term === null ? ['slug' => ['nullable', 'string', 'max:255']] : []),
            'description' => ['nullable', 'string', 'max:1000'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:'.ColumnRange::INTEGER_MAX],
        ])->validate();
    }

    /**
     * Save a term. The slug of a term in the trash stays taken.
     *
     * @param  Closure(): Taxonomy  $save
     *
     * @throws ValidationException
     */
    private function saveTerm(string $field, Closure $save): Taxonomy
    {
        try {
            return DB::transaction($save);
        } catch (DuplicateSlugException|UniqueConstraintViolationException) {
            throw ValidationException::withMessages([$field => __('validation.unique', ['attribute' => 'slug'])]);
        }
    }

    /**
     * List all taxonomy types (root taxonomies where parent_id is null).
     */
    protected function handleListTypes(): Response
    {
        $types = Taxonomy::whereNull('parent_id')
            ->orderBy('name')
            ->get();

        $formattedTypes = $types->map(function ($type) {
            $termsCount = Taxonomy::where('parent_id', $type->id)->count();

            return [
                'id' => $type->id,
                'name' => $type->name,
                'slug' => $type->slug,
                'description' => $type->description,
                'terms_count' => $termsCount,
                'is_protected' => in_array($type->slug, self::PROTECTED_TAXONOMY_SLUGS),
            ];
        })->toArray();

        return $this->successResponse([
            'action' => 'list_types',
            'total' => count($formattedTypes),
            'taxonomy_types' => $formattedTypes,
            'hint' => 'Use action="list_terms" with type="<slug>" to see terms within a taxonomy type.',
        ]);
    }

    /**
     * List terms within a specific taxonomy type.
     */
    protected function handleListTerms(array $validated): Response
    {
        if (empty($validated['type'])) {
            return $this->errorResponse('The "type" parameter is required for list_terms action. Use the slug from list_types (e.g., "department", "scope", "policy-status").');
        }

        $typeSlug = $validated['type'];

        // Find the parent taxonomy type
        $parentType = Taxonomy::whereNull('parent_id')
            ->where(function ($q) use ($typeSlug) {
                $q->where('slug', $typeSlug)
                    ->orWhere('name', $typeSlug);
            })
            ->first();

        if (! $parentType) {
            $availableTypes = Taxonomy::whereNull('parent_id')
                ->pluck('slug')
                ->toArray();

            return $this->errorResponse(
                "Taxonomy type '{$typeSlug}' not found.",
                ['available_types' => $availableTypes]
            );
        }

        $terms = Taxonomy::where('parent_id', $parentType->id)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $formattedTerms = $terms->map(function ($term) {
            return [
                'id' => $term->id,
                'name' => $term->name,
                'slug' => $term->slug,
                'description' => $term->description,
                'sort_order' => $term->sort_order,
            ];
        })->toArray();

        return $this->successResponse([
            'action' => 'list_terms',
            'taxonomy_type' => [
                'id' => $parentType->id,
                'name' => $parentType->name,
                'slug' => $parentType->slug,
            ],
            'total' => count($formattedTerms),
            'terms' => $formattedTerms,
            'hint' => 'Use the term "id" when setting fields like department_id, scope_id, or status_id.',
        ]);
    }

    /**
     * Get a specific taxonomy term by ID or by type+name.
     */
    protected function handleGet(array $validated, User $user): Response
    {
        // Get by ID
        if (! empty($validated['id'])) {
            $term = Taxonomy::with('parent')->find($validated['id']);

            if (! $term) {
                return $this->errorResponse("Taxonomy term with ID {$validated['id']} not found.");
            }

            return $this->successResponse([
                'action' => 'get',
                'term' => $this->formatTerm($term),
            ]);
        }

        // Get by type + name
        if (! empty($validated['type']) && ! empty($validated['name'])) {
            $typeSlug = $validated['type'];
            $termName = $validated['name'];

            $parentType = Taxonomy::whereNull('parent_id')
                ->where(function ($q) use ($typeSlug) {
                    $q->where('slug', $typeSlug)
                        ->orWhere('name', $typeSlug);
                })
                ->first();

            if (! $parentType) {
                return $this->errorResponse("Taxonomy type '{$typeSlug}' not found.");
            }

            $term = Taxonomy::where('parent_id', $parentType->id)
                ->where(function ($q) use ($termName) {
                    $q->where('name', $termName)
                        ->orWhere('slug', Str::slug($termName));
                })
                ->first();

            if (! $term) {
                // Provide helpful suggestions to those who may list the terms
                $suggestions = $user->can('viewAny', Taxonomy::class)
                    ? ['available_terms' => Taxonomy::where('parent_id', $parentType->id)->pluck('name')->toArray()]
                    : [];

                return $this->errorResponse("Term '{$termName}' not found in taxonomy type '{$parentType->name}'.", $suggestions);
            }

            $term->setRelation('parent', $parentType);

            return $this->successResponse([
                'action' => 'get',
                'term' => $this->formatTerm($term),
                'hint' => "Use id={$term->id} when setting fields like department_id, scope_id, or status_id.",
            ]);
        }

        return $this->errorResponse('Either "id" or both "type" and "name" are required for get action.');
    }

    /**
     * Create a new taxonomy term.
     */
    protected function handleCreate(array $validated): Response
    {
        if (empty($validated['type'])) {
            return $this->errorResponse('The "type" parameter is required for create action. Use the slug of the parent taxonomy type.');
        }

        $typeSlug = $validated['type'];
        $data = $this->validateTerm($validated['data'] ?? []);

        // Find parent taxonomy type
        $parentType = Taxonomy::whereNull('parent_id')
            ->where(function ($q) use ($typeSlug) {
                $q->where('slug', $typeSlug)
                    ->orWhere('name', $typeSlug);
            })
            ->first();

        if (! $parentType) {
            return $this->errorResponse("Taxonomy type '{$typeSlug}' not found.");
        }

        // Check for duplicate name within the same parent
        $existingTerm = Taxonomy::where('parent_id', $parentType->id)
            ->where('name', $data['name'])
            ->first();

        if ($existingTerm) {
            return $this->errorResponse(
                "A term with name '{$data['name']}' already exists in '{$parentType->name}'.",
                ['existing_term_id' => $existingTerm->id]
            );
        }

        $term = $this->saveTerm('slug', fn (): Taxonomy => Taxonomy::create([
            'name' => $data['name'],
            // Without a slug the model makes one of the name.
            'slug' => $data['slug'] ?? null,
            // Terms have the type of the taxonomy they are in.
            'type' => $parentType->type,
            'description' => $data['description'] ?? null,
            'parent_id' => $parentType->id,
            'sort_order' => $data['sort_order'] ?? (Taxonomy::where('parent_id', $parentType->id)->max('sort_order') ?? 0) + 1,
        ]));

        $term->setRelation('parent', $parentType);

        return $this->successResponse([
            'action' => 'created',
            'message' => "Taxonomy term '{$term->name}' created successfully in '{$parentType->name}'.",
            'term' => $this->formatTerm($term),
        ]);
    }

    /**
     * Update an existing taxonomy term.
     */
    protected function handleUpdate(array $validated): Response
    {
        if (empty($validated['id'])) {
            return $this->errorResponse('The "id" parameter is required for update action.');
        }

        if (empty($validated['data'])) {
            return $this->errorResponse('The "data" parameter is required for update action.');
        }

        $term = Taxonomy::with('parent')->find($validated['id']);

        if (! $term) {
            return $this->errorResponse("Taxonomy term with ID {$validated['id']} not found.");
        }

        // Prevent updating protected root taxonomy types
        if ($term->parent_id === null && in_array($term->slug, self::PROTECTED_TAXONOMY_SLUGS)) {
            return $this->errorResponse(
                "Cannot update protected system taxonomy type '{$term->name}'.",
                ['is_protected' => true]
            );
        }

        $data = $validated['data'];
        $allowedFields = ['name', 'description', 'sort_order'];
        $updateData = array_intersect_key($data, array_flip($allowedFields));

        if (empty($updateData)) {
            return $this->errorResponse(
                'No valid fields to update.',
                ['allowed_fields' => $allowedFields]
            );
        }

        $updateData = $this->validateTerm($updateData, $term);

        // Check for duplicate name if updating name
        if (isset($updateData['name']) && $term->parent_id !== null) {
            $existingTerm = Taxonomy::where('parent_id', $term->parent_id)
                ->where('name', $updateData['name'])
                ->where('id', '!=', $term->id)
                ->first();

            if ($existingTerm) {
                return $this->errorResponse(
                    "A term with name '{$updateData['name']}' already exists in this taxonomy type.",
                    ['existing_term_id' => $existingTerm->id]
                );
            }
        }

        $this->saveTerm('name', function () use ($term, $updateData): Taxonomy {
            $term->update($updateData);

            return $term;
        });
        $term->refresh();
        $term->load('parent');

        return $this->successResponse([
            'action' => 'updated',
            'message' => "Taxonomy term '{$term->name}' updated successfully.",
            'updated_fields' => array_keys($updateData),
            'term' => $this->formatTerm($term),
        ]);
    }

    /**
     * Delete a taxonomy term.
     */
    protected function handleDelete(array $validated): Response
    {
        if (empty($validated['id'])) {
            return $this->errorResponse('The "id" parameter is required for delete action.');
        }

        if (empty($validated['confirm']) || $validated['confirm'] !== true) {
            return $this->errorResponse('Delete operation not confirmed. Set confirm: true to proceed.');
        }

        $term = Taxonomy::with('parent', 'children')->find($validated['id']);

        if (! $term) {
            return $this->errorResponse("Taxonomy term with ID {$validated['id']} not found.");
        }

        // Prevent deleting protected taxonomy types
        if (in_array($term->slug, self::PROTECTED_TAXONOMY_SLUGS)) {
            return $this->errorResponse(
                "Cannot delete protected system taxonomy '{$term->name}'.",
                ['is_protected' => true]
            );
        }

        // Prevent deleting taxonomy types (root terms) that have children
        if ($term->parent_id === null && $term->children->isNotEmpty()) {
            return $this->errorResponse(
                "Cannot delete taxonomy type '{$term->name}' because it has {$term->children->count()} terms. Delete the terms first.",
                ['children_count' => $term->children->count()]
            );
        }

        $termName = $term->name;
        $termId = $term->id;
        $parentName = $term->parent?->name ?? 'root';

        if ($term->delete() === false) {
            return $this->errorResponse("Taxonomy term '{$termName}' (ID: {$termId}) cannot be deleted.");
        }

        return $this->successResponse([
            'action' => 'deleted',
            'message' => "Taxonomy term '{$termName}' (ID: {$termId}) has been deleted from '{$parentName}'.",
            'soft_deleted' => true,
            'restorable' => true,
        ]);
    }

    /**
     * Format a taxonomy term for response.
     *
     * @return array<string, mixed>
     */
    protected function formatTerm(Taxonomy $term): array
    {
        $output = [
            'id' => $term->id,
            'name' => $term->name,
            'slug' => $term->slug,
            'description' => $term->description,
            'sort_order' => $term->sort_order,
        ];

        if ($term->parent) {
            $output['taxonomy_type'] = [
                'id' => $term->parent->id,
                'name' => $term->parent->name,
                'slug' => $term->parent->slug,
            ];
        } else {
            $output['is_root_type'] = true;
            $output['is_protected'] = in_array($term->slug, self::PROTECTED_TAXONOMY_SLUGS);
        }

        $output['created_at'] = $term->created_at?->toIso8601String();
        $output['updated_at'] = $term->updated_at?->toIso8601String();

        return $output;
    }

    /**
     * Return a success response.
     *
     * @param  array<string, mixed>  $data
     */
    protected function successResponse(array $data): Response
    {
        return Response::text(json_encode(
            array_merge(['success' => true], $data),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        ));
    }

    /**
     * Return an error response.
     *
     * @param  array<string, mixed>  $extra
     */
    protected function errorResponse(string $message, array $extra = []): Response
    {
        return Response::text(json_encode(
            array_merge(['success' => false, 'error' => $message], $extra),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        ));
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()
                ->enum(['list_types', 'list_terms', 'get', 'create', 'update', 'delete'])
                ->description('The action to perform: list_types (see taxonomy types like Department, Scope), list_terms (see terms within a type), get (find specific term by id or by type+name), create (add new term), update, or delete.')
                ->required(),

            'id' => $schema->integer()
                ->description('The taxonomy term ID. Required for get (by ID), update, and delete actions.'),

            'type' => $schema->string()
                ->description('The taxonomy type slug (e.g., "department", "scope", "policy-status"). Required for list_terms, get (by name), and create actions.'),

            'name' => $schema->string()
                ->description('The term name to look up. Used with "type" for get action to find a term by name.'),

            'data' => $schema->object()
                ->description('Term data for create/update. Fields: name (required for create), slug (optional, create only), description (optional), sort_order (optional).'),

            'confirm' => $schema->boolean()
                ->description('Must be set to true to confirm delete action.'),
        ];
    }
}
