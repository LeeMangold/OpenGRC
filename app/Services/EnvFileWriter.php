<?php

namespace App\Services;

use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

/**
 * The only place that writes to the environment file.
 *
 * Anything in that file is configuration the framework trusts, so a value must
 * never be able to end its own line and start another variable. Values are read
 * back by vlucas/phpdotenv exactly as they were passed in.
 *
 * The file is rewritten in place under an exclusive lock rather than replaced by
 * rename: a rename fails on a bind-mounted file and in a directory the web server
 * can't write to, and it would change the file's owner and permissions.
 */
final class EnvFileWriter
{
    public const KEY_PATTERN = '/\A[A-Z][A-Z0-9_]*\z/';

    /** Valid UTF-8 without control characters or Unicode line and paragraph separators. */
    public const VALUE_PATTERN = '/\A[^\p{Cc}\p{Zl}\p{Zp}]*\z/u';

    /** Values that mean the same with or without quotes. */
    private const PLAIN_VALUE_PATTERN = '/\A[A-Za-z0-9_.:\/+=,@%-]*\z/';

    public function __construct(private readonly string $path) {}

    /**
     * A writer for the environment file the application loads.
     */
    public static function forApplication(): self
    {
        return new self(app()->environmentFilePath());
    }

    /**
     * Set the given variables, leaving every other line as it is.
     *
     * @param  array<string, mixed>  $values
     * @param  bool  $createMissing  Append variables the file doesn't have yet; otherwise they are skipped.
     *
     * @throws InvalidArgumentException If a name or value can't be stored safely. Nothing is written.
     * @throws RuntimeException If the file can't be read or written.
     */
    public function write(#[SensitiveParameter] array $values, bool $createMissing = true): void
    {
        $assignments = [];

        foreach ($values as $key => $value) {
            $assignments[$key] = $this->assignment((string) $key, $value);
        }

        $handle = @fopen($this->path, 'r+b');

        if ($handle === false) {
            throw new RuntimeException('The environment file does not exist or is not writable.');
        }

        try {
            if (! flock($handle, LOCK_EX)) {
                throw new RuntimeException('The environment file could not be locked.');
            }

            $original = stream_get_contents($handle);

            if ($original === false) {
                throw new RuntimeException('The environment file could not be read.');
            }

            if (! $this->overwrite($handle, $this->replace($original, $assignments, $createMissing))) {
                $this->overwrite($handle, $original);

                throw new RuntimeException('The environment file could not be written.');
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Build the "KEY=value" line for a variable. Messages name the variable, never its value.
     */
    private function assignment(string $key, #[SensitiveParameter] mixed $value): string
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException('Invalid environment variable name.');
        }

        if ($value !== null && ! is_scalar($value)) {
            throw new InvalidArgumentException("The value for {$key} must be a string.");
        }

        $value = (string) $value;

        if (preg_match(self::VALUE_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException("The value for {$key} contains line breaks or other control characters.");
        }

        if (preg_match(self::PLAIN_VALUE_PATTERN, $value) === 1) {
            return "{$key}={$value}";
        }

        return $key.'="'.addcslashes($value, '\\"$').'"';
    }

    /**
     * @param  array<string, string>  $assignments
     */
    private function replace(#[SensitiveParameter] string $contents, #[SensitiveParameter] array $assignments, bool $createMissing): string
    {
        // Even entries are lines, odd entries are the line endings that follow them.
        $parts = preg_split('/(\r\n|\n|\r)/', $contents, -1, PREG_SPLIT_DELIM_CAPTURE);
        $missing = $assignments;
        $result = '';

        for ($i = 0; $i < count($parts); $i += 2) {
            $last = $this->lastLineOfEntry($parts, $i);
            // Dotenv also reads "export KEY=" and spaces around the name.
            $key = preg_match('/\A\s*(?:export\s+)?([A-Z][A-Z0-9_]*)\s*=/', $parts[$i], $matches) === 1 ? $matches[1] : null;

            if ($key !== null && isset($assignments[$key])) {
                // Every duplicate gets the new value, so it doesn't matter which one wins.
                $result .= $assignments[$key];
                unset($missing[$key]);
            } else {
                $result .= implode('', array_slice($parts, $i, $last - $i + 1));
            }

            $result .= $parts[$last + 1] ?? '';
            $i = $last;
        }

        if (! $createMissing || $missing === []) {
            return $result;
        }

        if ($result !== '' && ! str_ends_with($result, "\n")) {
            $result .= "\n";
        }

        return $result.implode("\n", $missing)."\n";
    }

    /**
     * Find where the entry starting at the given line ends. A double-quoted value may span
     * several lines; this follows the rules of Dotenv\Parser\Lines. A quote that is never
     * closed doesn't claim the rest of the file.
     *
     * @param  array<int, string>  $parts
     */
    private function lastLineOfEntry(#[SensitiveParameter] array $parts, int $start): int
    {
        $line = $parts[$start];
        $quote = strpos($line, '="');
        $comment = strpos($line, '#');

        if ($quote === false || ($comment !== false && $comment < $quote) || $this->countQuotes($line) > 1) {
            return $start;
        }

        for ($i = $start + 2; $i < count($parts); $i += 2) {
            if ($this->countQuotes($parts[$i]) > 0) {
                return $i;
            }
        }

        return $start;
    }

    private function countQuotes(#[SensitiveParameter] string $line): int
    {
        return (int) preg_match_all('/(?<!\\\\)"/', str_replace('\\\\', '', $line));
    }

    /**
     * @param  resource  $handle
     */
    private function overwrite($handle, #[SensitiveParameter] string $contents): bool
    {
        return rewind($handle)
            && fwrite($handle, $contents) === strlen($contents)
            && ftruncate($handle, strlen($contents))
            && fflush($handle);
    }
}
