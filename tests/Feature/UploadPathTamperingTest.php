<?php

namespace Tests\Feature;

use App\Enums\VendorDocumentType;
use App\Filament\Resources\DataRequestResponseResource\Pages\EditDataRequestResponse;
use App\Filament\Resources\PolicyResource\Pages\EditPolicy;
use App\Filament\Resources\VendorDocumentResource\Pages\CreateVendorDocument;
use App\Models\Application;
use App\Models\Asset;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\Policy;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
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

    /**
     * The audit, uploader and response of an attachment come from the server:
     * they decide who may read the file.
     */
    #[Test]
    public function new_response_attachment_is_filed_under_its_own_audit_and_uploader(): void
    {
        [$response, $attachment, $requestee] = $this->responseWithAttachment();
        $other = DataRequestResponse::factory()->create();

        Livewire::test(EditDataRequestResponse::class, ['record' => $response->getRouteKey()])
            ->set('data.attachments.new', [
                'description' => 'Added',
                'file_path' => [],
                'uploaded_by' => User::factory()->create()->id,
                'audit_id' => $other->dataRequest->audit_id,
                'data_request_response_id' => $other->id,
            ])
            ->set('data.attachments.new.file_path', [UploadedFile::fake()->create('new.pdf', 10, 'application/pdf')])
            ->call('save')
            ->assertHasNoErrors();

        $added = FileAttachment::where('description', 'Added')->sole();
        $this->assertSame($attachment->audit_id, $added->audit_id);
        $this->assertSame($response->id, $added->data_request_response_id);
        $this->assertSame($requestee->id, (int) $added->uploaded_by);
        $this->assertSame('new.pdf', $added->file_name);
        Storage::disk('private')->assertExists($added->file_path);
    }

    #[Test]
    public function saved_response_attachment_keeps_its_audit_and_uploader(): void
    {
        [$response, $attachment] = $this->responseWithAttachment();
        $uploader = User::factory()->create();
        $attachment->update(['uploaded_by' => $uploader->id]);
        $other = DataRequestResponse::factory()->create();
        $item = "data.attachments.record-{$attachment->id}";

        Livewire::test(EditDataRequestResponse::class, ['record' => $response->getRouteKey()])
            ->set("{$item}.description", 'Updated description')
            ->set("{$item}.audit_id", $other->dataRequest->audit_id)
            ->set("{$item}.uploaded_by", auth()->id())
            ->set("{$item}.data_request_response_id", $other->id)
            ->call('save')
            ->assertHasNoErrors();

        $saved = $attachment->fresh();
        $this->assertSame('Updated description', $saved->description);
        $this->assertSame($attachment->audit_id, $saved->audit_id);
        $this->assertSame($response->id, $saved->data_request_response_id);
        $this->assertSame($uploader->id, (int) $saved->uploaded_by);
    }

    #[Test]
    public function policy_evidence_stays_on_its_own_response(): void
    {
        [$response] = $this->responseWithAttachment();
        $other = DataRequestResponse::factory()->create();
        $policy = Policy::factory()->create();

        Livewire::test(EditDataRequestResponse::class, ['record' => $response->getRouteKey()])
            ->set('data.policyAttachments.new', [
                'policy_id' => $policy->id,
                'description' => 'Relevant',
                'data_request_response_id' => $other->id,
            ])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($policy->id, $response->policyAttachments()->sole()->policy_id);
        $this->assertSame(0, $other->policyAttachments()->count());
    }

    // ---------------------------------------------------------------
    // REST API and MCP server: files are only uploaded in the browser
    // ---------------------------------------------------------------

    #[Test]
    public function policy_api_ignores_a_document_path(): void
    {
        $user = $this->userWith(['Create Policies', 'Update Policies', 'Read Policies']);
        $token = $user->createToken('test')->plainTextToken;

        $created = $this->withToken($token)
            ->postJson('/api/policies', ['code' => 'POL-1', 'name' => 'Access', 'document_path' => self::VICTIM])
            ->assertCreated()
            ->json('data.id');
        $this->assertSame('Access', Policy::findOrFail($created)->name);
        $this->assertNull(Policy::findOrFail($created)->document_path);

        $policy = Policy::factory()->create(['document_path' => 'policies/own.pdf']);
        $this->withToken($token)
            ->putJson("/api/policies/{$policy->id}", ['name' => 'Renamed', 'document_path' => self::VICTIM])
            ->assertOk()
            ->assertJsonPath('data.name', 'Renamed')
            ->assertJsonPath('data.document_path', 'policies/own.pdf');
        $this->assertSame('policies/own.pdf', $policy->fresh()->document_path);
    }

    /**
     * @return array<string, array{class-string<Model>, string, string, mixed, mixed, array<string, mixed>}>
     */
    public static function mcpFileFields(): array
    {
        return [
            'policy' => [Policy::class, 'ManagePolicy', 'document_path', self::VICTIM, 'policies/own.pdf', ['name' => 'New']],
            'vendor' => [Vendor::class, 'ManageVendor', 'logo', [self::VICTIM], ['vendor-logos/own.png'], ['name' => 'New', 'status' => 'Accepted', 'risk_rating' => 'Low']],
            'application' => [Application::class, 'ManageApplication', 'logo', [self::VICTIM], ['application-logos/own.png'], ['name' => 'New', 'type' => 'SaaS', 'status' => 'Approved']],
            'asset' => [Asset::class, 'ManageAsset', 'image_url', 'https://example.com/victim.png', 'own.png', ['name' => 'New', 'asset_tag' => 'A-2']],
        ];
    }

    /**
     * @param  class-string<Model>  $model
     * @param  array<string, mixed>  $required
     */
    #[Test]
    #[DataProvider('mcpFileFields')]
    public function mcp_tools_show_a_stored_file_but_do_not_accept_one(string $model, string $tool, string $field, mixed $forged, mixed $own, array $required): void
    {
        setting(['mcp.enabled' => true]);
        $plural = Str::plural(class_basename($model));
        $user = User::factory()->create();
        foreach (['Read', 'Create', 'Update'] as $ability) {
            // The MCP route signs in through the api guard, so permissions are looked up there.
            $user->givePermissionTo(Permission::create(['name' => "{$ability} {$plural}", 'guard_name' => 'api']));
        }
        Passport::actingAs($user, ['mcp:use']);
        $call = fn (array $arguments): array => json_decode((string) $this->postJson('/mcp/opengrc', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ])->assertOk()->json('result.content.0.text'), true);

        if ($model === Vendor::class) {
            $required['vendor_manager_id'] = $user->id;
        }
        if ($model === Application::class) {
            $required += ['owner_id' => $user->id, 'vendor_id' => Vendor::factory()->create()->id];
        }

        $result = $call(['action' => 'create', 'data' => $required + [$field => $forged]]);
        $this->assertTrue($result['success'] ?? false, json_encode($result) ?: '');
        $record = $model::where('name', 'New')->sole();
        $this->assertNull($record->getAttribute($field));

        $record->update([$field => $own]);
        $updated = $call(['action' => 'update', 'id' => $record->id, 'data' => ['name' => 'Renamed', $field => $forged]]);
        $this->assertTrue($updated['success'] ?? false);
        $this->assertSame('Renamed', $record->fresh()->name);
        $this->assertSame($own, $record->fresh()->getAttribute($field));

        // Its own path is still shown.
        foreach ([$updated, $call(['action' => 'get', 'id' => $record->id])] as $shown) {
            $this->assertSame([$own], array_column(array_filter($shown, is_array(...)), $field));
        }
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
