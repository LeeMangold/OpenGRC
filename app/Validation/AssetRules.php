<?php

namespace App\Validation;

use App\Models\Asset;
use App\Models\User;
use App\Rules\FitsTextColumn;
use App\Support\ColumnRange;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The path of the image is not one of the fields: whoever may read an asset may read the file it
 * names.
 *
 * @extends RecordRules<Asset>
 */
class AssetRules extends RecordRules
{
    /**
     * Names that never matched a column. Refuse them, so nobody thinks their value was saved.
     */
    private const RENAMED_FIELDS = [
        'description' => 'missing',
        'asset_type' => 'missing',
        'asset_owner_id' => 'missing',
        'location' => 'missing',
        'status' => 'missing',
    ];

    /** Text of at most 255 characters. */
    private const TEXT_FIELDS = [
        'serial_number',
        'manufacturer',
        'model',
        'processor',
        'storage_type',
        'graphics_card',
        'mac_address',
        'ip_address',
        'hostname',
        'operating_system',
        'os_version',
        'building',
        'floor',
        'room',
        'cloud_provider',
        'purchase_order_number',
        'invoice_number',
        'depreciation_method',
        'warranty_type',
        'warranty_provider',
        'support_contract_number',
        'disposal_method',
        'license_type',
        'endpoint_agent_id',
        'alternative_name',
    ];

    /** The ID of a taxonomy term. */
    private const TAXONOMY_FIELDS = [
        'asset_type_id',
        'category_id',
        'status_id',
        'location_id',
        'department_id',
        'supplier_id',
        'condition_id',
        'compliance_status_id',
        'data_classification_id',
        'asset_exposure_id',
        'asset_criticality_id',
    ];

    /** A whole number, not below zero. */
    private const COUNT_FIELDS = [
        'ram_gb',
        'storage_capacity_gb',
        'expected_life_years',
        'license_seats',
    ];

    /** A date. */
    private const DATE_FIELDS = [
        'purchase_date',
        'warranty_start_date',
        'warranty_end_date',
        'support_expiry_date',
        'received_date',
        'deployment_date',
        'last_audit_date',
        'next_audit_date',
        'retirement_date',
        'disposal_date',
        'license_expiry_date',
    ];

    /** A date with a time. */
    private const TIMESTAMP_FIELDS = [
        'assigned_at',
        'last_maintenance_date',
        'next_maintenance_date',
        'last_security_scan',
    ];

    /**
     * An amount with two decimals, and the most that its column holds.
     */
    private const AMOUNT_FIELDS = [
        'purchase_price' => '99999999.99',
        'current_value' => '99999999.99',
        'residual_value' => '99999999.99',
        'cost_per_hour' => '99999999.99',
        'depreciation_rate' => '999.99',
    ];

    protected function rules(?Model $record, array $input): array
    {
        $required = $record === null ? 'required' : 'sometimes';

        return [
            ...self::RENAMED_FIELDS,
            'asset_tag' => [$required, 'string', 'max:255', Rule::unique('assets', 'asset_tag')->ignore($record?->id)],
            'name' => [$required, 'string', 'max:255'],
            ...array_fill_keys(self::TEXT_FIELDS, 'nullable|string|max:255'),
            ...array_fill_keys(self::COUNT_FIELDS, 'nullable|integer|min:0|max:'.ColumnRange::INTEGER_MAX),
            ...array_fill_keys(self::DATE_FIELDS, 'nullable|'.ColumnRange::DATE_RULES),
            ...array_fill_keys(self::TIMESTAMP_FIELDS, 'nullable|'.ColumnRange::TIMESTAMP_RULES),
            ...array_map(fn (string $max): string => "nullable|decimal:0,2|min:-{$max}|max:{$max}", self::AMOUNT_FIELDS),
            ...Arr::map(array_flip(self::TAXONOMY_FIELDS), fn (int $position, string $field): array => ['nullable', 'integer', $this->existsRule('taxonomies', $record?->getAttribute($field))]),
            'screen_size' => 'nullable|decimal:0,2|min:0|max:99.99',
            'assigned_to_user_id' => ['nullable', 'integer', User::assignableRule($record?->assigned_to_user_id)],
            // An asset cannot be its own parent.
            'parent_asset_id' => ['nullable', 'integer', $this->existsRule('assets', $record?->parent_asset_id)->whereNot('id', $record->id ?? 0)],
            'encryption_enabled' => 'sometimes|boolean',
            'antivirus_installed' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
            'maintenance_notes' => ['nullable', 'string', new FitsTextColumn],
            'notes' => ['nullable', 'string', new FitsTextColumn],
            // Stored encrypted, which takes almost twice the space.
            'license_key' => 'nullable|string|max:8000',
            'tags' => 'nullable|list',
            'tags.*' => 'string|max:255',
        ];
    }

    protected function complete(array $validated, ?Model $record): array
    {
        $dates = ['warranty_start_date', 'warranty_end_date'];

        // Either date can come alone, so compare them the way they would be stored.
        $changed = (new Asset)->forceFill([
            ...Arr::only($record?->getAttributes() ?? [], $dates),
            ...Arr::only($validated, $dates),
        ]);

        if (Arr::hasAny($validated, $dates) && $changed->warranty_start_date && $changed->warranty_end_date?->lte($changed->warranty_start_date)) {
            throw ValidationException::withMessages(['warranty_end_date' => __('validation.after', ['attribute' => 'warranty end date', 'date' => 'warranty start date'])]);
        }

        return $validated;
    }
}
