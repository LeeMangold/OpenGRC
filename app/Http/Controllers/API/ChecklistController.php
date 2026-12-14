<?php

namespace App\Http\Controllers\API;

use App\Enums\SurveyStatus;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ChecklistController extends BaseApiController
{
    protected string $modelClass = Survey::class;

    protected string $resourceName = 'Checklists';

    protected array $indexRelations = ['template', 'assignedTo', 'approver'];

    protected array $showRelations = ['template', 'template.questions', 'answers', 'assignedTo', 'createdBy', 'approver'];

    protected array $allowedWith = ['template', 'template.questions', 'answers', 'assignedTo', 'createdBy', 'approver'];

    protected array $parentAuthorizedRelations = ['template', 'template.questions', 'answers'];

    protected array $searchableFields = ['title', 'description', 'template.title'];

    protected array $sortableFields = ['id', 'title', 'status', 'due_date', 'completed_at', 'approved_at', 'created_at', 'updated_at'];

    /**
     * Checklists are surveys of the internal checklist type: every lookup is scoped to it,
     * so another survey type's id is a 404 here.
     *
     * @return Builder<Survey>
     */
    protected function baseQuery(): Builder
    {
        // A checklist made from a non-checklist template (possible before the
        // template rule on create) would expose that template as its own.
        return Survey::query()
            ->checklists()
            ->whereIn('survey_template_id', SurveyTemplate::withTrashed()
                ->where('type', SurveyType::INTERNAL_CHECKLIST)
                ->select('id'));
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
            'assigned_to_id' => 'nullable|exists:users,id',
            'due_date' => 'nullable|date',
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
            'assigned_to_id' => 'nullable|exists:users,id',
            'due_date' => 'nullable|date',
            'status' => 'sometimes|string',
        ]);
    }

    /**
     * Approve a checklist.
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        $checklist = $this->baseQuery()->findOrFail($id);

        $this->authorize('update', $checklist);

        if ($checklist->status !== SurveyStatus::COMPLETED) {
            return response()->json([
                'message' => 'Checklist must be completed before approval',
            ], JsonResponse::HTTP_BAD_REQUEST);
        }

        if ($checklist->isApproved()) {
            return response()->json([
                'message' => 'Checklist is already approved',
            ], JsonResponse::HTTP_BAD_REQUEST);
        }

        $validated = $request->validate([
            'approval_signature' => 'required|string|max:255',
            'approval_notes' => 'nullable|string|max:2000',
        ]);

        $checklist->update([
            'approved_by_id' => auth()->id(),
            'approved_at' => now(),
            'approval_signature' => $validated['approval_signature'],
            'approval_notes' => $validated['approval_notes'] ?? null,
        ]);

        $this->loadAuthorizedRelations($request, $checklist, $this->showRelations);

        return response()->json([
            'message' => 'Checklist approved successfully',
            'data' => $checklist,
        ], JsonResponse::HTTP_OK);
    }
}
