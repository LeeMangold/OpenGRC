<?php

namespace App\Http\Controllers\API;

use App\Enums\Applicability;
use App\Enums\ControlCategory;
use App\Enums\ControlEnforcementCategory;
use App\Enums\ControlType;
use App\Enums\Effectiveness;
use App\Models\Control;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ControlController extends BaseApiController
{
    protected string $modelClass = Control::class;

    protected string $resourceName = 'Controls';

    protected array $indexRelations = ['standard'];

    protected array $showRelations = ['standard', 'implementations', 'controlOwner'];

    protected array $allowedWith = ['standard', 'implementations', 'controlOwner', 'policies', 'programs'];

    protected array $searchableFields = ['code', 'title', 'description', 'standard.code', 'standard.name'];

    protected array $sortableFields = ['id', 'code', 'title', 'effectiveness', 'created_at', 'updated_at'];

    /**
     * Names that never matched a column. Refuse them, so nobody thinks their value was saved.
     */
    private const RENAMED_FIELDS = ['identifier' => 'missing', 'status' => 'missing'];

    protected function validateStore(Request $request): array
    {
        return $request->validate($this->rules());
    }

    /**
     * @param  Control  $resource
     */
    protected function validateUpdate(Request $request, Model $resource): array
    {
        return $request->validate($this->rules($resource));
    }

    /**
     * The fields that a new and a changed control share. A new one needs the required fields.
     *
     * @return array<string, mixed>
     */
    private function rules(?Control $control = null): array
    {
        $required = $control === null ? 'required' : 'sometimes';

        return [
            ...self::RENAMED_FIELDS,
            'standard_id' => [$required, 'integer', $this->existsRule('standards', $control?->standard_id)],
            'code' => [$required, 'string', 'max:255', Rule::unique('controls', 'code')->ignore($control?->id)],
            'title' => [$required, 'string', 'max:1024'],
            'description' => [$required, 'string', 'max:65535'],
            'discussion' => 'nullable|string|max:65535',
            'test' => 'nullable|string|max:65535',
            'type' => ['sometimes', 'string', Rule::enum(ControlType::class)],
            'category' => ['sometimes', 'string', Rule::enum(ControlCategory::class)],
            'enforcement' => ['sometimes', 'string', Rule::enum(ControlEnforcementCategory::class)],
            'effectiveness' => ['sometimes', 'string', Rule::enum(Effectiveness::class)],
            'applicability' => ['sometimes', 'string', Rule::enum(Applicability::class)],
            'control_owner_id' => ['nullable', 'integer', User::assignableRule($control?->control_owner_id)],
        ];
    }
}
