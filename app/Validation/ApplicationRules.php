<?php

namespace App\Validation;

use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Models\Application;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * @extends RecordRules<Application>
 */
class ApplicationRules extends RecordRules
{
    /**
     * Names that never matched a column. Refuse them, so nobody thinks their value was saved.
     */
    private const RENAMED_FIELDS = ['application_owner_id' => 'missing', 'version' => 'missing'];

    protected function rules(?Model $record, array $input): array
    {
        $required = $record === null ? 'required' : 'sometimes';

        return [
            ...self::RENAMED_FIELDS,
            'name' => [$required, 'string', 'max:255'],
            'owner_id' => [$required, 'integer', User::assignableRule($record?->owner_id)],
            'vendor_id' => [$required, 'integer', $this->existsRule('vendors', $record?->vendor_id)],
            'type' => ['sometimes', 'string', Rule::enum(ApplicationType::class)],
            'status' => ['sometimes', 'string', Rule::enum(ApplicationStatus::class)],
            'description' => 'nullable|string|max:65535',
            'url' => 'nullable|url|max:512',
            'notes' => 'nullable|string|max:65535',
        ];
    }
}
