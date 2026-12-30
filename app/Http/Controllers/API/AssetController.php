<?php

namespace App\Http\Controllers\API;

use App\Models\Asset;

class AssetController extends BaseApiController
{
    protected string $modelClass = Asset::class;

    protected string $resourceName = 'Assets';

    protected array $indexRelations = ['assignedToUser'];

    protected array $showRelations = ['assignedToUser', 'implementations'];

    protected array $allowedWith = ['assignedToUser', 'implementations', 'risks'];

    protected array $searchableFields = ['name', 'asset_tag', 'serial_number', 'notes'];

    protected array $sortableFields = ['id', 'name', 'asset_type_id', 'created_at', 'updated_at'];
}
