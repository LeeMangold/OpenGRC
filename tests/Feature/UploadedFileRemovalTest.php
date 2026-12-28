<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\Settings\ReportSettings;
use App\Filament\Resources\ApplicationResource\Pages\EditApplication;
use App\Filament\Resources\DataRequestResponseResource\Pages\EditDataRequestResponse;
use App\Filament\Resources\VendorResource\Pages\EditVendor;
use App\Models\Application;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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
 * Removing a file from an upload field only changes the form. It never deletes
 * a stored file: not the removed one, which the record names until it is saved,
 * and not one that is left in the field, which can be any path a client sent.
 */
class UploadedFileRemovalTest extends TestCase
{
    use RefreshDatabase;

    /** Another record's private file. */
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
        $this->store(self::VICTIM);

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
        Storage::disk('private')->put($path, 'contents');

        return $path;
    }

    /**
     * Press the remove button of one file in an upload field.
     */
    protected function remove(Testable $page, string $field, string $fileKey): Testable
    {
        return $page->call('callSchemaComponentMethod', $field, 'deleteUploadedFile', ['fileKey' => $fileKey]);
    }

    /**
     * Upload a file next to a path the client put in the field, and remove the
     * upload again.
     */
    protected function assertRemovingAnUploadKeeps(string $path, Testable $page, string $field, string $state): void
    {
        $page->set($state, ['left' => $path])->set("{$state}.upload", UploadedFile::fake()->image('a.png'));

        $this->remove($page, $field, 'upload')->assertSet($state, ['left' => $path]);

        Storage::disk('private')->assertExists($path);
    }

    /**
     * @return array<string, array{class-string<Vendor|Application>, class-string, string, string}>
     */
    public static function logoPages(): array
    {
        return [
            'vendor' => [Vendor::class, EditVendor::class, 'Vendors', 'vendor-logos/logo.png'],
            'application' => [Application::class, EditApplication::class, 'Applications', 'application-logos/logo.png'],
        ];
    }

    /**
     * @param  class-string<Vendor|Application>  $model
     * @param  class-string  $page
     */
    #[Test]
    #[DataProvider('logoPages')]
    public function removing_a_logo_deletes_no_stored_file(string $model, string $page, string $permission, string $logo): void
    {
        $this->store($logo);
        $record = $model::factory()->create(['logo' => [$logo]]);
        $this->signInWith(["List {$permission}", "Read {$permission}", "Update {$permission}"]);
        $open = fn (): Testable => Livewire::test($page, ['record' => $record->getRouteKey()])->assertOk();

        $this->assertRemovingAnUploadKeeps(self::VICTIM, $open(), 'form.logo', 'data.logo');

        $edit = $open();
        $this->remove($edit, 'form.logo', (string) array_key_first($edit->get('data.logo')))->assertSet('data.logo', []);
        Storage::disk('private')->assertExists($logo);
        $this->assertSame([$logo], $record->fresh()->logo);

        $edit->call('save')->assertHasNoErrors();
        $this->assertEmpty($record->fresh()->logo);
        Storage::disk('private')->assertExists($logo);
    }

    #[Test]
    public function removing_response_evidence_deletes_no_stored_file(): void
    {
        $requestee = $this->signInWith(['List DataRequestResponses', 'Read DataRequestResponses']);
        $response = DataRequestResponse::factory()->pending()->create(['requestee_id' => $requestee->id, 'response' => '<p>Attached.</p>']);
        $own = $this->store('data-request-attachments/01HXYZ-own.pdf');
        $attachment = FileAttachment::create([
            'description' => 'Evidence',
            'file_name' => 'own.pdf',
            'file_path' => $own,
            'audit_id' => $response->dataRequest->audit_id,
            'data_request_response_id' => $response->id,
        ]);
        $field = "form.attachments.record-{$attachment->id}.file_path";
        $state = "data.attachments.record-{$attachment->id}.file_path";
        $open = fn (): Testable => Livewire::test(EditDataRequestResponse::class, ['record' => $response->getRouteKey()])->assertOk();

        $this->assertRemovingAnUploadKeeps(self::VICTIM, $open(), $field, $state);
        $this->assertRemovingAnUploadKeeps($own, $open(), $field, $state);

        $edit = $open();
        $this->remove($edit, $field, (string) array_key_first($edit->get($state)))->assertSet($state, []);
        Storage::disk('private')->assertExists($own);
        $this->assertSame($own, $attachment->fresh()->file_path);
    }

    /**
     * StoredPathContainmentTest covers removing the saved report logo.
     */
    #[Test]
    public function removing_a_report_logo_upload_deletes_no_stored_file(): void
    {
        $this->signInWith(['Manage Preferences']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->assertRemovingAnUploadKeeps(self::VICTIM, Livewire::test(ReportSettings::class)->assertOk(), 'form.report.logo', 'data.report.logo');
    }
}
