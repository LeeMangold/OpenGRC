<?php

namespace App\Mcp\Traits;

trait ReadsEmptyText
{
    /**
     * Read empty text as no value, as the API does. Validation skips most rules for empty text.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function withoutEmptyText(array $data): array
    {
        return array_map(fn (mixed $value): mixed => $value === '' ? null : $value, $data);
    }
}
