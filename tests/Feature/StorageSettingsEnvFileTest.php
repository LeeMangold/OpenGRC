<?php

namespace Tests\Feature;

use App\Console\Commands\Deploy;
use App\Console\Commands\Install;
use App\Filament\Admin\Pages\Settings\StorageSettings;
use App\Http\Controllers\HelperController;
use App\Models\User;
use Dotenv\Dotenv;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use MangoldSecurity\Settings\Models\Setting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class StorageSettingsEnvFileTest extends TestCase
{
    use RefreshDatabase;

    private const CONTENTS = "# comment\nAPP_NAME=OpenGRC\nFILESYSTEM_DISK=local\nAWS_BUCKET=old\n";

    private const INJECTION = "bucket\nAPP_CONFIG_CACHE=/tmp/x.php";

    private string $directory;

    /** @var array<string, string> */
    private array $projectFiles;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectFiles = $this->hashProjectFiles();

        $this->directory = sys_get_temp_dir().'/env-'.bin2hex(random_bytes(8));
        mkdir($this->directory);
        $this->app->useEnvironmentPath($this->directory);
        file_put_contents($this->app->environmentFilePath(), self::CONTENTS);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->actingAs(User::factory()->create()->givePermissionTo(
            Permission::firstOrCreate(['name' => 'Manage Preferences', 'guard_name' => 'web'])
        ));
    }

    protected function tearDown(): void
    {
        $projectFiles = $this->hashProjectFiles();
        File::deleteDirectory($this->directory);

        parent::tearDown();

        $this->assertSame($this->projectFiles, $projectFiles, 'A test changed a real environment file.');
    }

    /**
     * @return array<string, string>
     */
    private function hashProjectFiles(): array
    {
        return collect(glob(base_path('.env*')) ?: [])
            ->mapWithKeys(fn (string $path): array => [$path => (string) hash_file('sha256', $path)])
            ->all();
    }

    private function contents(): string
    {
        return (string) file_get_contents($this->app->environmentFilePath());
    }

    /**
     * @param  array<string, string>  $values
     */
    private function saveSettings(string $driver, array $values): Testable
    {
        $page = Livewire::test(StorageSettings::class);
        $page->assertOk();
        $page->set('data.storage.driver', $driver);

        foreach ($values as $field => $value) {
            $page->set("data.storage.{$driver}.{$field}", $value);
        }

        return $page->call('save');
    }

    /**
     * @return array<string, string>
     */
    private static function validValues(string $driver): array
    {
        return [
            'key' => 'AKIAIOSFODNN7EXAMPLE',
            'secret' => 'ab$1\\1"#c/d+e=',
            'region' => $driver === 's3' ? 'us-east-1' : 'nyc3',
            'bucket' => 'my.bucket-1',
        ];
    }

    #[Test]
    public function saving_s3_settings_writes_them_to_the_env_file(): void
    {
        $this->saveSettings('s3', self::validValues('s3'))->assertHasNoErrors();

        $this->assertSame([
            'APP_NAME' => 'OpenGRC',
            'FILESYSTEM_DISK' => 's3',
            'AWS_BUCKET' => 'my.bucket-1',
            'AWS_ACCESS_KEY_ID' => 'AKIAIOSFODNN7EXAMPLE',
            'AWS_SECRET_ACCESS_KEY' => 'ab$1\\1"#c/d+e=',
            'AWS_DEFAULT_REGION' => 'us-east-1',
        ], Dotenv::parse($this->contents()));
        $this->assertStringStartsWith("# comment\n", $this->contents());
        $this->assertSame('my.bucket-1', setting('storage.s3.bucket'));
    }

    #[Test]
    public function saving_digitalocean_settings_writes_them_to_the_env_file(): void
    {
        $this->saveSettings('digitalocean', self::validValues('digitalocean'))->assertHasNoErrors();

        $this->assertSame([
            'APP_NAME' => 'OpenGRC',
            'FILESYSTEM_DISK' => 'digitalocean',
            'AWS_BUCKET' => 'old',
            'DO_SPACES_KEY' => 'AKIAIOSFODNN7EXAMPLE',
            'DO_SPACES_SECRET' => 'ab$1\\1"#c/d+e=',
            'DO_SPACES_REGION' => 'us-east-1',
            'DO_SPACES_BUCKET' => 'my.bucket-1',
            'DO_SPACES_ENDPOINT' => 'https://nyc3.digitaloceanspaces.com',
            'DO_SPACES_USE_PATH_STYLE' => 'true',
        ], Dotenv::parse($this->contents()));
    }

    #[Test]
    public function switching_to_private_storage_clears_the_cloud_values(): void
    {
        $this->saveSettings('private', [])->assertHasNoErrors();

        $values = Dotenv::parse($this->contents());
        $this->assertSame('private', $values['FILESYSTEM_DISK']);
        $this->assertSame('', $values['AWS_BUCKET']);
        $this->assertSame('', $values['DO_SPACES_SECRET']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function rejectedValues(): iterable
    {
        foreach (['s3', 'digitalocean'] as $driver) {
            foreach (['key', 'secret', 'region', 'bucket'] as $field) {
                yield "{$driver} {$field} with an extra entry" => [$driver, $field, self::INJECTION];
                yield "{$driver} {$field} with a trailing line feed" => [$driver, $field, "abc1\n"];
                yield "{$driver} {$field} with a carriage return" => [$driver, $field, "abc1\rAPP_DEBUG=true"];
            }

            yield "{$driver} region with a host" => [$driver, 'region', 'example.com/x'];
            yield "{$driver} bucket with a space" => [$driver, 'bucket', 'my bucket'];
        }
    }

    #[Test]
    #[DataProvider('rejectedValues')]
    public function a_malformed_value_is_an_error_on_its_field_and_nothing_is_saved(string $driver, string $field, string $value): void
    {
        $this->saveSettings($driver, [...self::validValues($driver), $field => $value])
            ->assertHasErrors(["data.storage.{$driver}.{$field}" => 'regex']);

        $this->assertSame(self::CONTENTS, $this->contents());
        $this->assertNull(setting("storage.{$driver}.{$field}"));
        $this->assertNotSame($driver, setting('storage.driver'));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function unusualButValidValues(): array
    {
        return [
            'legacy bucket' => ['s3', 'bucket', 'My_Legacy.Bucket-01'],
            'Ceph tenant' => ['s3', 'bucket', 'engineering:records'],
            'access point' => ['s3', 'bucket', 'arn:aws:s3:us-east-1:123456789012:accesspoint/my-ap'],
            'government region' => ['s3', 'region', 'us-gov-west-1'],
            'key of an S3-compatible service' => ['s3', 'key', 'minio.admin-user@site'],
            'secret of an S3-compatible service' => ['s3', 'secret', 'pass phrase, ünïcode'],
            'upper case region' => ['digitalocean', 'region', 'NYC3'],
        ];
    }

    #[Test]
    #[DataProvider('unusualButValidValues')]
    public function unusual_but_valid_values_are_accepted(string $driver, string $field, string $value): void
    {
        $this->saveSettings($driver, [...self::validValues($driver), $field => $value])->assertHasNoErrors();

        $this->assertSame($driver, Dotenv::parse($this->contents())['FILESYSTEM_DISK']);
    }

    #[Test]
    public function a_stored_value_with_a_line_break_does_not_reach_the_env_file(): void
    {
        setting(['storage.s3' => [
            'key' => Crypt::encryptString('AKIAIOSFODNN7EXAMPLE'),
            'secret' => Crypt::encryptString("secret\nAPP_CONFIG_CACHE=/tmp/x.php"),
            'region' => 'us-east-1',
            'bucket' => 'my-bucket',
        ]]);

        try {
            StorageSettings::updateS3EnvVars();
            $this->fail('The stored value was accepted.');
        } catch (InvalidArgumentException) {
            $this->assertSame(self::CONTENTS, $this->contents());
        }
    }

    #[Test]
    public function a_stored_digitalocean_region_with_a_trailing_line_feed_is_refused(): void
    {
        setting(['storage.digitalocean' => [
            'key' => Crypt::encryptString('key'),
            'secret' => Crypt::encryptString('secret'),
            'region' => "nyc3\n",
            'bucket' => 'my-bucket',
        ]]);

        $this->expectExceptionMessage('Invalid DigitalOcean region format');

        try {
            StorageSettings::updateDigitalOceanEnvVars();
        } finally {
            $this->assertSame(self::CONTENTS, $this->contents());
        }
    }

    #[Test]
    public function the_save_is_undone_and_explained_when_the_writer_refuses_a_stored_value(): void
    {
        // Something other than the form changes the stored value while it is being saved.
        Event::listen('eloquent.saved: '.Setting::class, function (Setting $setting): void {
            if ($setting->key === 'storage.s3.bucket') {
                Setting::query()->where('key', $setting->key)->update(['value' => json_encode(self::INJECTION)]);
            }
        });

        $this->saveSettings('s3', self::validValues('s3'))->assertHasNoErrors();

        Notification::assertNotified('Storage settings were not saved');
        Notification::assertNotNotified(__('filament-settings::settings.notifications.saved.title'));
        $this->assertSame(self::CONTENTS, $this->contents());
        $this->assertNull(setting('storage.s3.bucket'));
        $this->assertNull(setting('storage.s3.secret'));
        $this->assertNotSame('s3', setting('storage.driver'));
    }

    #[Test]
    public function the_settings_are_kept_and_the_admin_is_told_when_there_is_no_env_file(): void
    {
        unlink($this->app->environmentFilePath());

        $this->saveSettings('s3', self::validValues('s3'))->assertHasNoErrors();

        Notification::assertNotified('The .env file was not updated');
        $this->assertSame('my.bucket-1', setting('storage.s3.bucket'));
        $this->assertFileDoesNotExist($this->app->environmentFilePath());
    }

    #[Test]
    public function a_user_without_the_permission_cannot_open_the_page(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(StorageSettings::class)->assertForbidden();
        $this->assertSame(self::CONTENTS, $this->contents());
    }

    /**
     * @return array<string, array{callable(array<string, mixed>): void, bool}>
     */
    public static function otherWriters(): array
    {
        return [
            'install command' => [fn (array $values) => (new ReflectionMethod(Install::class, 'updateEnv'))->invoke(new Install, $values), false],
            'deploy command' => [fn (array $values) => (new ReflectionMethod(Deploy::class, 'updateEnv'))->invoke(new Deploy, $values), true],
            'helper' => [fn (array $values) => HelperController::updateEnv($values), false],
            'helper creating variables' => [fn (array $values) => HelperController::updateEnv($values, true), true],
        ];
    }

    #[Test]
    #[DataProvider('otherWriters')]
    public function the_other_writers_store_values_exactly_and_refuse_line_breaks(callable $write, bool $createsMissing): void
    {
        $name = 'O\'Brien "GRC" $1 \\1 ${APP_NAME} #1';
        $write(['APP_NAME' => $name, 'DB_PASSWORD' => $name]);

        $contents = $this->contents();
        $values = Dotenv::parse($contents);
        $this->assertSame($name, $values['APP_NAME']);
        $this->assertSame($createsMissing ? $name : null, $values['DB_PASSWORD'] ?? null);

        try {
            $write(['APP_NAME' => self::INJECTION]);
            $this->fail('The value was accepted.');
        } catch (InvalidArgumentException) {
            $this->assertSame($contents, $this->contents());
        }
    }
}
