<?php

namespace App\Http\Controllers\API;

use App\Enums\ChecklistApprovalRefusal;
use App\Enums\SurveyStatus;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Exceptions\ChecklistApprovalRefusedException;
use App\Models\Survey;
use App\Models\User;
use App\Support\ColumnRange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ChecklistController extends BaseApiController
{
    protected string $modelClass = Survey::class;

    protected string $resourceName = 'Checklists';

    protected array $indexRelations = ['template', 'assignedTo', 'approver', 'latestApproval'];

    protected array $showRelations = ['template', 'template.questions', 'answers', 'assignedTo', 'createdBy', 'approver', 'latestApproval'];

    protected array $allowedWith = ['template', 'template.questions', 'answers', 'assignedTo', 'createdBy', 'approver', 'latestApproval'];

    protected array $parentAuthorizedRelations = Survey::CHECKLIST_OWNED_RELATIONS;

    protected array $searchableFields = ['title', 'description', 'template.title'];

    protected array $sortableFields = ['id', 'title', 'status', 'due_date', 'completed_at', 'created_at', 'updated_at'];

    /**
     * Checklists are surveys of the internal checklist type: every lookup is scoped to it,
     * so another survey type's id is a 404 here.
     *
     * @return Builder<Survey>
     */
    protected function baseQuery(): Builder
    {
        return Survey::query()->checklists();
    }

    protected function authorizationSubject(): Survey
    {
        return Survey::emptyChecklist();
    }

    protected function validateStore(Request $request): array
    {
        $validated = $request->validate([
            // Same choice as the Filament checklist form: active internal checklist templates only.
            'survey_template_id' => [
                'required',
                'integer',
                Rule::exists('survey_templates', 'id')
                    ->where('type', SurveyType::INTERNAL_CHECKLIST->value)
                    ->where('status', SurveyTemplateStatus::ACTIVE->value)
                    ->whereNull('deleted_at'),
            ],
            'title' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'assigned_to_id' => ['nullable', 'integer', User::assignableRule()],
            'due_date' => 'nullable|'.ColumnRange::DATE_RULES,
        ]);

        // Set required fields
        $validated['type'] = SurveyType::INTERNAL_CHECKLIST;
        $validated['status'] = SurveyStatus::DRAFT;
        $validated['created_by_id'] = auth()->id();

        return $validated;
    }

    protected function validateUpdate(Request $request, $resource): array
    {
        return $request->validate([
            'title' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'assigned_to_id' => ['nullable', 'integer', User::assignableRule($resource->assigned_to_id)],
            'due_date' => 'nullable|'.ColumnRange::DATE_RULES,
            'status' => ['sometimes', 'string', Rule::enum(SurveyStatus::class)],
        ]);
    }

    /**
     * Approve a checklist, by the same rule as the web page: only its designated approver can.
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        /** @var Survey $checklist */
        $checklist = $this->baseQuery()->findOrFail($id);
        $user = $request->user();
        $refusal = $checklist->approvalRefusal($user);

        if ($refusal !== null) {
            return $this->approvalRefused($refusal);
        }

        $validated = $request->validate([
            'approval_signature' => 'required|string|max:255',
            'approval_notes' => 'nullable|string|max:2000',
        ]);

        try {
            $checklist->approveChecklist($user, $validated['approval_signature'], $validated['approval_notes'] ?? null);
        } catch (ChecklistApprovalRefusedException $e) {
            return $this->approvalRefused($e->reason);
        }

        $this->loadAuthorizedRelations($request, $checklist, $this->showRelations);

        return response()->json([
            'message' => 'Checklist approved successfully',
            'data' => $checklist,
        ], JsonResponse::HTTP_OK);
    }

    private function approvalRefused(ChecklistApprovalRefusal $refusal): JsonResponse
    {
        return response()->json(['message' => $refusal->message()], match ($refusal) {
            ChecklistApprovalRefusal::NO_PERMISSION, ChecklistApprovalRefusal::NOT_THE_APPROVER => JsonResponse::HTTP_FORBIDDEN,
            ChecklistApprovalRefusal::NOT_COMPLETED, ChecklistApprovalRefusal::ALREADY_APPROVED, ChecklistApprovalRefusal::CHANGED => JsonResponse::HTTP_BAD_REQUEST,
        });
    }
}
