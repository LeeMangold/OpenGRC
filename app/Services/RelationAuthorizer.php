<?php

namespace App\Services;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use ReflectionMethod;

/**
 * Decides which relations of a record a caller may load, once the record itself has been
 * authorized. The REST API and the MCP tools both use it, so they apply the same rule.
 *
 * A relation is allowed when the caller can viewAny the related model, or when the parent
 * record's own check covers it (see parentAuthorizesSegment()).
 */
final class RelationAuthorizer
{
    /**
     * @param  class-string<Model>  $modelClass  the model every path starts from
     * @param  array<string, list<class-string<Model>>>  $morphTargets  possible models of each MorphTo path; one with no entry is never loaded
     * @param  list<string>  $parentAuthorizedRelations  owned children anyone who may view the record may load
     * @param  list<string>  $userColumns  the only user columns loaded for a caller who can't list users
     */
    public function __construct(
        private readonly ?User $user,
        private readonly string $modelClass,
        private readonly array $morphTargets = [],
        private readonly array $parentAuthorizedRelations = [],
        private readonly array $userColumns = ['id', 'name'],
    ) {}

    /**
     * Walk a dotted relation path from the model and check the caller can viewAny the
     * related model at every segment.
     *
     * Returns the outcome for the whole path, the longest leading part of it the caller
     * may load ('' when not even the first segment is allowed), and the constraint to
     * eager-load the whole path with, if any.
     *
     * @return array{'allowed'|'denied'|'invalid', string, Closure|null}
     */
    public function check(string $path): array
    {
        $model = new $this->modelClass;
        $segments = explode('.', $path);
        $allowed = [];
        $denied = false;
        $constraint = null;

        foreach ($segments as $index => $segment) {
            if (! method_exists($model, $segment)) {
                return ['invalid', implode('.', $allowed), null];
            }

            $method = new ReflectionMethod($model, $segment);
            if (! $method->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters() > 0) {
                return ['invalid', implode('.', $allowed), null];
            }

            $relation = $model->{$segment}();
            if (! $relation instanceof Relation) {
                return ['invalid', implode('.', $allowed), null];
            }

            if ($relation instanceof MorphTo) {
                $targets = $this->morphTargets[implode('.', [...array_slice($segments, 0, $index), $segment])] ?? [];

                // Targets are undeclared, or the path continues past a polymorphic relation.
                $permitted = $targets !== [] && $index === count($segments) - 1;
                foreach ($targets as $target) {
                    $permitted = $permitted && $this->canViewAny($target);
                }

                if (! $permitted) {
                    return ['denied', implode('.', $allowed), null];
                }

                // Never extend the loadable prefix past a segment that was already denied.
                if (! $denied) {
                    $allowed[] = $segment;
                }

                continue;
            }

            $related = $relation->getRelated();
            $isLast = $index === count($segments) - 1;
            [$byParent, $segmentConstraint] = $this->parentAuthorizesSegment(
                implode('.', array_slice($segments, 0, $index + 1)), $relation, $isLast
            );

            if (! $denied && $this->canViewAny($related::class)) {
                $allowed[] = $segment;
            } elseif (! $denied && $byParent) {
                $allowed[] = $segment;
                $constraint = $isLast ? $segmentConstraint : null;
            } else {
                // Keep walking so a later invalid segment still reports as invalid.
                $denied = true;
            }

            $model = $related;
        }

        return $denied
            ? ['denied', implode('.', $allowed), null]
            : ['allowed', implode('.', $allowed), $constraint];
    }

    /**
     * Cut each path back silently to the part the caller may load: the first segment they
     * can't see is dropped with its dotted descendants.
     *
     * @param  array<int, string>  $paths
     * @return array<string, Closure|null> relation path => load constraint
     */
    public function permitted(array $paths): array
    {
        $relations = [];

        foreach ($paths as $path) {
            [, $permittedPath, $constraint] = $this->check($path);

            if ($permittedPath !== '') {
                $relations[$permittedPath] = $constraint;
            }
        }

        return $relations;
    }

    /**
     * Turn relation path => constraint pairs into the argument with() and load() take.
     *
     * @param  array<string, Closure|null>  $relations
     * @return array<int|string, string|Closure> relation paths, or path => load constraint
     */
    public static function eagerLoads(array $relations): array
    {
        $load = [];

        foreach ($relations as $path => $constraint) {
            if ($constraint === null) {
                $load[] = $path;
            } else {
                $load[$path] = $constraint;
            }
        }

        return $load;
    }

    /**
     * Load the permitted part of these relations onto a record.
     *
     * @param  array<int, string>  $paths
     */
    public function loadOnto(Model $model, array $paths): void
    {
        $relations = self::eagerLoads($this->permitted($paths));

        if ($relations !== []) {
            $model->load($relations);
            $this->dropUndeclaredMorphs([$model], $relations);
        }
    }

    /**
     * Unset every loaded polymorphic relation whose model is not one of the declared
     * morph targets for its path. Authorization checked viewAny on the declared targets
     * only, so a row whose stored type is anything else must never be serialized.
     *
     * @param  iterable<Model>  $models
     * @param  array<int|string, string|Closure>  $relations  as returned by eagerLoads()
     */
    public function dropUndeclaredMorphs(iterable $models, array $relations): void
    {
        $loaded = [];
        foreach ($relations as $key => $value) {
            $loaded[] = is_int($key) ? (string) $value : $key;
        }

        foreach ($this->morphTargets as $morphPath => $targets) {
            if (! in_array($morphPath, $loaded, true)) {
                continue;
            }

            $segments = explode('.', $morphPath);
            $morph = (string) array_pop($segments);

            $parents = [];
            foreach ($models as $model) {
                $parents[] = $model;
            }

            foreach ($segments as $segment) {
                $next = [];
                foreach ($parents as $parent) {
                    $related = $parent->relationLoaded($segment) ? $parent->getRelation($segment) : null;

                    if ($related instanceof Model) {
                        $next[] = $related;
                    } elseif (is_iterable($related)) {
                        foreach ($related as $child) {
                            $next[] = $child;
                        }
                    }
                }
                $parents = $next;
            }

            foreach ($parents as $parent) {
                if (! $parent->relationLoaded($morph)) {
                    continue;
                }

                $related = $parent->getRelation($morph);
                $declared = false;
                foreach ($targets as $target) {
                    $declared = $declared || $related instanceof $target;
                }

                if ($related !== null && ! $declared) {
                    $parent->setRelation($morph, null);
                }
            }
        }
    }

    /**
     * Whether the parent record having passed its own check is enough to load this
     * segment, for a caller who can't viewAny the related model. This is the one place
     * that decides it:
     *
     * - a path listed in $parentAuthorizedRelations (owned children of the record);
     * - as the last segment, a BelongsTo to a single User (owner, manager, assignee...),
     *   loaded with $userColumns only;
     * - as the last segment, a BelongsTo to a Taxonomy term (status, scope, department...).
     *
     * Many-user relations (members, roles, permissions...) are not covered and still need
     * viewAny.
     *
     * @param  Relation<Model, Model, mixed>  $relation
     * @return array{bool, Closure|null} whether the parent authorizes it, and the load constraint
     */
    private function parentAuthorizesSegment(string $path, Relation $relation, bool $isLast): array
    {
        if (in_array($path, $this->parentAuthorizedRelations, true)) {
            return [true, null];
        }

        if (! $isLast || ! $relation instanceof BelongsTo) {
            return [false, null];
        }

        $related = $relation->getRelated();

        if ($related instanceof User) {
            $columns = $related->qualifyColumns($this->userColumns);

            return [true, function (Relation $query) use ($columns): void {
                $query->select($columns);
            }];
        }

        if ($related instanceof Taxonomy) {
            return [true, null];
        }

        return [false, null];
    }

    /**
     * @param  class-string  $modelClass
     */
    private function canViewAny(string $modelClass): bool
    {
        return $this->user !== null && Gate::forUser($this->user)->allows('viewAny', $modelClass);
    }
}
