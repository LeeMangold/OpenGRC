<?php

namespace App\Validation;

use App\Enums\Applicability;
use App\Enums\ControlCategory;
use App\Enums\ControlEnforcementCategory;
use App\Enums\ControlType;
use App\Enums\Effectiveness;
use App\Models\Control;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * @extends RecordRules<Control>
 */
class ControlRules extends RecordRules
{
    /**
     * Names that never matched a column. Refuse them, so nobody thinks their value was saved.
     */
    private const RENAMED_FIELDS = ['identifier' => 'missing', 'status' => 'missing'];

    protected function rules(?Model $record, array $input): array
    {
        $required = $record === null ? 'required' : 'sometimes';

        return [
            ...self::RENAMED_FIELDS,
            'standard_id' => [$required, 'integer', $this->existsRule('standards', $record?->standard_id)],
            'code' => [$required, 'string', 'max:255', Rule::unique('controls', 'code')->ignore($record?->id)],
            'title' => [$required, 'string', 'max:1024'],
            'description' => [$required, 'string', 'max:65535'],
            'discussion' => 'nullable|string|max:65535',
            'test' => 'nullable|string|max:65535',
            'type' => ['sometimes', 'string', Rule::enum(ControlType::class)],
            'category' => ['sometimes', 'string', Rule::enum(ControlCategory::class)],
            'enforcement' => ['sometimes', 'string', Rule::enum(ControlEnforcementCategory::class)],
            'effectiveness' => ['sometimes', 'string', Rule::enum(Effectiveness::class)],
            'applicability' => ['sometimes', 'string', Rule::enum(Applicability::class)],
            'control_owner_id' => ['nullable', 'integer', User::assignableRule($record?->control_owner_id)],
        ];
    }
}
