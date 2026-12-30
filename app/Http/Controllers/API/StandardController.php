<?php

namespace App\Http\Controllers\API;

use App\Enums\StandardStatus;
use App\Models\Standard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StandardController extends BaseApiController
{
    protected string $modelClass = Standard::class;

    protected string $resourceName = 'Standards';

    protected array $indexRelations = [];

    protected array $showRelations = ['controls', 'programs'];

    protected array $allowedWith = ['controls', 'programs', 'audits'];

    protected array $searchableFields = ['code', 'name', 'description'];

    protected array $sortableFields = ['id', 'code', 'name', 'status', 'created_at', 'updated_at'];

    /**
     * A name that never matched a column. Refuse it, so nobody thinks their value was saved.
     */
    private const RENAMED_FIELDS = ['title' => 'missing'];

    protected function validateStore(Request $request): array
    {
        return $request->validate($this->rules());
    }

    /**
     * @param  Standard  $resource
     */
    protected function validateUpdate(Request $request, Model $resource): array
    {
        return $request->validate($this->rules($resource));
    }

    /**
     * The fields that a new and a changed standard share. A new one needs the required fields.
     *
     * @return array<string, mixed>
     */
    private function rules(?Standard $standard = null): array
    {
        $required = $standard === null ? 'required' : 'sometimes';

        return [
            ...self::RENAMED_FIELDS,
            'code' => [$required, 'string', 'max:255', Rule::unique('standards', 'code')->ignore($standard?->id)],
            'name' => [$required, 'string', 'max:255'],
            'description' => [$required, 'string', 'max:65535'],
            'authority' => [$required, 'string', 'max:255'],
            'reference_url' => 'nullable|url|max:255',
            'status' => ['sometimes', 'string', Rule::enum(StandardStatus::class)],
        ];
    }
}
