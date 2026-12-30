<?php

namespace App\Http\Controllers\API;

use App\Models\Vendor;

class VendorController extends BaseApiController
{
    protected string $modelClass = Vendor::class;

    protected string $resourceName = 'Vendors';

    protected array $indexRelations = [];

    protected array $showRelations = [];

    protected array $allowedWith = ['vendorManager', 'applications', 'implementations'];

    protected array $searchableFields = ['name', 'description', 'contact_name', 'contact_email'];

    protected array $sortableFields = ['id', 'name', 'risk_rating', 'risk_score', 'created_at', 'updated_at'];
}
