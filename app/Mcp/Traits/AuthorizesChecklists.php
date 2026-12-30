<?php

namespace App\Mcp\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Names the permission that an action on checklists or their templates needs, and asks the policy about
 * the record, as the REST API and the web pages do.
 */
trait AuthorizesChecklists
{
    protected function refuseWithout(Request $request, string $permission, string $task): ?Response
    {
        return $request->user()?->can($permission) ? null : $this->refused($task, ['required_permission' => $permission]);
    }

    protected function refuseByPolicy(Request $request, string $ability, Model $record, string $task): ?Response
    {
        // The policy gets a copy, so relations that it loads do not end up in the output.
        return Gate::forUser($request->user())->denies($ability, $record->withoutRelations()) ? $this->refused($task) : null;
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
