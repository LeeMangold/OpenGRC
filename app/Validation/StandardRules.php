<?php

namespace App\Validation;

use App\Enums\StandardStatus;
use App\Models\Standard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * @extends RecordRules<Standard>
 */
class StandardRules extends RecordRules
{
    /**
     * A name that never matched a column. Refuse it, so nobody thinks their value was saved.
     */
    private const RENAMED_FIELDS = ['title' => 'missing'];

    protected function rules(?Model $record, array $input): array
    {
        $required = $record === null ? 'required' : 'sometimes';

        return [
            ...self::RENAMED_FIELDS,
            'code' => [$required, 'string', 'max:255', Rule::unique('standards', 'code')->ignore($record?->id)],
            'name' => [$required, 'string', 'max:255'],
            'description' => [$required, 'string', 'max:65535'],
            'authority' => [$required, 'string', 'max:255'],
            'reference_url' => 'nullable|url|max:255',
            'status' => ['sometimes', 'string', Rule::enum(StandardStatus::class)],
        ];
    }
}
