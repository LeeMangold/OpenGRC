<?php

namespace App\Validation;

use App\Enums\RiskStatus;
use App\Models\Risk;
use App\Rules\FitsTextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * @extends RecordRules<Risk>
 */
class RiskRules extends RecordRules
{
    /**
     * Names that never matched a column. Refuse them, so nobody thinks their value was saved.
     */
    private const RENAMED_FIELDS = [
        'title' => 'missing',
        'mitigation' => 'missing',
        'likelihood' => 'missing',
        'impact' => 'missing',
        'risk_level' => 'missing',
        'risk_owner_id' => 'missing',
    ];

    protected function rules(?Model $record, array $input): array
    {
        $required = $record === null ? 'required' : 'sometimes';

        return [
            ...self::RENAMED_FIELDS,
            'code' => [$required, 'string', 'max:255', Rule::unique('risks', 'code')->ignore($record?->id)],
            'name' => [$required, 'string', 'max:255'],
            'description' => ['nullable', 'string', new FitsTextColumn],
            'status' => ['sometimes', 'string', Rule::enum(RiskStatus::class)],
            'inherent_likelihood' => 'sometimes|integer|between:1,5',
            'inherent_impact' => 'sometimes|integer|between:1,5',
            'residual_likelihood' => 'sometimes|integer|between:1,5',
            'residual_impact' => 'sometimes|integer|between:1,5',
            'is_active' => 'sometimes|boolean',
        ];
    }

    protected function complete(array $validated, ?Model $record): array
    {
        return Risk::withScores($validated, $record);
    }
}
