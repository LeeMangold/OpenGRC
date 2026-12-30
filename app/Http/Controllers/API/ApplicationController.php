<?php

namespace App\Http\Controllers\API;

use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Models\Application;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ApplicationController extends BaseApiController
{
    protected string $modelClass = Application::class;

    protected string $resourceName = 'Applications';

    protected array $indexRelations = ['vendor'];

    protected array $showRelations = ['vendor', 'owner'];

    protected array $allowedWith = ['vendor', 'owner', 'implementations'];

    protected array $searchableFields = ['name', 'description', 'vendor.name'];

    protected array $sortableFields = ['id', 'name', 'created_at', 'updated_at'];

    /**
     * Names that never matched a column. Refuse them, so nobody thinks their value was saved.
     */
    private const RENAMED_FIELDS = ['application_owner_id' => 'missing', 'version' => 'missing'];

    protected function validateStore(Request $request): array
    {
        return $request->validate($this->rules());
    }

    /**
     * @param  Application  $resource
     */
    protected function validateUpdate(Request $request, Model $resource): array
    {
        return $request->validate($this->rules($resource));
    }

    /**
     * The fields that a new and a changed application share. A new one needs the required fields.
     *
     * @return array<string, mixed>
     */
    private function rules(?Application $application = null): array
    {
        $required = $application === null ? 'required' : 'sometimes';

        return [
            ...self::RENAMED_FIELDS,
            'name' => [$required, 'string', 'max:255'],
            'owner_id' => [$required, 'integer', User::assignableRule($application?->owner_id)],
            'vendor_id' => [$required, 'integer', $this->existsRule('vendors', $application?->vendor_id)],
            'type' => ['sometimes', 'string', Rule::enum(ApplicationType::class)],
            'status' => ['sometimes', 'string', Rule::enum(ApplicationStatus::class)],
            'description' => 'nullable|string|max:65535',
            'url' => 'nullable|url|max:512',
            'notes' => 'nullable|string|max:65535',
        ];
    }
}
