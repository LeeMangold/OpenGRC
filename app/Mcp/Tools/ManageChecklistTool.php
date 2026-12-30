<?php

namespace App\Mcp\Tools;

use App\Enums\ChecklistApprovalRefusal;
use App\Enums\SurveyStatus;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Exceptions\ChecklistApprovalRefusedException;
use App\Mcp\Traits\AuthorizesChecklists;
use App\Mcp\Traits\AuthorizesRelations;
use App\Mcp\Traits\ReadsEmptyText;
use App\Mcp\Traits\ReportsFailures;
use App\Models\Survey;
use App\Models\User;
use App\Services\RelationAuthorizer;
use App\Support\ColumnRange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * Tool for managing Checklist entities.
 *
 * Checklists are internal self-assessments using the Survey model
 * with type = INTERNAL_CHECKLIST.
 */
class ManageChecklistTool extends Tool
{
    use AuthorizesChecklists;
    use AuthorizesRelations;
    use ReadsEmptyText;
    use ReportsFailures;

    protected string $name = 'ManageChecklist';

    protected string $title = 'Checklists';

    protected string $description = 'Manage checklists: list, get, create, update, delete, approve. Changes clear the approval.';

    /**
     * Map of MCP actions to permission action names.
     */
    protected const ACTION_PERMISSION_MAP = [
        'list' => 'List',
        'get' => 'Read',
        'create' => 'Create',
        'update' => 'Update',
        'delete' => 'Delete',
        'approve' => 'Update',
    ];

    /** What formatListItem() shows. */
    private const LIST_RELATIONS = ['template', 'assignedTo', 'approver', 'latestApproval'];

    /**
     * Only the designated approver approves, see Survey::approvalRefusal().
     *
     * @return list<string>
     */
    private function permissionsFor(string $action): array
    {
        $verb = self::ACTION_PERMISSION_MAP[$action];

        return $action === 'approve' ? ["{$verb} Checklists"] : ["{$verb} Checklists", "{$verb} Surveys"];
    }

    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'action' => 'required|string|in:list,get,create,update,delete,approve',
            'id' => 'nullable|integer',
            'page' => 'nullable|integer|min:1',
            'data' => 'nullable|array',
            'confirm' => 'nullable|boolean',
        ]);

        if (isset($validated['data'])) {
            $validated['data'] = $this->withoutEmptyText($validated['data']);
        }

        $action = $validated['action'];

        if (! $request->user()) {
            return Response::text((string) json_encode([
                'success' => false,
                'error' => 'Authentication required.',
            ], JSON_PRETTY_PRINT));
        }

        $error = $this->refuseWithout($request, $this->permissionsFor($action), self::ACTION_PERMISSION_MAP[$action].' checklists')
            ?? match ($action) {
                'list' => $this->refuseByPolicy($request, 'viewAny', Survey::class, 'list checklists'),
                'create' => $this->refuseByPolicy($request, 'create', Survey::class, 'create checklists'),
                default => null,
            };

        if ($error) {
            return $error;
        }

        $relations = $this->relationAuthorizer($request, Survey::class, Survey::CHECKLIST_OWNED_RELATIONS);

        return match ($action) {
            'list' => $this->handleList($validated, $relations),
            'get' => $this->handleGet($validated, $request, $relations),
            'create' => $this->handleCreate($validated, $request, $relations),
            'update' => $this->handleUpdate($validated, $request, $relations),
            'delete' => $this->handleDelete($validated, $request),
            'approve' => $this->handleApprove($validated, $request, $relations),
        };
    }

    protected function handleList(array $validated, RelationAuthorizer $relations): Response
    {
        $query = Survey::checklists()
            ->with(RelationAuthorizer::eagerLoads($relations->permitted(self::LIST_RELATIONS)))
            // The progress of a checklist reads these counts. Its template is one of the owned relations.
            ->with(['template' => fn (Relation $query) => $query->withCount('questions')])
            ->withCount(['answers as answered_questions_count' => fn (Builder $query) => $query->whereNotNull('answer_value')])
            ->orderBy('created_at', 'desc');

        $page = $validated['page'] ?? 1;
        $results = $query->paginate(50, ['*'], 'page', $page);

        $items = $results->map(fn ($item) => $this->formatListItem($item))->toArray();

        return Response::text(json_encode([
            'success' => true,
            'action' => 'list',
            'type' => 'checklist',
            'pagination' => [
                'current_page' => $results->currentPage(),
                'per_page' => $results->perPage(),
                'total' => $results->total(),
                'last_page' => $results->lastPage(),
            ],
            'checklists' => $items,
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

        $checklist = Survey::checklists()->find($validated['id']);

        if (! $checklist) {
            return Response::text(json_encode([
                'success' => false,
                'error' => "Checklist with ID {$validated['id']} not found.",
            ], JSON_PRETTY_PRINT));
        }

        if ($error = $this->refuseByPolicy($request, 'view', $checklist, 'read this checklist')) {
            return $error;
        }

        $relations->loadOnto($checklist, [...self::LIST_RELATIONS, 'template.questions', 'answers', 'createdBy']);

        return Response::text(json_encode([
            'success' => true,
            'action' => 'get',
            'type' => 'checklist',
            'checklist' => $this->formatDetailItem($checklist),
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

        $data = $validated['data'];

        try {
            validator($validated, [
                // Same choice as the Filament checklist form: active internal checklist templates only.
                'data.survey_template_id' => [
                    'required',
                    'integer',
                    Rule::exists('survey_templates', 'id')
                        ->where('type', SurveyType::INTERNAL_CHECKLIST->value)
                        ->where('status', SurveyTemplateStatus::ACTIVE->value)
                        ->whereNull('deleted_at'),
                ],
                'data.title' => 'nullable|string|max:255',
                'data.description' => 'nullable|string',
                'data.assigned_to_id' => ['nullable', 'integer', User::assignableRule()],
                'data.due_date' => 'nullable|'.ColumnRange::DATE_RULES,
            ])->validate();
        } catch (ValidationException $e) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'Validation failed',
                'validation_errors' => $e->errors(),
            ], JSON_PRETTY_PRINT));
        }

        try {
            return DB::transaction(function () use ($data, $request, $relations) {
                $checklist = Survey::create([
                    'survey_template_id' => $data['survey_template_id'],
                    'title' => $data['title'] ?? null,
                    'description' => $data['description'] ?? null,
                    'type' => SurveyType::INTERNAL_CHECKLIST,
                    'status' => SurveyStatus::DRAFT,
                    'assigned_to_id' => $data['assigned_to_id'] ?? null,
                    'due_date' => $data['due_date'] ?? null,
                    'created_by_id' => $request->user()->id,
                ]);

                $relations->loadOnto($checklist, $this->readableRelations($request, $checklist, self::LIST_RELATIONS));

                return Response::text(json_encode([
                    'success' => true,
                    'action' => 'created',
                    'message' => "Checklist '{$checklist->display_title}' created successfully.",
                    'checklist' => $this->formatListItem($checklist),
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            });
        } catch (Throwable $e) {
            return $this->failed('Failed to create checklist', $e);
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

        $checklist = Survey::checklists()->find($validated['id']);

        if (! $checklist) {
            return Response::text(json_encode([
                'success' => false,
                'error' => "Checklist with ID {$validated['id']} not found.",
            ], JSON_PRETTY_PRINT));
        }

        if ($error = $this->refuseByPolicy($request, 'update', $checklist, 'update this checklist')) {
            return $error;
        }

        $data = $validated['data'];
        $allowedFields = ['title', 'description', 'assigned_to_id', 'due_date', 'status'];
        $filteredData = array_intersect_key($data, array_flip($allowedFields));

        if (empty($filteredData)) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'No valid fields to update. Allowed fields: '.implode(', ', $allowedFields),
            ], JSON_PRETTY_PRINT));
        }

        try {
            validator($validated, [
                'data.title' => 'sometimes|required|string|max:255',
                'data.description' => 'nullable|string',
                'data.assigned_to_id' => ['nullable', 'integer', User::assignableRule($checklist->assigned_to_id)],
                'data.due_date' => 'nullable|'.ColumnRange::DATE_RULES,
                'data.status' => ['sometimes', 'required', 'string', Rule::enum(SurveyStatus::class)],
            ])->validate();
        } catch (ValidationException $e) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'Validation failed',
                'validation_errors' => $e->errors(),
            ], JSON_PRETTY_PRINT));
        }

        try {
            $checklist->update($filteredData);
            $relations->loadOnto($checklist, $this->readableRelations($request, $checklist, self::LIST_RELATIONS));

            return Response::text(json_encode([
                'success' => true,
                'action' => 'updated',
                'message' => "Checklist '{$checklist->display_title}' updated successfully.",
                'updated_fields' => array_keys($filteredData),
                'checklist' => $this->formatListItem($checklist),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } catch (Throwable $e) {
            return $this->failed('Failed to update checklist', $e);
        }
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

        $checklist = Survey::checklists()->find($validated['id']);

        if (! $checklist) {
            return Response::text(json_encode([
                'success' => false,
                'error' => "Checklist with ID {$validated['id']} not found.",
            ], JSON_PRETTY_PRINT));
        }

        if ($error = $this->refuseByPolicy($request, 'delete', $checklist, 'delete this checklist')) {
            return $error;
        }

        $title = $checklist->display_title;
        $checklistId = $checklist->id;

        try {
            // A listener can refuse the deletion.
            if ($checklist->delete() === false) {
                return Response::text((string) json_encode([
                    'success' => false,
                    'error' => "Checklist '{$title}' (ID: {$checklistId}) cannot be deleted.",
                ], JSON_PRETTY_PRINT));
            }

            return Response::text(json_encode([
                'success' => true,
                'action' => 'deleted',
                'message' => "Checklist '{$title}' (ID: {$checklistId}) has been deleted.",
                'soft_deleted' => true,
                'restorable' => true,
            ], JSON_PRETTY_PRINT));
        } catch (Throwable $e) {
            return $this->failed('Failed to delete checklist', $e);
        }
    }

    protected function handleApprove(array $validated, Request $request, RelationAuthorizer $relations): Response
    {
        if (empty($validated['id'])) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'ID is required for approve action.',
            ], JSON_PRETTY_PRINT));
        }

        $checklist = Survey::checklists()->find($validated['id']);

        if (! $checklist) {
            return Response::text(json_encode([
                'success' => false,
                'error' => "Checklist with ID {$validated['id']} not found.",
            ], JSON_PRETTY_PRINT));
        }

        $user = $request->user();
        $refusal = $checklist->approvalRefusal($user);

        if ($refusal !== null) {
            return $this->approvalRefused($refusal);
        }

        try {
            validator($validated, [
                'data.approval_signature' => 'required|string|max:255',
                'data.approval_notes' => 'nullable|string|max:2000',
            ])->validate();
        } catch (ValidationException $e) {
            return Response::text(json_encode([
                'success' => false,
                'error' => 'Validation failed',
                'validation_errors' => $e->errors(),
            ], JSON_PRETTY_PRINT));
        }

        try {
            $checklist->approveChecklist($user, $validated['data']['approval_signature'], $validated['data']['approval_notes'] ?? null);

            $relations->loadOnto($checklist, $this->readableRelations($request, $checklist, self::LIST_RELATIONS));

            return Response::text(json_encode([
                'success' => true,
                'action' => 'approved',
                'message' => "Checklist '{$checklist->display_title}' approved successfully.",
                'checklist' => $this->formatListItem($checklist),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } catch (ChecklistApprovalRefusedException $e) {
            return $this->approvalRefused($e->reason);
        } catch (Throwable $e) {
            return $this->failed('Failed to approve checklist', $e);
        }
    }

    private function approvalRefused(ChecklistApprovalRefusal $refusal): Response
    {
        return Response::text(json_encode([
            'success' => false,
            'error' => $refusal->message().'.',
        ], JSON_PRETTY_PRINT));
    }

    protected function formatListItem(Survey $item): array
    {
        $template = $item->relationLoaded('template') ? $item->template : null;

        return [
            'id' => $item->id,
            'title' => $item->display_title,
            'template' => $template ? [
                'id' => $template->id,
                'title' => $template->title,
            ] : null,
            'status' => $item->status?->value,
            'progress' => $item->progress,
            'assigned_to' => $this->loadedUser($item, 'assignedTo'),
            'due_date' => $item->due_date?->format('Y-m-d'),
            'completed_at' => $item->completed_at?->toIso8601String(),
            'is_approved' => $item->isApproved(),
            'approver' => $this->loadedUser($item, 'approver'),
            'approved_at' => $item->latestApproval?->approved_at?->toIso8601String(),
            'created_at' => $item->created_at->toIso8601String(),
            'url' => url('/app/checklists/'.$item->id),
        ];
    }

    protected function formatDetailItem(Survey $item): array
    {
        $output = $this->formatListItem($item);
        $output['description'] = $item->description;
        $output['approval_signature'] = $item->latestApproval?->signature;
        $output['approval_notes'] = $item->latestApproval?->notes;
        $output['created_by'] = $this->loadedUser($item, 'createdBy');

        $template = $item->relationLoaded('template') ? $item->template : null;

        if ($template && $template->relationLoaded('questions')) {
            $answers = $item->relationLoaded('answers') ? $item->answers : null;
            $output['questions'] = $template->questions->map(function ($q) use ($answers) {
                $answer = $answers?->firstWhere('survey_question_id', $q->id);

                return [
                    'id' => $q->id,
                    'question' => $q->question_text,
                    'type' => $q->question_type->value,
                    'is_required' => $q->is_required,
                    'answer' => $answer?->answer_value,
                ];
            })->toArray();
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
                ->enum(['list', 'get', 'create', 'update', 'delete', 'approve'])
                ->description('Action to perform.')
                ->required(),

            'id' => $schema->integer()
                ->description('Checklist ID (required for get/update/delete/approve).'),

            'page' => $schema->integer()
                ->description('Page number for list (default: 1, 50/page).'),

            'data' => $schema->object()
                ->description('Create: survey_template_id (req), title, assigned_to_id, due_date. Update: title, description, assigned_to_id, due_date, status. Approve: approval_signature (req), approval_notes.'),

            'confirm' => $schema->boolean()
                ->description('Set true for delete.'),
        ];
    }
}
