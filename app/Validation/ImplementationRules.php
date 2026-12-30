<?php

namespace App\Validation;

use App\Enums\Effectiveness;
use App\Enums\ImplementationStatus;
use App\Models\Implementation;
use App\Models\User;
use App\Rules\FitsTextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * @extends RecordRules<Implementation>
 */
class ImplementationRules extends RecordRules
{
    protected function rules(?Model $record, array $input): array
    {
        $required = $record === null ? 'required' : 'sometimes';

        return [
            'code' => ['nullable', 'string', 'max:255', Rule::unique('implementations', 'code')->ignore($record?->id)],
            'title' => [$required, 'string', 'max:255'],
            'details' => ['nullable', 'string', new FitsTextColumn(html: true)],
            'notes' => ['nullable', 'string', new FitsTextColumn(html: true)],
            'test_procedure' => ['nullable', 'string', new FitsTextColumn(html: true)],
            'status' => ['sometimes', 'string', Rule::enum(ImplementationStatus::class)],
            'effectiveness' => ['sometimes', 'string', Rule::enum(Effectiveness::class)],
            'implementation_owner_id' => ['nullable', 'integer', User::assignableRule($record?->implementation_owner_id)],
        ];
    }
}
