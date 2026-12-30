<?php

namespace App\Http\Controllers\API;

use App\Models\Program;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProgramController extends BaseApiController
{
    protected string $modelClass = Program::class;

    protected string $resourceName = 'Programs';

    protected array $indexRelations = ['programManager'];

    protected array $showRelations = ['programManager', 'standards', 'controls'];

    protected array $allowedWith = ['programManager', 'standards', 'controls', 'risks', 'audits'];

    protected array $searchableFields = ['name', 'description'];

    protected array $sortableFields = ['id', 'name', 'created_at', 'updated_at'];

    private const SCOPE_STATUSES = ['In Scope', 'Out of Scope', 'Pending Review'];

    protected function validateStore(Request $request): array
    {
        return $request->validate($this->rules());
    }

    /**
     * @param  Program  $resource
     */
    protected function validateUpdate(Request $request, Model $resource): array
    {
        return $request->validate($this->rules($resource));
    }

    /**
     * The fields that a new and a changed program share. A new one needs the required fields.
     *
     * @return array<string, mixed>
     */
    private function rules(?Program $program = null): array
    {
        $required = $program === null ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:255'],
            'description' => 'nullable|string',
            'program_manager_id' => ['nullable', 'integer', User::assignableRule($program?->program_manager_id)],
            'scope_status' => [$required, 'string', Rule::in([...self::SCOPE_STATUSES, $program?->scope_status])],
        ];
    }
}
