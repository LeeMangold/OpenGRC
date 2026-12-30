<?php

namespace App\Http\Controllers\API;

use App\Enums\Effectiveness;
use App\Enums\ImplementationStatus;
use App\Models\Implementation;
use App\Models\User;
use App\Rules\FitsTextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ImplementationController extends BaseApiController
{
    protected string $modelClass = Implementation::class;

    protected string $resourceName = 'Implementations';

    protected array $indexRelations = [];

    protected array $showRelations = ['controls', 'risks', 'assets', 'implementationOwner'];

    protected array $allowedWith = ['controls', 'risks', 'assets', 'implementationOwner', 'policies', 'applications', 'vendors'];

    protected array $searchableFields = ['title', 'details', 'notes'];

    protected array $sortableFields = ['id', 'title', 'status', 'effectiveness', 'created_at', 'updated_at'];

    protected function validateStore(Request $request): array
    {
        return $request->validate($this->rules());
    }

    /**
     * @param  Implementation  $resource
     */
    protected function validateUpdate(Request $request, Model $resource): array
    {
        return $request->validate($this->rules($resource));
    }

    /**
     * The fields that a new and a changed implementation share. A new one needs the required fields.
     *
     * @return array<string, mixed>
     */
    private function rules(?Implementation $implementation = null): array
    {
        $required = $implementation === null ? 'required' : 'sometimes';

        return [
            'code' => ['nullable', 'string', 'max:255', Rule::unique('implementations', 'code')->ignore($implementation?->id)],
            'title' => [$required, 'string', 'max:255'],
            'details' => ['nullable', 'string', new FitsTextColumn(html: true)],
            'notes' => ['nullable', 'string', new FitsTextColumn(html: true)],
            'test_procedure' => ['nullable', 'string', new FitsTextColumn(html: true)],
            'status' => ['sometimes', 'string', Rule::enum(ImplementationStatus::class)],
            'effectiveness' => ['sometimes', 'string', Rule::enum(Effectiveness::class)],
            'implementation_owner_id' => ['nullable', 'integer', User::assignableRule($implementation?->implementation_owner_id)],
        ];
    }
}
