<?php

namespace App\Http\Controllers\API;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UserController extends BaseApiController
{
    protected string $modelClass = User::class;

    protected string $resourceName = 'Users';

    protected array $indexRelations = ['roles'];

    protected array $showRelations = ['roles', 'permissions', 'managedPrograms'];

    protected array $allowedWith = ['roles', 'permissions', 'managedPrograms'];

    protected array $searchableFields = ['name', 'email'];

    protected array $sortableFields = ['id', 'name', 'email', 'created_at', 'updated_at', 'last_activity'];

    protected function validateStore(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => ['required', 'confirmed', Password::default()->mixedCase()->uncompromised(3)->min(12)],
            'roles' => 'nullable|array',
            'roles.*' => ['string', Rule::exists('roles', 'name')->where('guard_name', 'web')],
        ]);
    }

    protected function validateUpdate(Request $request, Model $resource): array
    {
        return $request->validate([
            'name' => 'sometimes|string|max:255',
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($resource->id)],
            'password' => ['nullable', 'confirmed', Password::default()->mixedCase()->uncompromised(3)->min(12)],
            'roles' => 'nullable|array',
            'roles.*' => ['string', Rule::exists('roles', 'name')->where('guard_name', 'web')],
        ]);
    }

    /**
     * Save a new user together with its roles, or neither.
     */
    protected function createRecord(Request $request, array $validatedData): Model
    {
        return DB::transaction(function () use ($validatedData): User {
            $user = User::create(Arr::except($validatedData, 'roles'));
            $user->assignRole($validatedData['roles'] ?? []);

            return $user;
        });
    }

    /**
     * Save a change together with the roles, if they are sent. An empty password keeps the old one.
     */
    protected function saveChanges(Model $resource, array $validatedData): void
    {
        $ignored = empty($validatedData['password']) ? ['roles', 'password'] : ['roles'];
        $resource->update(Arr::except($validatedData, $ignored));

        if ($resource instanceof User && isset($validatedData['roles'])) {
            $resource->syncRoles($validatedData['roles']);
        }
    }
}
