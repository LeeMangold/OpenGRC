<?php

namespace Tests\Support;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Models\Application;
use App\Models\Asset;
use App\Models\Audit;
use App\Models\Control;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\Program;
use App\Models\Risk;
use App\Models\Standard;
use App\Models\User;
use App\Models\Vendor;
use BackedEnum;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * The fields a caller may write per entity, with values that are stored and values that are refused.
 * The REST API and the MCP tools are tested with the same ones.
 */
trait DescribesWritableFields
{
    /** Four bytes each, so 20000 of them are too many for a TEXT column but not for max:65535. */
    private const WIDE_TEXT_LENGTH = 20000;

    /**
     * @return array<string, array{string}>
     */
    public static function entities(): array
    {
        $names = ['standards', 'controls', 'risks', 'vendors', 'applications', 'assets', 'audits', 'programs', 'implementations', 'policies'];

        return array_combine($names, array_map(fn (string $name): array => [$name], $names));
    }

    /**
     * The model, the name in its permissions, a body with only the required fields, a body with
     * every field, other values for all of them, and values that each field refuses.
     *
     * @return array{class-string<Model>, string, array<string, mixed>, array<string, mixed>, array<string, mixed>, array<string, list<mixed>>}
     */
    private function definition(string $entity): array
    {
        $user = fn (): int => User::factory()->create()->id;
        $required = fn (int $max): array => [null, '', 7, str_repeat('x', $max + 1)];
        $optional = fn (int $max): array => [7, str_repeat('x', $max + 1)];
        $enum = [null, '', 'Nope', 7];
        $reference = [999999, 'x', 1.5];
        $requiredReference = [null, ...$reference];
        $date = ['x', '+10000-01-01', '0999-12-31', 20310115];
        $time = ['x', '2040-01-01', '1960-01-01', 20310115];

        return match ($entity) {
            'standards' => [Standard::class, 'Standards',
                $minimal = ['code' => 'S-1', 'name' => 'Standard', 'description' => 'Text', 'authority' => 'Body'],
                [...$minimal, 'reference_url' => 'https://example.com/a', 'status' => 'In Scope'],
                ['code' => 'S-2', 'name' => 'Other', 'description' => 'Other text', 'authority' => 'Other body', 'reference_url' => null, 'status' => 'Not in Scope'],
                ['code' => $required(255), 'name' => $required(255), 'description' => $required(65535), 'authority' => $required(255), 'reference_url' => ['x', 'https://example.com/'.str_repeat('x', 255)], 'status' => $enum],
            ],
            'controls' => [Control::class, 'Controls',
                $minimal = ['standard_id' => Standard::factory()->create()->id, 'code' => 'C-1', 'title' => 'Control', 'description' => 'Text'],
                [...$minimal, 'discussion' => 'Talk', 'test' => 'Try', 'type' => 'Technical', 'category' => 'Detective', 'enforcement' => 'Optional', 'effectiveness' => 'Effective', 'applicability' => 'Applicable', 'control_owner_id' => $user()],
                ['standard_id' => Standard::factory()->create()->id, 'code' => 'C-2', 'title' => str_repeat('t', 1024), 'description' => 'Other', 'discussion' => null, 'test' => null, 'type' => 'Physical', 'category' => 'Recovery', 'enforcement' => 'Addressable', 'effectiveness' => 'Not Effective', 'applicability' => 'Not Applicable', 'control_owner_id' => null],
                ['standard_id' => $requiredReference, 'code' => $required(255), 'title' => $required(1024), 'description' => $required(65535), 'discussion' => $optional(65535), 'test' => $optional(65535), 'type' => $enum, 'category' => $enum, 'enforcement' => $enum, 'effectiveness' => $enum, 'applicability' => $enum, 'control_owner_id' => $reference],
            ],
            'risks' => [Risk::class, 'Risks',
                $minimal = ['code' => 'R-1', 'name' => 'Risk'],
                [...$minimal, 'description' => 'Text', 'status' => 'Assessed', 'inherent_likelihood' => 5, 'inherent_impact' => 4, 'residual_likelihood' => 2, 'residual_impact' => 1, 'is_active' => false],
                ['code' => 'R-2', 'name' => 'Other', 'description' => null, 'status' => 'Closed', 'inherent_likelihood' => 1, 'inherent_impact' => 2, 'residual_likelihood' => 4, 'residual_impact' => 5, 'is_active' => true],
                ['code' => $required(255), 'name' => $required(255), 'description' => [7, ...$this->tooLargeText()], 'status' => $enum, ...array_fill_keys(['inherent_likelihood', 'inherent_impact', 'residual_likelihood', 'residual_impact'], [null, 0, 6, 1.5, 'High']), 'is_active' => [null, 'x', 2]],
            ],
            'vendors' => [Vendor::class, 'Vendors',
                $minimal = ['name' => 'Vendor', 'vendor_manager_id' => $user()],
                [...$minimal, 'description' => 'Text', 'url' => 'https://example.com', 'contact_name' => 'Ann', 'contact_email' => 'ann@example.com', 'contact_phone' => '555', 'address' => 'Street 1', 'status' => 'Accepted', 'risk_rating' => 'Very Low', 'notes' => 'Note'],
                ['name' => 'Other', 'vendor_manager_id' => $user(), 'description' => null, 'url' => null, 'contact_name' => null, 'contact_email' => null, 'contact_phone' => null, 'address' => null, 'status' => 'Terminated', 'risk_rating' => 'Critical', 'notes' => null],
                ['name' => $required(255), 'vendor_manager_id' => $requiredReference, 'description' => $optional(65535), 'url' => ['x', 'https://example.com/'.str_repeat('x', 512)], 'contact_name' => $optional(255), 'contact_email' => ['x', str_repeat('x', 250).'@example.com'], 'contact_phone' => $optional(255), 'address' => [7, ...$this->tooLargeText()], 'status' => $enum, 'risk_rating' => $enum, 'notes' => $optional(65535)],
            ],
            'applications' => [Application::class, 'Applications',
                $minimal = ['name' => 'App', 'owner_id' => $user(), 'vendor_id' => Vendor::factory()->create()->id],
                [...$minimal, 'type' => 'SaaS', 'status' => 'Limited', 'description' => 'Text', 'url' => 'https://example.com', 'notes' => 'Note'],
                ['name' => 'Other', 'owner_id' => $user(), 'vendor_id' => Vendor::factory()->create()->id, 'type' => 'Desktop', 'status' => 'Expired', 'description' => null, 'url' => null, 'notes' => null],
                ['name' => $required(255), 'owner_id' => $requiredReference, 'vendor_id' => $requiredReference, 'type' => $enum, 'status' => $enum, 'description' => $optional(65535), 'url' => ['x', 'https://example.com/'.str_repeat('x', 512)], 'notes' => $optional(65535)],
            ],
            'assets' => $this->assetDefinition($required, $optional, $reference, $date, $time),
            'audits' => [Audit::class, 'Audits',
                $minimal = ['title' => 'Audit', 'audit_type' => 'standards', 'start_date' => '2025-01-01', 'end_date' => '2025-06-01'],
                [...$minimal, 'description' => 'Text', 'status' => 'In Progress', 'manager_id' => $user(), 'program_id' => Program::factory()->create()->id, 'sid' => Standard::factory()->create()->id],
                ['title' => 'Other', 'audit_type' => 'program', 'start_date' => '2025-02-01', 'end_date' => '2025-07-01', 'description' => null, 'status' => 'Completed', 'manager_id' => null, 'program_id' => null, 'sid' => null],
                ['title' => $required(255), 'audit_type' => $enum, 'start_date' => [null, ...$date], 'end_date' => [null, ...$date], 'description' => [7], 'status' => $enum, 'manager_id' => $reference, 'program_id' => $reference, 'sid' => $reference],
            ],
            'programs' => [Program::class, 'Programs',
                $minimal = ['name' => 'Program', 'scope_status' => 'In Scope'],
                [...$minimal, 'description' => 'Text', 'program_manager_id' => $user()],
                ['name' => 'Other', 'scope_status' => 'Pending Review', 'description' => null, 'program_manager_id' => null],
                ['name' => $required(255), 'scope_status' => $enum, 'description' => [7], 'program_manager_id' => $reference],
            ],
            'implementations' => [Implementation::class, 'Implementations',
                $minimal = ['title' => 'Implementation'],
                [...$minimal, 'code' => 'I-1', 'details' => 'Text', 'notes' => 'Note', 'test_procedure' => 'Try', 'status' => 'Implemented', 'effectiveness' => 'Effective', 'implementation_owner_id' => $user()],
                ['title' => 'Other', 'code' => 'I-2', 'details' => null, 'notes' => null, 'test_procedure' => null, 'status' => 'Not Implemented', 'effectiveness' => 'Not Effective', 'implementation_owner_id' => null],
                ['title' => $required(255), 'code' => $optional(255), ...array_fill_keys(['details', 'notes', 'test_procedure'], [7, ...$this->tooLargeHtml()]), 'status' => $enum, 'effectiveness' => $enum, 'implementation_owner_id' => $reference],
            ],
            'policies' => [Policy::class, 'Policies',
                $minimal = ['code' => 'P-1', 'name' => 'Policy'],
                [...$minimal, 'document_type' => 'standard', 'policy_scope' => 'All', 'purpose' => 'Why', 'body' => 'Text', 'scope_id' => $this->term()->id, 'department_id' => $this->term()->id, 'status_id' => $this->term()->id, 'owner_id' => $user(), 'effective_date' => '2025-01-01', 'retired_date' => '2026-01-01', 'revision_history' => [['version' => '1', 'date' => '2025-01-01', 'author' => 'Ann', 'changes' => 'First']]],
                ['code' => 'P-2', 'name' => 'Other', 'document_type' => 'procedure', 'policy_scope' => null, 'purpose' => null, 'body' => null, 'scope_id' => null, 'department_id' => null, 'status_id' => null, 'owner_id' => null, 'effective_date' => null, 'retired_date' => null, 'revision_history' => null],
                ['code' => $required(255), 'name' => $required(255), 'document_type' => $enum, 'policy_scope' => [7], 'purpose' => [7], 'body' => [7], 'scope_id' => $reference, 'department_id' => $reference, 'status_id' => $reference, 'owner_id' => $reference, 'effective_date' => $date, 'retired_date' => $date],
            ],
            default => throw new LogicException($entity),
        };
    }

    /**
     * @param  Closure(int): list<mixed>  $required
     * @param  Closure(int): list<mixed>  $optional
     * @param  list<mixed>  $reference
     * @param  list<mixed>  $date
     * @param  list<mixed>  $time
     * @return array{class-string<Model>, string, array<string, mixed>, array<string, mixed>, array<string, mixed>, array<string, list<mixed>>}
     */
    private function assetDefinition(Closure $required, Closure $optional, array $reference, array $date, array $time): array
    {
        $texts = [
            'serial_number', 'manufacturer', 'model', 'processor', 'storage_type', 'graphics_card', 'mac_address', 'ip_address', 'hostname', 'operating_system', 'os_version',
            'building', 'floor', 'room', 'cloud_provider', 'purchase_order_number', 'invoice_number', 'depreciation_method', 'warranty_type', 'warranty_provider',
            'support_contract_number', 'disposal_method', 'license_type', 'endpoint_agent_id', 'alternative_name',
        ];
        $counts = ['ram_gb', 'storage_capacity_gb', 'expected_life_years', 'license_seats'];
        $amounts = ['purchase_price', 'current_value', 'residual_value', 'cost_per_hour'];
        $dates = [
            'purchase_date', 'warranty_start_date', 'support_expiry_date', 'received_date', 'deployment_date', 'last_audit_date', 'next_audit_date', 'retirement_date', 'disposal_date', 'license_expiry_date',
        ];
        $times = ['assigned_at', 'last_maintenance_date', 'next_maintenance_date', 'last_security_scan'];
        $terms = [
            'asset_type_id', 'category_id', 'status_id', 'location_id', 'department_id', 'supplier_id', 'condition_id', 'compliance_status_id', 'data_classification_id', 'asset_exposure_id', 'asset_criticality_id',
        ];
        $switches = ['encryption_enabled', 'antivirus_installed', 'is_active'];
        $nullable = [
            ...$texts, ...$counts, ...$amounts, 'depreciation_rate', 'screen_size', ...$dates, 'warranty_end_date', ...$times, ...$terms,
            'assigned_to_user_id', 'parent_asset_id', 'maintenance_notes', 'notes', 'license_key', 'tags',
        ];
        $minimal = ['asset_tag' => 'A-1', 'name' => 'Asset'];

        return [Asset::class, 'Assets', $minimal,
            [
                ...$minimal,
                // Each its own value, so none can end up in the column of another.
                ...array_combine($texts, array_map(fn (string $field): string => "$field value", $texts)),
                ...array_combine($counts, range(1, count($counts))),
                ...array_combine($amounts, ['99999999.99', '-0.50', '12.30', '7.00']),
                'depreciation_rate' => '999.99',
                'screen_size' => '99.99',
                ...array_combine($dates, array_map(fn (int $day): string => sprintf('2025-01-%02d', $day), range(1, count($dates)))),
                'warranty_end_date' => '2026-01-01',
                ...array_combine($times, array_map(fn (int $hour): string => sprintf('2025-01-01 %02d:30:00', $hour), range(1, count($times)))),
                ...array_combine($terms, array_map(fn (): int => $this->term()->id, $terms)),
                ...array_fill_keys($switches, false),
                'assigned_to_user_id' => User::factory()->create()->id,
                'parent_asset_id' => Asset::create(['asset_tag' => uniqid(), 'name' => 'Rack'])->id,
                'maintenance_notes' => 'Oil',
                'notes' => 'Note',
                'license_key' => str_repeat('é', 8000),
                'tags' => ['a', 'b'],
            ],
            ['asset_tag' => 'A-2', 'name' => 'Other', ...array_fill_keys($switches, true), ...array_fill_keys($nullable, null)],
            [
                'asset_tag' => $required(255),
                'name' => $required(255),
                ...array_fill_keys($texts, $optional(255)),
                ...array_fill_keys($counts, [-1, 2147483648, 1.5, 'x']),
                ...array_fill_keys($amounts, [100000000, -100000000, 1.234, '1e3', 'x']),
                'depreciation_rate' => [1000, 1.234, 'x'],
                'screen_size' => [100, -1, 'x'],
                ...array_fill_keys([...$dates, 'warranty_end_date'], $date),
                ...array_fill_keys($times, $time),
                ...array_fill_keys([...$terms, 'assigned_to_user_id', 'parent_asset_id'], $reference),
                ...array_fill_keys($switches, [null, 'x', 2]),
                ...array_fill_keys(['maintenance_notes', 'notes'], [7, ...$this->tooLargeText()]),
                'license_key' => $optional(8000),
                'tags' => ['x', ['a' => 'b']],
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private function tooLargeText(): array
    {
        return [str_repeat('x', 65536), str_repeat("\u{1F512}", self::WIDE_TEXT_LENGTH)];
    }

    /**
     * The last one only grows too large when it is written as HTML.
     *
     * @return list<string>
     */
    private function tooLargeHtml(): array
    {
        return [...$this->tooLargeText(), str_repeat('& ', 20000)];
    }

    /**
     * Only its manager gives an audit another status.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function managedBy(User $user, string $entity, array $values): array
    {
        return $entity === 'audits' ? [...$values, 'manager_id' => $user->id] : $values;
    }

    private function term(): Taxonomy
    {
        return Taxonomy::create(['name' => uniqid('Term '), 'type' => 'test']);
    }

    /**
     * @return list<int>
     */
    private function existing(string $entity): array
    {
        return $entity === 'assets' ? Asset::where('name', 'Rack')->pluck('id')->all() : [];
    }

    /**
     * @return array<string, string>
     */
    private function uniqueValue(string $entity): array
    {
        return match ($entity) {
            'assets' => ['asset_tag' => uniqid()],
            'controls', 'policies' => ['code' => uniqid()],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    private function assertStored(array $expected, Model $record): void
    {
        foreach ($expected as $field => $value) {
            $stored = $record->getAttribute($field);

            if (is_array($value)) {
                // A database may return the keys inside a JSON value in another order.
                $this->assertEquals($value, $stored, $record::class.' '.$field);

                continue;
            }

            $stored = match (true) {
                $stored instanceof BackedEnum => $stored->value,
                $stored instanceof DateTimeInterface => $stored->format(strlen((string) $value) > 10 ? 'Y-m-d H:i:s' : 'Y-m-d'),
                default => $stored,
            };

            $this->assertSame(is_int($value) ? (string) $value : $value, is_int($value) ? (string) (int) $stored : $stored, $record::class.' '.$field);
        }
    }
}
