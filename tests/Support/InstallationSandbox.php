<?php

namespace Tests\Support;

use FilesystemIterator;
use Illuminate\Filesystem\Filesystem;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Process\Process;

/**
 * A throwaway copy of the application, for testing scripts that change files and permissions.
 *
 * Commands run with a sudo that always refuses and an npm that does nothing, and with none of
 * the environment variables that PHPUnit sets.
 */
final class InstallationSandbox
{
    public readonly string $path;

    public string $output = '';

    private readonly string $bin;

    private readonly string $root;

    public function __construct()
    {
        $this->root = sys_get_temp_dir().'/opengrc-sandbox-'.bin2hex(random_bytes(6));
        $this->path = $this->root.'/site';
        $this->bin = $this->root.'/bin';

        mkdir($this->root, 0700);
        mkdir($this->path, 0755);
        chmod($this->path, 0755);
        mkdir($this->bin);

        $this->stub('sudo', 'exit 1');
        $this->stub('npm', 'exit 0');
    }

    /**
     * Copy what the artisan commands need. The dependencies are linked: set_permissions leaves
     * whatever a link points to alone. Of the database directory only the code is copied, because
     * the rest can be somebody's data.
     */
    public function withApplication(): self
    {
        $files = new Filesystem;

        foreach (['Modules', 'app', 'config', 'database/factories', 'database/migrations', 'database/seeders', 'lang', 'resources', 'routes'] as $directory) {
            $files->copyDirectory(base_path($directory), "{$this->path}/{$directory}");
        }

        foreach (['artisan', 'composer.json', 'modules_statuses.json', '.env.example', 'set_permissions', 'install.sh', 'update.sh', 'bootstrap/app.php', 'public/index.php'] as $file) {
            $this->put($file, (string) file_get_contents(base_path($file)));
        }

        foreach (['bootstrap/cache', 'storage/app/public', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs'] as $directory) {
            mkdir("{$this->path}/{$directory}", 0755, true);
        }

        // The class loader finds the application next to itself, so it can't be a link.
        $files->copyDirectory(base_path('vendor/composer'), "{$this->path}/vendor/composer");
        copy(base_path('vendor/autoload.php'), "{$this->path}/vendor/autoload.php");

        foreach ($files->directories(base_path('vendor')) as $package) {
            if (basename($package) !== 'composer') {
                symlink($package, "{$this->path}/vendor/".basename($package));
            }
        }

        return $this;
    }

    /**
     * Just enough for set_permissions to accept the directory.
     */
    public function withFiles(): self
    {
        foreach (['set_permissions', 'update.sh', 'artisan', 'composer.json', 'app/Console/Commands/Install.php', 'public/index.php'] as $file) {
            $this->put($file, (string) file_get_contents(base_path($file)));
        }

        $this->put('.env', "APP_KEY=secret\n");
        $this->put('database/opengrc.sqlite', '');
        $this->put('storage/oauth-private.key', '');
        $this->put('storage/logs/laravel.log', '');
        $this->put('bootstrap/cache/config.php', '<?php');
        $this->put('.git/config', '');

        return $this;
    }

    public function put(string $file, string $contents): void
    {
        $path = "{$this->path}/{$file}";

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, $contents);
        chmod($path, 0644);
    }

    /**
     * What the installer of older versions did.
     */
    public function openToEveryone(): void
    {
        foreach ($this->files() as $path) {
            chmod($path, is_dir($path) ? 0777 : 0666);
        }
    }

    public function stub(string $command, string $script): void
    {
        file_put_contents("{$this->bin}/{$command}", "#!/bin/bash\n{$script}\n");
        chmod("{$this->bin}/{$command}", 0755);
    }

    /**
     * @param  array<string, string>  $environment
     */
    public function run(string $command, array $environment = [], string $umask = '022'): int
    {
        $inherited = array_fill_keys(array_keys(getenv() + $_ENV + $_SERVER), false);

        $process = Process::fromShellCommandline("umask {$umask}; {$command}", $this->path, [
            ...$inherited,
            'PATH' => $this->bin.':'.getenv('PATH'),
            'HOME' => $this->root,
            'SANDBOX' => $this->root,
            ...$environment,
        ], null, 300);

        $process->run();
        $this->output = $process->getOutput().$process->getErrorOutput();
        clearstatcache();

        return (int) $process->getExitCode();
    }

    /**
     * What a stub has written to $SANDBOX/log.
     */
    public function log(): string
    {
        return (string) @file_get_contents($this->root.'/log');
    }

    public function mode(string $file = ''): string
    {
        clearstatcache();

        return decoct(fileperms("{$this->path}/{$file}") & 07777);
    }

    /**
     * Files and directories with any of the given permission bits. Symbolic links don't have any.
     *
     * @return array<int, string>
     */
    public function filesWith(int $bits): array
    {
        clearstatcache();

        return array_values(array_filter($this->files(), fn (string $path) => (fileperms($path) & $bits) !== 0));
    }

    public function delete(): void
    {
        foreach ($this->files() as $path) {
            if (is_dir($path)) {
                @chmod($path, 0700);
            }
        }

        (new Filesystem)->deleteDirectory($this->root);
    }

    /**
     * @return array<int, string>
     */
    private function files(): array
    {
        $files = [$this->path];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $file) {
            if (! $file->isLink()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
