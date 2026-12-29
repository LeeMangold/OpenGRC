<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use SQLite3;
use Tests\Support\InstallationSandbox;
use Tests\TestCase;

/**
 * An unattended installation gives the administrator a password that nobody
 * can know beforehand.
 */
class UnattendedInstallTest extends TestCase
{
    private InstallationSandbox $sandbox;

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY !== 'Linux' || ! function_exists('posix_geteuid') || posix_geteuid() === 0) {
            $this->markTestSkipped('Needs Linux and an account other than root.');
        }

        $this->sandbox = new InstallationSandbox;
        $this->sandbox->withApplication();
        $this->sandbox->stub('npm', 'exit 0');
        $this->sandbox->stub('sudo', 'exit 1');
    }

    protected function tearDown(): void
    {
        if (isset($this->sandbox)) {
            $this->sandbox->delete();
        }

        parent::tearDown();
    }

    #[Test]
    public function the_administrator_gets_a_random_password_that_is_printed_once(): void
    {
        $passwords = [];

        foreach (['first', 'second'] as $run) {
            $this->assertSame(0, $this->sandbox->run('php artisan opengrc:install --unattended'), $this->sandbox->output);
            $this->assertSame(1, preg_match_all('/Password: +(\S+)/', $this->sandbox->output, $matches), $this->sandbox->output);
            $password = $matches[1][0];
            $user = $this->administrator();

            $this->assertTrue(password_verify($password, $user['password']));
            $this->assertFalse(password_verify('password', $user['password']));
            $this->assertSame(1, $user['password_reset_required']);
            $this->assertSame(1, substr_count($this->sandbox->output, $password));
            $this->assertGreaterThanOrEqual(20, strlen($password));
            $passwords[$run] = $password;
        }

        $this->assertNotSame($passwords['first'], $passwords['second']);
    }

    #[Test]
    #[TestWith(['--quiet'])]
    #[TestWith(['--silent'])]
    public function it_does_not_start_if_it_cannot_print_the_password(string $option): void
    {
        $this->assertSame(1, $this->sandbox->run("php artisan opengrc:install --unattended {$option}"));
        $this->assertFileDoesNotExist($this->sandbox->path.'/.env');
        $this->assertFileDoesNotExist($this->sandbox->path.'/database/opengrc.sqlite');
    }

    /**
     * @return array<string, mixed>
     */
    private function administrator(): array
    {
        $database = new SQLite3($this->sandbox->path.'/database/opengrc.sqlite', SQLITE3_OPEN_READONLY);
        $user = $database->query("select * from users where email = 'admin@example.com'")->fetchArray(SQLITE3_ASSOC);
        $database->close();
        $this->assertIsArray($user);

        return $user;
    }
}
