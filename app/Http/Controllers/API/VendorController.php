<?php

namespace App\Http\Controllers\API;

use App\Enums\VendorRiskRating;
use App\Enums\VendorStatus;
use App\Models\User;
use App\Models\Vendor;
use App\Rules\FitsTextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VendorController extends BaseApiController
{
    protected string $modelClass = Vendor::class;

    protected string $resourceName = 'Vendors';

    protected array $indexRelations = [];

    protected array $showRelations = [];

    protected array $allowedWith = ['vendorManager', 'applications', 'implementations'];

    protected array $searchableFields = ['name', 'description', 'contact_name', 'contact_email'];

    protected array $sortableFields = ['id', 'name', 'risk_rating', 'risk_score', 'created_at', 'updated_at'];

    /**
     * Names that never matched a column. Refuse them, so nobody thinks their value was saved.
     */
    private const RENAMED_FIELDS = ['website' => 'missing', 'risk_level' => 'missing'];

    protected function validateStore(Request $request): array
    {
        return $request->validate($this->rules());
    }

    /**
     * @param  Vendor  $resource
     */
    protected function validateUpdate(Request $request, Model $resource): array
    {
        return $request->validate($this->rules($resource));
    }

    /**
     * The fields that a new and a changed vendor share. A new one needs the required fields.
     *
     * @return array<string, mixed>
     */
    private function rules(?Vendor $vendor = null): array
    {
        $required = $vendor === null ? 'required' : 'sometimes';

        return [
            ...self::RENAMED_FIELDS,
            'name' => [$required, 'string', 'max:255'],
            'vendor_manager_id' => [$required, 'integer', User::assignableRule($vendor?->vendor_manager_id)],
            'description' => 'nullable|string|max:65535',
            'url' => 'nullable|url|max:512',
            'contact_name' => 'nullable|string|max:255',
            'contact_email' => 'nullable|email|max:255',
            'contact_phone' => 'nullable|string|max:255',
            'address' => ['nullable', 'string', new FitsTextColumn],
            'status' => ['sometimes', 'string', Rule::enum(VendorStatus::class)],
            'risk_rating' => ['sometimes', 'string', Rule::enum(VendorRiskRating::class)],
            'notes' => 'nullable|string|max:65535',
        ];
    }
}
