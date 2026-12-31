<?php

namespace Modules\DataManager\Services;

use App\Models\User;
use App\Services\LockedTemplateImportGuard;
use App\Services\RecordOwnerImportGuard;
use App\Services\StoredPath;
use App\Services\StoredPathImportGuard;
use App\Services\SurveyTemplateImportGuard;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use League\Csv\Reader;

class ImportService
{
    public const STOPPED = 'The import stopped because of an unexpected error. No changes were saved.';

    /**
     * The records that rows of the current file have written, by record id, with the id
     * that the row itself gives. It is null when that row has none.
     *
     * @var array<int, int|null>
     */
    private array $claims = [];

    /**
     * The ids of the records that the current file has created.
     *
     * @var array<int, true>
     */
    private array $created = [];

    /**
     * The columns of each unique index of the table to import into.
     *
     * @var list<list<string>>
     */
    private array $uniqueColumns = [];

    public function __construct(
        protected EntityRegistry $entityRegistry,
        protected SchemaInspector $schemaInspector,
        protected EnumResolver $enumResolver,
        protected ImportAccess $access
    ) {}

    /**
     * Parse a CSV file and return headers and preview data.
     *
     * @return array{headers: array<string>, preview: array<array>, total_rows: int}
     */
    public function parseFile(string $filePath): array
    {
        $reader = Reader::createFromPath($filePath);
        $reader->setHeaderOffset(0);

        return [
            'headers' => $reader->getHeader(),
            'preview' => array_slice(iterator_to_array($reader->getRecords()), 0, 10),
            'total_rows' => $reader->count(),
        ];
    }

    /**
     * Auto-map CSV headers to database fields.
     *
     * @param  array<string>  $csvHeaders
     * @param  array<string, array>  $dbFields
     * @return array<int, string|null> CSV index => database field name
     */
    public function autoMapColumns(array $csvHeaders, array $dbFields): array
    {
        $mapping = [];

        foreach ($csvHeaders as $index => $header) {
            $mapping[$index] = $this->findMatchingField($header, $dbFields);
        }

        return $mapping;
    }

    /**
     * Find a matching database field for a CSV header.
     *
     * @param  array<string, array>  $dbFields
     */
    protected function findMatchingField(string $header, array $dbFields): ?string
    {
        $normalizedHeader = $this->normalizeFieldName($header);

        foreach ($dbFields as $fieldName => $fieldConfig) {
            // Exact match on field name
            if ($fieldName === $header) {
                return $fieldName;
            }

            // Normalized match
            if ($this->normalizeFieldName($fieldName) === $normalizedHeader) {
                return $fieldName;
            }

            // Match on label
            $normalizedLabel = $this->normalizeFieldName($fieldConfig['label'] ?? '');
            if ($normalizedLabel === $normalizedHeader) {
                return $fieldName;
            }
        }

        return null;
    }

    /**
     * Normalize a field name for comparison.
     */
    protected function normalizeFieldName(string $name): string
    {
        return strtolower(str_replace([' ', '-', '_'], '', $name));
    }

    /**
     * Validate column mapping has all required fields.
     *
     * @param  array<int, string|null>  $mapping
     * @param  array<string, array>  $requiredFields
     * @return array<string> Array of error messages
     */
    public function validateMapping(array $mapping, array $requiredFields): array
    {
        $errors = [];
        $mappedFields = array_values(array_filter($mapping));

        foreach ($requiredFields as $fieldName => $fieldConfig) {
            if (! in_array($fieldName, $mappedFields)) {
                $errors[] = "Required field '{$fieldConfig['label']}' ({$fieldName}) is not mapped.";
            }
        }

        return $errors;
    }

    /**
     * Import the records that the user may add or change from a CSV file.
     *
     * @param  array<int, string|null>  $columnMapping
     * @param  callable|null  $progressCallback  function(int $processed, int $total)
     *
     * @throws AuthorizationException when the user may not import the entity
     */
    public function import(
        ?User $user,
        string $entityKey,
        string $filePath,
        array $columnMapping,
        ?callable $progressCallback = null
    ): ImportResult {
        // The entity comes from the browser, so the choice the page offers is not a check.
        $user = $this->access->authorize($user, $entityKey);

        /** @var class-string<Model> $modelClass */
        $modelClass = $this->entityRegistry->getModel($entityKey);

        // The mapping comes from the browser and models are unguarded, so only the offered fields count.
        $fields = $this->schemaInspector->getImportableFields($modelClass);

        $reader = Reader::createFromPath($filePath);
        $reader->setHeaderOffset(0);

        $result = new ImportResult;
        $total = $reader->count();
        $processed = 0;
        $this->claims = [];
        $this->created = [];
        $this->uniqueColumns = array_values(array_map(
            fn (array $index): array => $index['columns'],
            array_filter(Schema::getIndexes((new $modelClass)->getTable()), fn (array $index): bool => $index['unique'] && ! $index['primary']),
        ));

        DB::beginTransaction();

        try {
            foreach ($reader->getRecords() as $rowIndex => $row) {
                try {
                    // A row that fails takes only its own changes back.
                    $record = DB::transaction(function () use ($row, $columnMapping, $fields, $user, $modelClass): Model {
                        $data = $this->mapRowToData($row, $columnMapping, $fields);

                        $this->validateRow($data, $fields);

                        return $this->upsertRecord($user, $modelClass, $data);
                    });

                    $result->addSuccess($rowIndex, (int) $record->getKey());
                } catch (DeadlockException $e) {
                    // MySQL has undone the whole transaction, so the rows before this one are gone.
                    throw $e;
                } catch (\Exception $e) {
                    $result->addError($rowIndex, UserMessage::for($e, 'This row could not be saved. Check that every id in it belongs to an existing record and that no text is too long.'));
                }

                $processed++;
                if ($progressCallback) {
                    $progressCallback($processed, $total);
                }
            }

            // Check error threshold (rollback if > 10% errors)
            $errorRate = $total > 0 ? ($result->errorCount() / $total) : 0;
            if ($errorRate > 0.1 && $result->errorCount() > 0) {
                DB::rollBack();
                $result->setRolledBack(true);
            } else {
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            report($e);
            $result->setRolledBack(true);
            $result->setCriticalError(self::STOPPED);
        }

        return $result;
    }

    /**
     * Map a CSV row to model data.
     *
     * @param  array<string, string>  $row
     * @param  array<int, string|null>  $mapping
     * @param  array<string, array>  $fields
     * @return array<string, mixed>
     */
    protected function mapRowToData(array $row, array $mapping, array $fields): array
    {
        $data = [];
        $csvHeaders = array_keys($row);

        foreach ($mapping as $csvIndex => $dbField) {
            if ($dbField === null || ! isset($fields[$dbField])) {
                continue;
            }

            $csvHeader = $csvHeaders[$csvIndex] ?? null;
            if ($csvHeader === null) {
                continue;
            }

            $rawValue = $row[$csvHeader] ?? null;
            $field = $fields[$dbField];

            $data[$dbField] = $this->convertValue($rawValue, $field);
        }

        return $data;
    }

    /**
     * Convert a raw value to the appropriate type.
     *
     * @param  array<string, mixed>  $field
     */
    protected function convertValue(mixed $rawValue, array $field): mixed
    {
        if ($rawValue === null || $rawValue === '') {
            return null;
        }

        // The apostrophe goes first, or trimming could change what comes after it.
        $rawValue = trim(CsvText::fromCell((string) $rawValue));

        return match ($field['field_type']) {
            'enum' => $this->convertEnum($rawValue, $field['enum_class']),
            'boolean' => $this->convertBoolean($rawValue),
            'integer' => $this->convertInteger($rawValue),
            'decimal' => $this->convertDecimal($rawValue),
            'date' => $this->convertDate($rawValue),
            'datetime' => $this->convertDateTime($rawValue),
            // An export writes a logo that is one path as plain text.
            'json' => StoredPath::columns([$field['name']]) !== [] && ! json_validate($rawValue)
                ? $rawValue
                : $this->convertJson($rawValue),
            default => $rawValue,
        };
    }

    /**
     * Convert string to enum value.
     */
    protected function convertEnum(string $value, ?string $enumClass): mixed
    {
        if (! $enumClass) {
            return $value;
        }

        $resolved = $this->enumResolver->resolve($enumClass, $value);

        if ($resolved === null && $value !== '') {
            throw new \InvalidArgumentException(
                $this->enumResolver->getValidationError($enumClass, $value)
            );
        }

        return $resolved;
    }

    /**
     * Convert string to a whole number. PHP reads text as 0, which would replace a value
     * without a word; exports of older versions have "true" where MySQL has a score.
     */
    protected function convertInteger(string $value): int
    {
        // A spreadsheet can write 3 as 3.0.
        // Digits only from here on: a decimal number would round a large id.
        $integer = preg_match('/^([+-]?)0*(\d+?)(\.0*)?$/D', $value, $parts) === 1
            ? filter_var($parts[1].$parts[2], FILTER_VALIDATE_INT)
            : false;

        if ($integer === false) {
            throw new \InvalidArgumentException("'{$value}' is not a whole number.");
        }

        return $integer;
    }

    /**
     * Convert string to a decimal number.
     */
    protected function convertDecimal(string $value): float
    {
        if (! is_numeric($value) || ! is_finite((float) $value)) {
            throw new \InvalidArgumentException("'{$value}' is not a number.");
        }

        return (float) $value;
    }

    /**
     * Convert string to boolean.
     */
    protected function convertBoolean(string $value): bool
    {
        $trueValues = ['true', '1', 'yes', 'y', 'on'];
        $falseValues = ['false', '0', 'no', 'n', 'off'];

        $lower = strtolower($value);

        if (in_array($lower, $trueValues)) {
            return true;
        }

        if (in_array($lower, $falseValues)) {
            return false;
        }

        throw new \InvalidArgumentException("'{$value}' is not a valid boolean value.");
    }

    /**
     * Convert string to date.
     */
    protected function convertDate(string $value): ?Carbon
    {
        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Exception $e) {
            throw new \InvalidArgumentException("'{$value}' is not a valid date.");
        }
    }

    /**
     * Convert string to datetime.
     */
    protected function convertDateTime(string $value): ?Carbon
    {
        try {
            return Carbon::parse($value);
        } catch (\Exception $e) {
            throw new \InvalidArgumentException("'{$value}' is not a valid datetime.");
        }
    }

    /**
     * Convert string to JSON/array.
     */
    protected function convertJson(string $value): mixed
    {
        $decoded = json_decode($value, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \InvalidArgumentException("'{$value}' is not valid JSON.");
        }

        return $decoded;
    }

    /**
     * Validate row data.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, array>  $fields
     */
    protected function validateRow(array $data, array $fields): void
    {
        foreach ($fields as $fieldName => $field) {
            if ($field['required'] && ! $field['is_primary'] && ! $field['is_timestamp']) {
                $value = $data[$fieldName] ?? null;
                if ($value === null || $value === '') {
                    throw new \InvalidArgumentException("Required field '{$field['label']}' is missing or empty.");
                }
            }
        }
    }

    /**
     * Upsert a record (update or create).
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $data
     */
    protected function upsertRecord(User $user, string $modelClass, array $data): Model
    {
        $record = $this->findRecord($user, $modelClass, $data);

        if ($record === null) {
            $this->access->checkNew($user, $modelClass, $data);
        } else {
            app(RecordOwnerImportGuard::class)->check($data, $record);
            $this->access->checkMove($user, $record, $data);
        }

        app(LockedTemplateImportGuard::class)->check($modelClass, $data, $record);
        app(SurveyTemplateImportGuard::class)->check($modelClass, $data, $record);
        app(StoredPathImportGuard::class)->check($modelClass, $data, $record);
        $this->checkUniqueColumns($modelClass, $data, $record);

        // Update the record that was checked, not the result of a second lookup.
        if ($record !== null) {
            $record->fill(Arr::except($data, 'id'))->save();
        } else {
            $record = $modelClass::create($data);
            $this->created[(int) $record->getKey()] = true;
        }

        $this->claims[(int) $record->getKey()] = $data['id'] ?? null;

        return $record;
    }

    /**
     * Whether another row of this file has written this record. Only the same id in both rows
     * says that they are the same record.
     */
    private function isOfAnotherRow(Model $record, ?int $rowId): bool
    {
        $recordId = (int) $record->getKey();

        return array_key_exists($recordId, $this->claims)
            && ($rowId === null || $this->claims[$recordId] !== $rowId);
    }

    /**
     * Refuse a value that another record has in a column with a unique index, in words
     * rather than with the error of the database.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $data
     */
    private function checkUniqueColumns(string $modelClass, array $data, ?Model $record): void
    {
        foreach ($this->uniqueColumns as $columns) {
            $values = array_filter(Arr::only($data, $columns), fn (mixed $value): bool => $value !== null);

            // A database allows any number of rows without a value.
            if (count($values) !== count($columns)) {
                continue;
            }

            // A deleted record still has its values.
            $query = $modelClass::withoutGlobalScopes()->where($values);
            $other = ($record === null ? $query : $query->whereKeyNot($record->getKey()))->first();

            if ($other !== null) {
                $names = implode(' and ', $columns);
                $owner = array_key_exists((int) $other->getKey(), $this->claims) ? 'Another row in this file' : 'Another record, possibly a deleted one,';

                throw new \InvalidArgumentException("{$owner} has the same {$names}. Each record needs its own {$names}.");
            }
        }
    }

    /**
     * Find the existing record a row is for, or null when it is for a new one. A record that
     * another row of this file has written is not found, or the row would overwrite that one.
     * Nothing is said about a record that the user may not change.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $data
     *
     * @throws \InvalidArgumentException when the user may not change the record, or the row does not say which one it is for
     */
    protected function findRecord(User $user, string $modelClass, array $data): ?Model
    {
        $id = $data['id'] ?? null;
        $record = $id === null ? null : $modelClass::find($id);
        $key = $this->getNaturalKey($data);
        $idIsTaken = $record !== null && isset($this->created[$id]) && $this->isOfAnotherRow($record, $id);

        if ($idIsTaken) {
            // The other row has no id, and its new record got this one by chance.
            $record = null;
        }

        if ($record !== null) {
            $this->access->checkExisting($user, $record);
        }

        if ($key !== null && $record !== null) {
            // An export keeps spaces around a value, which reading the file removed.
            $hasSameKey = trim((string) $record->getRawOriginal($key)) === (string) $data[$key]
                || $modelClass::whereKey($id)->where($key, $data[$key])->exists();

            if (! $hasSameKey) {
                throw new \InvalidArgumentException("The id in this row belongs to a record with a different {$key}.");
            }
        } elseif ($key !== null) {
            $query = $modelClass::where($key, $data[$key]);
            $parentColumn = RecordOwnerImportGuard::parentColumn($modelClass);

            // Two owners can each have a record of the same name.
            if ($parentColumn !== null && isset($data[$parentColumn])) {
                $query->where($parentColumn, $data[$parentColumn]);
            }

            $matches = $query->get();
            [$ofOtherRows, $free] = $matches->partition(fn (Model $match): bool => $this->isOfAnotherRow($match, $id));

            if ($ofOtherRows->contains(fn (Model $match): bool => $id === null || $this->claims[(int) $match->getKey()] === null)) {
                $this->refuseSameKey($key);
            }

            $free->each(fn (Model $match) => $this->access->checkExisting($user, $match));

            if ($free->isNotEmpty() && $matches->count() > 1) {
                throw new \InvalidArgumentException("More than one record has this {$key}. Add the id column to say which one the row is for.");
            }

            $record = $free->first();
        }

        if ($record !== null && $this->isOfAnotherRow($record, $id)) {
            if ($key !== null && $this->claims[(int) $record->getKey()] === null) {
                $this->refuseSameKey($key);
            }

            throw new \InvalidArgumentException('Another row in this file is already for the record with this id.');
        }

        if ($record === null && $idIsTaken) {
            throw new \InvalidArgumentException('The id in this row was given to a new record of another row in this file. Give every row an id, or none of them.');
        }

        $deleted = $record === null && $id !== null ? $modelClass::withoutGlobalScopes()->whereKey($id)->first() : null;

        if ($deleted !== null) {
            $this->access->checkExisting($user, $deleted);

            throw new \InvalidArgumentException('The id in this row belongs to a deleted record.');
        }

        return $record;
    }

    private function refuseSameKey(string $key): never
    {
        throw new \InvalidArgumentException("Another row in this file has the same {$key}. Add the id column to say which record each row is for.");
    }

    /**
     * Get the column that identifies the row's record besides its id.
     *
     * @param  array<string, mixed>  $data
     */
    protected function getNaturalKey(array $data): ?string
    {
        // Common unique identifiers in priority order
        return Arr::first(['code', 'email', 'name'], fn (string $field): bool => ! in_array($data[$field] ?? null, [null, ''], true));
    }
}

/**
 * Import result tracking class.
 */
class ImportResult
{
    protected array $successes = [];

    protected array $errors = [];

    protected bool $rolledBack = false;

    protected ?string $criticalError = null;

    public function addSuccess(int $rowIndex, int $recordId): void
    {
        $this->successes[$rowIndex] = $recordId;
    }

    public function addError(int $rowIndex, string $message): void
    {
        $this->errors[$rowIndex] = $message;
    }

    public function setRolledBack(bool $rolledBack): void
    {
        $this->rolledBack = $rolledBack;
    }

    public function setCriticalError(string $error): void
    {
        $this->criticalError = $error;
    }

    public function successCount(): int
    {
        return count($this->successes);
    }

    public function errorCount(): int
    {
        return count($this->errors);
    }

    public function totalRows(): int
    {
        return $this->successCount() + $this->errorCount();
    }

    public function hasErrors(): bool
    {
        return $this->errorCount() > 0 || $this->criticalError !== null;
    }

    public function isRolledBack(): bool
    {
        return $this->rolledBack;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }

    public function getSuccesses(): array
    {
        return $this->successes;
    }

    public function getCriticalError(): ?string
    {
        return $this->criticalError;
    }

    public function toArray(): array
    {
        return [
            'success_count' => $this->successCount(),
            'error_count' => $this->errorCount(),
            'total_rows' => $this->totalRows(),
            'rolled_back' => $this->rolledBack,
            'critical_error' => $this->criticalError,
            'errors' => $this->errors,
        ];
    }
}
