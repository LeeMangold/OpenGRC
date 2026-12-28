<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Decides whether an import may write a stored file path to a record.
 *
 * Whoever may read a record may read the file it names, so a path is accepted
 * only when the record already has it, or when it is in the record type's own
 * upload folder and no other record names it.
 */
class StoredPathImportGuard
{
    public function __construct(private StoredFileAuthorizer $files) {}

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $data  the values to write, by column
     * @param  Model|null  $record  the record they are written to, null for a new one
     *
     * @throws InvalidArgumentException when a path is refused
     */
    public function check(string $modelClass, array $data, ?Model $record): void
    {
        foreach (StoredPath::columns(array_keys($data)) as $column) {
            $current = $this->paths($record?->getAttribute($column));

            foreach ($this->paths($data[$column]) as $path) {
                $this->checkPath($column, $path, $current, $modelClass, $record);
            }
        }
    }

    /**
     * @param  list<mixed>  $current
     * @param  class-string<Model>  $modelClass
     */
    private function checkPath(string $column, mixed $path, array $current, string $modelClass, ?Model $record): void
    {
        if (! is_string($path)) {
            throw new InvalidArgumentException("The {$column} column must hold a file path.");
        }

        if (in_array($path, $current, true)) {
            return;
        }

        if (Str::startsWith($path, ['exports/', 'audit_reports/'])) {
            throw new InvalidArgumentException("The file '{$path}' in {$column} is an audit export or report, which cannot be imported.");
        }

        if (! StoredPath::isUploadFor($modelClass, $path)) {
            throw new InvalidArgumentException("The file '{$path}' in {$column} is not in the upload folder for this type of record.");
        }

        if ($this->files->isNamedByAnotherRecord($path, $record)) {
            throw new InvalidArgumentException("The file '{$path}' in {$column} already belongs to another record.");
        }
    }

    /**
     * The paths in a column. A logo is a string, a list, or a map that holds
     * the path as its key or its value.
     *
     * @return list<mixed>
     */
    private function paths(mixed $value): array
    {
        $values = Arr::wrap($value);

        return [...array_values($values), ...array_filter(array_keys($values), is_string(...))];
    }
}
