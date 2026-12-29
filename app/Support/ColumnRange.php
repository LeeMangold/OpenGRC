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

    /** A date column. */
    public const DATE_MIN = '1000-01-01';

    public const DATE_MAX = '9999-12-31';

    /** Validation reads 20310115 as a date, but a model reads any number as seconds since 1970. */
    private const NOT_A_NUMBER = 'not_regex:/^\d+(\.\d+)?$/';

    /** The validation rules of a value for a date column. */
    public const DATE_RULES = self::NOT_A_NUMBER.'|date|after_or_equal:'.self::DATE_MIN.'|before_or_equal:'.self::DATE_MAX;

    /** The validation rules of a value for a timestamp column. */
    public const TIMESTAMP_RULES = self::NOT_A_NUMBER.'|date|after_or_equal:'.self::TIMESTAMP_MIN.'|before_or_equal:'.self::TIMESTAMP_MAX;

    /** A timestamp column ends on 19 January 2038. The margins allow for time zones. */
    public const TIMESTAMP_MIN = '1970-01-02 00:00:00';

    public const TIMESTAMP_MAX = '2038-01-17 23:59:59';
}
