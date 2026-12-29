<?php

namespace App\Support;

/**
 * The values that every supported database can store. MySQL refuses anything
 * outside them, so a form has to refuse it first, with a message on the field.
 */
final class ColumnRange
{
    /** An integer column. */
    public const INTEGER_MIN = -2147483648;

    public const INTEGER_MAX = 2147483647;

    /** A timestamp column ends on 19 January 2038. The margins allow for time zones. */
    public const TIMESTAMP_MIN = '1970-01-02 00:00:00';

    public const TIMESTAMP_MAX = '2038-01-17 23:59:59';
}
