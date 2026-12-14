<?php

namespace Tests\Feature;

use App\Enums\VendorDocumentType;
use App\Filament\Resources\DataRequestResponseResource\Pages\EditDataRequestResponse;
use App\Filament\Resources\PolicyResource\Pages\EditPolicy;
use App\Filament\Resources\VendorDocumentResource\Pages\CreateVendorDocument;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\Policy;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Record-backed upload fields store a path that the file routes later trust to
 * decide who may read the file. A client must not be able to save a path it
 * did not upload, such as another record's private file.
 */
class UploadPathTamperingTest extends TestCase
{
    use RefreshDatabase;

    /** Another response's private upload, which the attacker wants to claim. */
    private const VICTIM = 'data-request-attachments/01HXYZ-victim-evidence.pdf';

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

        Filament::setCurrentPanel(Filament::getPanel('app'));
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

    /**
     * A response whose requestee (the least-privileged user who can edit it)
     * already has one legitimate attachment.
     *
     * @return array{DataRequestResponse, FileAttachment, User}
     */
    protected function responseWithAttachment(): array
    {
        $requestee = $this->userWith(['List DataRequestResponses', 'Read DataRequestResponses']);
        $response = DataRequestResponse::factory()->pending()->create([
            'requestee_id' => $requestee->id,
            'response' => '<p>See attached.</p>',
        ]);

        $ownPath = 'data-request-attachments/01HXYZ-own.pdf';
        Storage::disk('private')->put($ownPath, 'own evidence');
        $attachment = FileAttachment::create([
            'description' => 'Own evidence',
            'file_name' => 'own.pdf',
            'file_path' => $ownPath,
            'audit_id' => $response->dataRequest->audit_id,
            'data_request_response_id' => $response->id,
            'uploaded_by' => $requestee->id,
        ]);

        $this->actingAs($requestee);

        return [$response, $attachment, $requestee];
    }

    #[Test]
    public function response_attachment_repeater_refuses_a_forged_path_on_a_new_item(): void
    {
        [$response, $attachment, $requestee] = $this->responseWithAttachment();

        $page = Livewire::test(EditDataRequestResponse::class, ['record' => $response->getRouteKey()]);
        $items = $page->get('data.attachments');
        $items['forged'] = [
            'description' => 'Claimed',
            'file_path' => ['forged' => self::VICTIM],
            'uploaded_by' => $requestee->id,
            'audit_id' => $attachment->audit_id,
        ];

        $page->set('data.attachments', $items)
            ->call('save')
            ->assertHasErrors(['data.attachments.forged.file_path']);

        $this->assertFalse(FileAttachment::where('file_path', self::VICTIM)->exists());
    }

    #[Test]
    public function response_attachment_repeater_refuses_a_forged_path_on_an_existing_item(): void
    {
        [$response, $attachment] = $this->responseWithAttachment();

        Livewire::test(EditDataRequestResponse::class, ['record' => $response->getRouteKey()])
            ->set("data.attachments.record-{$attachment->id}.file_path", ['forged' => self::VICTIM])
            ->call('save')
            ->assertHasErrors(["data.attachments.record-{$attachment->id}.file_path"]);

        $this->assertSame('data-request-attachments/01HXYZ-own.pdf', $attachment->fresh()->file_path);
    }

    #[Test]
    public function response_attachment_repeater_keeps_the_existing_path_on_save(): void
    {
        [$response, $attachment] = $this->responseWithAttachment();

        Livewire::test(EditDataRequestResponse::class, ['record' => $response->getRouteKey()])
            ->set("data.attachments.record-{$attachment->id}.description", 'Updated description')
            ->call('save')
            ->assertHasNoErrors();

        $attachment->refresh();
        $this->assertSame('Updated description', $attachment->description);
        $this->assertSame('data-request-attachments/01HXYZ-own.pdf', $attachment->file_path);
    }

    #[Test]
    public function response_attachment_repeater_saves_a_new_upload(): void
    {
        [$response, $attachment, $requestee] = $this->responseWithAttachment();

        $page = Livewire::test(EditDataRequestResponse::class, ['record' => $response->getRouteKey()]);
        $items = $page->get('data.attachments');
        $items['new'] = [
            'description' => 'New evidence',
            'file_path' => [],
            'uploaded_by' => $requestee->id,
            'audit_id' => $attachment->audit_id,
        ];

        $page->set('data.attachments', $items)
            ->set('data.attachments.new.file_path', [UploadedFile::fake()->create('firewall.pdf', 10, 'application/pdf')])
            ->call('save')
            ->assertHasNoErrors();

        $new = FileAttachment::where('description', 'New evidence')->sole();
        $this->assertStringStartsWith('data-request-attachments/', $new->file_path);
        Storage::disk('private')->assertExists($new->file_path);
    }

    #[Test]
    public function policy_document_refuses_a_forged_path(): void
    {
        $policy = Policy::factory()->create(['document_path' => null]);
        $this->actingAs($this->userWith(['List Policies', 'Read Policies', 'Update Policies']));

        Livewire::test(EditPolicy::class, ['record' => $policy->getRouteKey()])
            ->set('data.document_path', ['forged' => self::VICTIM])
            ->call('save')
            ->assertHasErrors(['data.document_path']);

        $this->assertNull($policy->fresh()->document_path);
    }

    #[Test]
    public function vendor_document_create_saves_a_new_upload(): void
    {
        $vendor = Vendor::factory()->create();
        $this->actingAs($this->userWith(['List Surveys', 'Read Surveys', 'Create Surveys']));

        $page = Livewire::test(CreateVendorDocument::class)
            ->fillForm([
                'vendor_id' => $vendor->id,
                'document_type' => VendorDocumentType::OTHER->value,
                'name' => 'SOC 2',
            ])
            ->set('data.file_path', [UploadedFile::fake()->create('soc2.pdf', 10, 'application/pdf')]);
        $page->call('create')->assertHasNoErrors();

        $document = VendorDocument::sole();
        $this->assertStringStartsWith('vendor-documents/', $document->file_path);
        Storage::disk('private')->assertExists($document->file_path);
    }

    #[Test]
    public function vendor_document_create_refuses_a_forged_path(): void
    {
        $vendor = Vendor::factory()->create();
        $this->actingAs($this->userWith(['List Surveys', 'Read Surveys', 'Create Surveys']));

        Livewire::test(CreateVendorDocument::class)
            ->fillForm([
                'vendor_id' => $vendor->id,
                'document_type' => VendorDocumentType::OTHER->value,
                'name' => 'Claimed',
            ])
            ->set('data.file_path', ['forged' => self::VICTIM])
            ->set('data.file_name', 'victim-evidence.pdf')
            ->call('create')
            ->assertHasErrors(['data.file_path']);

        $this->assertFalse(VendorDocument::where('file_path', self::VICTIM)->exists());
    }
}
