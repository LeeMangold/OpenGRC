<?php

namespace App\Mcp\Traits;

use Illuminate\Support\Str;

trait ReadsEmptyText
{
    /**
     * Trim text and read empty text as no value, also inside lists, as the API does for every
     * request. Validation skips most rules for empty text.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    protected function withoutEmptyText(array $data): array
    {
        return array_map(function (mixed $value): mixed {
            if (is_array($value)) {
                return $this->withoutEmptyText($value);
            }

            if (is_string($value)) {
                $value = Str::trim($value);
            }

            return $value === '' ? null : $value;
        }, $data);
    }
}
