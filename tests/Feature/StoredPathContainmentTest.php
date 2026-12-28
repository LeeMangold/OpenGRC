<?php

namespace Tests\Feature;

use App\Enums\AccessRequestStatus;
use App\Enums\TrustLevel;
use App\Enums\VendorDocumentType;
use App\Filament\Admin\Pages\Settings\ReportSettings;
use App\Filament\Resources\DataRequestResource\Pages\ViewDataRequest;
use App\Filament\Resources\TrustCenterDocumentResource\Pages\ViewTrustCenterDocument;
use App\Filament\Resources\VendorDocumentResource\Pages\ListVendorDocuments;
use App\Filament\Resources\VendorDocumentResource\Pages\ViewVendorDocument;
use App\Filament\Resources\VendorResource\Pages\ViewVendor;
use App\Filament\Resources\VendorResource\RelationManagers\VendorDocumentsRelationManager;
use App\Jobs\ExportAuditEvidenceJob;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\Program;
use App\Models\TrustCenterAccessRequest;
use App\Models\TrustCenterDocument;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Models\VendorUser;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

/**
 * Rows saved before upload paths were checked can name any private file. Code
 * that streams, embeds or deletes the file a record names must only do so
 * inside the folder that record type uploads to.
 */
class StoredPathContainmentTest extends TestCase
{
    use RefreshDatabase;

    /** Another record's private file, which a poisoned row names. */
    private const VICTIM = 'data-request-attachments/01HXYZ-victim.pdf';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Notification::fake();
        Mail::fake();

        config(['filesystems.default' => 'private']);
        Storage::fake('private');
        Storage::disk('private')->put(self::VICTIM, 'victim evidence');
    }

    /**
     * @param  list<string>  $permissions
     */
    protected function userWith(array $permissions): User
    {
        $role = Role::create(['name' => 'Only '.Str::random(8), 'guard_name' => 'web'])
            ->givePermissionTo($permissions);

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    protected function trustCenterDocument(string $path, TrustLevel $level = TrustLevel::PUBLIC): TrustCenterDocument
    {
        return TrustCenterDocument::create([
            'name' => 'SOC 2',
            'trust_level' => $level,
            'file_path' => $path,
            'file_name' => 'soc2.pdf',
            'is_active' => true,
        ]);
    }

    protected function vendorDocument(string $path, ?Vendor $vendor = null): VendorDocument
    {
        return VendorDocument::create([
            'vendor_id' => ($vendor ?? Vendor::factory()->create())->id,
            'document_type' => VendorDocumentType::OTHER,
            'name' => 'Pentest',
            'file_path' => $path,
            'file_name' => 'pentest.pdf',
        ]);
    }

    protected function legitimateFile(string $path): string
    {
        Storage::disk('private')->put($path, 'own file');

        return $path;
    }

    /**
     * Paths outside every document folder, including ones that only look inside.
     *
     * @return array<string, array{string}>
     */
    public static function poisonedDocumentPaths(): array
    {
        return [
            'another record type' => [self::VICTIM],
            'disk root' => ['firewall-config.pdf'],
            'traversal' => ['trust-center-documents/../'.self::VICTIM],
            'similar folder name' => ['trust-center-documents-old/a.pdf'],
        ];
    }

    #[Test]
    #[DataProvider('poisonedDocumentPaths')]
    public function public_trust_center_download_refuses_a_path_outside_its_folder(string $path): void
    {
        Storage::disk('private')->put('firewall-config.pdf', 'secret');
        Storage::disk('private')->put('trust-center-documents-old/a.pdf', 'secret');

        $this->get(route('trust-center.document.download', $this->trustCenterDocument($path)))->assertNotFound();
    }

    #[Test]
    public function public_trust_center_download_serves_its_own_file(): void
    {
        $document = $this->trustCenterDocument($this->legitimateFile('trust-center-documents/soc2.pdf'));

        $response = $this->get(route('trust-center.document.download', $document))->assertOk();
        $this->assertSame('own file', $response->streamedContent());
    }

    #[Test]
    public function protected_trust_center_download_is_limited_to_its_folder(): void
    {
        $poisoned = $this->trustCenterDocument(self::VICTIM, TrustLevel::PROTECTED);
        $own = $this->trustCenterDocument($this->legitimateFile('trust-center-documents/soc2.pdf'), TrustLevel::PROTECTED);
        $access = TrustCenterAccessRequest::create([
            'requester_name' => 'Pat Buyer',
            'requester_email' => 'pat@buyer.test',
            'requester_company' => 'Buyer',
            'status' => AccessRequestStatus::APPROVED,
            'access_token' => Str::random(40),
            'access_expires_at' => now()->addDay(),
        ]);
        $access->documents()->attach([$poisoned->id, $own->id]);
        $url = fn (TrustCenterDocument $document): string => URL::signedRoute('trust-center.protected-download', [$access, $document]);

        $this->get($url($poisoned))->assertNotFound();
        $this->assertNull($access->documents()->find($poisoned->id)->pivot->downloaded_at);

        $this->assertSame('own file', $this->get($url($own))->assertOk()->streamedContent());
    }

    #[Test]
    public function vendor_portal_download_is_limited_to_the_vendor_documents_folder(): void
    {
        $vendor = Vendor::factory()->create();
        $vendorUser = VendorUser::create([
            'vendor_id' => $vendor->id,
            'name' => 'Vendor Contact',
            'email' => 'contact@vendor.test',
            'password' => 'password-123456',
        ]);
        $poisoned = $this->vendorDocument(self::VICTIM, $vendor);
        $own = $this->vendorDocument($this->legitimateFile('vendor-documents/acme/pentest.pdf'), $vendor);

        $this->actingAs($vendorUser, 'vendor');

        $this->get(route('vendor.document.download', $poisoned))->assertNotFound();
        $this->assertSame('own file', $this->get(route('vendor.document.download', $own))->assertOk()->streamedContent());
    }

    #[Test]
    public function vendor_document_table_download_is_limited_to_its_folder(): void
    {
        $poisoned = $this->vendorDocument(self::VICTIM);
        $own = $this->vendorDocument($this->legitimateFile('vendor-documents/pentest.pdf'));
        $this->actingAs($this->userWith(['List Surveys', 'Read Surveys']));
        Filament::setCurrentPanel(Filament::getPanel('app'));

        Livewire::test(ListVendorDocuments::class)->assertOk()->call('mountAction', 'download', [], ['table' => true, 'recordKey' => (string) $poisoned->id])->assertNotFound();
        Livewire::test(ListVendorDocuments::class)->callTableAction('download', $own)->assertFileDownloaded('pentest.pdf', 'own file');
    }

    #[Test]
    public function vendor_document_page_download_is_limited_to_its_folder(): void
    {
        $poisoned = $this->vendorDocument(self::VICTIM);
        $own = $this->vendorDocument($this->legitimateFile('vendor-documents/pentest.pdf'));
        $this->actingAs($this->userWith(['List Surveys', 'Read Surveys']));
        Filament::setCurrentPanel(Filament::getPanel('app'));

        Livewire::test(ViewVendorDocument::class, ['record' => $poisoned->id])->assertOk()->call('mountAction', 'download')->assertNotFound();
        Livewire::test(ViewVendorDocument::class, ['record' => $own->id])->callAction('download')->assertFileDownloaded('pentest.pdf', 'own file');
    }

    #[Test]
    public function vendor_relation_manager_download_is_limited_to_its_folder(): void
    {
        $vendor = Vendor::factory()->create();
        $poisoned = $this->vendorDocument(self::VICTIM, $vendor);
        $own = $this->vendorDocument($this->legitimateFile('vendor-documents/pentest.pdf'), $vendor);
        $this->actingAs($this->userWith(['List Vendors', 'Read Vendors', 'List Surveys', 'Read Surveys']));
        Filament::setCurrentPanel(Filament::getPanel('app'));

        $page = fn () => Livewire::test(VendorDocumentsRelationManager::class, ['ownerRecord' => $vendor, 'pageClass' => ViewVendor::class]);

        $page()->assertOk()->call('mountAction', 'download', [], ['table' => true, 'recordKey' => (string) $poisoned->id])->assertNotFound();
        $page()->callTableAction('download', $own)->assertFileDownloaded('pentest.pdf', 'own file');
    }

    #[Test]
    public function trust_center_document_page_download_is_limited_to_its_folder(): void
    {
        $poisoned = $this->trustCenterDocument(self::VICTIM);
        $own = $this->trustCenterDocument($this->legitimateFile('trust-center-documents/soc2.pdf'));
        $this->actingAs($this->userWith(['Manage Trust Center']));
        Filament::setCurrentPanel(Filament::getPanel('app'));

        Livewire::test(ViewTrustCenterDocument::class, ['record' => $poisoned->id])->assertOk()->call('mountAction', 'download')->assertNotFound();
        Livewire::test(ViewTrustCenterDocument::class, ['record' => $own->id])->callAction('download')->assertFileDownloaded('soc2.pdf', 'own file');
    }

    // ---------------------------------------------------------------
    // Data request evidence
    // ---------------------------------------------------------------

    /**
     * @param  array<string, string>  $files  file name => stored path
     */
    protected function dataRequestWithAttachments(array $files): DataRequest
    {
        $audit = Audit::factory()->create();
        $item = AuditItem::factory()->create(['audit_id' => $audit->id]);
        $request = DataRequest::factory()->create(['audit_id' => $audit->id, 'audit_item_id' => $item->id, 'code' => 'DR-1']);
        $response = DataRequestResponse::factory()->create(['data_request_id' => $request->id, 'response' => '<p>Done</p>']);

        foreach ($files as $name => $path) {
            FileAttachment::create([
                'file_name' => $name,
                'file_path' => $path,
                'description' => 'Evidence',
                'audit_id' => $audit->id,
                'data_request_response_id' => $response->id,
            ]);
        }

        return $request;
    }

    #[Test]
    public function data_request_page_links_only_files_in_the_evidence_folders(): void
    {
        // On S3 the link is presigned, so it would open whatever the row names.
        config(['filesystems.default' => 's3']);
        Storage::fake('s3');
        foreach (['policies/secret.pdf', 'data-request-attachments/new.pdf', 'attachments/1730000000-ab/old.pdf'] as $path) {
            Storage::disk('s3')->put($path, 'x');
        }
        $request = $this->dataRequestWithAttachments([
            'poisoned.pdf' => 'policies/secret.pdf',
            'new.pdf' => 'data-request-attachments/new.pdf',
            'old.pdf' => 'attachments/1730000000-ab/old.pdf',
        ]);
        $this->actingAs($this->userWith(['List DataRequests', 'Read DataRequests']));
        Filament::setCurrentPanel(Filament::getPanel('app'));

        Livewire::test(ViewDataRequest::class, ['record' => $request->id])
            ->assertOk()
            ->assertSee('poisoned.pdf (not available)')
            ->assertDontSee('policies/secret.pdf')
            ->assertSee('data-request-attachments/new.pdf')
            ->assertSee('attachments/1730000000-ab/old.pdf');
    }

    #[Test]
    public function evidence_export_includes_only_files_in_the_evidence_folders(): void
    {
        setting(['storage.driver' => 's3']);
        config(['filesystems.default' => 's3']);
        Storage::fake('s3');
        $png = UploadedFile::fake()->image('a.png', 20, 20)->getContent();
        Storage::disk('s3')->put('policies/secret.txt', 'secret');
        Storage::disk('s3')->put('policies/secret.png', $png);
        Storage::disk('s3')->put('data-request-attachments/notes.txt', 'new notes');
        Storage::disk('s3')->put('attachments/1730000000-ab/old.txt', 'old notes');
        Storage::disk('s3')->put('data-request-attachments/photo.png', $png);

        $poisoned = $this->dataRequestWithAttachments(['secret.txt' => 'policies/secret.txt', 'secret.png' => 'policies/secret.png']);
        $legitimate = $this->dataRequestWithAttachments([
            'notes.txt' => 'data-request-attachments/notes.txt',
            'old.txt' => 'attachments/1730000000-ab/old.txt',
            'photo.png' => 'data-request-attachments/photo.png',
        ]);

        [$names, $images] = $this->exportedEvidence($poisoned);
        $this->assertNotContains('data_request_DR-1_secret.txt', $names);
        $this->assertSame(0, $images);

        [$names, $images] = $this->exportedEvidence($legitimate);
        $this->assertContains('data_request_DR-1_notes.txt', $names);
        $this->assertContains('data_request_DR-1_old.txt', $names);
        $this->assertGreaterThan(0, $images);
    }

    /**
     * Run the export job and return the ZIP's file names and the number of
     * images embedded in the data request PDF.
     *
     * @return array{list<string>, int}
     */
    protected function exportedEvidence(DataRequest $request): array
    {
        ExportAuditEvidenceJob::dispatchSync($request->audit_id, User::factory()->create()->id);

        $contents = Storage::disk('s3')->get("exports/audit_{$request->audit_id}/audit_{$request->audit_id}_data_requests.zip");
        $file = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($file, $contents);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file));
        $names = array_map(fn (int $index): string => (string) $zip->getNameIndex($index), range(0, $zip->numFiles - 1));
        $images = substr_count((string) $zip->getFromName('data_request_DR-1.pdf'), '/Subtype /Image');
        $zip->close();
        unlink($file);

        return [$names, $images];
    }

    // ---------------------------------------------------------------
    // Report logo
    // ---------------------------------------------------------------

    protected function reportSettingsPage(): mixed
    {
        $this->actingAs($this->userWith(['Manage Preferences']));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return Livewire::test(ReportSettings::class)->assertOk();
    }

    #[Test]
    public function report_logo_cannot_be_set_to_a_path_that_was_not_uploaded(): void
    {
        $this->reportSettingsPage()
            ->set('data.report.logo', ['forged' => self::VICTIM])
            ->call('save')
            ->assertHasErrors(['data.report.logo']);

        $this->assertNotSame(self::VICTIM, setting('report.logo'));
    }

    #[Test]
    public function report_logo_upload_is_saved_and_kept_on_the_next_save(): void
    {
        $this->reportSettingsPage()
            ->set('data.report.logo', [UploadedFile::fake()->image('logo.png')])
            ->call('save')
            ->assertHasNoErrors();

        $logo = setting('report.logo');
        $this->assertStringStartsWith('report-assets/', $logo);

        $this->reportSettingsPage()->call('save')->assertHasNoErrors();
        $this->assertSame($logo, setting('report.logo'));
        Storage::disk('private')->assertExists($logo);
    }

    #[Test]
    public function a_stored_logo_outside_the_folder_is_dropped_when_the_page_is_saved(): void
    {
        setting(['report.logo' => self::VICTIM]);

        $this->reportSettingsPage()->call('save')->assertHasNoErrors();

        $this->assertEmpty(setting('report.logo'));
        Storage::disk('private')->assertExists(self::VICTIM);
    }

    #[Test]
    public function removing_a_report_logo_never_deletes_another_file(): void
    {
        $other = $this->legitimateFile('policies/other.pdf');

        foreach ([['a' => self::VICTIM], ['a' => self::VICTIM, 'b' => $other], ['b' => $other, 'a' => self::VICTIM]] as $state) {
            $this->reportSettingsPage()
                ->set('data.report.logo', $state)
                ->call('callSchemaComponentMethod', 'form.report.logo', 'deleteUploadedFile', ['fileKey' => 'a']);
        }

        Storage::disk('private')->assertExists([self::VICTIM, $other]);
    }

    #[Test]
    public function removing_the_stored_report_logo_clears_the_setting_on_save_and_keeps_the_file(): void
    {
        $logo = $this->legitimateFile('report-assets/logo.png');
        setting(['report.logo' => $logo]);

        $page = $this->reportSettingsPage();
        $key = array_key_first($page->get('data.report.logo'));
        $page->call('callSchemaComponentMethod', 'form.report.logo', 'deleteUploadedFile', ['fileKey' => (string) $key]);
        $this->assertSame($logo, setting('report.logo'));

        $page->call('save')->assertHasNoErrors();
        $this->assertEmpty(setting('report.logo'));
        Storage::disk('private')->assertExists($logo);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function logoReports(): array
    {
        return ['audit' => ['audit'], 'ssp' => ['ssp'], 'risk report' => ['risk-report']];
    }

    #[Test]
    #[DataProvider('logoReports')]
    public function report_templates_use_the_logo_only_from_its_folder(string $report): void
    {
        $audit = Audit::factory()->create();
        $data = [
            'audit' => $audit,
            'auditItems' => collect(),
            'program' => Program::factory()->create(),
            'controls' => Control::query()->whereRaw('1 = 0')->get(),
            'risks' => collect(),
        ];
        $render = fn (): string => view("reports.{$report}", $data)->render();
        $default = 'src="'.public_path('img/logo.png').'"';

        setting(['report.logo' => self::VICTIM]);
        $this->assertTrue(str_contains($render(), $default));

        setting(['report.logo' => $this->legitimateFile('report-assets/logo.png')]);
        $html = $render();
        $this->assertFalse(str_contains($html, $default));
        $this->assertTrue(str_contains($html, '_logo.png"'));
    }

    #[Test]
    public function implementation_report_uses_the_logo_only_from_its_folder(): void
    {
        $render = fn (): string => view('reports.implementation-report', [
            'audit' => Audit::factory()->create(),
            'auditItems' => collect(),
        ])->render();

        setting(['report.logo' => '../private/'.self::VICTIM]);
        $this->assertTrue(str_contains($render(), 'src="'.public_path('img/logo.png').'"'));

        setting(['report.logo' => 'report-assets/logo.png']);
        $this->assertTrue(str_contains($render(), 'src="'.storage_path('app/public/report-assets/logo.png').'"'));
    }
}
