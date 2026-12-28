<?php

namespace App\Mcp\Traits;

use App\Models\User;
use App\Services\RelationAuthorizer;
use Illuminate\Database\Eloquent\Model;
use Laravel\Mcp\Request;

/**
 * Gives an MCP tool the relation rule the REST API uses, for the caller of the request.
 */
trait AuthorizesRelations
{
    /**
     * @param  class-string<Model>  $modelClass
     * @param  list<string>  $ownedRelations  children that are part of the record itself
     * @param  array<string, list<class-string<Model>>>  $morphTargets  possible models of each MorphTo relation
     */
    protected function relationAuthorizer(Request $request, string $modelClass, array $ownedRelations = [], array $morphTargets = []): RelationAuthorizer
    {
        $user = $request->user();

        return new RelationAuthorizer($user instanceof User ? $user : null, $modelClass, $morphTargets, $ownedRelations);
    }

    /**
     * The id and name of a related user, or null if there is none or it was not loaded.
     * Never lazy-loads: a relation the caller may not see is one that was not loaded.
     *
     * @return array{id: mixed, name: mixed}|null
     */
    protected function loadedUser(Model $item, string $relation): ?array
    {
        $user = $item->relationLoaded($relation) ? $item->getRelation($relation) : null;

        return $user instanceof User ? ['id' => $user->id, 'name' => $user->name] : null;
    }
}
