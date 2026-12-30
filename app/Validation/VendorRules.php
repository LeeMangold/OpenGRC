<?php

namespace App\Validation;

use App\Enums\VendorRiskRating;
use App\Enums\VendorStatus;
use App\Models\User;
use App\Models\Vendor;
use App\Rules\FitsTextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * @extends RecordRules<Vendor>
 */
class VendorRules extends RecordRules
{
    /**
     * Names that never matched a column. Refuse them, so nobody thinks their value was saved.
     */
    private const RENAMED_FIELDS = ['website' => 'missing', 'risk_level' => 'missing'];

    protected function rules(?Model $record, array $input): array
    {
        $required = $record === null ? 'required' : 'sometimes';

        return [
            ...self::RENAMED_FIELDS,
            'name' => [$required, 'string', 'max:255'],
            'vendor_manager_id' => [$required, 'integer', User::assignableRule($record?->vendor_manager_id)],
            'description' => 'nullable|string|max:65535',
            'url' => 'nullable|url|max:512',
            'contact_name' => 'nullable|string|max:255',
            'contact_email' => 'nullable|email|max:255',
            'contact_phone' => 'nullable|string|max:255',
            'address' => ['nullable', 'string', new FitsTextColumn],
            'status' => ['sometimes', 'string', Rule::enum(VendorStatus::class)],
            'risk_rating' => ['sometimes', 'string', Rule::enum(VendorRiskRating::class)],
            'notes' => 'nullable|string|max:65535',
        ];
    }
}
