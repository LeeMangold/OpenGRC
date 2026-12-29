<?php

namespace App\Console\Commands;

use App\Models\Asset;
use App\Models\Policy;
use App\Services\HtmlAttributes;
use App\Services\RichTextImages;
use App\Services\StoredFileAuthorizer;
use App\Services\StoredPath;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Moves files of internal records from the public disk, where anyone with the
 * address can open them, to the private disk: policy documents, asset images
 * and the images in the rich text columns of RichTextImages::FIELDS.
 *
 * A public file is deleted last, once its private copy is verified and nothing
 * refers to the public one any more, so every step can fail or be interrupted
 * and the next run continues. The Docker entrypoint runs this on every
 * container start and update.sh on every update.
 */
#[AsCommand(name: 'opengrc:secure-files')]
class SecureFiles extends Command
{
    /**
     * Columns that hold a file's path: the folder it moves to, and whether
     * older versions stored it at the disk root.
     *
     * @var list<array{class-string<Model>, string, list<string>, bool}>
     */
    private const PATH_COLUMNS = [
        [Policy::class, 'document_path', StoredPath::POLICY_DOCUMENTS, false],
        [Asset::class, 'image_url', StoredPath::ASSET_IMAGES, true],
    ];

    /** Files left here belong to no other feature, so they move even if no record names them. */
    private const LEFTOVER_FOLDERS = ['policies', 'policy-images', 'control-images'];

    /** Part of the source code, so it stays where it is. */
    private const SHIPPED_FILE = 'irl-template.csv';

    /** Tables whose text is a log or temporary data and does not show a file to anyone. */
    private const IGNORED_TABLES = [
        'activity_log', 'cache', 'cache_locks', 'exports', 'failed_import_rows', 'failed_jobs', 'imports', 'job_batches',
        'jobs', 'migrations', 'notifications', 'oauth_*', 'password_reset_tokens', 'personal_access_tokens', 'pulse_*',
        'sessions', 'sqlite_*', 'telescope_*',
    ];

    /** After this many failed copies in a row the private disk is taken to be unavailable. */
    private const MAX_FAILURES_IN_A_ROW = 5;

    /**
     * @var string
     */
    protected $signature = 'opengrc:secure-files {--dry-run : Only show what would be done}';

    /**
     * @var string
     */
    protected $description = 'Move files of internal records from public to private storage';

    private FilesystemAdapter $public;

    private FilesystemAdapter $private;

    private bool $dryRun = false;

    /** @var array<string, array<string, string>> public path => folder => private path */
    private array $copies = [];

    /** @var array<string, string> public path, or record => what went wrong */
    private array $failures = [];

    /** @var array<string, true> private paths the texts name */
    private array $named = [];

    private int $failuresInARow = 0;

    private int $updated = 0;

    public function handle(): int
    {
        $this->copies = $this->failures = $this->named = [];
        $this->failuresInARow = $this->updated = 0;
        $this->dryRun = (bool) $this->option('dry-run');
        $deleted = 0;

        try {
            $this->public = $this->adapter('public');
            $this->private = $this->adapter(StoredPath::privateDisk());

            $this->eachRecord($this->secureRecord(...));
            $this->copyLeftovers();
            $deleted = $this->deletePublicFiles();
        } catch (Throwable $e) {
            $this->failures['the remaining files'] = $e->getMessage();
        }

        foreach ($this->failures as $subject => $message) {
            $this->error("Not moved: {$subject} ({$message})");
        }

        if ($deleted > 0 || $this->updated > 0) {
            $this->info($this->dryRun
                ? "Would move {$deleted} files to private storage and update {$this->updated} records."
                : "Moved {$deleted} files to private storage and updated {$this->updated} records.");
        }

        return $this->failures === [] ? self::SUCCESS : self::FAILURE;
    }

    private function adapter(string $name): FilesystemAdapter
    {
        $disk = Storage::disk($name);

        if (! $disk instanceof FilesystemAdapter || $name === 'public' && ! $disk instanceof LocalFilesystemAdapter) {
            throw new RuntimeException("the {$name} disk is not supported");
        }

        return $disk;
    }

    // ---------------------------------------------------------------
    // Records
    // ---------------------------------------------------------------

    /**
     * Rich text columns and path columns per record type.
     *
     * @return array<class-string<Model>, list<string>>
     */
    private static function columns(): array
    {
        $columns = array_map(fn (array $field): array => $field[1], RichTextImages::FIELDS);

        foreach (self::PATH_COLUMNS as [$model, $column]) {
            $columns[$model][] = $column;
        }

        return $columns;
    }

    /**
     * Every record that can name a file, deleted ones included. Reads and
     * writes skip the models, so there are no events, casts, log entries or
     * changed timestamps.
     *
     * @param  callable(class-string<Model>, int, array<string, ?string>): mixed  $callback
     */
    private function eachRecord(callable $callback): void
    {
        foreach (self::columns() as $model => $columns) {
            $this->rows($model)
                ->select(['id', ...$columns])
                ->where(function (Builder $query) use ($model, $columns): void {
                    foreach ($columns as $column) {
                        $this->isPathColumn($model, $column)
                            ? $query->orWhereNotNull($column)
                            : $query->orWhere($column, 'like', '%storage/%')->orWhere($column, 'like', '%data-id%')->orWhere($column, 'like', '%/media/%');
                    }
                })
                ->chunkById(100, function ($rows) use ($model, $callback): void {
                    foreach ($rows as $row) {
                        $values = (array) $row;
                        $callback($model, (int) $values['id'], Arr::except($values, 'id'));
                    }
                });
        }
    }

    private function rows(string $model): Builder
    {
        /** @var Model $instance */
        $instance = new $model;

        return $instance->getConnection()->table($instance->getTable());
    }

    private function isPathColumn(string $model, string $column): bool
    {
        return Arr::first(self::PATH_COLUMNS, fn (array $field): bool => $field[0] === $model && $field[1] === $column) !== null;
    }

    /**
     * @param  array<string, ?string>  $old
     */
    private function secureRecord(string $model, int $id, array $old): void
    {
        try {
            // Someone may save the record between reading and writing it.
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                $new = $this->securedValues($model, $old);

                if ($new === $old) {
                    return;
                }

                if ($this->dryRun || $this->replace($model, $id, $old, $new)) {
                    $this->updated++;

                    return;
                }

                $old = (array) $this->rows($model)->where('id', $id)->first(array_keys($old));

                if ($old === []) {
                    return;
                }
            }

            throw new RuntimeException('it is being edited');
        } catch (Throwable $e) {
            $this->failures[class_basename($model).' '.$id] = $e->getMessage();
        }
    }

    /**
     * @param  array<string, ?string>  $old
     * @param  array<string, ?string>  $new
     */
    private function replace(string $model, int $id, array $old, array $new): bool
    {
        $table = fn (): Builder => $this->rows($model)->where('id', $id);

        return $table()->getConnection()->transaction(function () use ($table, $old, $new): bool {
            // Compared here because a database collation may ignore case and accents.
            if ((array) $table()->lockForUpdate()->first(array_keys($old)) !== $old) {
                return false;
            }

            $table()->update(array_diff_assoc($new, $old));

            return true;
        });
    }

    /**
     * @param  array<string, ?string>  $values
     * @return array<string, ?string>
     */
    private function securedValues(string $model, array $values): array
    {
        foreach (self::PATH_COLUMNS as [$owner, $column, $folder, $atRoot]) {
            $path = $owner === $model ? $values[$column] : null;

            if ($path !== null && ($atRoot && ! str_contains($path, '/') || Str::startsWith($path, $folder)) && $this->isPublicFile($path)) {
                $values[$column] = $this->copy($path, $folder[0]) ?? $path;
            }

            if ($owner === $model) {
                $this->named[(string) $values[$column]] = true;
            }
        }

        foreach (RichTextImages::FIELDS[$model][1] ?? [] as $column) {
            if ($values[$column] !== null) {
                $values[$column] = $this->securedHtml($values[$column], RichTextImages::FIELDS[$model][0][0]);
            }
        }

        return $values;
    }

    private function securedHtml(string $html, string $folder): string
    {
        return HtmlAttributes::rewrite($html, function (string $tag, array $attributes) use ($folder): array {
            $changes = [];

            foreach ($this->publicReferences($attributes) as $name => $path) {
                $copy = $this->copy($path, $folder);

                if ($copy !== null) {
                    $changes[$name] = $name === 'data-id' ? $copy : RichTextImages::url($copy);
                }
            }

            $changes += $this->missingLink($tag, [...$attributes, ...$changes]);

            foreach (['src', 'href'] as $name) {
                $this->named[Str::after($changes[$name] ?? $attributes[$name] ?? '', '/media/')] = true;
            }

            return $changes;
        });
    }

    /**
     * Images uploaded to the private disk by older versions were saved without
     * an address, or with a presigned one that has expired.
     *
     * @param  array<string, string>  $attributes
     * @return array<string, string>
     */
    private function missingLink(string $tag, array $attributes): array
    {
        $path = $attributes['data-id'] ?? '';
        $source = $attributes['src'] ?? '';

        return $tag === 'img'
            && ($source === '' || str_contains($source, 'X-Amz-Signature='))
            && RichTextImages::ownerOf($path) !== null
            && $this->private->exists($path) ? ['src' => RichTextImages::url($path)] : [];
    }

    // ---------------------------------------------------------------
    // References
    // ---------------------------------------------------------------

    /**
     * The attributes of a tag that name a file on the public disk.
     *
     * @param  array<string, string>  $attributes
     * @return array<string, string> attribute => public path
     */
    private function publicReferences(array $attributes): array
    {
        $references = [];

        foreach (['src', 'href'] as $name) {
            $references[$name] = $this->publicPathOf($attributes[$name] ?? '');
        }

        // The editor's name for the image. It is the same on both disks, so it only counts if the address isn't private.
        if (! Str::contains($attributes['src'] ?? '', ['/media/', '/app/priv-storage/'])) {
            $id = $attributes['data-id'] ?? '';
            $references['data-id'] = Arr::first([$id, rawurldecode($id)], $this->isPublicFile(...));
        }

        return array_filter($references, is_string(...));
    }

    /**
     * The public file an address points to. The host may be any this
     * installation once had, so only the path counts, if the file exists.
     */
    private function publicPathOf(string $url): ?string
    {
        if (preg_match('~^\s*(?:(?:https?:)?//[^/?#]*)?((?:/|(?![a-z][a-z0-9+.-]*:))[^?#]*)~i', $url, $matches) !== 1) {
            return null;
        }

        $path = Str::start(rtrim($matches[1]), '/');

        for ($at = strpos($path, '/storage/'); $at !== false; $at = strpos($path, '/storage/', $at + 1)) {
            $file = substr($path, $at + strlen('/storage/'));

            foreach ([rawurldecode($file), $file] as $candidate) {
                if ($this->isPublicFile($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Whether the path is a file on the public disk this command may move:
     * at the disk root or in a folder that holds files of internal records.
     */
    private function isPublicFile(string $path): bool
    {
        $folders = array_merge(StoredPath::POLICY_DOCUMENTS, StoredPath::ASSET_IMAGES, ...array_column(RichTextImages::FIELDS, 0));

        return StoredFileAuthorizer::normalizePath($path) !== null
            && ! str_contains('/'.$path, '/.')
            && $path !== self::SHIPPED_FILE
            && (! str_contains($path, '/') || Str::startsWith($path, $folders))
            && $this->public->fileExists($path);
    }

    // ---------------------------------------------------------------
    // Files
    // ---------------------------------------------------------------

    /**
     * The path of the file's private copy in the folder, or null if it could
     * not be made.
     */
    private function copy(string $path, string $folder): ?string
    {
        if (isset($this->copies[$path][$folder])) {
            return $this->copies[$path][$folder];
        }

        if (isset($this->failures[$path])) {
            return null;
        }

        try {
            if ($this->failuresInARow >= self::MAX_FAILURES_IN_A_ROW) {
                throw new RuntimeException('skipped because private storage does not work');
            }

            $hash = $this->hash($this->public, $path);
            $this->failuresInARow++;
            $copy = Arr::first(
                self::privatePaths($path, $folder, $hash),
                fn (string $candidate): bool => ! $this->private->exists($candidate) || $this->isSameFile($path, $candidate),
            ) ?? throw new RuntimeException('other files already have its name');

            if (! $this->dryRun && ! $this->private->exists($copy)) {
                $this->write($path, $copy);
            }

            $this->failuresInARow = 0;

            return $this->copies[$path][$folder] = $copy;
        } catch (Throwable $e) {
            $this->failures[$path] = $e->getMessage();

            return null;
        }
    }

    /**
     * The names a public file can get in a private folder, best first. They
     * depend only on the file, so a later run finds the same ones.
     *
     * @return list<string>
     */
    private static function privatePaths(string $path, string $folder, string $hash): array
    {
        $name = Str::startsWith($path, $folder) ? substr($path, strlen($folder)) : basename($path);
        $extension = preg_replace('/[^A-Za-z0-9]+/', '', pathinfo($name, PATHINFO_EXTENSION));
        $stem = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo($name, PATHINFO_FILENAME)), '-');
        $unique = $folder.($stem === '' ? '' : Str::limit($stem, 60, '').'-').substr($hash, 0, 16).($extension === '' ? '' : '.'.$extension);

        // Other names would need encoding in an address.
        return preg_match('~^[A-Za-z0-9][A-Za-z0-9._/-]*$~', $name) === 1 ? [$folder.$name, $unique] : [$unique];
    }

    private function write(string $path, string $copy): void
    {
        $stream = $this->public->readStream($path) ?? throw new RuntimeException('it could not be read');

        try {
            $webServer = $this->private instanceof LocalFilesystemAdapter ? $this->prepareFolder(dirname($this->private->path($copy))) : null;

            if (! $this->private->writeStream($copy, $stream, ['visibility' => 'private'])) {
                throw new RuntimeException('it could not be copied to private storage');
            }

            if (! $this->isSameFile($path, $copy, fresh: true)) {
                throw new RuntimeException('its private copy is not complete');
            }

            if ($webServer !== null) {
                $this->share($this->private->path($copy), $webServer, 0666);
            }
        } catch (Throwable $e) {
            rescue(fn () => $this->private->delete($copy), report: false);

            throw $e;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Create the folder with the access its parent has. This command may run
     * as another account than the web server, which must be able to read the
     * files, and Laravel would make them readable for this account only.
     *
     * @return array<int|string, int> stat of the folder
     */
    private function prepareFolder(string $folder): array
    {
        if (! is_dir($folder)) {
            $parent = $this->prepareFolder(dirname($folder));

            if (! @mkdir($folder) && ! is_dir($folder)) {
                throw new RuntimeException("the folder {$folder} could not be created");
            }

            $this->share($folder, $parent, 07777);
        }

        clearstatcache(true, $folder);

        return stat($folder) ?: throw new RuntimeException("the folder {$folder} could not be read");
    }

    /**
     * @param  array<int|string, int>  $like  stat of the folder the path is in
     */
    private function share(string $path, array $like, int $mask): void
    {
        // Only root may change the owner.
        @chown($path, $like['uid']);
        @chgrp($path, $like['gid']);
        @chmod($path, $like['mode'] & $mask);
        clearstatcache(true, $path);

        // The web server may be the folder's owner or in its group, so both must be able to read.
        $sameGroup = filegroup($path) === $like['gid'];
        $groupReads = ($like['mode'] & 0040) !== 0;
        $isShared = ($like['mode'] & 0004) !== 0
            || ($sameGroup || ! $groupReads)
            && (fileowner($path) === $like['uid'] || $sameGroup && $groupReads && self::isInGroup($like['uid'], $like['gid']));

        if (! $isShared || (fileperms($path) & 0777 & $mask) !== ($like['mode'] & 0777 & $mask)) {
            throw new RuntimeException("the web server could not be given access to it; run this command as root or as the web server's account");
        }
    }

    private static function isInGroup(int $user, int $group): bool
    {
        $account = function_exists('posix_getpwuid') ? posix_getpwuid($user) : false;

        return $account !== false
            && ($account['gid'] === $group || in_array($account['name'], posix_getgrgid($group)['members'] ?? [], true));
    }

    private function isSameFile(string $path, string $copy, bool $fresh = false): bool
    {
        if ($this->public->size($path) !== $this->private->size($copy)) {
            return false;
        }

        // Reading back a file just sent to a cloud disk is slow, and its client verifies the upload.
        return $fresh && ! $this->private instanceof LocalFilesystemAdapter
            || $this->hash($this->public, $path) === $this->hash($this->private, $copy);
    }

    private function hash(FilesystemAdapter $disk, string $path): string
    {
        $stream = $disk->readStream($path) ?? throw new RuntimeException('it could not be read');
        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);
        fclose($stream);

        return hash_final($hash);
    }

    /**
     * Files no text names, and files an interrupted run copied but did not
     * delete.
     */
    private function copyLeftovers(): void
    {
        foreach (self::LEFTOVER_FOLDERS as $folder) {
            foreach ($this->public->allFiles($folder) as $path) {
                if (! isset($this->copies[$path]) && $this->isPublicFile($path)) {
                    $this->copy($path, $folder.'/');
                }
            }
        }

        $folders = array_merge(StoredPath::ASSET_IMAGES, ...array_column(RichTextImages::FIELDS, 0));

        foreach (array_merge($this->public->files(), ...array_map(fn (string $folder): array => $this->public->allFiles($folder), $folders)) as $path) {
            if (isset($this->copies[$path]) || isset($this->failures[$path]) || ! $this->isPublicFile($path)) {
                continue;
            }

            // Not one this command knows if it can't be read.
            $hash = rescue(fn (): string => $this->hash($this->public, $path), report: false);

            foreach ($hash === null ? [] : $folders as $folder) {
                foreach (self::privatePaths($path, $folder, $hash) as $copy) {
                    if (isset($this->named[$copy]) && $this->private->exists($copy) && $this->isSameFile($path, $copy)) {
                        $this->copies[$path][$folder] = $copy;
                    }
                }
            }
        }
    }

    /**
     * @return int how many were deleted, or would be
     */
    private function deletePublicFiles(): int
    {
        $paths = array_values(array_diff(array_keys($this->copies), array_keys($this->failures)));

        if ($paths === []) {
            return 0;
        }

        $inUse = $this->otherReferences($paths) + ($this->dryRun ? [] : $this->remainingReferences());
        $deleted = 0;

        foreach ($paths as $path) {
            if (isset($inUse[$path])) {
                $this->warn("Still public: {$path}, because {$inUse[$path]} uses it. A private copy was made for internal records.");

                continue;
            }

            if ($this->dryRun) {
                $this->line("Would move {$path} to ".implode(', ', $this->copies[$path]));
            } elseif (! $this->public->delete($path) || $this->public->exists($path)) {
                $this->failures[$path] = 'it was copied, but the public file could not be deleted';

                continue;
            }

            $deleted++;
        }

        return $deleted;
    }

    /**
     * Public files that records of this command still name, because an update
     * failed or a record was saved since it was read.
     *
     * @return array<string, string> public path => where it is named
     */
    private function remainingReferences(): array
    {
        $references = [];

        $this->eachRecord(function (string $model, int $id, array $values) use (&$references): void {
            foreach (self::PATH_COLUMNS as [$owner, $column, $folder]) {
                $path = $owner === $model ? (string) $values[$column] : '';

                // A policy document keeps its path, so its record needs no change.
                if (isset($this->copies[$path][$folder[0]]) && $this->copies[$path][$folder[0]] !== $path) {
                    $references[$path] = class_basename($model).' '.$id;
                }
            }

            foreach (RichTextImages::FIELDS[$model][1] ?? [] as $column) {
                HtmlAttributes::rewrite((string) $values[$column], function (string $tag, array $attributes) use ($model, $id, &$references): array {
                    foreach ($this->publicReferences($attributes) as $path) {
                        $references[$path] = class_basename($model).' '.$id;
                    }

                    return [];
                });
            }
        });

        return $references;
    }

    /**
     * Which of the files are named anywhere else, such as a Trust Center block,
     * an email template or a survey. Looks at every text column, so that it
     * does not depend on a list of features.
     *
     * @param  list<string>  $paths
     * @return array<string, string> public path => where it is named
     */
    private function otherReferences(array $paths): array
    {
        $own = [];

        foreach (self::columns() as $model => $columns) {
            $own[(new $model)->getTable()] = $columns;
        }

        $references = [];

        foreach (Schema::getTables(Schema::getCurrentSchemaName()) as ['name' => $table]) {
            if (Str::is(self::IGNORED_TABLES, $table)) {
                continue;
            }

            foreach (Schema::getColumns($table) as ['name' => $column, 'type_name' => $type]) {
                if (in_array($column, $own[$table] ?? [], true) || ! Str::contains($type, ['char', 'text', 'json'], ignoreCase: true)) {
                    continue;
                }

                // Uploads other records name by path are on the private disk, but the Trust Center shows the report logo from the public one.
                $isPath = $table === 'settings';

                // Slashes are escaped in JSON; "_" matches the backslash.
                DB::table($table)->select($column)->whereNotNull($column)
                    ->unless($isPath, fn (Builder $query) => $query->where(fn (Builder $query) => $query->where($column, 'like', '%storage/%')->orWhere($column, 'like', '%storage_/%')))
                    ->cursor()
                    ->each(function (object $row) use ($column, $table, $isPath, $paths, &$references): void {
                        $value = str_replace('\/', '/', (string) $row->{$column});
                        $text = $value.' '.rawurldecode(html_entity_decode($value, ENT_QUOTES | ENT_HTML5));

                        foreach ($paths as $path) {
                            if (str_contains($text, 'storage/'.$path) || $isPath && ($value === $path || str_contains($value, '"'.$path.'"'))) {
                                $references[$path] ??= "{$table}.{$column}";
                            }
                        }
                    });
            }
        }

        return $references;
    }
}
