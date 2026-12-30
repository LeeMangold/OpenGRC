<?php

namespace App\Validation;

use App\Enums\DocumentType;
use App\Models\Policy;
use App\Models\User;
use App\Support\ColumnRange;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * @extends RecordRules<Policy>
 */
class PolicyRules extends RecordRules
{
    protected function rules(?Model $record, array $input): array
    {
        $required = $record === null ? 'required' : 'sometimes';

        return [
            'code' => [$required, 'string', 'max:255', Rule::unique('policies', 'code')->ignore($record?->id)],
            'name' => [$required, 'string', 'max:255'],
            'document_type' => ['sometimes', 'string', Rule::enum(DocumentType::class)],
            'policy_scope' => 'nullable|string',
            'purpose' => 'nullable|string',
            'body' => 'nullable|string',
            'scope_id' => ['nullable', 'integer', $this->existsRule('taxonomies', $record?->scope_id)],
            'department_id' => ['nullable', 'integer', $this->existsRule('taxonomies', $record?->department_id)],
            'status_id' => ['nullable', 'integer', $this->existsRule('taxonomies', $record?->status_id)],
            'owner_id' => ['nullable', 'integer', User::assignableRule($record?->owner_id)],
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
