<?php

namespace Tests\Feature;

use App\Models\Standard;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\DataManager\Filament\Admin\Pages\Import;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use TypeError;

class DataManagerImportTest extends TestCase
{
    use RefreshDatabase;

    private ?string $serverFile = null;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create()->givePermissionTo(Permission::findByName('Import Data', 'web')));
    }

    protected function tearDown(): void
    {
        if ($this->serverFile !== null) {
            unlink($this->serverFile);
        }

        parent::tearDown();
    }

    #[Test]
    public function an_uploaded_file_is_parsed_and_imported(): void
    {
        $page = $this->upload("code,name,authority,description,status\nSTD-1,Uploaded,Somebody,Text,Draft\n");

        $page->assertHasNoErrors();
        $page->assertSet('csv_headers', ['code', 'name', 'authority', 'description', 'status']);
        $page->assertSet('total_rows', 1);
        $page->call('save');

        $this->assertSame('Uploaded', Standard::where('code', 'STD-1')->sole()->name);
    }

    #[Test]
    public function the_browser_cannot_name_the_file_to_import(): void
    {
        $page = $this->upload("code,name,authority,description,status\nSTD-1,Uploaded,Somebody,Text,Draft\n");

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $page->set('upload_file_path', $this->serverFile());
    }

    #[Test]
    #[TestWith(['upload_file', true])]
    #[TestWith(['upload_file.file', false])]
    #[TestWith(['upload_file.file', true])]
    public function a_path_in_the_upload_field_is_not_read(string $property, bool $inArray): void
    {
        $page = $this->openPage();

        $page->set($property, $inArray ? ['file' => $this->serverFile()] : $this->serverFile());

        $page->assertSet('csv_headers', []);
        $page->assertSet('preview_data', []);
        $page->assertSet('upload_file_path', null);
        $page->assertHasErrors('upload_file');
    }

    #[Test]
    public function a_path_cannot_replace_the_upload_field(): void
    {
        $page = $this->openPage();

        // The property only holds an array, so this never gets as far as reading.
        $this->expectException(TypeError::class);
        $page->set('upload_file', $this->serverFile());
    }

    #[Test]
    public function columns_that_the_mapping_does_not_offer_are_not_written(): void
    {
        $standard = Standard::factory()->create(['code' => 'STD-1', 'name' => 'Before']);
        $createdAt = $standard->fresh()->created_at;
        $page = $this->upload("code,name,authority,description,status,first,second\nSTD-1,After,Somebody,Text,Draft,2001-01-01,2001-01-01\n");

        $page->call('updateMapping', 5, 'created_at');
        $page->set('column_mapping.6', 'deleted_at');
        $page->call('save');

        $standard = Standard::withTrashed()->find($standard->id);
        // The offered columns of the same row are still imported.
        $this->assertSame('After', $standard->name);
        $this->assertNull($standard->deleted_at);
        $this->assertEquals($createdAt, $standard->created_at);
    }

    private function openPage(): Testable
    {
        $page = Livewire::test(Import::class);
        $page->assertOk();
        $page->set('entity_type', 'standards');

        return $page;
    }

    private function upload(string $csv): Testable
    {
        return $this->openPage()->set('upload_file', [UploadedFile::fake()->createWithContent('standards.csv', $csv)]);
    }

    private function serverFile(): string
    {
        $this->serverFile = tempnam(sys_get_temp_dir(), 'server-file');
        file_put_contents($this->serverFile, "code,name,authority,description,status\nSECRET,Secret,Secret,Secret,Draft\n");

        return $this->serverFile;
    }
}
