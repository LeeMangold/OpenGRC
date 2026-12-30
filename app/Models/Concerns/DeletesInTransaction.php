<?php

namespace App\Models\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * For models that delete other records in their `deleting` event: when the database then refuses
 * the deletion, those records stay too.
 */
trait DeletesInTransaction
{
    /**
     * @return bool|null
     */
    public function delete()
    {
        return DB::transaction(fn () => parent::delete());
    }
}
