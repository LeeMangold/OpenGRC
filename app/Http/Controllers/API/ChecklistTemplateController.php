<?php

namespace App\Http\Controllers\API;

use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Models\SurveyTemplate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class ChecklistTemplateController extends BaseApiController
{
    protected string $modelClass = SurveyTemplate::class;

    protected string $resourceName = 'Checklist Templates';

    protected array $indexRelations = ['defaultAssignee', 'createdBy'];

    protected array $showRelations = ['questions', 'defaultAssignee', 'createdBy'];

    protected array $allowedWith = ['questions', 'defaultAssignee', 'createdBy'];

    protected array $parentAuthorizedRelations = SurveyTemplate::CHECKLIST_OWNED_RELATIONS;

    protected array $searchableFields = ['title', 'description'];

    protected array $sortableFields = ['id', 'title', 'status', 'recurrence_frequency', 'next_checklist_due_at', 'created_at', 'updated_at'];

    /**
     * Checklist templates are survey templates of the internal checklist type: every
     * lookup is scoped to it, so another template type's id is a 404 here.
     *
     * @return Builder<SurveyTemplate>
     */
    protected function baseQuery(): Builder
    {
        return SurveyTemplate::query()->checklists();
    }

    protected function authorizationSubject(): SurveyTemplate
    {
        return SurveyTemplate::emptyChecklist();
    }

    protected function validateStore(Request $request): array
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            ...SurveyTemplate::checklistRules(),
        ]);

        // Set required fields
        $validated['type'] = SurveyType::INTERNAL_CHECKLIST;
        $validated['status'] = $validated['status'] ?? SurveyTemplateStatus::DRAFT;
        $validated['created_by_id'] = auth()->id();

        return $validated;
    }

    protected function validateUpdate(Request $request, $resource): array
    {
        return $request->validate([
            'title' => 'sometimes|string|max:255',
            ...SurveyTemplate::checklistRules($resource->default_assignee_id),
        ]);
    }
}
