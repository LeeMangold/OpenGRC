<?php

namespace Tests\Feature;

use App\Models\Audit;
use App\Models\DataRequest;
use App\Models\Policy;
use App\Models\Risk;
use App\Models\Standard;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use League\Csv\Writer;
use Livewire\Livewire;
use Modules\DataManager\Filament\Admin\Pages\Import;
use Modules\DataManager\Services\ImportService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Within one file, a record is written by the row it belongs to and by no other row.
 */
class DataImportDuplicateCodesTest extends TestCase
{
    use RefreshDatabase;

    private const string SAME_KEY = 'Another row in this file has the same code. Add the id column to say which record each row is for.';

    private const string SAME_ID = 'Another row in this file is already for the record with this id.';

    private const string ID_IS_TAKEN = 'The id in this row was given to a new record of another row in this file. Give every row an id, or none of them.';

    private User $importer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->importer = User::factory()->create();
        $this->importer->givePermissionTo('Import Data', 'Create Standards', 'Update Standards', 'Create Policies', 'Update Policies', 'Create Risks', 'Create Surveys', 'Update Surveys');
        $this->actingAs($this->importer);
    }

    #[Test]
    public function two_requests_of_an_audit_with_the_same_code_stay_two_requests(): void
    {
        $this->importer->givePermissionTo('Create DataRequests', 'Update DataRequests');
        $audit = $this->audit();

        $this->assertImported($this->import('data_requests', [
            $this->requestRow($audit, 501, 'First'),
            $this->requestRow($audit, 502, 'Second'),
        ]), 2);

        $this->assertSame(['First', 'Second'], DataRequest::orderBy('details')->pluck('details')->all());

        // The same file again updates both, each by its own row.
        $this->assertImported($this->import('data_requests', [
            $this->requestRow($audit, 502, 'Second again'),
            $this->requestRow($audit, 501, 'First again'),
        ]), 2);

        $this->assertSame([501 => 'First again', 502 => 'Second again'], DataRequest::orderBy('id')->pluck('details', 'id')->all());
    }

    #[Test]
    public function rows_with_unknown_ids_do_not_share_the_record_they_match_by_code(): void
    {
        $existing = self::standard('STD-1');

        $this->assertImported($this->import('standards', [
            self::row('STD-1', 'First', 501),
            self::row('STD-1', 'Second', 502),
        ]), 2);

        $this->assertEquals([$existing->id => 'First', 502 => 'Second'], Standard::pluck('name', 'id')->all());
    }

    #[Test]
    #[TestWith([null, null, false])]
    #[TestWith([501, null, false])]
    #[TestWith([null, 501, false])]
    #[TestWith([null, null, true])]
    #[TestWith([501, null, true])]
    #[TestWith([null, 501, true])]
    public function rows_with_the_same_code_need_an_id(?int $first, ?int $second, bool $exists): void
    {
        if ($exists) {
            self::standard('STD-1');
        }

        $result = $this->import('standards', [self::row('STD-1', 'First', $first), self::row('STD-1', 'Second', $second), ...self::fillers()]);

        $this->assertRefused(self::SAME_KEY, $result);
        $this->assertSame('First', Standard::where('code', 'STD-1')->sole()->name);
    }

    #[Test]
    public function the_message_names_the_column_that_is_the_same(): void
    {
        $row = ['name' => 'Report', 'vendor_id' => Vendor::factory()->create()->id, 'document_type' => 'other', 'status' => 'pending', 'file_name' => 'a.pdf'];

        $result = $this->import('vendor_documents', [
            [...$row, 'file_path' => 'vendor-documents/a.pdf'],
            [...$row, 'file_path' => 'vendor-documents/b.pdf'],
        ]);

        $this->assertSame([str_replace('code', 'name', self::SAME_KEY)], array_values($result['errors']));
    }

    #[Test]
    public function the_last_row_with_the_same_id_wins(): void
    {
        $existing = self::standard('STD-1');

        $this->assertImported($this->import('standards', [
            self::row('STD-1', 'First', $existing->id),
            self::row('STD-1', 'Second', $existing->id),
            self::row('STD-2', 'First', 501),
            self::row('STD-2', 'Second', 501),
        ]), 4);

        $this->assertEquals([$existing->id => 'Second', 501 => 'Second'], Standard::pluck('name', 'id')->all());
    }

    #[Test]
    public function an_id_that_a_new_record_got_by_chance_is_not_the_id_of_a_later_row(): void
    {
        $match = self::standard('STD-3');
        $next = $match->id + 1;

        // The first row has no id, so its new record gets the one that the second row names.
        $result = $this->import('standards', [
            self::row('STD-1', 'First'),
            self::row('STD-2', 'Second', $next),
            self::row('STD-3', 'Third', $next),
            ...self::fillers(),
        ]);

        // The third row finds its own record by its code, as with any id that is not in use.
        $this->assertRefused(self::ID_IS_TAKEN, $result);
        $this->assertSame('STD-1', Standard::findOrFail($next)->code);
        $this->assertSame('Third', $match->fresh()->name);
        $this->assertSame(0, Standard::where('code', 'STD-2')->count());
    }

    #[Test]
    #[TestWith([null, self::SAME_KEY])]
    #[TestWith([501, self::SAME_ID])]
    public function a_record_that_a_row_matched_by_code_is_not_written_by_the_row_with_its_id(?int $id, string $message): void
    {
        $existing = self::standard('STD-1');

        $result = $this->import('standards', [self::row('STD-1', 'First', $id), self::row('STD-1', 'Second', $existing->id), ...self::fillers()]);

        $this->assertRefused($message, $result);
        $this->assertSame('First', Standard::where('code', 'STD-1')->sole()->name);
    }

    #[Test]
    public function a_row_without_a_code_does_not_write_the_record_of_another_row(): void
    {
        $this->importer->givePermissionTo('Update DataRequests', 'Create DataRequests');
        $audit = $this->audit();
        $existing = DataRequest::factory()->create(['code' => 'DR-1', 'audit_id' => $audit->id]);
        $fillers = array_map(fn (int $i): array => [...$this->requestRow($audit, null, 'Filler'), 'code' => "NEW-{$i}"], range(1, 11));

        $result = $this->import('data_requests', [
            [...$this->requestRow($audit, 501, 'First'), 'code' => 'DR-1'],
            [...$this->requestRow($audit, $existing->id, 'Second'), 'code' => ''],
            ...$fillers,
        ]);

        $this->assertRefused(self::SAME_ID, $result);
        $this->assertSame('First', $existing->fresh()->details);
    }

    #[Test]
    public function a_code_of_two_records_stays_unclear_when_a_row_has_one_of_them(): void
    {
        $first = self::standard('STD-1');
        $second = self::standard('STD-1');

        $result = $this->import('standards', [self::row('STD-1', 'First', $first->id), self::row('STD-1', 'Second', 501), ...self::fillers()]);

        $this->assertRefused('More than one record has this code. Add the id column to say which one the row is for.', $result);
        $this->assertSame(['First', 'Before'], [$first->fresh()->name, $second->fresh()->name]);
    }

    #[Test]
    public function a_code_that_must_be_unique_says_so(): void
    {
        $scores = array_fill_keys(['inherent_likelihood', 'inherent_impact', 'residual_likelihood', 'residual_impact', 'inherent_risk', 'residual_risk'], 3);
        $row = fn (int $id, string $code): array => ['id' => $id, 'code' => $code, 'name' => "Name {$id}", 'status' => 'Not Assessed', 'is_active' => 1, ...$scores];

        $result = $this->import('risks', [
            $row(501, 'R-1'), $row(502, 'R-1'),
            ...array_map(fn (int $i): array => $row(600 + $i, "NEW-{$i}"), range(1, 11)),
        ]);

        $this->assertRefused('Another row in this file has the same code. Each record needs its own code.', $result);
        $this->assertSame([501], Risk::where('code', 'R-1')->pluck('id')->all());
    }

    #[Test]
    public function a_code_that_a_deleted_record_still_has_says_so(): void
    {
        $deleted = Policy::factory()->create(['code' => 'P-1']);
        $deleted->delete();
        $this->assertSoftDeleted($deleted);
        $row = fn (int $id, string $code): array => ['id' => $id, 'code' => $code, 'name' => "Name {$id}", 'document_type' => 'policy'];

        $result = $this->import('policies', [$row(501, 'P-1'), ...array_map(fn (int $i): array => $row(600 + $i, "NEW-{$i}"), range(1, 11))]);

        $this->assertRefused('Another record, possibly a deleted one, has the same code. Each record needs its own code.', $result);
    }

    #[Test]
    public function each_import_starts_without_the_rows_of_the_last_one(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'import');
        $this->assertIsString($file);
        file_put_contents($file, self::csv([self::row('STD-1', 'New')]));
        $service = app(ImportService::class);

        foreach (range(1, 2) as $run) {
            $result = $service->import($this->importer, 'standards', $file, ['id', 'code', 'name', 'authority', 'description', 'status']);
            $this->assertSame([], $result->getErrors(), "Run {$run}");
        }

        unlink($file);
        $this->assertSame(1, Standard::where('code', 'STD-1')->count());
    }

    #[Test]
    public function a_row_that_becomes_a_new_record_takes_the_permission_to_create_it(): void
    {
        $this->importer->givePermissionTo('Update DataRequests');
        $audit = $this->audit();
        $existing = DataRequest::factory()->create(['code' => 'DR-1', 'audit_id' => $audit->id]);
        $rows = [$this->requestRow($audit, $existing->id, 'First'), $this->requestRow($audit, 502, 'Second')];

        $result = $this->import('data_requests', $rows);
        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('You cannot add data requests to this audit.', (string) reset($result['errors']));
        $this->assertSame(1, DataRequest::count());

        $this->importer->givePermissionTo('Create DataRequests');
        $this->assertImported($this->import('data_requests', $rows), 2);
        $this->assertSame(['First', 'Second'], DataRequest::orderBy('details')->pluck('details')->all());
    }

    #[Test]
    public function a_row_that_becomes_a_new_record_cannot_name_the_file_of_the_first(): void
    {
        $vendor = Vendor::factory()->create();
        $row = [
            'id' => 501, 'name' => 'Report', 'vendor_id' => $vendor->id, 'document_type' => 'other', 'status' => 'pending',
            'file_name' => 'a.pdf', 'file_path' => 'vendor-documents/a.pdf',
        ];

        $result = $this->import('vendor_documents', [$row, [...$row, 'id' => 502]]);
        $this->assertSame(["The file 'vendor-documents/a.pdf' in file_path already belongs to another record."], array_values($result['errors']));

        $this->assertImported($this->import('vendor_documents', [$row, [...$row, 'id' => 502, 'file_path' => 'vendor-documents/b.pdf']]), 2);
        $this->assertSame([501 => 'vendor-documents/a.pdf', 502 => 'vendor-documents/b.pdf'], VendorDocument::orderBy('id')->pluck('file_path', 'id')->all());
    }

    private function audit(): Audit
    {
        return Audit::factory()->create(['manager_id' => $this->importer->id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function requestRow(Audit $audit, ?int $id, string $details): array
    {
        return [
            'id' => $id, 'code' => 'DR-1', 'audit_id' => $audit->id, 'details' => $details, 'status' => 'Pending',
            'created_by_id' => $this->importer->id, 'assigned_to_id' => $this->importer->id,
        ];
    }

    private static function standard(string $code): Standard
    {
        return Standard::factory()->create(['code' => $code, 'name' => 'Before']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(string $code, string $name, ?int $id = null): array
    {
        return ['id' => $id, 'code' => $code, 'name' => $name, 'authority' => 'Somebody', 'description' => 'Text', 'status' => 'Draft'];
    }

    /**
     * Rows that succeed, so that one refused row does not undo the file.
     *
     * @return list<array<string, mixed>>
     */
    private static function fillers(): array
    {
        return array_map(fn (int $i): array => self::row("FILLER-{$i}", "Filler {$i}"), range(1, 11));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private static function csv(array $rows): string
    {
        $csv = Writer::createFromString();
        $csv->insertOne(array_keys($rows[0]));
        $csv->insertAll(array_map(array_values(...), $rows));

        return $csv->toString();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function import(string $entity, array $rows): array
    {
        $page = Livewire::test(Import::class);
        $page->assertOk();
        $page->set('entity_type', $entity);
        $page->set('upload_file', [UploadedFile::fake()->createWithContent('import.csv', self::csv($rows))]);
        $page->call('save');
        $result = $page->get('import_result');
        $this->assertIsArray($result);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function assertImported(array $result, int $rows): void
    {
        $this->assertSame([], $result['errors']);
        $this->assertSame($rows, $result['success_count']);
        $this->assertFalse($result['rolled_back']);
    }

    /**
     * One row was refused, and the others were kept.
     *
     * @param  array<string, mixed>  $result
     */
    private function assertRefused(string $message, array $result): void
    {
        $this->assertSame([$message], array_values($result['errors']));
        $this->assertFalse($result['rolled_back']);
    }
}
