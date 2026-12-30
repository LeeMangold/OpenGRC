<?php

namespace App\Rules;

use App\Services\HtmlSanitizerService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Text for a TEXT column. MySQL holds 65535 bytes in one, while max: counts characters.
 */
final class FitsTextColumn implements ValidationRule
{
    private const MAX_BYTES = 65535;

    /**
     * @param  bool  $html  the column is cast to SanitizedHtml, which writes some characters longer
     */
    public function __construct(private readonly bool $html = false) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $stored = $this->html ? app(HtmlSanitizerService::class)->sanitize($value) : $value;

        if (strlen($stored) > self::MAX_BYTES) {
            $fail('The :attribute field must not be larger than '.self::MAX_BYTES.' bytes.');
        }
    }
}
