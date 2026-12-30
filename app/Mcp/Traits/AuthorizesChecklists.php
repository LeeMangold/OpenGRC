<?php

namespace App\Mcp\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Checklists are surveys, and their templates are survey templates. The REST API and the web pages
 * ask the policies of those models, so a tool asks them as well as for its own permission.
 */
trait AuthorizesChecklists
{
    /**
     * @param  list<string>  $permissions  every one of them is needed
     */
    protected function refuseWithout(Request $request, array $permissions, string $task): ?Response
    {
        foreach ($permissions as $permission) {
            if (! $request->user()?->can($permission)) {
                return $this->refused($task, ['required_permission' => $permission]);
            }
        }

        return null;
    }

    /**
     * @param  Model|class-string<Model>  $record
     */
    protected function refuseByPolicy(Request $request, string $ability, Model|string $record, string $task): ?Response
    {
        // The policy gets a copy, so relations that it loads do not end up in the output.
        $subject = $record instanceof Model ? $record->withoutRelations() : $record;

        return Gate::forUser($request->user())->denies($ability, $subject) ? $this->refused($task) : null;
    }

    /**
     * The related records to answer a write with: none for a caller who may not read the record.
     *
     * @param  list<string>  $relations
     * @return list<string>
     */
    protected function readableRelations(Request $request, Model $record, array $relations): array
    {
        return Gate::forUser($request->user())->allows('view', $record->withoutRelations()) ? $relations : [];
    }

    /**
     * @param  array<string, string>  $extra
     */
    private function refused(string $task, array $extra = []): Response
    {
        return Response::text((string) json_encode([
            'success' => false,
            'error' => "You do not have permission to {$task}.",
            ...$extra,
        ], JSON_PRETTY_PRINT));
    }
}
