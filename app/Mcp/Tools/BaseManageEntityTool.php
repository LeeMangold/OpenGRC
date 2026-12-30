<?php

namespace App\Mcp\Tools;

use App\Mcp\EntityConfig;
use App\Mcp\Traits\AuthorizesRelations;
use App\Mcp\Traits\ReadsEmptyText;
use App\Mcp\Traits\ReportsFailures;
use App\Models\User;
use App\Services\RelationAuthorizer;
use App\Validation\RecordRules;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use LogicException;
use Throwable;

/**
 * Base class for entity management tools.
 *
 * Provides list, get, create, update, and delete operations for GRC entities.
 * Uses convention-over-configuration to derive tool name, description,
 * and entity type from the class name (e.g., ManageVendorTool → vendor).
 * Subclasses can override for customization.
 *
 * Each action requires the corresponding permission (e.g., "List Policies", "Create Controls")
 * and asks the policy of the model, as the REST API does. What may be written is defined for
 * both in App\Validation\RecordRules.
 */
abstract class BaseManageEntityTool extends Tool
{
    use AuthorizesRelations;
    use ReadsEmptyText;
    use ReportsFailures;

    /**
     * Map of MCP actions to permission action names.
     */
    protected const ACTION_PERMISSION_MAP = [
        'list' => 'List',
        'get' => 'Read',
        'create' => 'Create',
        'update' => 'Update',
        'delete' => 'Delete',
    ];

    /**
     * The entity type this tool manages (e.g., 'policy', 'control').
     * Derived from class name by default (ManagePolicyTool → policy).
     */
    protected function entityType(): string
    {
        $className = class_basename(static::class);
        // ManageVendorTool → Vendor → vendor
        // ManageAuditItemTool → AuditItem → audit_item
        $entityName = Str::replaceLast('Tool', '', Str::replaceFirst('Manage', '', $className));

        return Str::snake($entityName);
    }

    /**
     * Get the tool name.
     * Derived from class name by default (ManagePolicyTool → ManagePolicy).
     */
    public function name(): string
    {
        if (isset($this->name) && $this->name !== '') {
            return $this->name;
        }

        $className = class_basename(static::class);

        // ManageVendorTool → ManageVendor
        return Str::replaceLast('Tool', '', $className);
    }

    /**
     * Get the tool's display title.
     * Kept short because it is sent twice per tool in tools/list
     * (ManageAuditItemTool → Audit Items).
     */
    public function title(): string
    {
        if ($this->title !== '') {
            return $this->title;
        }

        return Str::headline(Str::plural($this->entityType()));
    }

    /**
     * Get the tool description.
     * Derived from EntityConfig by default.
     */
    public function description(): string
    {
        if (isset($this->description) && $this->description !== '') {
            return $this->description;
        }

        $config = EntityConfig::get($this->entityType());
        $label = $config['label'] ?? Str::title(str_replace('_', ' ', $this->entityType()));
        $plural = $config['plural'] ?? Str::plural($label);

        return "Manage {$plural}: list, get, create, update, delete.";
    }

    /**
     * Get the permission name for a given action.
     *
     * Builds permission strings like "List Policies", "Create Controls", etc.
     * Uses the entity's model class name to derive the plural form.
     */
    protected function getPermissionName(string $action): string
    {
        $config = EntityConfig::get($this->entityType());
        $modelClass = $config['model'];
        $className = class_basename($modelClass);
        $plural = Str::plural($className);

        return "{$action} {$plural}";
    }

    /**
     * Check if the current user is authorized to perform the given action.
     *
     * Returns an error Response if authorization fails, or null if authorized.
     */
    protected function authorize(Request $request, string $action): ?Response
    {
        $user = $request->user();

        if (! $user) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'Authentication required.',
            ], JSON_PRETTY_PRINT));
        }

        $permission = $this->getPermissionName($action);

        if (! $user->can($permission)) {
            $actionLower = strtolower($action);

            return Response::text(json_encode([
                'success' => false,
                'error' => "You do not have permission to {$actionLower} this entity.",
                'required_permission' => $permission,
            ], JSON_PRETTY_PRINT));
        }

        return null;
    }

    /**
     * Cut the configured relations and counts back to those the caller may see, so the
     * handlers and formatters below only ever load and print those.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    protected function authorizedConfig(array $config, RelationAuthorizer $relations): array
    {
        foreach (['list_relations', 'list_counts', 'detail_relations'] as $key) {
            $config[$key] = array_keys($relations->permitted($config[$key] ?? []));
        }

        return $config;
    }

    /**
     * What to tell a caller whom a policy refuses.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $config
     */
    protected function refusal(string $action, array $data, array $config): string
    {
        return "You do not have permission to {$action} this {$config['label']}.";
    }

    /**
     * Ask the policy about a record. The policy gets a copy, so relations that it loads do not end
     * up in the output.
     *
     * @throws AuthorizationException
     */
    private function authorizeRecord(?User $user, string $ability, Model $record): void
    {
        Gate::forUser($user)->authorize($ability, $record->withoutRelations());
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function rules(string $modelClass): RecordRules
    {
        return RecordRules::of($modelClass) ?? throw new LogicException("No rules for {$modelClass}");
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'action' => 'required|string|in:list,get,create,update,delete',
            'id' => 'nullable|integer',
            'page' => 'nullable|integer|min:1',
            'data' => 'nullable|array',
            'confirm' => 'nullable|boolean',
        ]);

        $action = $validated['action'];

        // Map MCP action to permission action and check authorization
        $permissionAction = self::ACTION_PERMISSION_MAP[$action];
        if ($error = $this->authorize($request, $permissionAction)) {
            return $error;
        }

        $type = $this->entityType();
        $config = EntityConfig::get($type);

        if (! $config) {
            return Response::text(json_encode([
                'success' => false,
                'error' => "Unknown entity type: {$type}",
            ], JSON_PRETTY_PRINT));
        }

        $relations = $this->relationAuthorizer($request, $config['model'], $config['owned_relations'] ?? [], $config['morph_targets'] ?? []);

        // A caller who may write the record but not read it gets no relations back.
        if (in_array($action, ['create', 'update'], true) && ! $request->user()?->can($this->getPermissionName('Read'))) {
            $config = [...$config, 'list_relations' => [], 'list_counts' => [], 'detail_relations' => []];
        }

        $config = $this->authorizedConfig($config, $relations);

        $user = $request->user();
        $data = $this->withoutEmptyText($validated['data'] ?? []);

        try {
            return match ($action) {
                'list' => $this->handleList($validated, $config, $relations, $user),
                'get' => $this->handleGet($validated, $config, $relations, $user),
                'create' => $this->handleCreate($data, $config, $relations, $user),
                'update' => $this->handleUpdate($validated, $data, $config, $relations, $user),
                'delete' => $this->handleDelete($validated, $config, $user),
            };
        } catch (ValidationException $e) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'Validation failed',
                'validation_errors' => Arr::prependKeysWith($e->errors(), 'data.'),
            ], JSON_PRETTY_PRINT));
        } catch (AuthorizationException) {
            return Response::text(json_encode([
                'success' => false,
                'error' => $this->refusal($action, $data, $config),
            ], JSON_PRETTY_PRINT));
        } catch (Throwable $e) {
            return $this->failed("Failed to {$action} {$config['label']}", $e);
        }
    }

    /**
     * Handle list action - returns paginated list of entities.
     */
    protected function handleList(array $validated, array $config, RelationAuthorizer $relations, ?User $user): Response
    {
        $modelClass = $config['model'];
        Gate::forUser($user)->authorize('viewAny', $modelClass);

        $query = $modelClass::query();

        // Load relations for list view
        $eagerLoads = RelationAuthorizer::eagerLoads($relations->permitted($config['list_relations']));
        $query->with($eagerLoads);

        // Add counts
        if (! empty($config['list_counts'])) {
            $query->withCount($config['list_counts']);
        }

        // Order by code if available, otherwise by name/title, otherwise by id
        if ($config['code_field']) {
            $query->orderBy($config['code_field']);
        } elseif ($config['name_field']) {
            $query->orderBy($config['name_field']);
        } else {
            $query->orderBy('id');
        }

        // Paginate with default of 50 items per page
        $page = $validated['page'] ?? 1;
        $results = $query->paginate(50, ['*'], 'page', $page);
        $relations->dropUndeclaredMorphs($results->getCollection(), $eagerLoads);

        // Format results
        $items = $results->map(function ($item) use ($config) {
            return $this->formatListItem($item, $config);
        })->toArray();

        $result = [
            'success' => true,
            'action' => 'list',
            'type' => $this->entityType(),
            'pagination' => [
                'current_page' => $results->currentPage(),
                'per_page' => $results->perPage(),
                'total' => $results->total(),
                'last_page' => $results->lastPage(),
            ],
            $config['plural'] => $items,
        ];

        return Response::text(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Handle get action - returns a single entity by ID.
     */
    protected function handleGet(array $validated, array $config, RelationAuthorizer $relations, ?User $user): Response
    {
        if (empty($validated['id'])) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'ID is required for get action.',
            ], JSON_PRETTY_PRINT));
        }

        $modelClass = $config['model'];
        $entity = $modelClass::query()->find($validated['id']);

        if (! $entity) {
            return Response::text(json_encode([
                'success' => false,
                'error' => "{$config['label']} with ID {$validated['id']} not found.",
            ], JSON_PRETTY_PRINT));
        }

        $this->authorizeRecord($user, 'view', $entity);

        // Load relations for detail view
        $relations->loadOnto($entity, $config['detail_relations']);

        $result = [
            'success' => true,
            'action' => 'get',
            'type' => $this->entityType(),
            Str::singular($config['plural']) => $this->formatDetailItem($entity, $config),
        ];

        return Response::text(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Handle create action.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleCreate(array $data, array $config, RelationAuthorizer $relations, ?User $user): Response
    {
        $modelClass = $config['model'];
        Gate::forUser($user)->authorize('create', $modelClass);

        if ($data === []) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'Data is required for create action.',
            ], JSON_PRETTY_PRINT));
        }

        return DB::transaction(function () use ($config, $data, $modelClass, $relations, $user) {
            // Auto-generate code inside transaction with locking to prevent race conditions
            if ($this->shouldAutoGenerateCode($data)) {
                $data['code'] = $this->generateUniqueCode($modelClass, $this->getCodePrefix());
            }

            // Allow child classes to set defaults before creation
            $data = $this->prepareCreateData($data);

            if ($error = $this->duplicateCode($data, $config)) {
                return $error;
            }

            $entity = $modelClass::create($this->rules($modelClass)->validate($data, $user));

            // Load relations for response
            $relations->loadOnto($entity, $config['detail_relations']);

            $nameField = $config['name_field'] ?? 'name';
            $name = $entity->{$nameField} ?? $entity->{$config['code_field']} ?? "#{$entity->id}";

            return Response::text(json_encode([
                'success' => true,
                'action' => 'created',
                'message' => "{$config['label']} '{$name}' created successfully.",
                Str::singular($config['plural']) => $this->formatItem($entity, $config),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        });
    }

    /**
     * Handle update action.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleUpdate(array $validated, array $data, array $config, RelationAuthorizer $relations, ?User $user): Response
    {
        if (empty($validated['id'])) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'ID is required for update action.',
            ], JSON_PRETTY_PRINT));
        }

        if ($data === []) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'Data is required for update action.',
            ], JSON_PRETTY_PRINT));
        }

        return DB::transaction(function () use ($validated, $config, $data, $relations, $user) {
            $modelClass = $config['model'];
            // Locked, so the record is still what the checks saw when it is saved.
            $entity = $modelClass::query()->lockForUpdate()->find($validated['id']);

            if (! $entity) {
                return Response::text(json_encode([
                    'success' => false,
                    'error' => "{$config['label']} with ID {$validated['id']} not found.",
                ], JSON_PRETTY_PRINT));
            }

            $this->authorizeRecord($user, 'update', $entity);

            if ($error = $this->duplicateCode($data, $config, $entity)) {
                return $error;
            }

            $values = $this->rules($modelClass)->validate($data, $user, $entity);

            if ($values === []) {
                return Response::text(json_encode([
                    'success' => false,
                    'error' => 'No valid fields to update. Allowed fields: '.implode(', ', $config['update_fields']),
                ], JSON_PRETTY_PRINT));
            }

            // An update must also be allowed where the record would end up, not only where it is now.
            $changed = $entity->withoutRelations();
            $changed->setRawAttributes([...$entity->getAttributes(), ...$values]);
            $this->authorizeRecord($user, 'update', $changed);

            $this->rules($modelClass)->save($entity, $values);

            // Reload with relations
            $relations->loadOnto($entity, $config['detail_relations']);

            $nameField = $config['name_field'] ?? 'name';
            $name = $entity->{$nameField} ?? $entity->{$config['code_field']} ?? "#{$entity->id}";

            return Response::text(json_encode([
                'success' => true,
                'action' => 'updated',
                'message' => "{$config['label']} '{$name}' updated successfully.",
                'updated_fields' => array_keys(array_intersect_key($values, $data)),
                Str::singular($config['plural']) => $this->formatItem($entity, $config),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        });
    }

    /**
     * Name the code that another record has. The rules refuse it too, and one in the trash.
     *
     * @param  array<string, mixed>  $data
     */
    private function duplicateCode(array $data, array $config, ?Model $record = null): ?Response
    {
        $code = $config['code_field'] ? $data[$config['code_field']] ?? null : null;

        if (! is_string($code) || ! $config['model']::where($config['code_field'], $code)->whereKeyNot($record?->getKey())->exists()) {
            return null;
        }

        return Response::text(json_encode([
            'success' => false,
            'error' => "A {$config['label']} with code '{$code}' already exists.",
        ], JSON_PRETTY_PRINT));
    }

    /**
     * Handle delete action.
     */
    protected function handleDelete(array $validated, array $config, ?User $user): Response
    {
        if (empty($validated['id'])) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'ID is required for delete action.',
            ], JSON_PRETTY_PRINT));
        }

        if (empty($validated['confirm']) || $validated['confirm'] !== true) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'Delete operation not confirmed. Set confirm: true to proceed.',
            ], JSON_PRETTY_PRINT));
        }

        $modelClass = $config['model'];
        $entity = $modelClass::find($validated['id']);

        if (! $entity) {
            return Response::text(json_encode([
                'success' => false,
                'error' => "{$config['label']} with ID {$validated['id']} not found.",
            ], JSON_PRETTY_PRINT));
        }

        $this->authorizeRecord($user, 'delete', $entity);

        // Get identifying info before deletion
        $nameField = $config['name_field'] ?? 'name';
        $name = $entity->{$nameField} ?? $entity->{$config['code_field']} ?? "#{$entity->id}";
        $entityId = $entity->id;
        $usesSoftDeletes = in_array(SoftDeletes::class, class_uses_recursive($modelClass));

        // A listener can refuse the deletion.
        if ($entity->delete() === false) {
            return Response::text(json_encode([
                'success' => false,
                'error' => "{$config['label']} '{$name}' (ID: {$entityId}) cannot be deleted.",
            ], JSON_PRETTY_PRINT));
        }

        return Response::text(json_encode([
            'success' => true,
            'action' => 'deleted',
            'message' => "{$config['label']} '{$name}' (ID: {$entityId}) has been deleted.",
            'soft_deleted' => $usesSoftDeletes,
            'restorable' => $usesSoftDeletes,
        ], JSON_PRETTY_PRINT));
    }

    /**
     * Determine if code should be auto-generated for this entity.
     * Override in child classes to enable auto-generation.
     */
    protected function shouldAutoGenerateCode(array $data): bool
    {
        return false;
    }

    /**
     * Get the prefix for auto-generated codes (e.g., 'POL', 'CTL').
     * Override in child classes that support auto-generation.
     */
    protected function getCodePrefix(): string
    {
        return '';
    }

    /**
     * Prepare data before entity creation.
     * Override in child classes to set defaults or transform data.
     */
    protected function prepareCreateData(array $data): array
    {
        return $data;
    }

    /**
     * Generate a unique code for an entity.
     * Must be called within a transaction for proper locking.
     */
    protected function generateUniqueCode(string $modelClass, string $prefix): string
    {
        $pattern = $prefix.'-%';

        // Use lockForUpdate to prevent race conditions when multiple requests
        // try to generate codes simultaneously within concurrent transactions.
        // Include soft-deleted records to avoid unique constraint violations.
        $query = $modelClass::withoutGlobalScope(SoftDeletingScope::class)->where('code', 'like', $pattern)->lockForUpdate();

        // Fetch all matching codes and find the max number in PHP
        // This is database-agnostic (works with SQLite, MySQL, PostgreSQL)
        $codes = $query->pluck('code');

        $maxNumber = 0;
        $patternRegex = '/^'.preg_quote($prefix, '/').'-(\d+)$/';

        foreach ($codes as $code) {
            if (preg_match($patternRegex, $code, $matches)) {
                $num = (int) $matches[1];
                if ($num > $maxNumber) {
                    $maxNumber = $num;
                }
            }
        }

        return sprintf('%s-%03d', $prefix, $maxNumber + 1);
    }

    /**
     * Format item for response.
     *
     * @return array<string, mixed>
     */
    protected function formatItem(mixed $item, array $config): array
    {
        $output = ['id' => $item->id];

        // Add code if available
        if ($config['code_field'] && isset($item->{$config['code_field']})) {
            $output[$config['code_field']] = $item->{$config['code_field']};
        }

        // Add name/title
        if ($config['name_field'] && isset($item->{$config['name_field']})) {
            $output[$config['name_field']] = $item->{$config['name_field']};
        }

        // Add other fields
        foreach ([...array_keys($config['create_fields'] ?? []), ...($config['read_only_fields'] ?? [])] as $field) {
            if (! isset($output[$field]) && isset($item->{$field})) {
                $value = $item->{$field};

                // Handle enums
                if (is_object($value) && method_exists($value, 'value')) {
                    $value = $value->value;
                }

                // Handle dates
                if ($value instanceof DateTimeInterface) {
                    $value = $value->format('Y-m-d');
                }

                $output[$field] = $value;
            }
        }

        // Add timestamps
        if (isset($item->created_at)) {
            $output['created_at'] = $item->created_at->toIso8601String();
        }
        if (isset($item->updated_at)) {
            $output['updated_at'] = $item->updated_at->toIso8601String();
        }

        // Add URL
        $output['url'] = url($config['url_path'].'/'.$item->id);

        return $output;
    }

    /**
     * Format a single item for list output.
     *
     * @return array<string, mixed>
     */
    protected function formatListItem(mixed $item, array $config): array
    {
        $output = [];

        // Add base fields
        foreach ($config['list_fields'] as $field) {
            $value = $item->{$field};

            // Handle enums
            if (is_object($value) && method_exists($value, 'value')) {
                $value = $value->value;
            }

            // Handle dates
            if ($value instanceof DateTimeInterface) {
                $value = $value->format('Y-m-d');
            }

            // Truncate long text fields
            if (is_string($value) && strlen($value) > 300) {
                $value = Str::limit(strip_tags($value), 300);
            }

            $output[$field] = $value;
        }

        // Add relation data
        foreach ($config['list_relations'] as $relation) {
            $related = $item->{$relation};
            if ($related) {
                $relatedName = Str::snake($relation);
                if ($related instanceof Model) {
                    $output[$relatedName] = [
                        'id' => $related->id,
                        'name' => $related->name ?? $related->title ?? $related->code ?? null,
                    ];
                }
            }
        }

        // Add counts
        foreach ($config['list_counts'] as $countRelation) {
            $countField = Str::snake($countRelation).'_count';
            $output[$countField] = $item->{$countField} ?? 0;
        }

        // Add URL
        $output['url'] = url($config['url_path'].'/'.$item->id);

        return $output;
    }

    /**
     * Format a single item for detail output.
     *
     * @return array<string, mixed>
     */
    protected function formatDetailItem(mixed $item, array $config): array
    {
        $output = [];

        // Get all model attributes (from the loaded data)
        $attributes = array_keys($item->getAttributes());

        foreach ($attributes as $field) {
            $value = $item->{$field};

            // Handle enums
            if (is_object($value) && method_exists($value, 'value')) {
                $value = $value->value;
            }

            // Handle dates, in the format of the cast if it names one
            if ($value instanceof DateTimeInterface) {
                $cast = (string) ($item->getCasts()[$field] ?? '');
                $value = str_starts_with($cast, 'date:') ? $value->format(Str::after($cast, ':')) : $value->toIso8601String();
            }

            $output[$field] = $value;
        }

        // Add relation data
        foreach ($config['detail_relations'] as $relation) {
            $related = $item->{$relation};
            $relatedName = Str::snake($relation);

            if ($related === null) {
                continue;
            }

            if ($related instanceof Collection) {
                $output[$relatedName] = $related->map(function ($r) {
                    return $this->formatRelatedItem($r);
                })->toArray();
            } elseif ($related instanceof Model) {
                $output[$relatedName] = [
                    'id' => $related->id,
                    'name' => $related->name ?? $related->title ?? $related->code ?? null,
                ];
            }
        }

        // Add URL
        $output['url'] = url($config['url_path'].'/'.$item->id);

        return $output;
    }

    /**
     * Format a related item for output.
     *
     * @return array<string, mixed>
     */
    protected function formatRelatedItem(mixed $item): array
    {
        $output = [
            'id' => $item->id,
        ];

        // Try common name fields
        foreach (['name', 'title', 'code'] as $field) {
            if (isset($item->{$field})) {
                $output[$field] = $item->{$field};
                break;
            }
        }

        // Add URL if we can determine the path
        $className = class_basename($item);
        $urlPath = Str::plural(Str::kebab($className));
        $output['url'] = url("/app/{$urlPath}/{$item->id}");

        return $output;
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        $config = EntityConfig::get($this->entityType());
        $createFields = $config['create_fields'] ?? [];
        $fieldDescriptions = $config['field_descriptions'] ?? [];

        // Build field descriptions for the data object
        $fieldDocs = [];
        foreach ($createFields as $field => $fieldConfig) {
            $desc = $fieldDescriptions[$field] ?? ucfirst(str_replace('_', ' ', $field));
            $generated = $field === 'code' && $this->getCodePrefix() !== '';
            $required = ($fieldConfig['required'] ?? false) && ! $generated ? ' (required for create)' : '';
            $fieldDocs[] = "- {$field}: {$desc}{$required}";
        }

        $dataDescription = "The entity data. Available fields:\n".implode("\n", $fieldDocs);

        return [
            'action' => $schema->string()
                ->enum(['list', 'get', 'create', 'update', 'delete'])
                ->description('The action to perform: list (paginated), get (by id), create, update, or delete.')
                ->required(),

            'id' => $schema->integer()
                ->description('The database ID of the entity (required for get, update, and delete actions).'),

            'page' => $schema->integer()
                ->description('Page number for list action (default: 1). Each page contains 50 items.'),

            'data' => $schema->object()
                ->description($dataDescription),

            'confirm' => $schema->boolean()
                ->description('Must be set to true to confirm delete action.'),
        ];
    }
}
