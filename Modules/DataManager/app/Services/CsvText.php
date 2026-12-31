<?php

namespace Modules\DataManager\Services;

/**
 * A spreadsheet runs text that starts like a formula. An export puts an apostrophe before such
 * text, and an import takes it off again, so the record gets the text it had.
 */
class CsvText
{
    public static function toCell(string $text): string
    {
        return self::needsApostrophe($text) ? "'{$text}" : $text;
    }

    public static function fromCell(string $cell): string
    {
        $text = substr($cell, 1);

        return str_starts_with($cell, "'") && self::needsApostrophe($text) ? $text : $cell;
    }

    /**
     * Text that already has apostrophes before the formula gets one more, or an import could not
     * tell it from the text without them. A signed number is not a formula.
     */
    private static function needsApostrophe(string $text): bool
    {
        return preg_match('/^\'*[=+\-@\t\r]/', $text) === 1 && ! is_numeric($text);
    }
}
