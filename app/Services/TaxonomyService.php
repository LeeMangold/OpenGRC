<?php

namespace App\Services;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use Illuminate\Support\Facades\DB;

/**
 * The rules for the taxonomies that the application itself uses, on every surface that changes one.
 */
class TaxonomyService
{
    /**
     * The application finds these taxonomies by their slug, for the options of a form. Without one of
     * them its field has nothing to choose from.
     */
    private const array PROTECTED_SLUGS = [
        'scope',
        'department',
        'policy-status',
        'policy-scope',
        'asset-type',
        'asset-status',
        'asset-condition',
        'compliance-status',
        'data-classification',
        'asset-category',
        'asset-location',
        'asset-supplier',
        'asset-exposure',
        'asset-criticality',
    ];

    /**
     * A protected taxonomy cannot be deleted and keeps its slug. Its terms are the user's own.
     */
    public static function isProtected(Taxonomy $taxonomy): bool
    {
        return $taxonomy->parent_id === null
            && in_array($taxonomy->getOriginal('slug') ?? $taxonomy->slug, self::PROTECTED_SLUGS, true);
    }

    /**
     * Delete a taxonomy or term together with the terms below it.
     *
     * @return bool False for a protected taxonomy, which stays as it is.
     */
    public static function delete(Taxonomy $taxonomy): bool
    {
        if (self::isProtected($taxonomy)) {
            return false;
        }

        DB::transaction(function () use ($taxonomy): void {
            // The package moves the terms of a deleted taxonomy one level up, so they go first.
            $children = $taxonomy->children()->get();
            $children->each(fn (Taxonomy $child): bool => self::delete($child));

            $taxonomy->delete();

            // It moves deleted terms too. They have to be found again when the taxonomy is restored.
            Taxonomy::onlyTrashed()->whereKey($children->modelKeys())->toBase()->update(['parent_id' => $taxonomy->id]);
        });

        return true;
    }

    /**
     * The package makes a new slug from a new name. A protected taxonomy can have another name, but the
     * application looks for its slug.
     */
    public static function keepProtectedSlug(Taxonomy $taxonomy): void
    {
        if (self::isProtected($taxonomy)) {
            $taxonomy->slug = $taxonomy->getOriginal('slug');
        }
    }
}
