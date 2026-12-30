<?php

namespace Tests\Feature;

use App\Filament\Resources\ApplicationResource\Pages\CreateApplication;
use App\Filament\Resources\ApplicationResource\Pages\EditApplication;
use App\Filament\Resources\VendorResource\Pages\CreateVendor;
use App\Filament\Resources\VendorResource\Pages\EditVendor;
use App\Models\Application;
use App\Models\User;
use App\Models\Vendor;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\FileUploadController;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * A logo is a PNG, JPEG, GIF or WebP image, judged by its content.
 */
class LogoUploadTest extends TestCase
{
    use RefreshDatabase;

    private const string SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><script>alert(1)</script></svg>';

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.default' => 'private']);
        Storage::fake('private');
        Filament::setCurrentPanel('app');
    }

    /** @return array<string, array{class-string, class-string<Vendor|Application>, string}> */
    public static function pages(): array
    {
        return [
            'create application' => [CreateApplication::class, Application::class, 'create'],
            'edit application' => [EditApplication::class, Application::class, 'save'],
            'create vendor' => [CreateVendor::class, Vendor::class, 'create'],
            'edit vendor' => [EditVendor::class, Vendor::class, 'save'],
        ];
    }

    /** @return array<string, array{class-string<Vendor|Application>, class-string}> */
    public static function editPages(): array
    {
        return ['application' => [Application::class, EditApplication::class], 'vendor' => [Vendor::class, EditVendor::class]];
    }

    /**
     * @param  class-string  $page
     * @param  class-string<Vendor|Application>  $model
     */
    #[Test]
    #[DataProvider('pages')]
    public function a_logo_that_is_not_a_raster_image_is_refused(string $page, string $model, string $submit): void
    {
        $component = $this->open($page, $model);
        $before = $model::count();

        foreach ([
            'page.html' => '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>',
            'report.pdf' => "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n",
            'logo.svg' => self::SVG,
            'declared.svg' => '<?xml version="1.0"?>'.self::SVG,
        ] as $name => $content) {
            // The name does not decide what a file is.
            foreach ([$name, 'logo.png'] as $uploadedAs) {
                $this->upload($component, $uploadedAs, $content);
                $component->call($submit)->assertHasFormErrors(['logo']);
                $this->assertStringContainsString('must be a file of type: image/png, image/jpeg, image/gif, image/webp.', $component->errors()->first('data.logo'));
            }
        }

        $this->assertSame($before, $model::count());
        $this->assertSame([], Storage::disk('private')->allFiles($this->folder($model)));
    }

    /**
     * @param  class-string  $page
     * @param  class-string<Vendor|Application>  $model
     */
    #[Test]
    #[DataProvider('pages')]
    public function a_raster_image_is_saved_as_the_logo(string $page, string $model, string $submit): void
    {
        foreach (['png', 'jpg', 'gif', 'webp'] as $type) {
            $image = UploadedFile::fake()->image("logo.{$type}", 20, 20);
            $content = (string) $image->getContent();

            $component = $this->open($page, $model);
            $this->upload($component, "logo.{$type}", $content);
            $component->call($submit)->assertHasNoFormErrors();

            $files = Storage::disk('private')->allFiles($this->folder($model));
            $this->assertCount(1, $files, $type);
            $this->assertSame($content, Storage::disk('private')->get($files[0]));
            $this->assertStringContainsString($files[0], json_encode($model::latest('id')->firstOrFail()->logo, JSON_UNESCAPED_SLASHES) ?: '');
            Storage::disk('private')->delete($files);
        }
    }

    /**
     * @param  class-string  $page
     * @param  class-string<Vendor|Application>  $model
     */
    #[Test]
    #[DataProvider('pages')]
    public function a_logo_can_not_be_too_large_or_name_another_file(string $page, string $model, string $submit): void
    {
        $image = UploadedFile::fake()->image('logo.png', 20, 20);
        $component = $this->open($page, $model);
        $this->upload($component, 'logo.png', $image->getContent().str_repeat('0', 1024 * 1024));
        $component->call($submit)->assertHasFormErrors(['logo']);
        $this->assertStringContainsString('1024 kilobytes', $component->errors()->first('data.logo'));

        Storage::disk('private')->put('policies/other.pdf', 'Not a logo');
        $component = $this->open($page, $model);
        $component->set('data.logo', ['forged' => 'policies/other.pdf'])->call($submit)->assertHasFormErrors(['logo']);

        $this->assertSame([], $model::whereNotNull('logo')->pluck('logo')->filter()->all());
    }

    /**
     * @param  class-string<Vendor|Application>  $model
     * @param  class-string  $page
     */
    #[Test]
    #[DataProvider('editPages')]
    public function an_older_logo_of_another_type_is_kept(string $model, string $page): void
    {
        foreach (['old.svg' => self::SVG, 'old.html' => '<!DOCTYPE html><html></html>', 'old.pdf' => '%PDF-1.4'] as $name => $content) {
            $path = "{$this->folder($model)}/{$name}";
            Storage::disk('private')->put($path, $content);

            // The forms saved a map from an upload key to the path, or only the path.
            foreach ([['01HXYZ-upload' => $path], [$path], $path] as $logo) {
                $record = $model::factory()->create(['logo' => $logo]);
                $this->signIn($model, 'Update');
                Livewire::test($page, ['record' => $record->id])->assertOk()
                    ->fillForm(['name' => 'Renamed'])->call('save')->assertHasNoFormErrors();

                $record->refresh();
                $this->assertSame('Renamed', $record->name);
                $this->assertSame([$path], array_values(Arr::wrap($record->logo)));
                $this->assertSame($content, Storage::disk('private')->get($path));
            }
        }
    }

    /**
     * @param  class-string  $page
     * @param  class-string<Vendor|Application>  $model
     */
    private function open(string $page, string $model): Testable
    {
        $creates = str_contains(class_basename($page), 'Create');
        $user = $this->signIn($model, $creates ? 'Create' : 'Update');

        if (! $creates) {
            return Livewire::test($page, ['record' => $model::factory()->create(['logo' => null])->id])->assertOk();
        }

        return Livewire::test($page)->assertOk()->fillForm($model === Vendor::class
            ? ['name' => 'New', 'vendor_manager_id' => $user->id, 'status' => 'Accepted', 'risk_rating' => 'Low']
            : ['name' => 'New', 'owner_id' => $user->id, 'type' => 'SaaS', 'status' => 'Approved', 'vendor_id' => Vendor::factory()->create()->id]);
    }

    /** @param  class-string<Vendor|Application>  $model */
    private function signIn(string $model, string $ability): User
    {
        $user = User::factory()->create();

        foreach (['List', 'Read', $ability] as $verb) {
            $user->givePermissionTo(Permission::findOrCreate("{$verb} ".class_basename($model).'s', 'web'));
        }

        $this->actingAs($user);

        return $user;
    }

    /** @param  class-string<Vendor|Application>  $model */
    private function folder(string $model): string
    {
        return $model === Vendor::class ? 'vendor-logos' : 'application-logos';
    }

    /**
     * Upload the way a browser does. Setting the field to a fake file would make Livewire
     * report the type the file name suggests, and not look at the content.
     */
    private function upload(Testable $page, string $name, string $content): void
    {
        $path = tempnam(sys_get_temp_dir(), 'logo');
        file_put_contents($path, $content);

        $signed = (new FileUploadController)->validateAndStore([new UploadedFile($path, $name, 'image/png', null, true)], FileUploadConfiguration::disk());
        unlink($path);

        $page->set('data.logo', [])->call('_finishUpload', 'data.logo.upload', $signed->all(), false);
    }
}
