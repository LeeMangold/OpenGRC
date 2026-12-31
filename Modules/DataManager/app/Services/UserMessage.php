<?php

namespace Modules\DataManager\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Turns an error into a sentence for the user of an import or export.
 */
class UserMessage
{
    /**
     * The message of the error when this code wrote it for the user. Any other error can hold a
     * query or a path, so it is reported and the user reads the other sentence.
     */
    public static function for(Throwable $error, string $unexpected): string
    {
        // A kind of InvalidArgumentException comes from a library.
        $isForUser = $error::class === \InvalidArgumentException::class
            || $error instanceof ValidationException
            || $error instanceof AuthorizationException;

        if ($isForUser) {
            return $error->getMessage();
        }

        report($error);

        return $unexpected;
    }
}
