<?php

namespace App\Http\Controllers\API;

use App\Models\Policy;

class PolicyController extends BaseApiController
{
    protected string $modelClass = Policy::class;

    protected string $resourceName = 'Policies';

    protected array $indexRelations = ['status', 'scope', 'department', 'owner', 'creator', 'updater'];

    protected array $showRelations = ['status', 'scope', 'department', 'owner', 'creator', 'updater', 'controls', 'implementations', 'risks'];

    protected array $allowedWith = ['status', 'scope', 'department', 'owner', 'creator', 'updater', 'controls', 'implementations', 'risks'];

    protected array $searchableFields = ['code', 'name', 'policy_scope', 'purpose', 'body'];

    protected array $sortableFields = ['id', 'code', 'name', 'created_at', 'updated_at'];
}
