<?php

namespace App\Http\Controllers\API;

use App\Models\Program;

class ProgramController extends BaseApiController
{
    protected string $modelClass = Program::class;

    protected string $resourceName = 'Programs';

    protected array $indexRelations = ['programManager'];

    protected array $showRelations = ['programManager', 'standards', 'controls'];

    protected array $allowedWith = ['programManager', 'standards', 'controls', 'risks', 'audits'];

    protected array $searchableFields = ['name', 'description'];

    protected array $sortableFields = ['id', 'name', 'created_at', 'updated_at'];
}
