<?php

namespace Tests\Feature;

use App\Filament\Resources\AssetResource\Pages\EditAsset;
use App\Filament\Resources\AuditResource\Pages\ViewAudit;
use App\Filament\Resources\AuditResource\RelationManagers\AttachmentsRelationManager;
use App\Filament\Resources\DataRequestResponseResource\Pages\EditDataRequestResponse;
use App\Filament\Resources\VendorResource\Pages\EditVendor;
use App\Models\Asset;
use App\Models\Audit;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\User;
use App\Models\Vendor;
use App\Services\StoredPath;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * On S3 an upload field hands the browser a presigned link to the file its
 * record names, and nothing checks that link again. Rows saved before upload
 * paths were checked can name any file, so a field only links to files in the
 * folder it uploads to.
 */
class UploadFieldLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Notification::fake();
        Mail::fake();

        Storage::fake('s3')->buildTemporaryUrlsUsing(fn (string $path): string => "https://bucket.test/{$path}?signature=1");
        setting(['storage.driver' => 's3']);
        config(['filesystems.default' => 's3', 'filament.default_filesystem_disk' => 's3']);
        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    /**
     * @param  list<string>  $permissions
     */
    protected function signInWith(array $permissions): User
    {
        $role = Role::create(['name' => 'Only '.Str::random(8), 'guard_name' => 'web'])
            ->givePermissionTo($permissions);
        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);

        return $user;
    }

    protected function store(string $path): string
    {
        Storage::disk('s3')->put($path, 'contents');

        return $path;
    }

    /**
     * What the browser gets when the upload field loads its files.
     */
    protected function assertLinksTo(?string $path, Testable $page, string $field): void
    {
        $page->call('callSchemaComponentMethod', $field, 'getUploadedFiles');
        $files = array_values((array) data_get($page->effects, 'returns.0'));

        $this->assertCount(1, $files);
        $this->assertSame($path === null ? null : "https://bucket.test/{$path}?signature=1", $files[0]['url'] ?? null);
        $this->assertStringNotContainsString($path === null ? 'signature' : 'none', (string) json_encode($files[0]));
    }

    protected function attachment(string $path, int $auditId, ?int $responseId = null): FileAttachment
    {
        return FileAttachment::create([
            'description' => 'Evidence',
            'file_name' => basename($path),
            'file_path' => $this->store($path),
            'audit_id' => $auditId,
            'data_request_response_id' => $responseId,
        ]);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function responsePaths(): array
    {
        return [
            'own folder' => ['data-request-attachments/own.pdf', true],
            'folder before April 2025' => ['attachments/1712345678-ab/own.pdf', true],
            'evidence export' => ['exports/audit_1/x.zip', false],
            'another record type' => ['vendor-documents/pentest.pdf', false],
            'disk root' => ['firewall.pdf', false],
            'similar folder' => ['data-request-attachments-old/x.pdf', false],
        ];
    }

    #[Test]
    #[DataProvider('responsePaths')]
    public function response_evidence_links_only_to_its_upload_folders(string $path, bool $links): void
    {
        $requestee = $this->signInWith(['List DataRequestResponses', 'Read DataRequestResponses']);
        $response = DataRequestResponse::factory()->pending()->create(['requestee_id' => $requestee->id, 'response' => '<p>Attached.</p>']);
        $attachment = $this->attachment($path, $response->dataRequest->audit_id, $response->id);

        $page = Livewire::test(EditDataRequestResponse::class, ['record' => $response->getRouteKey()])->assertOk();
        $this->assertLinksTo($links ? $path : null, $page, "form.attachments.record-{$attachment->id}.file_path");

        // Saving leaves the path alone, whether or not it is shown.
        $page->set("data.attachments.record-{$attachment->id}.description", 'Updated')->call('save')->assertHasNoErrors();
        $this->assertSame('Updated', $attachment->fresh()->description);
        $this->assertSame($path, $attachment->fresh()->file_path);
    }

    #[Test]
    public function vendor_logo_links_only_to_its_upload_folder(): void
    {
        $this->signInWith(['List Vendors', 'Read Vendors', 'Update Vendors']);

        foreach (['vendor-logos/own.png' => true, 'data-request-attachments/victim.pdf' => false] as $path => $links) {
            $vendor = Vendor::factory()->create(['logo' => [$this->store($path)]]);
            $page = Livewire::test(EditVendor::class, ['record' => $vendor->getRouteKey()])->assertOk();
            $this->assertLinksTo($links ? $path : null, $page, 'form.logo');
        }
    }

    #[Test]
    public function asset_image_links_only_to_files_at_the_disk_root(): void
    {
        $this->signInWith(['List Assets', 'Read Assets', 'Update Assets']);

        foreach (['laptop.png' => true, 'data-request-attachments/victim.pdf' => false] as $path => $links) {
            $asset = Asset::create(['name' => 'Laptop', 'asset_tag' => $path, 'image_url' => $this->store($path)]);
            $page = Livewire::test(EditAsset::class, ['record' => $asset->getRouteKey()])->assertOk();
            $this->assertLinksTo($links ? $path : null, $page, 'form.image_url');
        }
    }

    /**
     * The list also shows the audit's response evidence and evidence exports.
     */
    #[Test]
    public function audit_attachment_links_only_to_files_of_its_audit(): void
    {
        $this->signInWith(['List Audits', 'Read Audits', 'List FileAttachments', 'Read FileAttachments']);
        [$audit, $other] = Audit::factory()->count(2)->create();

        foreach ([
            'report.pdf' => true,
            'data-request-attachments/evidence.pdf' => true,
            'attachments/1712345678-ab/evidence.pdf' => true,
            "exports/audit_{$audit->id}/evidence.zip" => true,
            "exports/audit_{$other->id}/evidence.zip" => false,
            "exports/audit_{$audit->id}1/evidence.zip" => false,
            'vendor-documents/pentest.pdf' => false,
        ] as $path => $links) {
            $attachment = $this->attachment($path, $audit->id);
            $page = Livewire::test(AttachmentsRelationManager::class, ['ownerRecord' => $audit, 'pageClass' => ViewAudit::class])
                ->mountTableAction('view', $attachment)
                ->assertSet('mountedActions.0.name', 'view');
            $this->assertLinksTo($links ? $path : null, $page, 'mountedActionSchema0.file_path');
        }
    }

    /**
     * @return array<string, array{?string, string, bool}>
     */
    public static function fieldFolders(): array
    {
        return [
            'survey answer' => ['survey-attachments', 'survey-attachments/a.pdf', true],
            'checklist answer stored by the survey page' => ['checklist-attachments', 'survey-attachments/a.pdf', true],
            'checklist answer on the survey page' => ['survey-attachments', 'checklist-attachments/a.pdf', true],
            'survey field, other folder' => ['survey-attachments', 'data-request-attachments/a.pdf', false],
            'file attachment with a folder per upload' => ['attachments/1712345678-ab', 'attachments/1700000000-zz/a.pdf', true],
            'file attachment, other folder' => ['attachments/1712345678-ab', 'exports/audit_1/a.zip', false],
            'traversal' => ['policies', 'policies/../exports/audit_1/a.zip', false],
            'root traversal' => [null, '../a.pdf', false],
            'nested folder' => ['policies', 'policies/2024/a.pdf', true],
        ];
    }

    #[Test]
    #[DataProvider('fieldFolders')]
    public function a_file_belongs_to_a_field_when_it_is_in_a_folder_the_field_stores_to(?string $directory, string $path, bool $belongs): void
    {
        $this->assertSame($belongs, StoredPath::isUploadOf(FileUpload::make('file')->directory($directory), $path));
    }
}
