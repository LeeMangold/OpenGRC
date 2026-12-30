<?php

namespace Tests\Feature;

use App\Filament\Exports\VendorExporter;
use App\Models\Standard;
use App\Models\Vendor;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export as ExportRecord;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use League\Csv\Reader;
use Livewire\Livewire;
use Modules\DataManager\Filament\Admin\Pages\Export;
use Modules\DataManager\Filament\Admin\Pages\Import;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\WorksWithChecklists;
use Tests\TestCase;

/**
 * A spreadsheet runs a cell that starts like a formula, so exported text never starts that way.
 */
class SpreadsheetFormulasTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithChecklists;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /**
     * The text of a record and its cell in the file.
     *
     * @return array<string, array{string, string}>
     */
    public static function texts(): array
    {
        return [
            'formula' => ['=1+1', "'=1+1"],
            'at' => ['@SUM(A1)', "'@SUM(A1)"],
            'list item' => ['- list item', "'- list item"],
            'phone number' => ['+1 555 0100', "'+1 555 0100"],
            'several lines' => ["=1+1\n- two\n'=3", "'=1+1\n- two\n'=3"],
            'apostrophe before a formula' => ["'=x", "''=x"],
            'apostrophes before a formula' => ["''=x", "'''=x"],
            'apostrophe before a number' => ["'-5", "''-5"],
            'negative number' => ['-5', '-5'],
            'signed decimal' => ['+1.5', '+1.5'],
            'apostrophe before text' => ["'tis", "'tis"],
            'formula later on' => ['a =1+1', 'a =1+1'],
            'text' => ['Plain text', 'Plain text'],
        ];
    }

    #[Test]
    #[DataProvider('texts')]
    public function text_survives_an_export_and_an_import(string $text, string $cell): void
    {
        $this->actingAs($this->userWith('Import Data', 'Export Data', 'List Standards', 'Read Standards', 'Update Standards'));
        $standard = Standard::factory()->create(['code' => $text, 'name' => $text, 'authority' => $text]);
        $before = $standard->fresh()->only(['code', 'name', 'authority']);
        $this->assertSame($text, $before['authority']);

        $page = Livewire::test(Export::class);
        $page->assertOk();
        $page->set('entity_type', 'standards')->set('selected_fields', ['id', 'code', 'name', 'authority', 'description', 'status'])->call('save');
        $page->assertFileDownloaded();
        $csv = base64_decode($page->effects['download']['content']);
        $row = Reader::createFromString($csv)->setHeaderOffset(0)->first();
        $this->assertSame([$cell, $cell, $cell], [$row['code'], $row['name'], $row['authority']]);

        // Another text, so the import has something to write.
        Standard::withoutEvents(fn () => $standard->update(['name' => 'Other', 'authority' => 'Other']));
        $page = Livewire::test(Import::class);
        $page->assertOk();
        $page->set('entity_type', 'standards')->set('upload_file', [UploadedFile::fake()->createWithContent('import.csv', $csv)])->call('save');

        $this->assertSame([], $page->get('import_result')['errors']);
        $this->assertSame($before, $standard->fresh()->only(['code', 'name', 'authority']));
    }

    /**
     * A file that somebody typed.
     */
    #[Test]
    #[TestWith(["'tis", "'tis"])]
    #[TestWith(["'-5", "'-5"])]
    #[TestWith(['=1+1', '=1+1'])]
    #[TestWith(["'=1+1", '=1+1'])]
    public function an_import_takes_off_only_the_apostrophe_of_an_export(string $cell, string $text): void
    {
        $this->actingAs($this->userWith('Import Data', 'Create Standards'));
        $page = Livewire::test(Import::class);
        $page->assertOk();
        $page->set('entity_type', 'standards');
        $page->set('upload_file', [UploadedFile::fake()->createWithContent('import.csv', "code,name,authority,description,status\nSTD-1,{$cell},Somebody,Text,Draft\n")]);

        $page->call('save');

        $this->assertSame([], $page->get('import_result')['errors']);
        $this->assertSame($text, Standard::sole()->name);
    }

    /**
     * The exports of the tables make a CSV and an Excel file of the same values.
     */
    #[Test]
    public function every_exporter_protects_its_columns(): void
    {
        $unprotected = [];
        $checked = 0;

        foreach (File::files(app_path('Filament/Exports')) as $file) {
            /** @var class-string<Exporter> $class */
            $class = 'App\\Filament\\Exports\\'.$file->getBasename('.php');

            foreach ((new $class(new ExportRecord, [], []))->getCachedColumns() as $column) {
                $checked++;

                if (! $column->shouldPreventFormulaInjection()) {
                    $unprotected[] = class_basename($class).': '.$column->getName();
                }
            }
        }

        $this->assertGreaterThan(100, $checked);
        $this->assertSame([], $unprotected);
    }

    #[Test]
    #[DataProvider('texts')]
    public function the_export_of_a_table_has_no_formulas(string $text, string $cell): void
    {
        $vendor = Vendor::factory()->create(['name' => $text]);
        $exporter = new VendorExporter(new ExportRecord, ['name' => 'Name'], []);

        // This one leaves text that already starts with an apostrophe as it is, since a spreadsheet does not run that.
        $this->assertSame([str_starts_with($text, "'") ? $text : $cell], $exporter($vendor));
    }
}
