<?php

namespace App\Http\Controllers\API;

use App\Models\Control;

class ControlController extends BaseApiController
{
    protected string $modelClass = Control::class;

    protected string $resourceName = 'Controls';

    protected array $indexRelations = ['standard'];

    protected array $showRelations = ['standard', 'implementations', 'controlOwner'];

    protected array $allowedWith = ['standard', 'implementations', 'controlOwner', 'policies', 'programs'];

    protected array $searchableFields = ['code', 'title', 'description', 'standard.code', 'standard.name'];

    protected array $sortableFields = ['id', 'code', 'title', 'effectiveness', 'created_at', 'updated_at'];
}
