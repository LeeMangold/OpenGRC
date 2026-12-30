<?php

namespace App\Http\Controllers\API;

use App\Models\Application;

class ApplicationController extends BaseApiController
{
    protected string $modelClass = Application::class;

    protected string $resourceName = 'Applications';

    protected array $indexRelations = ['vendor'];

    protected array $showRelations = ['vendor', 'owner'];

    protected array $allowedWith = ['vendor', 'owner', 'implementations'];

    protected array $searchableFields = ['name', 'description', 'vendor.name'];

    protected array $sortableFields = ['id', 'name', 'created_at', 'updated_at'];
}
