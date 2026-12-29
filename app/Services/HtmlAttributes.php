<?php

namespace App\Services;

use Closure;
use RuntimeException;

/**
 * Changes attribute values in HTML and leaves every other byte as it was,
 * which parsing and serializing the document again would not.
 */
class HtmlAttributes
{
    /** A start tag. A ">" inside a quoted value does not end it. */
    private const TAG = <<<'REGEX'
        ~<([a-zA-Z][^\s>/]*+)((?:[^"'>]++|"[^"]*+"|'[^']*+')*+)>~
        REGEX;

    private const ATTRIBUTE = <<<'REGEX'
        ~([^\s"'>/=]++)(?:\s*+=\s*+("[^"]*+"|'[^']*+'|[^\s"'>]++))?~
        REGEX;

    /**
     * @param  Closure(string, array<string, string>): array<string, string>  $change  gets the tag name and its
     *                                                                                 decoded attributes, returns the values to set; an attribute the tag lacks is added
     */
    public static function rewrite(string $html, Closure $change): string
    {
        $result = preg_replace_callback(self::TAG, function (array $tag) use ($change): string {
            $found = self::attributes($tag[2]);
            $attributes = $tag[2];
            $added = '';

            $values = $change(strtolower($tag[1]), array_map(fn (array $attribute): string => $attribute['value'], $found));

            // From the last to the first, so that the offsets stay right.
            foreach (array_reverse($found) as $name => $attribute) {
                if (isset($values[$name]) && $values[$name] !== $attribute['value']) {
                    $quote = $attribute['quote'];
                    $attributes = substr_replace($attributes, ($attribute['bare'] ? '=' : '').$quote.e($values[$name]).$quote, $attribute['offset'], $attribute['length']);
                }
            }

            foreach (array_diff_key($values, $found) as $name => $value) {
                $added .= ' '.$name.'="'.e($value).'"';
            }

            return '<'.$tag[1].$added.$attributes.'>';
        }, $html);

        return $result ?? throw new RuntimeException('The HTML could not be read: '.preg_last_error_msg());
    }

    /**
     * The first attribute of each name, as a browser reads it, and where its
     * value is.
     *
     * @return array<string, array{value: string, offset: int, length: int, quote: string, bare: bool}>
     */
    private static function attributes(string $source): array
    {
        preg_match_all(self::ATTRIBUTE, $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $attributes = [];

        foreach ($matches as $match) {
            [$name, $start] = $match[1];
            [$raw, $offset] = $match[2] ?? ['', $start + strlen($name)];
            $quoted = $raw !== '' && in_array($raw[0], ['"', "'"], true);

            $attributes[strtolower($name)] ??= [
                'value' => html_entity_decode($quoted ? substr($raw, 1, -1) : $raw, ENT_QUOTES | ENT_HTML5),
                'offset' => $offset,
                'length' => strlen($raw),
                'quote' => $quoted ? $raw[0] : '"',
                'bare' => ! isset($match[2]),
            ];
        }

        return $attributes;
    }
}
