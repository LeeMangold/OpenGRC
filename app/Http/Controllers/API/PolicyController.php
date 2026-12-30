<?php

namespace App\Http\Controllers\API;

use App\Enums\DocumentType;
use App\Models\Policy;
use App\Models\User;
use App\Support\ColumnRange;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PolicyController extends BaseApiController
{
    protected string $modelClass = Policy::class;

    protected string $resourceName = 'Policies';

    protected array $indexRelations = ['status', 'scope', 'department', 'owner', 'creator', 'updater'];

    protected array $showRelations = ['status', 'scope', 'department', 'owner', 'creator', 'updater', 'controls', 'implementations', 'risks'];

    protected array $allowedWith = ['status', 'scope', 'department', 'owner', 'creator', 'updater', 'controls', 'implementations', 'risks'];

    protected array $searchableFields = ['code', 'name', 'policy_scope', 'purpose', 'body'];

    protected array $sortableFields = ['id', 'code', 'name', 'created_at', 'updated_at'];

    protected function validateStore(Request $request): array
    {
        return $request->validate($this->rules());
    }

    /**
     * @param  Policy  $resource
     */
    protected function validateUpdate(Request $request, Model $resource): array
    {
        return $request->validate($this->rules($resource));
    }

    /**
     * The fields that a new and a changed policy share. A new one needs the required fields.
     *
     * @return array<string, mixed>
     */
    private function rules(?Policy $policy = null): array
    {
        $required = $policy === null ? 'required' : 'sometimes';

        return [
            'code' => [$required, 'string', 'max:255', Rule::unique('policies', 'code')->ignore($policy?->id)],
            'name' => [$required, 'string', 'max:255'],
            'document_type' => ['sometimes', 'string', Rule::enum(DocumentType::class)],
            'policy_scope' => 'nullable|string',
            'purpose' => 'nullable|string',
            'body' => 'nullable|string',
            'scope_id' => ['nullable', 'integer', $this->existsRule('taxonomies', $policy?->scope_id)],
            'department_id' => ['nullable', 'integer', $this->existsRule('taxonomies', $policy?->department_id)],
            'status_id' => ['nullable', 'integer', $this->existsRule('taxonomies', $policy?->status_id)],
            'owner_id' => ['nullable', 'integer', User::assignableRule($policy?->owner_id)],
            'effective_date' => 'nullable|'.ColumnRange::DATE_RULES,
            'retired_date' => 'nullable|'.ColumnRange::DATE_RULES,
            'revision_history' => 'nullable|array',
            'revision_history.*.version' => 'required|string|max:255',
            'revision_history.*.date' => 'required|date',
            'revision_history.*.author' => 'required|string|max:255',
            'revision_history.*.changes' => 'required|string',
        ];
    }
}
