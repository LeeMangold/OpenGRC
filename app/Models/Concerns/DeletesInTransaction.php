<?php

namespace App\Models\Concerns;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * For models that delete other records in their `deleting` event: when the database or another
 * listener then refuses the deletion, those records stay too.
 */
trait DeletesInTransaction
{
    /**
     * @return bool|null
     */
    public function delete()
    {
        $refused = new RuntimeException('A listener refused the deletion.');

        try {
            return DB::transaction(function () use ($refused): ?bool {
                $deleted = parent::delete();

                // Only an exception rolls back.
                throw_if($deleted === false, $refused);

                return $deleted;
            });
        } catch (RuntimeException $exception) {
            return $exception === $refused ? false : throw $exception;
        }
    }
}
