<?php

namespace Tests\Feature;

use App\Enums\Applicability;
use App\Enums\Effectiveness;
use App\Enums\ResponseStatus;
use App\Enums\WorkflowStatus;
use App\Filament\Resources\ApplicationResource\Pages\EditApplication;
use App\Filament\Resources\AuditResource\Pages\ViewAudit;
use App\Filament\Resources\DataRequestResponseResource\Pages\EditDataRequestResponse;
use App\Http\Controllers\BundleController;
use App\Jobs\ExportAuditEvidenceJob;
use App\Models\Application;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\Standard;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToWriteFile;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * A disk answers a failed write with false. No record may then say that the file is there.
 */
class FailedFileWriteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['filesystems.default' => 'private']);
        Filament::setCurrentPanel('app');
        $this->breakDisk('private');
    }

    private function breakDisk(string $disk): void
    {
        Storage::fake($disk);
        $adapter = new class(Storage::disk($disk)->path('')) extends LocalFilesystemAdapter
        {
            public function write(string $path, string $contents, Config $config): void
            {
                throw UnableToWriteFile::atLocation($path, 'The bucket is full');
            }

            public function writeStream(string $path, $contents, Config $config): void
            {
                $this->write($path, '', $config);
            }
        };

        Storage::set($disk, new FilesystemAdapter(new Filesystem($adapter), $adapter, ['throw' => false]));
    }

    private function signInWith(string ...$permissions): User
    {
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $user = User::factory()->create()->givePermissionTo($permissions);
        $this->actingAs($user);

        return $user;
    }

    #[Test]
    public function an_audit_is_not_completed_without_its_report(): void
    {
        Exceptions::fake();
        $manager = $this->signInWith('List Audits', 'Read Audits', 'Update Audits');
        $audit = Audit::factory()->inProgress()->create(['manager_id' => $manager->id]);
        $control = Control::factory()->create(['effectiveness' => Effectiveness::UNKNOWN, 'applicability' => Applicability::UNKNOWN]);
        $item = AuditItem::factory()->for($audit)->create([
            'auditable_type' => Control::class, 'auditable_id' => $control->id, 'status' => WorkflowStatus::INPROGRESS,
            'effectiveness' => Effectiveness::EFFECTIVE, 'applicability' => Applicability::APPLICABLE,
        ]);

        Livewire::test(ViewAudit::class, ['record' => $audit->id])->assertOk()
            ->callAction('complete_audit')
            ->assertNotified('The audit was not completed')
            ->assertNoRedirect();

        Exceptions::assertReported(fn (UnableToWriteFile $exception): bool => str_contains($exception->getMessage(), 'The bucket is full'));
        $this->assertSame(WorkflowStatus::INPROGRESS, $audit->fresh()->status);
        $this->assertSame(WorkflowStatus::INPROGRESS, $item->fresh()->status);
        $this->assertSame(Effectiveness::UNKNOWN, $control->fresh()->effectiveness);
    }

    #[Test]
    public function an_audit_is_not_completed_through_the_api_without_its_report(): void
    {
        Exceptions::fake();
        $manager = User::factory()->create()->givePermissionTo(Permission::findOrCreate('Update Audits', 'web'));
        Sanctum::actingAs($manager);
        $audit = Audit::factory()->inProgress()->create(['title' => 'Audit', 'manager_id' => $manager->id]);
        $item = AuditItem::factory()->for($audit)->inProgress()->create();

        $this->putJson("/api/audits/{$audit->id}", ['title' => 'Renamed', 'status' => 'Completed'])
            ->assertStatus(500)
            ->assertExactJson(['message' => 'The final audit report could not be made or saved, so the audit was not changed. Please try again, or ask an administrator to check the file storage.']);

        Exceptions::assertReported(UnableToWriteFile::class);
        Exceptions::assertReportedCount(1);
        $this->assertSame([WorkflowStatus::INPROGRESS, 'Audit'], [$audit->refresh()->status, $audit->title]);
        $this->assertSame(WorkflowStatus::INPROGRESS, $item->fresh()->status);
    }

    #[Test]
    public function an_evidence_export_that_is_not_stored_is_not_attached(): void
    {
        setting(['storage.driver' => 's3']);
        $this->breakDisk('s3');
        $user = User::factory()->create();
        $audit = Audit::factory()->inProgress()->create();
        $request = DataRequest::factory()->create(['audit_id' => $audit->id, 'audit_item_id' => AuditItem::factory()->create(['audit_id' => $audit->id])->id]);
        DataRequestResponse::factory()->create(['data_request_id' => $request->id, 'status' => ResponseStatus::RESPONDED]);

        try {
            ExportAuditEvidenceJob::dispatchSync($audit->id, $user->id);
            $this->fail('The export was stored.');
        } catch (UnableToWriteFile $exception) {
            $this->assertStringContainsString('The bucket is full', $exception->getMessage());
        }

        $this->assertSame(0, FileAttachment::count());
        $this->assertSame([], glob(sys_get_temp_dir()."/audit_{$audit->id}_*"));
        $this->assertSame(['The evidence export failed'], $user->notifications->pluck('data.title')->all());
    }

    #[Test]
    public function a_response_does_not_name_evidence_that_is_not_stored(): void
    {
        Exceptions::fake();
        $requestee = $this->signInWith('List DataRequestResponses', 'Read DataRequestResponses');
        $response = DataRequestResponse::factory()->pending()->create(['requestee_id' => $requestee->id, 'response' => '<p>Attached.</p>']);

        Livewire::test(EditDataRequestResponse::class, ['record' => $response->getRouteKey()])->assertOk()
            ->set('data.attachments.new.description', 'Firewall rules')
            ->set('data.attachments.new.file_path', [UploadedFile::fake()->create('firewall.pdf', 10, 'application/pdf')])
            ->call('save')
            ->assertHasErrors(['data.attachments.new.file_path' => 'The file failed to upload.']);

        $this->assertSame(0, FileAttachment::count());
        Exceptions::assertReportedCount(1);
    }

    #[Test]
    public function an_application_does_not_name_a_logo_that_is_not_stored(): void
    {
        Exceptions::fake();
        $this->signInWith('List Applications', 'Read Applications', 'Update Applications');
        $application = Application::factory()->create(['logo' => null]);

        Livewire::test(EditApplication::class, ['record' => $application->getRouteKey()])->assertOk()
            ->set('data.logo', [UploadedFile::fake()->image('logo.png')])
            ->call('save')
            ->assertHasErrors(['data.logo' => 'The logo failed to upload.']);

        $this->assertEmpty($application->fresh()->logo);
        Exceptions::assertReportedCount(1);
    }

    #[Test]
    public function a_bundle_that_is_not_stored_is_an_error(): void
    {
        $standard = Standard::factory()->create();

        $this->assertStringContainsString('The bucket is full', BundleController::generate($standard->code)['error'] ?? 'No error');
    }
}
