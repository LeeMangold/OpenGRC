<?php

namespace App\Http\Controllers\API;

use App\Models\Standard;

class StandardController extends BaseApiController
{
    protected string $modelClass = Standard::class;

    protected string $resourceName = 'Standards';

    protected array $indexRelations = [];

    protected array $showRelations = ['controls', 'programs'];

    protected array $allowedWith = ['controls', 'programs', 'audits'];

    protected array $searchableFields = ['code', 'name', 'description'];

    protected array $sortableFields = ['id', 'code', 'name', 'status', 'created_at', 'updated_at'];
}
