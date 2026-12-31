<?php

namespace Modules\DataManager\Services;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use League\Csv\Writer;

class ExportService
{
    public function __construct(
        protected SchemaInspector $schemaInspector,
        protected EnumResolver $enumResolver,
        protected RelationshipResolver $relationshipResolver,
        protected ExportAccess $access
    ) {}

    /**
     * Export the records the user may read to CSV string.
     *
     * @param  array<string>  $selectedFields
     * @param  array<string>  $selectedRelationships  Many-to-many relationship names
     *
     * @throws AuthorizationException when the user may not export the entity
     */
    public function export(
        ?User $user,
        string $entityKey,
        array $selectedFields,
        array $selectedRelationships = [],
        bool $includeHeaders = true
    ): string {
        $query = $this->access->query($user, $entityKey);
        $fields = $this->schemaInspector->getExportableFields($query->getModel()::class, true);

        $this->refuseUnknown($selectedFields, $fields);
        $this->refuseUnknown($selectedRelationships, $this->access->relationships($user, $entityKey));

        // Eager load selected many-to-many relationships
        if (! empty($selectedRelationships)) {
            $query->with($selectedRelationships);
        }

        $records = $query->get()->filter(fn (Model $record): bool => $this->access->allowsRecord($user, $record));

        $csv = Writer::createFromString();

        // Add headers
        if ($includeHeaders) {
            $headers = $this->buildHeaders($fields, $selectedFields, $selectedRelationships);
            $csv->insertOne($headers);
        }

        // Add data rows
        foreach ($records as $record) {
            $row = $this->buildRow($record, $fields, $selectedFields, $selectedRelationships);
            $csv->insertOne($row);
        }

        return $csv->toString();
    }

    /**
     * Count the records of an entity the user may export.
     *
     * @throws AuthorizationException when the user may not export the entity
     */
    public function getRecordCount(?User $user, string $entityKey): int
    {
        return $this->access->query($user, $entityKey)->count();
    }

    /**
     * Refuse a name that is not offered. The names come from the browser.
     *
     * @param  array<mixed>  $names
     * @param  array<string, array>  $offered
     */
    protected function refuseUnknown(array $names, array $offered): void
    {
        foreach ($names as $name) {
            if (! is_string($name) || ! isset($offered[$name])) {
                throw new \InvalidArgumentException('One of the selected columns cannot be exported.');
            }
        }
    }

    /**
     * Build CSV headers from selected fields.
     *
     * @param  array<string, array>  $fields
     * @param  array<string>  $selectedFields
     * @param  array<string>  $selectedRelationships
     * @return array<string>
     */
    protected function buildHeaders(array $fields, array $selectedFields, array $selectedRelationships): array
    {
        $headers = [];

        foreach ($selectedFields as $fieldName) {
            if (isset($fields[$fieldName])) {
                $headers[] = $fieldName;
            }
        }

        // Add relationship columns
        foreach ($selectedRelationships as $relationName) {
            $headers[] = $relationName.'_ids';
        }

        return $headers;
    }

    /**
     * Build a CSV row from a record.
     *
     * @param  array<string, array>  $fields
     * @param  array<string>  $selectedFields
     * @param  array<string>  $selectedRelationships
     * @return array<string>
     */
    protected function buildRow(Model $record, array $fields, array $selectedFields, array $selectedRelationships): array
    {
        $row = [];

        foreach ($selectedFields as $fieldName) {
            if (! isset($fields[$fieldName])) {
                $row[] = '';

                continue;
            }

            $field = $fields[$fieldName];
            $value = $record->{$fieldName};

            $row[] = CsvText::toCell($this->formatValue($value, $field));
        }

        // Add relationship data
        foreach ($selectedRelationships as $relationName) {
            $related = $record->{$relationName} ?? collect();
            $row[] = $this->relationshipResolver->formatForExport($related);
        }

        return $row;
    }

    /**
     * Format a value for CSV export.
     *
     * @param  array<string, mixed>  $field
     */
    protected function formatValue(mixed $value, array $field): string
    {
        if ($value === null) {
            return '';
        }

        // Handle enums
        if ($field['field_type'] === 'enum' && is_object($value)) {
            return $this->enumResolver->getExportValue($value);
        }

        // Handle booleans
        if ($field['field_type'] === 'boolean') {
            return $value ? 'true' : 'false';
        }

        // Handle dates
        if ($field['field_type'] === 'date' && $value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        // Handle datetime
        if ($field['field_type'] === 'datetime' && $value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        // Handle arrays/JSON
        if ($field['field_type'] === 'json' && is_array($value)) {
            return json_encode($value);
        }

        return (string) $value;
    }
}
