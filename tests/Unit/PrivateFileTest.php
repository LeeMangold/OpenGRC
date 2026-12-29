<?php

namespace Tests\Unit;

use App\Services\PrivateFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class PrivateFileTest extends TestCase
{
    private string $directory;

    private int $umask;

    protected function setUp(): void
    {
        parent::setUp();

        $this->umask = umask();
        $this->directory = sys_get_temp_dir().'/private-file-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        chmod($this->directory, 0755);
    }

    protected function tearDown(): void
    {
        umask($this->umask);
        array_map(unlink(...), glob($this->directory.'/{,.}[!.]*', GLOB_BRACE) ?: []);
        rmdir($this->directory);

        parent::tearDown();
    }

    /**
     * @return array<string, array{int}>
     */
    public static function umasks(): array
    {
        return ['000' => [0000], '022' => [0022], '077' => [0077]];
    }

    private function mode(string $path): string
    {
        clearstatcache();

        return decoct(fileperms($path) & 07777);
    }

    #[Test]
    #[DataProvider('umasks')]
    public function only_the_owner_can_read_a_new_file(int $umask): void
    {
        umask($umask);
        PrivateFile::create($this->directory.'/.env', "APP_KEY=\n");

        $this->assertSame('600', $this->mode($this->directory.'/.env'));
        $this->assertSame("APP_KEY=\n", file_get_contents($this->directory.'/.env'));
        $this->assertSame($umask, umask());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function closedDirectories(): array
    {
        return ['code, for .env' => [02750], 'live data, for SQLite' => [02770]];
    }

    #[Test]
    #[DataProvider('closedDirectories')]
    public function the_web_server_group_gets_access_in_a_directory_that_set_permissions_has_closed(int $mode): void
    {
        chmod($this->directory, $mode);
        umask(0022);

        PrivateFile::create($this->directory.'/.env');

        $this->assertSame('660', $this->mode($this->directory.'/.env'));
        $this->assertSame(filegroup($this->directory), filegroup($this->directory.'/.env'));
    }

    #[Test]
    public function a_shared_directory_that_others_can_open_does_not_share_the_file(): void
    {
        chmod($this->directory, 02775);

        PrivateFile::create($this->directory.'/.env');

        $this->assertSame('600', $this->mode($this->directory.'/.env'));
    }

    #[Test]
    public function an_existing_file_is_not_replaced(): void
    {
        file_put_contents($this->directory.'/.env', 'old');

        try {
            PrivateFile::create($this->directory.'/.env', 'new');
            $this->fail('An existing file was accepted.');
        } catch (RuntimeException) {
            $this->assertSame('old', file_get_contents($this->directory.'/.env'));
        }
    }

    #[Test]
    public function closing_a_file_only_takes_access_from_other_accounts(): void
    {
        file_put_contents($this->directory.'/.env', '');
        chmod($this->directory.'/.env', 0666);

        PrivateFile::close($this->directory.'/.env');

        $this->assertSame('660', $this->mode($this->directory.'/.env'));
    }
}
