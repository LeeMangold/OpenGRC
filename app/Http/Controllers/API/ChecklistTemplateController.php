<?php

namespace App\Http\Controllers\API;

use App\Enums\RecurrenceFrequency;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Models\SurveyTemplate;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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

    protected function validateStore(Request $request): array
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'status' => ['sometimes', 'string', Rule::enum(SurveyTemplateStatus::class)],
            'default_assignee_id' => ['nullable', 'integer', User::assignableRule()],
            'recurrence_frequency' => ['nullable', 'string', Rule::enum(RecurrenceFrequency::class)],
            'recurrence_interval' => 'nullable|integer|min:1|max:3650',
            'recurrence_day_of_week' => 'nullable|integer|min:0|max:6',
            'recurrence_day_of_month' => 'nullable|integer|min:1|max:31',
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
            'description' => 'nullable|string',
            'status' => ['sometimes', 'string', Rule::enum(SurveyTemplateStatus::class)],
            'default_assignee_id' => ['nullable', 'integer', User::assignableRule($resource->default_assignee_id)],
            'recurrence_frequency' => ['nullable', 'string', Rule::enum(RecurrenceFrequency::class)],
            'recurrence_interval' => 'nullable|integer|min:1|max:3650',
            'recurrence_day_of_week' => 'nullable|integer|min:0|max:6',
            'recurrence_day_of_month' => 'nullable|integer|min:1|max:31',
        ]);
    }
}
