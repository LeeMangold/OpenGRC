<?php

namespace App\Http\Controllers\API;

use App\Enums\RiskStatus;
use App\Models\Risk;
use App\Rules\FitsTextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RiskController extends BaseApiController
{
    protected string $modelClass = Risk::class;

    protected string $resourceName = 'Risks';

    protected array $showRelations = ['implementations'];

    protected array $allowedWith = ['implementations', 'policies', 'programs', 'assets'];

    protected array $searchableFields = ['code', 'name', 'description'];

    protected array $sortableFields = [
        'id', 'code', 'name', 'status', 'inherent_likelihood', 'inherent_impact', 'inherent_risk',
        'residual_likelihood', 'residual_impact', 'residual_risk', 'created_at', 'updated_at',
    ];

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

    protected function validateStore(Request $request): array
    {
        return Risk::withScores($request->validate($this->rules()));
    }

    /**
     * @param  Risk  $resource
     */
    protected function validateUpdate(Request $request, Model $resource): array
    {
        return Risk::withScores($request->validate($this->rules($resource)), $resource);
    }

    /**
     * The fields that a new and a changed risk share. A new one needs the required fields.
     *
     * @return array<string, mixed>
     */
    private function rules(?Risk $risk = null): array
    {
        $required = $risk === null ? 'required' : 'sometimes';

        return [
            ...self::RENAMED_FIELDS,
            'code' => [$required, 'string', 'max:255', Rule::unique('risks', 'code')->ignore($risk?->id)],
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
}
