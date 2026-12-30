<?php

namespace Tests\Feature;

use App\Enums\VendorDocumentStatus;
use App\Enums\VendorDocumentType;
use App\Models\Application;
use App\Models\Asset;
use App\Models\Audit;
use App\Models\FileAttachment;
use App\Models\Policy;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyAttachment;
use App\Models\SurveyQuestion;
use App\Models\SurveyTemplate;
use App\Models\TrustCenterDocument;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\DataManager\Filament\Admin\Pages\Import;
use Modules\DataManager\Services\ExportService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Whoever may read a record may read the file it names, so an import can only
 * name a file the record already has, or one in the record type's own upload
 * folder that no other record names.
 */
class DataImportFilePathTest extends TestCase
{
    use RefreshDatabase;

    private User $importer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('private');

        $this->importer = User::factory()->create();
        // The attachments in these tests are of audits that the importer manages.
        foreach (['Import Data', 'Create FileAttachments', 'Update FileAttachments'] as $permission) {
            $this->importer->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->importer);
    }

    /**
     * Import a CSV through the page and return its import result.
     *
     * @return array<string, mixed>
     */
    protected function import(string $entity, string $csv): array
    {
        $page = Livewire::test(Import::class)
            ->assertOk()
            ->set('entity_type', $entity)
            ->set('upload_file', [UploadedFile::fake()->createWithContent('import.csv', $csv)]);

        // A field that is not offered can still be mapped by the browser.
        foreach ($page->get('csv_headers') as $index => $header) {
            $page->call('updateMapping', $index, $header);
        }

        $page->call('save');
        $result = $page->get('import_result');
        $this->assertIsArray($result);

        return $result;
    }

    /**
     * @param  array<string, mixed>  ...$rows
     */
    protected function csv(array ...$rows): string
    {
        $lines = [array_keys($rows[0]), ...array_map(array_values(...), $rows)];

        return implode("\n", array_map(
            fn (array $line): string => implode(',', array_map(fn (mixed $value): string => '"'.str_replace('"', '""', (string) $value).'"', $line)),
            $lines,
        ))."\n";
    }

    /**
     * @param  array<string, mixed>  $result
     */
    protected function assertRefused(array $result, string $message): void
    {
        $this->assertSame(0, $result['success_count']);
        $this->assertSame(1, $result['error_count']);
        $this->assertStringContainsString($message, (string) reset($result['errors']));
    }

    /**
     * @param  array<string, mixed>  $result
     */
    protected function assertImported(array $result, int $rows = 1): void
    {
        $this->assertSame([], $result['errors']);
        $this->assertSame($rows, $result['success_count']);
        $this->assertFalse($result['rolled_back']);
    }

    protected function ownAudit(): Audit
    {
        return Audit::factory()->create(['manager_id' => $this->importer->id]);
    }

    protected function attachment(string $path, ?Audit $audit = null): FileAttachment
    {
        return FileAttachment::create([
            'description' => 'Evidence',
            'file_name' => basename($path),
            'file_path' => $path,
            'audit_id' => ($audit ?? $this->ownAudit())->id,
        ]);
    }

    protected function vendorDocument(string $path, string $name = 'SOC 2'): VendorDocument
    {
        return VendorDocument::create([
            'vendor_id' => Vendor::factory()->create()->id,
            'document_type' => VendorDocumentType::OTHER,
            'name' => $name,
            'file_path' => $path,
            'file_name' => basename($path),
            'status' => VendorDocumentStatus::PENDING,
        ]);
    }

    /**
     * A CSV row for a new record of each type that has a stored path column.
     *
     * @return array<string, mixed>
     */
    protected function newRow(string $entity, string $path): array
    {
        return match ($entity) {
            'file_attachments' => ['audit_id' => $this->ownAudit()->id, 'description' => 'New', 'file_name' => 'x', 'file_path' => $path],
            'vendor_documents' => ['vendor_id' => Vendor::factory()->create()->id, 'document_type' => 'other', 'name' => 'New', 'status' => 'pending', 'file_name' => 'x', 'file_path' => $path],
            'policies' => ['code' => 'NEW-1', 'name' => 'New', 'document_type' => 'policy', 'document_path' => $path],
            'vendors' => ['name' => 'New', 'vendor_manager_id' => $this->importer->id, 'status' => 'Accepted', 'risk_rating' => 'Low', 'logo' => $path],
            default => ['name' => 'New', 'asset_tag' => 'NEW-1', 'is_active' => 'true', 'encryption_enabled' => 'false', 'antivirus_installed' => 'false', 'image_url' => $path],
        };
    }

    /**
     * @return array<string, array{string, class-string<Model>, string, string}>
     */
    public static function newFiles(): array
    {
        return [
            'evidence' => ['file_attachments', FileAttachment::class, 'file_path', 'data-request-attachments/new.pdf'],
            'older evidence' => ['file_attachments', FileAttachment::class, 'file_path', 'attachments/1712345678-ab/new.pdf'],
            'audit attachment' => ['file_attachments', FileAttachment::class, 'file_path', 'new.pdf'],
            'vendor document' => ['vendor_documents', VendorDocument::class, 'file_path', 'vendor-documents/new.pdf'],
            'policy' => ['policies', Policy::class, 'document_path', 'policies/new.pdf'],
            'vendor logo' => ['vendors', Vendor::class, 'logo', 'vendor-logos/new.png'],
            'asset image' => ['assets', Asset::class, 'image_url', 'new.png'],
        ];
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[Test]
    #[DataProvider('newFiles')]
    public function a_new_record_can_name_an_unclaimed_file_in_its_own_folder(string $entity, string $model, string $column, string $path): void
    {
        $this->assertImported($this->import($entity, $this->csv($this->newRow($entity, $path))));

        $this->assertSame($path, $model::query()->latest('id')->firstOrFail()->getAttribute($column));
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[Test]
    #[DataProvider('newFiles')]
    public function a_new_record_cannot_name_a_file_outside_its_own_folder(string $entity, string $model, string $column, string $path): void
    {
        foreach (['survey-attachments/victim.pdf', 'report-assets/logo.png', dirname($path).'/../policies/../vendor-logos/x.png', '/etc/passwd', 'https://example.com/x.png'] as $forged) {
            $this->assertRefused($this->import($entity, $this->csv($this->newRow($entity, $forged))), 'upload folder');
            $this->assertFalse($model::query()->where($column, 'like', '%'.basename($forged).'%')->exists());
        }
    }

    #[Test]
    public function audit_exports_and_reports_cannot_be_newly_named(): void
    {
        $audit = $this->ownAudit();
        $export = $this->attachment("exports/audit_{$audit->id}/evidence.zip", $audit);

        foreach (["exports/audit_{$audit->id}/other.zip", "audit_reports/AuditReport-{$audit->id}.pdf"] as $path) {
            $this->assertRefused($this->import('file_attachments', $this->csv($this->newRow('file_attachments', $path))), 'audit export or report');
        }

        // The row the export job made keeps its file, so an export of the table can be imported again.
        $this->assertImported($this->import('file_attachments', $this->csv([
            'id' => $export->id, 'audit_id' => $audit->id, 'description' => 'Changed', 'file_path' => $export->file_path,
        ])));
        $this->assertSame('Changed', $export->fresh()->description);
    }

    /**
     * Records that can already name the file, each with a path an importable
     * type could otherwise claim.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function claimedFiles(): array
    {
        return [
            'evidence' => ['attachment', 'file_attachments', 'data-request-attachments/victim.pdf'],
            'audit attachment named by an asset' => ['attachment', 'assets', 'victim.pdf'],
            'asset image named by an attachment' => ['asset', 'file_attachments', 'victim.png'],
            'deleted asset' => ['deleted asset', 'assets', 'victim.png'],
            'vendor document' => ['vendor document', 'vendor_documents', 'vendor-documents/victim.pdf'],
            'deleted vendor document' => ['deleted vendor document', 'vendor_documents', 'vendor-documents/victim.pdf'],
            'trust center document' => ['trust center document', 'vendor_documents', 'vendor-documents/victim.pdf'],
            'survey answer' => ['survey answer', 'vendor_documents', 'vendor-documents/victim.pdf'],
            'policy' => ['policy', 'policies', 'policies/victim.pdf'],
            'deleted policy' => ['deleted policy', 'policies', 'policies/victim.pdf'],
            'vendor logo' => ['vendor', 'vendors', 'vendor-logos/victim.png'],
            'vendor logo with an accented name' => ['vendor', 'vendors', 'vendor-logos/viktimé.png'],
            'deleted vendor logo' => ['deleted vendor', 'vendors', 'vendor-logos/victim.png'],
            'application logo' => ['application', 'vendors', 'vendor-logos/victim.png'],
        ];
    }

    #[Test]
    #[DataProvider('claimedFiles')]
    public function a_file_another_record_names_is_refused(string $owner, string $entity, string $path): void
    {
        $record = match (str_replace('deleted ', '', $owner)) {
            'attachment' => $this->attachment($path),
            'asset' => Asset::create(['name' => 'Laptop', 'asset_tag' => 'A-1', 'image_url' => $path]),
            'vendor document' => $this->vendorDocument($path),
            'trust center document' => TrustCenterDocument::create(['name' => 'SOC 2', 'file_path' => $path, 'file_name' => 'victim.pdf', 'uploaded_by' => $this->importer->id]),
            'survey answer' => $this->surveyAttachment($path),
            'policy' => Policy::factory()->create(['document_path' => $path]),
            'vendor' => Vendor::factory()->create(['logo' => $path]),
            default => Application::factory()->create(['logo' => [$path]]),
        };
        if (str_starts_with($owner, 'deleted ')) {
            $record->delete();
            $this->assertSoftDeleted($record);
        }

        $this->assertRefused($this->import($entity, $this->csv($this->newRow($entity, $path))), 'another record');
    }

    protected function surveyAttachment(string $path): SurveyAttachment
    {
        $template = SurveyTemplate::create(['title' => 'Review', 'created_by_id' => $this->importer->id]);
        $question = SurveyQuestion::create(['survey_template_id' => $template->id, 'question_text' => 'File', 'question_type' => 'file']);
        $survey = Survey::create(['survey_template_id' => $template->id, 'title' => 'Review', 'created_by_id' => $this->importer->id]);
        $answer = SurveyAnswer::create(['survey_id' => $survey->id, 'survey_question_id' => $question->id]);

        return SurveyAttachment::create(['survey_answer_id' => $answer->id, 'file_name' => 'victim.pdf', 'file_path' => $path]);
    }

    #[Test]
    public function an_existing_record_cannot_be_pointed_at_another_file(): void
    {
        $victim = $this->attachment('data-request-attachments/victim.pdf');
        $own = $this->attachment('data-request-attachments/own.pdf');
        $row = ['id' => $own->id, 'audit_id' => $own->audit_id, 'description' => 'Changed'];

        $this->assertRefused($this->import('file_attachments', $this->csv([...$row, 'file_path' => $victim->file_path])), 'another record');
        $this->assertSame('Evidence', $own->fresh()->description);

        $this->assertImported($this->import('file_attachments', $this->csv([...$row, 'file_path' => 'data-request-attachments/moved.pdf'])));
        $this->assertSame('data-request-attachments/moved.pdf', $own->fresh()->file_path);
    }

    /**
     * A row whose id is unknown is matched on its name, so the id column does not
     * decide which record already has the file.
     */
    #[Test]
    public function the_record_that_is_updated_decides_which_file_it_has(): void
    {
        $victim = $this->vendorDocument('vendor-documents/victim.pdf', 'Pentest');
        $own = $this->vendorDocument('vendor-documents/own.pdf');

        $this->assertRefused($this->import('vendor_documents', $this->csv([
            'id' => $victim->id + 100, 'vendor_id' => $own->vendor_id, 'document_type' => 'other', 'name' => $own->name,
            'status' => 'pending', 'file_name' => 'x', 'file_path' => $victim->file_path,
        ])), 'another record');
        $this->assertSame('vendor-documents/own.pdf', $own->fresh()->file_path);
    }

    #[Test]
    public function only_the_first_of_two_rows_gets_the_same_file(): void
    {
        $rows = array_map(fn (int $i): array => [
            'code' => "NEW-{$i}", 'name' => "New {$i}", 'document_type' => 'policy', 'document_path' => 'policies/'.($i > 11 ? 'same' : $i).'.pdf',
        ], range(1, 13));

        $result = $this->import('policies', $this->csv(...$rows));

        $this->assertSame(12, $result['success_count']);
        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('another record', (string) reset($result['errors']));
        $this->assertSame('NEW-12', Policy::where('document_path', 'policies/same.pdf')->sole()->code);
        $this->assertFalse(Policy::where('code', 'NEW-13')->exists());
    }

    /**
     * Every column of the entity, as the export page writes it.
     */
    protected function export(string $entity, string $table): string
    {
        return app(ExportService::class)->export(User::factory()->create()->assignRole(Role::findOrCreate('Super Admin', 'web')), $entity, Schema::getColumnListing($table));
    }

    #[Test]
    public function an_export_can_be_imported_again(): void
    {
        // Including files that could not be claimed now: outside the folder, or
        // named by two records.
        $attachments = [
            $this->attachment('data-request-attachments/a.pdf'),
            $this->attachment('data-request-attachments/a.pdf'),
            $this->attachment('older/a.pdf'),
            $this->attachment('a.pdf'),
        ];
        $document = $this->vendorDocument('vendor-documents/a.pdf');
        $policy = Policy::factory()->create(['document_path' => 'policies/a.pdf']);
        $logos = ['vendor-logos/a.png', ['vendor-logos/b.png'], null];
        $vendors = array_map(fn (mixed $logo): Vendor => Vendor::factory()->create(['logo' => $logo, 'name' => 'V'.json_encode($logo)]), $logos);

        $this->assertImported($this->import('file_attachments', $this->export('file_attachments', 'file_attachments')), 4);
        $this->assertImported($this->import('vendor_documents', $this->export('vendor_documents', 'vendor_documents')));
        $this->assertImported($this->import('policies', $this->export('policies', 'policies')));
        $this->assertImported($this->import('vendors', $this->export('vendors', 'vendors')), Vendor::count());

        foreach ([...$attachments, $document] as $record) {
            $this->assertSame($record->file_path, $record->fresh()->file_path);
        }
        $this->assertSame('policies/a.pdf', $policy->fresh()->document_path);
        foreach ($vendors as $i => $vendor) {
            $this->assertSame($logos[$i], $vendor->fresh()->logo);
        }
    }

    #[Test]
    public function an_empty_path_column_still_imports(): void
    {
        $policy = Policy::factory()->create(['document_path' => 'policies/a.pdf']);
        $vendor = Vendor::factory()->create(['logo' => 'vendor-logos/a.png']);

        $this->assertImported($this->import('policies', $this->csv(['code' => $policy->code, 'name' => 'Renamed', 'document_type' => 'policy', 'document_path' => ''])));
        $this->assertImported($this->import('vendors', $this->csv([...$this->newRow('vendors', ''), 'name' => $vendor->name])));

        $this->assertSame('Renamed', $policy->fresh()->name);
        $this->assertNull($policy->fresh()->document_path);
        $this->assertNull($vendor->fresh()->logo);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function logoLists(): array
    {
        return [
            'one of two' => ['["vendor-logos/new.png","vendor-logos/victim.png"]', 'another record'],
            'as a key' => ['{"vendor-logos/victim.png":"vendor-logos/new.png"}', 'another record'],
            'outside the folder' => ['["policies/victim.pdf"]', 'upload folder'],
            'nested' => ['[["vendor-logos/victim.png"]]', 'file path'],
            'number' => ['5', 'file path'],
        ];
    }

    #[Test]
    #[DataProvider('logoLists')]
    public function every_file_in_a_logo_list_is_checked(string $logo, string $message): void
    {
        Vendor::factory()->create(['logo' => 'vendor-logos/victim.png']);
        $own = Vendor::factory()->create(['logo' => 'vendor-logos/own.png']);
        $row = [...$this->newRow('vendors', $logo), 'name' => $own->name];

        $this->assertRefused($this->import('vendors', $this->csv($row)), $message);
        $this->assertSame('vendor-logos/own.png', $own->fresh()->logo);

        $this->assertImported($this->import('vendors', $this->csv([...$row, 'logo' => '["vendor-logos/own.png","vendor-logos/new.png"]'])));
        $this->assertSame(['vendor-logos/own.png', 'vendor-logos/new.png'], $own->fresh()->logo);
    }

    #[Test]
    public function the_import_page_needs_its_permission(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(Import::class)->assertForbidden();
    }
}
