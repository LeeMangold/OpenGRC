<?php

namespace App\Http\Controllers\API;

use App\Models\AuditItem;

class AuditItemController extends BaseApiController
{
    protected string $modelClass = AuditItem::class;

    protected string $resourceName = 'AuditItems';

    protected array $indexRelations = ['audit', 'auditable'];

    protected array $showRelations = ['audit', 'auditable', 'dataRequests'];

    protected array $allowedWith = ['audit', 'auditable', 'dataRequests'];

    protected array $morphTargets = [
        'auditable' => AuditItem::AUDITABLE_TYPES,
    ];

    protected array $searchableFields = ['auditor_notes'];

    protected array $sortableFields = ['id', 'status', 'effectiveness', 'created_at', 'updated_at'];
}
