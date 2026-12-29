<?php

namespace Tests\Feature;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\InstallationSandbox;
use Tests\TestCase;

/**
 * No account but the owner and the web server may read secrets or write anything.
 *
 * A test can't hand files to another account, so the group of the account that runs the tests
 * stands in for a web server group it can use, and "daemon" for one it can't.
 */
class FilePermissionsTest extends TestCase
{
    private const FORBIDDEN_GROUP = 'daemon';

    private InstallationSandbox $sandbox;

    private string $ownGroup;

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY !== 'Linux' || ! function_exists('posix_geteuid') || posix_geteuid() === 0) {
            $this->markTestSkipped('Needs Linux and an account other than root.');
        }

        $this->ownGroup = (string) posix_getegid();
        $this->sandbox = new InstallationSandbox;
    }

    protected function tearDown(): void
    {
        if (isset($this->sandbox)) {
            $this->sandbox->delete();
        }

        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function umasks(): array
    {
        return ['umask 000' => ['000'], 'umask 022' => ['022']];
    }

    #[Test]
    #[DataProvider('umasks')]
    public function the_installer_never_opens_anything_to_other_accounts(string $umask): void
    {
        $this->sandbox->withApplication();
        // The front end is built before the permissions are set: record what is readable until then.
        $this->sandbox->stub('npm', <<<'BASH'
            touch public/built
            stat -c "%a %n" .env database/opengrc.sqlite public/built >> "$SANDBOX/log"
            BASH);
        $this->sandbox->stub('sudo', 'echo "sudo $*" >> "$SANDBOX/log"; exit 1');
        $this->sandbox->stub('bash', 'echo "bash $*" >> "$SANDBOX/log"; exec /bin/bash "$@"');

        $status = $this->sandbox->run('php artisan opengrc:install --unattended', ['OPENGRC_WEB_GROUP' => self::FORBIDDEN_GROUP], $umask);

        $this->assertSame(0, $status, $this->sandbox->output);
        $this->assertStringContainsString('installed successfully', $this->sandbox->output);
        $this->assertStringContainsString('600 .env', $this->sandbox->log());
        $this->assertStringContainsString('600 database/opengrc.sqlite', $this->sandbox->log());
        $this->assertStringContainsString('640 public/built', $this->sandbox->log());
        $this->assertSame([], $this->sandbox->filesWith(0007));

        // It says how to finish, and can't have waited for a password.
        $this->assertStringContainsString("sudo {$this->sandbox->path}/set_permissions --owner", $this->sandbox->output);
        $this->assertStringContainsString("set_permissions --fresh --non-interactive\n", $this->sandbox->log());
        $this->assertStringContainsString('sudo -n true', $this->sandbox->log());
        $this->assertDoesNotMatchRegularExpression('/^sudo (?!-n )/m', $this->sandbox->log());

        // The installing account can still use it.
        $this->assertSame(0, $this->sandbox->run('php artisan settings:set general.name Test'), $this->sandbox->output);
    }

    #[Test]
    public function the_installer_gives_the_web_server_group_access(): void
    {
        $this->sandbox->withApplication();
        $this->sandbox->put('.env', (string) file_get_contents(base_path('.env.example')));
        $this->sandbox->openToEveryone();
        $this->sandbox->stub('npm', 'stat -c "%a %n" .env >> "$SANDBOX/log"');

        $status = $this->sandbox->run('php artisan opengrc:install --unattended', ['OPENGRC_WEB_GROUP' => $this->ownGroup]);

        $this->assertSame(0, $status, $this->sandbox->output);
        $this->assertStringContainsString('660 .env', $this->sandbox->log(), 'An existing .env stayed open while secrets were written to it.');
        $this->assertSame([], $this->sandbox->filesWith(0007));
        $this->assertSame('2770', $this->sandbox->mode());
        $this->assertSame('2770', $this->sandbox->mode('storage/logs'));
        $this->assertSame('660', $this->sandbox->mode('.env'));
        $this->assertSame('660', $this->sandbox->mode('database/opengrc.sqlite'));
        $this->assertSame('770', $this->sandbox->mode('artisan'));

        // Whatever the umask is, the web server can write to what a later command creates.
        $this->assertSame(0, $this->sandbox->run('php artisan config:cache'), $this->sandbox->output);
        $this->assertNotContains($this->sandbox->path.'/bootstrap/cache/config.php', $this->withoutGroupAccess());
    }

    #[Test]
    public function the_deploy_command_never_opens_anything_to_other_accounts(): void
    {
        $this->sandbox->withApplication();
        mkdir($this->sandbox->path.'/node_modules');
        $this->sandbox->stub('npm', 'stat -c "%a %n" .env database/database.sqlite >> "$SANDBOX/log"');
        $this->sandbox->stub('sudo', 'echo "sudo $*" >> "$SANDBOX/log"; exit 1');
        $this->sandbox->stub('bash', 'echo "bash $*" >> "$SANDBOX/log"; exec /bin/bash "$@"');

        $status = $this->sandbox->run(
            'php artisan opengrc:deploy --accept --db-driver=sqlite --admin-password=long-enough-1',
            [
                'OPENGRC_WEB_GROUP' => self::FORBIDDEN_GROUP,
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $this->sandbox->path.'/database/database.sqlite',
            ],
            '000',
        );

        $this->assertSame(0, $status, $this->sandbox->output);
        $this->assertStringContainsString('600 .env', $this->sandbox->log());
        $this->assertStringContainsString('600 database/database.sqlite', $this->sandbox->log());
        $this->assertStringContainsString("set_permissions --fresh --non-interactive\n", $this->sandbox->log());
        $this->assertStringContainsString('permissions are not finished', $this->sandbox->output);
        $this->assertSame([], $this->sandbox->filesWith(0007));
    }

    #[Test]
    public function an_open_installation_is_repaired_once_and_then_left_alone(): void
    {
        $this->sandbox->withFiles()->openToEveryone();

        $this->assertSame(0, $this->sandbox->run('bash set_permissions --group '.$this->ownGroup), $this->sandbox->output);
        $this->assertSame([], $this->sandbox->filesWith(0007));
        $this->assertSame([], $this->withoutGroupAccess());
        $this->assertSame('660', $this->sandbox->mode('.env'));

        // The updater doesn't know the group that was chosen then.
        $this->assertSame(0, $this->sandbox->run('bash set_permissions'), $this->sandbox->output);
        $this->assertStringContainsString('already set', $this->sandbox->output);
    }

    #[Test]
    public function a_running_site_keeps_working_if_the_group_cannot_be_set(): void
    {
        $this->sandbox->withFiles()->openToEveryone();

        $status = $this->sandbox->run('bash set_permissions --group '.self::FORBIDDEN_GROUP);

        $this->assertSame(2, $status, $this->sandbox->output);
        $this->assertStringContainsString('WARNING: other accounts on this server can still read OpenGRC', $this->sandbox->output);
        $this->assertStringContainsString("sudo {$this->sandbox->path}/set_permissions --owner", $this->sandbox->output);

        // The web server may read and write these through no other permission.
        $this->assertSame('666', $this->sandbox->mode('.env'));
        $this->assertSame('666', $this->sandbox->mode('database/opengrc.sqlite'));
        $this->assertSame('777', $this->sandbox->mode('storage/logs'));

        // It only reads these.
        $this->assertSame('664', $this->sandbox->mode('public/index.php'));
        $this->assertSame('664', $this->sandbox->mode('bootstrap/cache/config.php'));
        $this->assertSame('664', $this->sandbox->mode('storage/oauth-private.key'));
        $this->assertSame('775', $this->sandbox->mode('app'));
    }

    #[Test]
    public function a_new_installation_is_closed_even_if_the_group_cannot_be_set(): void
    {
        $this->sandbox->withFiles()->openToEveryone();

        $this->assertSame(2, $this->sandbox->run('bash set_permissions --fresh --group '.self::FORBIDDEN_GROUP), $this->sandbox->output);
        $this->assertSame([], $this->sandbox->filesWith(0007));

        // An update later on doesn't claim that others can read it.
        $this->assertSame(2, $this->sandbox->run('bash set_permissions --group '.self::FORBIDDEN_GROUP), $this->sandbox->output);
        $this->assertStringContainsString('the web server may not be able to read OpenGRC', $this->sandbox->output);
        $this->assertStringNotContainsString('can still read', $this->sandbox->output);
    }

    #[Test]
    public function sudo_that_refuses_the_real_work_is_not_reported_as_success(): void
    {
        $this->sandbox->withFiles()->openToEveryone();
        $this->sandbox->stub('sudo', '[ "$*" = "-n true" ]');

        $this->assertSame(2, $this->sandbox->run('bash set_permissions --group '.self::FORBIDDEN_GROUP), $this->sandbox->output);
        $this->assertStringNotContainsString('Done.', $this->sandbox->output);
    }

    #[Test]
    public function a_sudo_password_is_only_asked_for_if_that_is_allowed(): void
    {
        if ($this->sandbox->run('command -v script') !== 0) {
            $this->markTestSkipped('Needs the script command, which provides a terminal.');
        }

        $this->sandbox->withFiles();
        $this->sandbox->stub('sudo', 'echo "sudo $*" >> "$SANDBOX/log"; exit 1');
        $command = 'bash set_permissions --group '.self::FORBIDDEN_GROUP;

        $this->sandbox->run("script -qec '{$command} --non-interactive' /dev/null");
        $this->assertSame("sudo -n true\n", $this->sandbox->log());

        $this->sandbox->run("script -qec '{$command}' /dev/null");
        $this->assertSame("sudo -n true\nsudo -n true\nsudo true\n", $this->sandbox->log());
    }

    #[Test]
    public function files_outside_the_installation_are_never_changed(): void
    {
        $this->sandbox->withFiles()->openToEveryone();
        $outside = dirname($this->sandbox->path).'/outside';
        mkdir($outside);
        file_put_contents($outside.'/file.key', '');
        chmod($outside, 0755);
        chmod($outside.'/file.key', 0644);

        symlink($outside, $this->sandbox->path.'/linked');
        symlink($outside, $this->sandbox->path.'/storage/linked');
        symlink($outside.'/file.key', $this->sandbox->path.'/storage/file.key');
        symlink($this->sandbox->path.'/set_permissions', $outside.'/started-here');

        // Started from there through a link, it still works on the installation.
        $this->assertSame(0, $this->sandbox->run("cd {$outside} && bash started-here --group ".$this->ownGroup), $this->sandbox->output);

        $this->assertSame('2770', $this->sandbox->mode());
        $this->assertSame('755', $this->sandbox->mode('../outside'));
        $this->assertSame('644', $this->sandbox->mode('../outside/file.key'));
    }

    #[Test]
    public function a_copy_outside_an_installation_changes_nothing(): void
    {
        $this->sandbox->put('set_permissions', (string) file_get_contents(base_path('set_permissions')));

        $this->assertSame(1, $this->sandbox->run('bash set_permissions --group '.$this->ownGroup), $this->sandbox->output);
        $this->assertSame('644', $this->sandbox->mode('set_permissions'));
    }

    #[Test]
    public function the_updater_sets_permissions_after_everything_else(): void
    {
        $this->sandbox->withFiles();
        $this->sandbox->stub('git', 'exit 0');
        $this->sandbox->stub('composer', 'exit 0');
        $this->sandbox->stub('php', 'touch "bootstrap/cache/from-$2"');
        $this->sandbox->stub('npm', 'mkdir -p public/build; touch "public/build/from-$1"');
        $this->sandbox->openToEveryone();

        $status = $this->sandbox->run('bash update.sh', ['OPENGRC_WEB_GROUP' => $this->ownGroup, 'TERM' => 'dumb'], '000');

        $this->assertSame(0, $status, $this->sandbox->output);
        $this->assertFileExists($this->sandbox->path.'/bootstrap/cache/from-migrate');
        $this->assertFileExists($this->sandbox->path.'/public/build/from-run');
        $this->assertSame([], $this->sandbox->filesWith(0007));
        $this->assertSame([], $this->withoutGroupAccess());
    }

    #[Test]
    public function composer_creates_a_private_env_file(): void
    {
        $script = json_decode((string) file_get_contents(base_path('composer.json')), true)['scripts']['post-root-package-install'][0];
        $this->assertStringStartsWith('@php ', $script);
        $this->sandbox->put('.env.example', "APP_KEY=\n");

        $this->assertSame(0, $this->sandbox->run(substr($script, 1), umask: '000'), $this->sandbox->output);
        $this->assertSame('600', $this->sandbox->mode('.env'));
    }

    #[Test]
    public function no_script_or_command_opens_files_to_other_accounts(): void
    {
        $sources = array_map(base_path(...), ['composer.json', 'package.json', 'Dockerfile', 'docker-entrypoint.sh', 'install.sh', 'update.sh', 'set_permissions', 'generate-sbom.php', 'artisan']);
        $commands = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Console'), FilesystemIterator::SKIP_DOTS));

        foreach ($commands as $file) {
            $sources[] = $file->getPathname();
        }

        foreach ($sources as $source) {
            $this->assertSame([], self::openings((string) file_get_contents($source)), "{$source} gives other accounts write access.");
        }

        // The check itself: what older versions did, and what is fine.
        foreach (['sudo chmod 666 .env', 'chmod -R 777 storage', 'chmod 1777 x', 'chmod o+w x', 'chmod a+rwX x', 'chmod +w x', 'mkdir($path, 0777, true)', 'umask 000', 'umask(0)', 'chmod u=rw,o=rw x', 'chmod 0602 x'] as $bad) {
            $this->assertNotSame([], self::openings($bad), $bad);
        }

        foreach (['chmod 660 .env', 'chmod -R 770 storage', 'chmod 0644 /etc/cron.d/x', 'chmod o-w x', 'chmod o= x', 'chmod +x x', 'chmod ug+x x', 'umask 022', 'umask(0077)'] as $good) {
            $this->assertSame([], self::openings($good), $good);
        }
    }

    /**
     * @return array<int, string>
     */
    private static function openings(string $source): array
    {
        preg_match_all(
            '/(?<![\w.-])[0-7]?(?:666|777)(?![\w.-])'
            .'|\bchmod\b[^\n;|&]*?[\s(,"\'][0-7]{0,3}[0-7]{2}[2367](?=[\s)"\';]|$)'
            .'|\bchmod\b[^\n;|&]*?(?:[\s,"\'](?:[ugo]*[oa][ugo]*)?[+=][rwxXst]*w)'
            .'|\bumask[\s(]+0*[0-7]{0,2}[0145](?=[\s);]|$)/m',
            $source,
            $matches,
        );

        return $matches[0];
    }

    /**
     * @return array<int, string>
     */
    private function withoutGroupAccess(): array
    {
        return array_values(array_filter(
            array_diff($this->sandbox->filesWith(07777), $this->sandbox->filesWith(0020)),
            fn (string $path) => ! str_contains($path, '/.git'),
        ));
    }
}
