<?php

namespace App\Services;

use Throwable;

/**
 * What a page says when an email could not be sent. The exception goes to the log only, because the
 * answer of a mail server can name hosts, accounts and addresses.
 */
class MailFailure
{
    /**
     * @param  string|null  $next  what the user can do, where the action cannot just be repeated
     */
    public static function report(Throwable $exception, ?string $next = null): string
    {
        report($exception);

        return __('The email was not sent.').' '.($next ?? __('Please try again, or ask an administrator to check the mail settings.'));
    }
}
