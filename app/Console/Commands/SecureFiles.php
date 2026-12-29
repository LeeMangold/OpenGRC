<?php

namespace App\Console\Commands;

use App\Models\Asset;
use App\Models\Policy;
use App\Services\HtmlAttributes;
use App\Services\RichTextImages;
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
 * container start and update.sh on every update, so two runs may overlap.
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

    /** @var array<string, string> public path => hash of the content that was copied */
    private array $hashes = [];

    /** @var array<string, true> public paths that stay because a record may mean the private file of the same name */
    private array $unclear = [];

    /** @var array<string, string> public path, or record => what went wrong */
    private array $failures = [];

    /** @var array<string, true> private paths the texts name */
    private array $named = [];

    private int $failuresInARow = 0;

    private int $updated = 0;

    public function handle(): int
    {
        $this->copies = $this->hashes = $this->unclear = $this->failures = $this->named = [];
        $this->failuresInARow = $this->updated = 0;
        $this->dryRun = (bool) $this->option('dry-run');
        $deleted = 0;

        try {
            $this->public = $this->adapter('public');
            $this->private = $this->adapter(StoredPath::privateDisk());

            if ($this->isSameStorage()) {
                $this->error('Nothing was moved: the storage driver "'.StoredPath::privateDisk().'" keeps its files in the public storage folder, in a folder inside it or in one that contains it. Choose another storage driver, then run this command again.');

                return self::FAILURE;
            }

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

    /**
     * Whether a file could be its own private copy.
     */
    private function isSameStorage(): bool
    {
        if (! $this->private instanceof LocalFilesystemAdapter) {
            return false;
        }

        $public = self::realPath($this->public->path(''));
        $private = self::realPath($this->private->path(''));

        return str_starts_with($public, $private) || str_starts_with($private, $public);
    }

    /**
     * The folder with its links resolved, also if it does not exist yet.
     */
    private static function realPath(string $folder): string
    {
        $folder = rtrim($folder, '/');
        $real = realpath($folder);

        return match (true) {
            $real !== false => rtrim($real, '/').'/',
            $folder === '' || dirname($folder) === $folder => $folder.'/',
            default => self::realPath(dirname($folder)).basename($folder).'/',
        };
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
     * @param  bool  $anyText  also records whose text has no address this command knows how to read
     */
    private function eachRecord(callable $callback, bool $anyText = false): void
    {
        foreach (self::columns() as $model => $columns) {
            $this->rows($model)
                ->select(['id', ...$columns])
                ->where(function (Builder $query) use ($model, $columns, $anyText): void {
                    foreach ($columns as $column) {
                        $anyText || $this->isPathColumn($model, $column)
                            ? $query->orWhereNotNull($column)
                            : $query->orWhere($column, 'like', '%storage%')->orWhere($column, 'like', '%data-id%')->orWhere($column, 'like', '%/media/%');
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
                $new = $this->securedValues($model, $id, $old);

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
    private function securedValues(string $model, int $id, array $values): array
    {
        foreach (self::PATH_COLUMNS as [$owner, $column, $folder, $atRoot]) {
            $path = $owner === $model ? $values[$column] : null;

            if ($path !== null && ($atRoot && ! str_contains($path, '/') || Str::startsWith($path, $folder)) && $this->isPublicFile($path)) {
                $values[$column] = $this->copy($path, $folder[0], isFromColumn: true) ?? $path;

                if (isset($this->unclear[$path])) {
                    $this->failures[class_basename($model).' '.$id] = "public and private storage have different files at {$path} and it may mean either; delete or rename the wrong one";
                }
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
     * The public file an address points to, if it exists.
     */
    private function publicPathOf(string $url): ?string
    {
        return Arr::first(StoredPath::publicPathsIn($url), $this->isPublicFile(...));
    }

    /**
     * Whether the path is a file on the public disk this command may move.
     */
    private function isPublicFile(string $path): bool
    {
        return StoredPath::wasPublic($path) && $path !== self::SHIPPED_FILE && $this->public->fileExists($path);
    }

    // ---------------------------------------------------------------
    // Files
    // ---------------------------------------------------------------

    /**
     * The path of the file's private copy in the folder, or null if it could
     * not be made.
     *
     * @param  bool  $isFromColumn  the path is from a column that names a file on either disk
     */
    private function copy(string $path, string $folder, bool $isFromColumn = false): ?string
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

            if ($isFromColumn && $this->private->exists($path) && $this->hash($this->private, $path) !== $hash) {
                $this->failuresInARow = 0;
                $this->unclear[$path] = true;

                return null;
            }

            $names = StoredPath::privateNames($path, $folder, $hash);

            // Two runs could give files from two folders the same name at once, and cloud disks overwrite.
            if (! $this->private instanceof LocalFilesystemAdapter && ! str_starts_with($path, $folder)) {
                $names = array_slice($names, -1);
            }

            $copy = Arr::first($names, fn (string $candidate): bool => $this->store($path, $candidate, $hash))
                ?? throw new RuntimeException('other files already have its name');
            $this->failuresInARow = 0;
            $this->hashes[$path] = $hash;

            return $this->copies[$path][$folder] = $copy;
        } catch (Throwable $e) {
            if (! $this->public->fileExists($path)) {
                // Another run has moved it since. That run updates the records first.
                $this->failuresInARow = 0;

                return null;
            }

            $this->failures[$path] = $e->getMessage();

            return null;
        }
    }

    /**
     * Make sure the private file is a copy of the public one.
     *
     * @return bool false if it is another file
     */
    private function store(string $path, string $copy, string $hash): bool
    {
        if (! $this->private->exists($copy) && ($this->dryRun || $this->write($path, $copy, $hash))) {
            return true;
        }

        if ($this->hash($this->private, $copy) !== $hash) {
            return false;
        }

        if (! $this->dryRun) {
            $this->giveAccess($copy);
        }

        return true;
    }

    /**
     * Copy to a name only this run uses, and give the copy its final name when
     * it is complete.
     *
     * @return bool false if another run was faster
     */
    private function write(string $path, string $copy, string $hash): bool
    {
        // The extension decides the content type on cloud disks.
        $extension = pathinfo($copy, PATHINFO_EXTENSION);
        $staging = dirname($copy).'/'.StoredPath::STAGING_PREFIX.Str::random(20).($extension === '' ? '' : '.'.$extension);
        $stream = $this->public->readStream($path) ?? throw new RuntimeException('it could not be read');

        try {
            if ($this->private instanceof LocalFilesystemAdapter) {
                $this->prepareFolder(dirname($this->private->path($copy)));
            }

            if (! $this->private->writeStream($staging, $stream, ['visibility' => 'private'])) {
                throw new RuntimeException('it could not be copied to private storage');
            }

            if ($this->hash($this->private, $staging) !== $hash) {
                throw new RuntimeException('its private copy is not complete');
            }

            $this->giveAccess($staging);

            return $this->publish($staging, $copy);
        } finally {
            rescue(fn () => $this->private->delete($staging), report: false);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Give the finished copy its final name, unless a file has it.
     */
    private function publish(string $staging, string $copy): bool
    {
        if ($this->private instanceof LocalFilesystemAdapter) {
            [$from, $to] = [$this->private->path($staging), $this->private->path($copy)];

            // Unlike a rename, a link never replaces a file. Not every file system has links.
            return @link($from, $to) || ! file_exists($to) && (@rename($from, $to) || throw new RuntimeException('its private copy could not be renamed'));
        }

        if ($this->private->exists($copy)) {
            return false;
        }

        // With a visibility, because the disk would otherwise ask for the file's access list.
        $this->private->getDriver()->move($staging, $copy, ['visibility' => 'private']);

        return true;
    }

    /**
     * Let the web server read a private copy (see prepareFolder()).
     */
    private function giveAccess(string $copy): void
    {
        if (! $this->private instanceof LocalFilesystemAdapter) {
            return;
        }

        $file = $this->private->path($copy);
        $folder = $this->prepareFolder(dirname($file));

        if (! self::isReadableLike($file, $folder)) {
            $this->share($file, $folder, 0666);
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

        if (! self::isReadableLike($path, $like) || (fileperms($path) & 0777 & $mask) !== ($like['mode'] & 0777 & $mask)) {
            throw new RuntimeException("the web server could not be given access to it; run this command as root or as the web server's account");
        }
    }

    /**
     * Whether everyone who can open the folder can read the path. The web
     * server may be the folder's owner or in its group.
     *
     * @param  array<int|string, int>  $folder  stat of the folder the path is in
     */
    private static function isReadableLike(string $path, array $folder): bool
    {
        clearstatcache(true, $path);
        $mode = fileperms($path);
        $owner = fileowner($path);
        $group = filegroup($path);

        $ownerReads = $folder['uid'] === 0 || ($mode & match (true) {
            $owner === $folder['uid'] => 0400,
            self::isInGroup($folder['uid'], $group) => 0040,
            default => 0004,
        }) !== 0;
        $groupReads = ($folder['mode'] & 0040) === 0 || ($mode & ($group === $folder['gid'] ? 0040 : 0004)) !== 0;
        $othersRead = ($folder['mode'] & 0004) === 0 || ($mode & 0004) !== 0;

        return $ownerReads && $groupReads && $othersRead;
    }

    private static function isInGroup(int $user, int $group): bool
    {
        $account = function_exists('posix_getpwuid') ? posix_getpwuid($user) : false;

        return $account !== false
            && ($account['gid'] === $group || in_array($account['name'], posix_getgrgid($group)['members'] ?? [], true));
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
                if (! isset($this->copies[$path]) && ! isset($this->unclear[$path]) && $this->isPublicFile($path)) {
                    $this->copy($path, $folder.'/');
                }
            }
        }

        $folders = array_merge(StoredPath::ASSET_IMAGES, ...array_column(RichTextImages::FIELDS, 0));

        foreach (array_merge($this->public->files(), ...array_map(fn (string $folder): array => $this->public->allFiles($folder), $folders)) as $path) {
            if (isset($this->copies[$path]) || isset($this->failures[$path]) || isset($this->unclear[$path]) || ! $this->isPublicFile($path)) {
                continue;
            }

            // Not one this command knows if it can't be read.
            $hash = rescue(fn (): string => $this->hash($this->public, $path), report: false);

            foreach ($hash === null ? [] : $folders as $folder) {
                foreach (StoredPath::privateNames($path, $folder, $hash) as $copy) {
                    if (isset($this->named[$copy]) && $this->private->exists($copy) && $this->hash($this->private, $copy) === $hash) {
                        $this->copies[$path][$folder] = $copy;
                        $this->hashes[$path] = $hash;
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
        $paths = array_values(array_diff(array_keys($this->copies), array_keys($this->failures), array_keys($this->unclear)));
        $others = $this->unhandledRootFiles();

        if ($paths === [] && $others === []) {
            return 0;
        }

        $inUse = $this->otherReferences([...$paths, ...$others]) + $this->remainingReferences([...$paths, ...$others]);
        $deleted = 0;

        foreach ($paths as $path) {
            if (isset($inUse[$path])) {
                $this->warn("Still public: {$path}, because {$inUse[$path]} uses it. A private copy was made for internal records.");

                continue;
            }

            if ($this->dryRun) {
                $this->line("Would move {$path} to ".implode(', ', $this->copies[$path]));
                $deleted++;

                continue;
            }

            try {
                $deleted += $this->deletePublicFile($path) ? 1 : 0;
            } catch (Throwable $e) {
                $this->failures[$path] = $e->getMessage();
            }
        }

        $unused = count(array_diff($others, array_keys($inUse)));

        if ($unused > 0) {
            $this->line("Files directly in storage/app/public that no record uses: {$unused}. Anyone with the address can open them. Check that folder and delete what should not be there.");
        }

        return $deleted;
    }

    /**
     * @return bool false if another run has deleted it
     */
    private function deletePublicFile(string $path): bool
    {
        $hash = rescue(fn (): string => $this->hash($this->public, $path), report: false);
        $exists = $this->public->fileExists($path);

        // Time has passed since the copy was made, and it will be the only one.
        foreach ($this->copies[$path] as $copy) {
            if ($this->private instanceof LocalFilesystemAdapter && ($file = realpath($this->private->path($copy))) !== false && $file === realpath($this->public->path($path))) {
                throw new RuntimeException('its private folder is a link to public storage; replace the link with a folder');
            }

            if (! $this->private->exists($copy) || $this->hash($this->private, $copy) !== ($exists ? $hash : $this->hashes[$path])) {
                throw new RuntimeException("its private copy {$copy} is missing or different");
            }

            $this->giveAccess($copy);
        }

        if ($exists && (! $this->public->delete($path) || $this->public->exists($path))) {
            throw new RuntimeException('it was copied, but the public file could not be deleted');
        }

        return $exists;
    }

    /**
     * Files at the root of the public disk this run has not dealt with, such as
     * old imports and images of assets that were deleted for good. Nothing
     * tells whether they are internal, so they are only counted.
     *
     * @return list<string>
     */
    private function unhandledRootFiles(): array
    {
        return array_values(array_filter($this->public->files(), fn (string $path): bool => $path !== self::SHIPPED_FILE
            && ! str_starts_with($path, '.')
            && ! isset($this->copies[$path])
            && ! isset($this->failures[$path])
            && ! isset($this->unclear[$path])));
    }

    /**
     * Public files that records of this command still name, because an update
     * failed, a record was saved since it was read or its text names the file
     * where securedHtml() does not look, such as in a srcset.
     *
     * @param  list<string>  $paths
     * @return array<string, string> public path => where it is named
     */
    private function remainingReferences(array $paths): array
    {
        $references = [];

        $this->eachRecord(function (string $model, int $id, array $values) use ($paths, &$references): void {
            if ($this->dryRun) {
                $values = $this->securedValues($model, $id, $values);
            }

            foreach (self::PATH_COLUMNS as [$owner, $column, $folder]) {
                $path = $owner === $model ? (string) $values[$column] : '';

                // A policy document keeps its path, so its record needs no change.
                if (isset($this->copies[$path][$folder[0]]) && $this->copies[$path][$folder[0]] !== $path) {
                    $references[$path] = class_basename($model).' '.$id;
                }
            }

            foreach (RichTextImages::FIELDS[$model][1] ?? [] as $column) {
                foreach (self::pathsNamedIn((string) $values[$column], $paths) as $path) {
                    $references[$path] = class_basename($model).' '.$id;
                }

                HtmlAttributes::rewrite((string) $values[$column], function (string $tag, array $attributes) use ($model, $id, &$references): array {
                    foreach ($this->publicReferences($attributes) as $path) {
                        $references[$path] = class_basename($model).' '.$id;
                    }

                    return [];
                });
            }
        }, anyText: true);

        return $references;
    }

    /**
     * The paths whose public address is anywhere in the text, however it is
     * encoded.
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    private static function pathsNamedIn(string $text, array $paths): array
    {
        $texts = [$text];

        // A few layers, such as a style in an attribute or HTML in JSON.
        for ($layer = 1; $layer <= 3; $layer++) {
            $text = str_replace('\/', '/', $text);
            $texts[] = $text;
            $texts[] = $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
            $texts[] = $text = rawurldecode($text);
        }

        // The private route's name ends like the public one.
        $all = str_replace('/priv-storage/', '/', implode("\n", array_unique($texts)));

        return str_contains($all, 'storage/') ? array_values(array_filter($paths, fn (string $path): bool => str_contains($all, 'storage/'.$path))) : [];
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

                DB::table($table)->select($column)->whereNotNull($column)
                    ->unless($isPath, fn (Builder $query) => $query->where($column, 'like', '%storage%'))
                    ->cursor()
                    ->each(function (object $row) use ($column, $table, $isPath, $paths, &$references): void {
                        $value = str_replace('\/', '/', (string) $row->{$column});
                        $named = self::pathsNamedIn($value, $paths);

                        if ($isPath) {
                            array_push($named, ...array_filter($paths, fn (string $path): bool => $value === $path || str_contains($value, '"'.$path.'"')));
                        }

                        foreach ($named as $path) {
                            $references[$path] ??= "{$table}.{$column}";
                        }
                    });
            }
        }

        return $references;
    }
}
