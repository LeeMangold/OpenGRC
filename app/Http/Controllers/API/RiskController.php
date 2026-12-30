<?php

namespace App\Http\Controllers\API;

use App\Models\Risk;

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
}
