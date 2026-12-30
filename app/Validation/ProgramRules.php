<?php

namespace App\Validation;

use App\Models\Program;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * @extends RecordRules<Program>
 */
class ProgramRules extends RecordRules
{
    private const SCOPE_STATUSES = ['In Scope', 'Out of Scope', 'Pending Review'];

    protected function rules(?Model $record, array $input): array
    {
        $required = $record === null ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:255'],
            'description' => 'nullable|string',
            'program_manager_id' => ['nullable', 'integer', User::assignableRule($record?->program_manager_id)],
            'scope_status' => [$required, 'string', Rule::in([...self::SCOPE_STATUSES, $record?->scope_status])],
        ];
    }
}
