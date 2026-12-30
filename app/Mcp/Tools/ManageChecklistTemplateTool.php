<?php

namespace App\Mcp\Tools;

use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Mcp\Traits\AuthorizesChecklists;
use App\Mcp\Traits\AuthorizesRelations;
use App\Mcp\Traits\ReadsEmptyText;
use App\Mcp\Traits\ReportsFailures;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Services\RelationAuthorizer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * Tool for managing Checklist Template entities.
 *
 * Checklist Templates are templates for internal checklists using the SurveyTemplate model
 * with type = INTERNAL_CHECKLIST.
 */
class ManageChecklistTemplateTool extends Tool
{
    use AuthorizesChecklists;
    use AuthorizesRelations;
    use ReadsEmptyText;
    use ReportsFailures;

    protected string $name = 'ManageChecklistTemplate';

    protected string $title = 'Checklist Templates';

    protected string $description = 'Manage checklist templates: list, get, create, update, delete.';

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

        if (! $request->user()) {
            return Response::text((string) json_encode([
                'success' => false,
                'error' => 'Authentication required.',
            ], JSON_PRETTY_PRINT));
        }

        $verb = self::ACTION_PERMISSION_MAP[$action];

        $error = $this->refuseWithout($request, "{$verb} ChecklistTemplates", "{$verb} checklist templates")
            ?? match ($action) {
                'list' => $this->refuseByPolicy($request, 'viewAny', SurveyTemplate::emptyChecklist(), 'list checklist templates'),
                'create' => $this->refuseByPolicy($request, 'create', SurveyTemplate::emptyChecklist(), 'create checklist templates'),
                default => null,
            };

        if ($error) {
            return $error;
        }

        $relations = $this->relationAuthorizer($request, SurveyTemplate::class, SurveyTemplate::CHECKLIST_OWNED_RELATIONS);

        return match ($action) {
            'list' => $this->handleList($validated, $request, $relations),
            'get' => $this->handleGet($validated, $request, $relations),
            'create' => $this->handleCreate($validated, $request, $relations),
            'update' => $this->handleUpdate($validated, $request, $relations),
            'delete' => $this->handleDelete($validated, $request),
        };
    }

    protected function handleList(array $validated, Request $request, RelationAuthorizer $relations): Response
    {
        $query = SurveyTemplate::checklists()
            ->with(RelationAuthorizer::eagerLoads($relations->permitted(['defaultAssignee', 'createdBy'])))
            ->withCount($this->countedRelations($request))
            ->orderBy('title');

        $page = $validated['page'] ?? 1;
        $results = $query->paginate(50, ['*'], 'page', $page);

        $items = $results->map(fn ($item) => $this->formatListItem($item, $request))->toArray();

        return Response::text(json_encode([
            'success' => true,
            'action' => 'list',
            'type' => 'checklist_template',
            'pagination' => [
                'current_page' => $results->currentPage(),
                'per_page' => $results->perPage(),
                'total' => $results->total(),
                'last_page' => $results->lastPage(),
            ],
            'checklist_templates' => $items,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    protected function handleGet(array $validated, Request $request, RelationAuthorizer $relations): Response
    {
        if (empty($validated['id'])) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'ID is required for get action.',
            ], JSON_PRETTY_PRINT));
        }

        $template = SurveyTemplate::checklists()
            ->withCount($this->countedRelations($request))
            ->find($validated['id']);

        if (! $template) {
            return Response::text(json_encode([
                'success' => false,
                'error' => "Checklist Template with ID {$validated['id']} not found.",
            ], JSON_PRETTY_PRINT));
        }

        if ($error = $this->refuseByPolicy($request, 'view', $template, 'read this checklist template')) {
            return $error;
        }

        $relations->loadOnto($template, ['questions', 'defaultAssignee', 'createdBy']);

        return Response::text(json_encode([
            'success' => true,
            'action' => 'get',
            'type' => 'checklist_template',
            'checklist_template' => $this->formatDetailItem($template, $request),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    protected function handleCreate(array $validated, Request $request, RelationAuthorizer $relations): Response
    {
        if (empty($validated['data'])) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'Data is required for create action.',
            ], JSON_PRETTY_PRINT));
        }

        $data = $this->withoutEmptyText($validated['data']);

        try {
            $this->validateData($data, [
                'title' => 'required|string|max:255',
                ...SurveyTemplate::checklistRules(),
            ]);
        } catch (ValidationException $e) {
            return $this->validationFailed($e);
        }

        try {
            return DB::transaction(function () use ($data, $request, $relations) {
                $template = SurveyTemplate::create([
                    'title' => $data['title'],
                    'description' => $data['description'] ?? null,
                    'type' => SurveyType::INTERNAL_CHECKLIST,
                    'status' => $data['status'] ?? SurveyTemplateStatus::DRAFT,
                    'default_assignee_id' => $data['default_assignee_id'] ?? null,
                    'recurrence_frequency' => $data['recurrence_frequency'] ?? null,
                    'recurrence_interval' => $data['recurrence_interval'] ?? null,
                    'recurrence_day_of_week' => $data['recurrence_day_of_week'] ?? null,
                    'recurrence_day_of_month' => $data['recurrence_day_of_month'] ?? null,
                    'created_by_id' => $request->user()->id,
                ]);

                $relations->loadOnto($template, $this->readableRelations($request, $template, ['defaultAssignee']));

                return Response::text(json_encode([
                    'success' => true,
                    'action' => 'created',
                    'message' => "Checklist Template '{$template->title}' created successfully.",
                    'checklist_template' => $this->formatListItem($template, $request),
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            });
        } catch (Throwable $e) {
            return $this->failed('Failed to create checklist template', $e);
        }
    }

    protected function handleUpdate(array $validated, Request $request, RelationAuthorizer $relations): Response
    {
        if (empty($validated['id'])) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'ID is required for update action.',
            ], JSON_PRETTY_PRINT));
        }

        if (empty($validated['data'])) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'Data is required for update action.',
            ], JSON_PRETTY_PRINT));
        }

        $template = SurveyTemplate::checklists()->find($validated['id']);

        if (! $template) {
            return Response::text(json_encode([
                'success' => false,
                'error' => "Checklist Template with ID {$validated['id']} not found.",
            ], JSON_PRETTY_PRINT));
        }

        if ($error = $this->refuseByPolicy($request, 'update', $template, 'update this checklist template')) {
            return $error;
        }

        $data = $this->withoutEmptyText($validated['data']);
        $allowedFields = [
            'title', 'description', 'status', 'default_assignee_id',
            'recurrence_frequency', 'recurrence_interval',
            'recurrence_day_of_week', 'recurrence_day_of_month',
        ];
        $filteredData = array_intersect_key($data, array_flip($allowedFields));

        if (empty($filteredData)) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'No valid fields to update. Allowed fields: '.implode(', ', $allowedFields),
            ], JSON_PRETTY_PRINT));
        }

        try {
            $this->validateData($filteredData, [
                'title' => 'sometimes|required|string|max:255',
                ...SurveyTemplate::checklistRules($template->default_assignee_id),
            ]);
        } catch (ValidationException $e) {
            return $this->validationFailed($e);
        }

        try {
            $template->update($filteredData);
            $relations->loadOnto($template, $this->readableRelations($request, $template, ['defaultAssignee']));

            return Response::text(json_encode([
                'success' => true,
                'action' => 'updated',
                'message' => "Checklist Template '{$template->title}' updated successfully.",
                'updated_fields' => array_keys($filteredData),
                'checklist_template' => $this->formatListItem($template, $request),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } catch (Throwable $e) {
            return $this->failed('Failed to update checklist template', $e);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules  by field; the messages name it as data.field
     *
     * @throws ValidationException
     */
    private function validateData(array $data, array $rules): void
    {
        validator(['data' => $data], Arr::prependKeysWith($rules, 'data.'))->validate();
    }

    private function validationFailed(ValidationException $e): Response
    {
        return Response::text(json_encode([
            'success' => false,
            'error' => 'Validation failed',
            'validation_errors' => $e->errors(),
        ], JSON_PRETTY_PRINT));
    }

    protected function handleDelete(array $validated, Request $request): Response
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

        $template = SurveyTemplate::checklists()->find($validated['id']);

        if (! $template) {
            return Response::text(json_encode([
                'success' => false,
                'error' => "Checklist Template with ID {$validated['id']} not found.",
            ], JSON_PRETTY_PRINT));
        }

        if ($error = $this->refuseByPolicy($request, 'delete', $template, 'delete this checklist template')) {
            return $error;
        }

        // The model refuses it too. This answer says why.
        if ($template->hasChecklists()) {
            return Response::text((string) json_encode([
                'success' => false,
                'error' => 'A checklist template that has checklists cannot be deleted.',
            ], JSON_PRETTY_PRINT));
        }

        $title = $template->title;
        $templateId = $template->id;

        try {
            // A listener can refuse the deletion.
            if ($template->delete() === false) {
                return Response::text((string) json_encode([
                    'success' => false,
                    'error' => "Checklist Template '{$title}' (ID: {$templateId}) cannot be deleted.",
                ], JSON_PRETTY_PRINT));
            }

            return Response::text(json_encode([
                'success' => true,
                'action' => 'deleted',
                'message' => "Checklist Template '{$title}' (ID: {$templateId}) has been deleted.",
                'soft_deleted' => true,
                'restorable' => true,
            ], JSON_PRETTY_PRINT));
        } catch (Throwable $e) {
            return $this->failed('Failed to delete checklist template', $e);
        }
    }

    /**
     * The checklists of a template are only counted for a caller who may list checklists.
     *
     * @return array<string, \Closure>
     */
    private function countedRelations(Request $request): array
    {
        return Gate::forUser($request->user())->allows('viewAny', Survey::emptyChecklist())
            ? ['surveys' => fn (Builder $query) => $query->where('type', SurveyType::INTERNAL_CHECKLIST)]
            : [];
    }

    protected function formatListItem(SurveyTemplate $item, Request $request): array
    {
        $output = [
            'id' => $item->id,
            'title' => $item->title,
            'status' => $item->status?->value,
            'default_assignee' => $this->loadedUser($item, 'defaultAssignee'),
            'recurrence_frequency' => $item->recurrence_frequency?->value,
            'recurrence_interval' => $item->recurrence_interval,
            'next_checklist_due_at' => $item->next_checklist_due_at?->toIso8601String(),
            'is_locked' => $item->isLocked(),
            'created_at' => $item->created_at->toIso8601String(),
            'url' => url('/app/checklist-templates/'.$item->id),
        ];

        if ($this->countedRelations($request) !== []) {
            $output['checklists_count'] = $item->surveys_count ?? $item->surveys()->where('type', SurveyType::INTERNAL_CHECKLIST)->count();
        }

        return $output;
    }

    protected function formatDetailItem(SurveyTemplate $item, Request $request): array
    {
        $output = $this->formatListItem($item, $request);
        $output['description'] = $item->description;
        $output['recurrence_day_of_week'] = $item->recurrence_day_of_week;
        $output['recurrence_day_of_month'] = $item->recurrence_day_of_month;
        $output['last_checklist_generated_at'] = $item->last_checklist_generated_at?->toIso8601String();
        $output['created_by'] = $this->loadedUser($item, 'createdBy');

        if ($item->relationLoaded('questions')) {
            $output['questions'] = $item->questions->map(fn ($q) => [
                'id' => $q->id,
                'question' => $q->question_text,
                'type' => $q->question_type->value,
                'is_required' => $q->is_required,
                'sort_order' => $q->sort_order,
            ])->toArray();
        }

        return $output;
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()
                ->enum(['list', 'get', 'create', 'update', 'delete'])
                ->description('Action to perform.')
                ->required(),

            'id' => $schema->integer()
                ->description('Template ID (required for get/update/delete).'),

            'page' => $schema->integer()
                ->description('Page number for list (default: 1, 50/page).'),

            'data' => $schema->object()
                ->description('Create/Update: title (req), description, status, default_assignee_id, recurrence_frequency, recurrence_interval.'),

            'confirm' => $schema->boolean()
                ->description('Set true for delete.'),
        ];
    }
}
