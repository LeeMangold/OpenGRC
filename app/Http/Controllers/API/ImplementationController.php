<?php

namespace App\Http\Controllers\API;

use App\Models\Implementation;

class ImplementationController extends BaseApiController
{
    protected string $modelClass = Implementation::class;

    protected string $resourceName = 'Implementations';

    protected array $indexRelations = [];

    protected array $showRelations = ['controls', 'risks', 'assets', 'implementationOwner'];

    protected array $allowedWith = ['controls', 'risks', 'assets', 'implementationOwner', 'policies', 'applications', 'vendors'];

    protected array $searchableFields = ['title', 'details', 'notes'];

    protected array $sortableFields = ['id', 'title', 'status', 'effectiveness', 'created_at', 'updated_at'];
}
