<?php

namespace App\Services;

use RuntimeException;

/**
 * Creates files that hold secrets, such as .env and the SQLite database.
 */
final class PrivateFile
{
    /**
     * Create a file that other accounts can't read at any moment, whatever the umask is.
     *
     * @throws RuntimeException If the file exists already or can't be created.
     */
    public static function create(string $path, string $contents = ''): void
    {
        $umask = umask(0077);

        try {
            $handle = @fopen($path, 'xb');
        } finally {
            umask($umask);
        }

        if ($handle === false) {
            throw new RuntimeException("The file {$path} could not be created.");
        }

        $written = fwrite($handle, $contents);
        fclose($handle);

        if ($written !== strlen($contents)) {
            unlink($path);

            throw new RuntimeException("The file {$path} could not be written.");
        }

        self::handOver($path);
    }

    /**
     * Take all access to an existing file from other accounts.
     */
    public static function close(string $path): void
    {
        $permissions = fileperms($path) & 0777;

        if (($permissions & 0007) !== 0) {
            // Fails for a file of another account. The set_permissions script reports those.
            @chmod($path, $permissions & ~0007);
        }
    }

    /**
     * Give the web server the access it has to the directory.
     */
    private static function handOver(string $path): void
    {
        $directory = dirname($path);
        $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

        if ($isRoot) {
            lchgrp($path, (int) filegroup($directory));
        }

        // The modes the set_permissions script gives directories along with the web server's group.
        if (in_array(fileperms($directory) & 07777, [02750, 02770], true)) {
            chmod($path, 0660);
        }

        if ($isRoot) {
            lchown($path, (int) fileowner($directory));
        }
    }
}
