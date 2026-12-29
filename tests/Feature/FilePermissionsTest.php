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
 * No account but the owner and the web server may read secrets, and only the owner may change
 * code. The web server writes to storage, bootstrap/cache, the database and .env.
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
        $this->assertStringContainsString("sudo bash {$this->sandbox->path}/set_permissions --owner", $this->sandbox->output);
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
        $this->assertSame([], $this->codeTheGroupCanChange());
        $this->assertSame('2750', $this->sandbox->mode());
        $this->assertSame('2770', $this->sandbox->mode('storage/logs'));
        $this->assertSame('660', $this->sandbox->mode('.env'));
        $this->assertSame('660', $this->sandbox->mode('database/opengrc.sqlite'));
        $this->assertSame('750', $this->sandbox->mode('artisan'));

        // Whatever the umask is, the web server can write to live data that a later command
        // creates, but not to assets.
        array_map(unlink(...), glob($this->sandbox->path.'/storage/logs/*.log') ?: []);
        $this->assertSame(0, $this->sandbox->run('php artisan config:cache'), $this->sandbox->output);
        $this->assertFileExists($this->sandbox->path.'/bootstrap/cache/config.php');
        $this->assertSame([], $this->liveDataTheGroupCannotChange());
        $this->assertSame(0, $this->sandbox->run('rm bootstrap/cache/*.php && php artisan filament:upgrade', umask: '000'), $this->sandbox->output);
        $this->assertNotSame([], glob($this->sandbox->path.'/public/js/filament/*'));
        $this->assertSame(0, $this->sandbox->run('php artisan config:make example', umask: '000'), $this->sandbox->output);
        $this->assertFileExists($this->sandbox->path.'/config/example.php');
        $this->assertSame([], $this->codeTheGroupCanChange());
        $this->assertSame([], $this->liveDataTheGroupCannotChange());

        // Run again, the installer itself doesn't let the group change what it builds.
        $this->sandbox->stub('npm', 'touch public/built; stat -c "%a %n" public/built .env >> "$SANDBOX/log"');
        $this->assertSame(0, $this->sandbox->run('php artisan opengrc:install --unattended', umask: '000'), $this->sandbox->output);
        $this->assertStringContainsString("644 public/built\n660 .env", $this->sandbox->log());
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
        $this->assertEveryModeIsRight();

        // The updater doesn't know the group that was chosen then.
        $this->assertSame(0, $this->sandbox->run('bash set_permissions'), $this->sandbox->output);
        $this->assertStringContainsString('already set', $this->sandbox->output);
    }

    #[Test]
    public function a_running_site_keeps_working_if_the_group_cannot_be_set(): void
    {
        $this->sandbox->withFiles();
        $this->sandbox->put('database/site.db', '');
        $this->sandbox->put('data/site.db', '');
        $this->sandbox->put('bootstrap/cache/filament/panels/app.php', '<?php');
        $this->sandbox->put('.env', 'DB_DATABASE="'.$this->sandbox->path.'/data/site.db"');
        $this->sandbox->openToEveryone();

        $status = $this->sandbox->run('bash set_permissions --group '.self::FORBIDDEN_GROUP);

        $this->assertSame(2, $status, $this->sandbox->output);
        $this->assertStringContainsString('WARNING: other accounts on this server can still read OpenGRC', $this->sandbox->output);
        $this->assertStringContainsString("sudo bash {$this->sandbox->path}/set_permissions --owner", $this->sandbox->output);

        // The web server may read and write these through no other permission.
        $this->assertSame('666', $this->sandbox->mode('.env'));
        $this->assertSame('666', $this->sandbox->mode('database/opengrc.sqlite'));
        $this->assertSame('777', $this->sandbox->mode('storage/logs'));
        $this->assertSame('666', $this->sandbox->mode('database/site.db'));
        $this->assertSame('777', $this->sandbox->mode('data'));
        $this->assertSame('666', $this->sandbox->mode('data/site.db'));
        $this->assertSame('777', $this->sandbox->mode('bootstrap/cache/filament/panels'));
        $this->assertSame('666', $this->sandbox->mode('bootstrap/cache/filament/panels/app.php'));

        // It only reads these.
        $this->assertSame('664', $this->sandbox->mode('public/index.php'));
        $this->assertSame('664', $this->sandbox->mode('storage/oauth-private.key'));
        $this->assertSame('775', $this->sandbox->mode('app'));
    }

    #[Test]
    public function a_new_installation_is_closed_even_if_the_group_cannot_be_set(): void
    {
        $this->sandbox->withFiles()->openToEveryone();

        $this->assertSame(2, $this->sandbox->run('bash set_permissions --fresh --group '.self::FORBIDDEN_GROUP), $this->sandbox->output);
        $this->assertSame([], $this->sandbox->filesWith(0007));
        // The directory has a group that other accounts may be in, not the web server's.
        $this->assertSame('700', $this->sandbox->mode());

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
    public function the_directory_stays_open_if_it_cannot_get_the_group(): void
    {
        $this->sandbox->withFiles()->openToEveryone();
        $this->sandbox->stub('sudo', '[ "$1" = "-n" ] && shift; [ "$1" != "chgrp" ] && exec "$@"');

        $this->assertSame(2, $this->sandbox->run('bash set_permissions --group '.self::FORBIDDEN_GROUP), $this->sandbox->output);
        $this->assertSame('777', $this->sandbox->mode());
    }

    #[Test]
    public function a_directory_that_another_group_can_open_is_not_closed(): void
    {
        $this->sandbox->withFiles();
        chmod($this->sandbox->path, 0750);

        $this->assertSame(2, $this->sandbox->run('bash set_permissions --group '.self::FORBIDDEN_GROUP), $this->sandbox->output);
        $this->assertStringContainsString('other accounts on this server can still read OpenGRC', $this->sandbox->output);
    }

    #[Test]
    public function files_the_web_server_cannot_use_are_reported(): void
    {
        $this->sandbox->withFiles();
        $this->sandbox->run('bash set_permissions --group '.$this->ownGroup);

        // The account is not in the group now, and these stand for files that it can't change.
        $this->sandbox->stub('id', '[ "$*" = "-G" ] && echo 54321 || exec /usr/bin/id "$@"');
        $this->assertSame(0, $this->sandbox->run('bash set_permissions; touch public/new; bash set_permissions'), $this->sandbox->output);
        $this->sandbox->stub('chmod', 'exit 0');

        foreach (['app/new.php' => 0600, 'app/writable.php' => 0660, 'storage/logs/new.log' => 0600, 'storage/logs/readable.log' => 0640] as $file => $mode) {
            $this->sandbox->put($file, '');
            chmod($this->sandbox->path.'/'.$file, $mode);

            $this->assertSame(2, $this->sandbox->run('bash set_permissions'), $file.$this->sandbox->output);
            $this->assertStringContainsString($file, $this->sandbox->output);
            unlink($this->sandbox->path.'/'.$file);
        }

        // It can't tell what is in here.
        mkdir($this->sandbox->path.'/storage/locked');
        chmod($this->sandbox->path.'/storage/locked', 02070);
        $status = $this->sandbox->run('bash set_permissions');
        chmod($this->sandbox->path.'/storage/locked', 0700);
        $this->assertSame(2, $status, $this->sandbox->output);
        $this->assertStringContainsString('not every file could be checked', $this->sandbox->output);
    }

    #[Test]
    public function an_account_that_wrote_files_here_keeps_its_access(): void
    {
        $this->sandbox->withFiles()->openToEveryone();
        $uid = posix_geteuid();
        $name = posix_getpwuid($uid)['name'];

        // The owner is another account here, so the one that runs the test is the one that wrote
        // the files: PHP, without a process that would show it.
        $groups = fn (string $groups) => $this->sandbox->stub('id', 'case "$*" in '
            .'"-g -- www-data") echo '.posix_getgrnam(self::FORBIDDEN_GROUP)['gid'].' ;; '
            ."\"-G -- {$uid}\") echo {$groups} ;; "
            .'*) exec /usr/bin/id "$@" ;; esac');

        $groups('54321');
        $this->assertSame(2, $this->sandbox->run('bash set_permissions --owner daemon'), $this->sandbox->output);
        $this->assertMatchesRegularExpression("/would lose access: .*\b{$name}\b/", $this->sandbox->output);
        $this->assertSame('775', $this->sandbox->mode());
        $this->assertSame('777', $this->sandbox->mode('storage/logs'));

        // It is asked again if an earlier run chose the group, but not if the caller names it.
        $this->assertSame(0, $this->sandbox->run('bash set_permissions --group '.$this->ownGroup), $this->sandbox->output);
        $this->assertSame(2, $this->sandbox->run('bash set_permissions --owner daemon'), $this->sandbox->output);
        $this->assertStringContainsString("If they don't, run this command", $this->sandbox->output);
        $this->sandbox->run('bash set_permissions --owner daemon --group '.$this->ownGroup);
        $this->assertStringNotContainsString("If they don't, run this command", $this->sandbox->output);

        // An account in the group has access.
        $groups($this->ownGroup);
        $this->sandbox->run('bash set_permissions --owner daemon');
        $this->assertStringNotContainsString("If they don't, run this command", $this->sandbox->output);
    }

    #[Test]
    public function compiled_views_do_not_change_owner(): void
    {
        // Laravel sets the time of a compiled view, which only the owner of the file may do.
        $this->sandbox->withFiles();
        $this->sandbox->put('storage/framework/views/.gitignore', '*');
        $this->sandbox->put('storage/framework/views/a.php', 'compiled');
        $this->sandbox->put('storage/framework/views/b.blade.php', 'inline component');
        $this->sandbox->put('storage/app/views/c.php', 'a file of a user');
        $this->sandbox->stub('sudo', 'while [ "${1#-}" != "$1" ]; do shift; done; exec "$@"');

        $this->sandbox->run('bash set_permissions --group '.$this->ownGroup);

        $this->assertStringContainsString('Done.', $this->sandbox->output);
        $this->assertFileDoesNotExist($this->sandbox->path.'/storage/framework/views/a.php');
        $this->assertFileDoesNotExist($this->sandbox->path.'/storage/framework/views/b.blade.php');
        $this->assertFileExists($this->sandbox->path.'/storage/framework/views/.gitignore');
        $this->assertFileExists($this->sandbox->path.'/storage/app/views/c.php');
    }

    #[Test]
    public function root_keeps_the_owner_of_the_git_directory(): void
    {
        $this->sandbox->withFiles();
        $this->sandbox->stub('id', '[ "$*" = "-u" ] && echo 0 || exec /usr/bin/id "$@"');
        $this->sandbox->stub('stat', '[ "$*" = "-c %u .git" ] && echo 1 || exec /usr/bin/stat "$@"');

        $this->sandbox->run('bash set_permissions --group '.self::FORBIDDEN_GROUP);
        $this->assertStringContainsString('Setting permissions for owner '.posix_getpwuid(1)['name'], $this->sandbox->output);

        $this->sandbox->run('rm -r .git; bash set_permissions --group '.self::FORBIDDEN_GROUP);
        $this->assertStringContainsString('Setting permissions for owner '.posix_getpwuid(posix_geteuid())['name'], $this->sandbox->output);
    }

    #[Test]
    public function the_directory_of_another_sqlite_database_is_writable(): void
    {
        $this->sandbox->withFiles();
        $this->sandbox->put('data/site.db', '');
        $this->sandbox->put('.env', "DB_DATABASE={$this->sandbox->path}/data/site.db # moved\n");

        $this->assertSame(0, $this->sandbox->run('bash set_permissions --group '.$this->ownGroup), $this->sandbox->output);
        $this->assertSame('2770', $this->sandbox->mode('data'));
        $this->assertSame('660', $this->sandbox->mode('data/site.db'));
        $this->assertSame('2750', $this->sandbox->mode('app'));
        $this->sandbox->run('bash set_permissions');
        $this->assertStringContainsString('already set', $this->sandbox->output);
    }

    #[Test]
    public function a_database_among_code_does_not_make_the_code_writable(): void
    {
        $this->sandbox->withFiles();
        $this->sandbox->put('app/site.db', '');
        $this->sandbox->put('.env', 'DB_DATABASE=app/site.db');
        $this->sandbox->openToEveryone();

        $this->assertSame(2, $this->sandbox->run('bash set_permissions --group '.$this->ownGroup), $this->sandbox->output);
        $this->assertStringContainsString("Move the database to {$this->sandbox->path}/database", $this->sandbox->output);
        // The site still works as it did.
        $this->assertSame('777', $this->sandbox->mode('app'));
        $this->assertSame('666', $this->sandbox->mode('app/site.db'));
        $this->assertSame('664', $this->sandbox->mode('artisan'));
    }

    #[Test]
    public function extra_acl_entries_are_mentioned_and_left_alone(): void
    {
        $this->sandbox->withFiles();

        if ($this->sandbox->run('setfacl -m u:daemon:r .env && getfacl .env') !== 0) {
            $this->markTestSkipped('Needs setfacl and a file system with ACLs.');
        }

        $this->assertSame(0, $this->sandbox->run('bash set_permissions --group '.$this->ownGroup), $this->sandbox->output);
        $this->assertStringContainsString("{$this->sandbox->path}/.env has extra ACL entries", $this->sandbox->output);
        $this->assertStringNotContainsString("{$this->sandbox->path} has extra ACL entries", $this->sandbox->output);
        $this->sandbox->run('getfacl -c .env');
        $this->assertStringContainsString('user:daemon:r', $this->sandbox->output);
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

        $this->assertSame('2750', $this->sandbox->mode());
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
        $this->sandbox->stub('npm', 'mkdir -p public/build; touch "public/build/from-$1"; stat -c "%a" "public/build/from-$1" >> "$SANDBOX/log"');
        $this->sandbox->openToEveryone();

        $status = $this->sandbox->run('bash update.sh', ['OPENGRC_WEB_GROUP' => $this->ownGroup, 'TERM' => 'dumb'], '000');

        $this->assertSame(0, $status, $this->sandbox->output);
        $this->assertFileExists($this->sandbox->path.'/bootstrap/cache/from-migrate');
        $this->assertFileExists($this->sandbox->path.'/public/build/from-run');
        $this->assertSame([], $this->sandbox->filesWith(0007));
        $this->assertEveryModeIsRight();
        $this->assertSame("644\n644\n", $this->sandbox->log());
    }

    #[Test]
    public function a_deployment_closes_an_existing_env_file_and_says_so(): void
    {
        $this->sandbox->withApplication();
        $database = $this->sandbox->path.'/database/database.sqlite';
        $command = 'php artisan opengrc:deploy --accept --db-driver=sqlite --admin-password=long-enough-1';
        $environment = ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database];
        $this->sandbox->put('.env', (string) file_get_contents(base_path('.env.example')));

        // Without node_modules it takes this for a container and doesn't set permissions.
        $this->assertSame(0, $this->sandbox->run($command, $environment), $this->sandbox->output);
        $this->assertSame('640', $this->sandbox->mode('.env'));
        $this->assertStringContainsString('may not be able to read .env', $this->sandbox->output);

        // Nothing to say if it was closed before and the group can read it.
        $this->assertSame(0, $this->sandbox->run($command, $environment), $this->sandbox->output);
        $this->assertStringNotContainsString('may not be able to read .env', $this->sandbox->output);

        chmod($this->sandbox->path.'/.env', 0600);
        $this->assertSame(0, $this->sandbox->run($command, $environment), $this->sandbox->output);
        $this->assertStringContainsString('may not be able to read .env', $this->sandbox->output);
    }

    #[Test]
    public function a_deployment_to_a_running_site_does_not_take_env_from_the_web_server(): void
    {
        $this->sandbox->withApplication();
        $command = 'php artisan opengrc:deploy --accept --db-driver=sqlite --admin-password=long-enough-1';
        $environment = [
            'OPENGRC_WEB_GROUP' => self::FORBIDDEN_GROUP,
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $this->sandbox->path.'/database/database.sqlite',
        ];
        $this->assertSame(0, $this->sandbox->run($command, $environment), $this->sandbox->output);

        // Whether it skips the permissions or can't finish them.
        foreach ([false, true] as $setsPermissions) {
            if ($setsPermissions) {
                mkdir($this->sandbox->path.'/node_modules');
            }

            $this->sandbox->openToEveryone();
            $this->assertSame(0, $this->sandbox->run($command, $environment), $this->sandbox->output);
            $this->assertStringContainsString('this is an update deployment', $this->sandbox->output);
            $this->assertSame('666', $this->sandbox->mode('.env'));
            $this->assertStringContainsString('Other accounts on this server can read .env', $this->sandbox->output);
        }
    }

    #[Test]
    public function a_deployment_that_cannot_reach_the_database_leaves_env_open(): void
    {
        $this->sandbox->withApplication();
        $this->sandbox->put('.env', (string) file_get_contents(base_path('.env.example')));

        $this->sandbox->run('php artisan opengrc:deploy --accept --db-driver=mysql --db-host=127.0.0.1 --db-port=1 --db-name=x --db-user=x --db-password=x --admin-password=long-enough-1');

        $this->assertStringContainsString('Database connection failed', $this->sandbox->output);
        $this->assertSame('644', $this->sandbox->mode('.env'));
    }

    #[Test]
    public function the_sandbox_leaves_the_data_of_a_developer_alone(): void
    {
        $this->sandbox->withApplication();

        $this->assertSame(['factories', 'migrations', 'seeders'], array_values(array_diff(scandir($this->sandbox->path.'/database'), ['.', '..'])));
        $this->assertSame('700', $this->sandbox->mode('..'));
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

        foreach (['Console', 'Jobs'] as $directory) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path($directory), FilesystemIterator::SKIP_DOTS)) as $file) {
                $sources[] = $file->getPathname();
            }
        }

        // Its modes are masks: a copy gets no more access than the folder it is in.
        $sources = array_diff($sources, [app_path('Console/Commands/SecureFiles.php')]);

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

    private function assertEveryModeIsRight(): void
    {
        $this->assertSame([], $this->sandbox->filesWith(0007));
        $this->assertSame([], $this->codeTheGroupCanChange());

        foreach (['', 'app', 'bootstrap', 'public', '.git'] as $directory) {
            $this->assertSame('2750', $this->sandbox->mode($directory), $directory);
        }
        foreach (['storage', 'storage/logs', 'bootstrap/cache', 'database'] as $directory) {
            $this->assertSame('2770', $this->sandbox->mode($directory), $directory);
        }
        foreach (['artisan', 'set_permissions', 'update.sh'] as $script) {
            $this->assertSame('750', $this->sandbox->mode($script), $script);
        }
        foreach (['public/index.php', 'composer.json', '.git/config'] as $file) {
            $this->assertSame('640', $this->sandbox->mode($file), $file);
        }
        foreach (['.env', 'storage/logs/laravel.log', 'storage/oauth-private.key', 'bootstrap/cache/config.php', 'database/opengrc.sqlite'] as $file) {
            $this->assertSame('660', $this->sandbox->mode($file), $file);
        }
    }

    /**
     * What the web server could change to run code as another account.
     *
     * @return array<int, string>
     */
    private function codeTheGroupCanChange(): array
    {
        return array_values(preg_grep($this->liveData(), $this->sandbox->filesWith(0020), PREG_GREP_INVERT) ?: []);
    }

    /**
     * @return array<int, string>
     */
    private function liveDataTheGroupCannotChange(): array
    {
        return array_values(preg_grep($this->liveData(), array_diff($this->sandbox->filesWith(07777), $this->sandbox->filesWith(0020))) ?: []);
    }

    private function liveData(): string
    {
        return '#^'.preg_quote($this->sandbox->path, '#').'/(storage|database|bootstrap/cache|\.env$)#';
    }
}
