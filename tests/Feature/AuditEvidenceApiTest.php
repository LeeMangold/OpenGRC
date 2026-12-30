<?php

namespace Tests\Feature;

use App\Enums\ResponseStatus;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AuditEvidenceApiTest extends TestCase
{
    use RefreshDatabase;

    private const JSON = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
    }

    private function actAsUserWith(string ...$permissions): User
    {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * An audit the user is a member of, or somebody else's when there is no user.
     */
    private function auditOf(?User $user = null): Audit
    {
        $audit = Audit::factory()->withManager()->create();
        $user && $audit->members()->attach($user);

        return $audit;
    }

    private function requestOn(Audit $audit): DataRequest
    {
        return DataRequest::factory()->create(['audit_id' => $audit->id, 'audit_item_id' => null]);
    }

    private function responseOn(Audit $audit, array $attributes = []): DataRequestResponse
    {
        return DataRequestResponse::factory()->create([
            'data_request_id' => $this->requestOn($audit)->id,
            'status' => ResponseStatus::RESPONDED,
            'response' => 'The answer',
            'due_at' => '2031-01-15',
            ...$attributes,
        ]);
    }

    private function file(string $name = 'evidence.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, 'evidence');
    }

    private function assertNoFileStored(): void
    {
        $this->assertSame([0, []], [FileAttachment::count(), Storage::disk('private')->allFiles()]);
    }

    // Data requests

    #[Test]
    public function a_member_of_the_audit_team_creates_a_data_request(): void
    {
        $user = $this->actAsUserWith('Create DataRequests');
        $audit = $this->auditOf($user);
        $assignee = User::factory()->create();

        $created = $this->postJson('/api/data-requests', ['audit_id' => $audit->id, 'assigned_to_id' => $assignee->id, 'details' => 'Send the firewall rules', 'created_by_id' => $assignee->id])
            ->assertCreated()
            ->json('data');

        $request = DataRequest::sole();
        $this->assertSame(
            [$audit->id, null, $assignee->id, $user->id, 'Send the firewall rules', "Request-{$request->id}", 'Pending'],
            [$request->audit_id, $request->audit_item_id, $request->assigned_to_id, $request->created_by_id, $request->details, $request->code, $request->status],
        );
        $this->assertSame(["Request-{$request->id}", 'Pending'], [$created['code'], $created['status']]);
        $this->assertTrue($request->createdBy->is($user));
        $this->assertSame(0, DataRequestResponse::count());

        $this->postJson('/api/data-requests', ['audit_id' => $audit->id, 'assigned_to_id' => $assignee->id, 'details' => 'More', 'code' => 'FW-1', 'status' => 'Responded'])
            ->assertCreated()->assertJsonPath('data.code', 'FW-1')->assertJsonPath('data.status', 'Responded');
    }

    #[Test]
    public function a_data_request_takes_its_audit_from_the_audit_item(): void
    {
        $user = $this->actAsUserWith('Create DataRequests');
        $audit = $this->auditOf($user);
        $item = AuditItem::factory()->create(['audit_id' => $audit->id]);
        $data = ['assigned_to_id' => $user->id, 'details' => 'Details'];

        $this->postJson('/api/data-requests', [...$data, 'audit_item_id' => $item->id])->assertCreated();
        $this->assertSame([$audit->id, $item->id], [DataRequest::sole()->audit_id, DataRequest::sole()->audit_item_id]);

        $this->postJson('/api/data-requests', [...$data, 'audit_item_id' => $item->id, 'audit_id' => $this->auditOf($user)->id])->assertJsonValidationErrorFor('audit_item_id');
        $this->postJson('/api/data-requests', [...$data, 'audit_item_id' => AuditItem::factory()->create(['audit_id' => null])->id])->assertJsonValidationErrorFor('audit_item_id');
        $this->postJson('/api/data-requests', $data)->assertJsonValidationErrorFor('audit_id');
        $this->assertSame(1, DataRequest::count());
    }

    #[Test]
    public function a_data_request_is_refused_when_a_column_cannot_hold_it(): void
    {
        $user = $this->actAsUserWith('Create DataRequests', 'Update DataRequests');
        $audit = $this->auditOf($user);
        $deactivated = User::factory()->create();
        $deactivated->delete();
        $data = ['audit_id' => $audit->id, 'assigned_to_id' => $user->id, 'details' => 'Details'];
        $request = $this->requestOn($audit);
        $before = $request->fresh()->getAttributes();

        foreach ([
            ['audit_id', null], ['audit_id', 999], ['audit_id', [1]],
            ['assigned_to_id', null], ['assigned_to_id', 999], ['assigned_to_id', $deactivated->id],
            ['details', null], ['details', ''], ['code', str_repeat('c', 256)],
            ['status', null], ['status', 'Unknown'], ['audit_item_id', 999], ['request_text', 'Text'],
        ] as [$field, $value]) {
            $this->postJson('/api/data-requests', [...$data, $field => $value])->assertJsonValidationErrorFor($field);
            $this->putJson("/api/data-requests/{$request->id}", [$field => $value])->assertJsonValidationErrorFor($field);
        }

        $this->assertSame(1, DataRequest::count());
        $this->assertSame($before, $request->fresh()->getAttributes());
    }

    #[Test]
    public function a_data_request_cannot_be_created_on_the_audit_of_another_team(): void
    {
        $user = $this->actAsUserWith('Create DataRequests');
        $this->auditOf($user);
        $theirs = $this->auditOf();
        $data = ['assigned_to_id' => $user->id, 'details' => 'Details'];

        $this->postJson('/api/data-requests', [...$data, 'audit_id' => $theirs->id])->assertForbidden();
        $this->postJson('/api/data-requests', [...$data, 'audit_item_id' => AuditItem::factory()->create(['audit_id' => $theirs->id])->id])->assertForbidden();
        $this->assertSame(0, DataRequest::count());
    }

    #[Test]
    public function a_data_request_takes_the_permission_as_well_as_the_team(): void
    {
        $user = $this->actAsUserWith('Read DataRequests');

        $this->postJson('/api/data-requests', ['audit_id' => $this->auditOf($user)->id, 'assigned_to_id' => $user->id, 'details' => 'Details'])->assertForbidden();
        $this->assertSame(0, DataRequest::count());
    }

    #[Test]
    public function a_data_request_moves_only_to_an_audit_of_the_same_user(): void
    {
        $user = $this->actAsUserWith('Update DataRequests');
        [$mine, $alsoMine, $theirs] = [$this->auditOf($user), $this->auditOf($user), $this->auditOf()];
        $request = $this->requestOn($mine);
        $url = "/api/data-requests/{$request->id}";

        $this->putJson($url, ['audit_id' => $theirs->id])->assertForbidden();
        $this->putJson($url, ['audit_item_id' => AuditItem::factory()->create(['audit_id' => $theirs->id])->id])->assertForbidden();
        $this->putJson("/api/data-requests/{$this->requestOn($theirs)->id}", ['details' => 'Mine now'])->assertForbidden();
        $this->assertSame($mine->id, $request->fresh()->audit_id);
        $this->assertDatabaseMissing('data_requests', ['details' => 'Mine now']);

        $this->putJson($url, ['audit_id' => $alsoMine->id, 'details' => 'Moved'])->assertOk()->assertJsonPath('data.details', 'Moved');
        $this->assertSame([$alsoMine->id, 'Moved'], [$request->fresh()->audit_id, $request->fresh()->details]);
    }

    #[Test]
    public function the_audit_and_the_audit_items_of_a_request_match_after_an_update(): void
    {
        $user = $this->actAsUserWith('Update DataRequests');
        [$audit, $other] = [$this->auditOf($user), $this->auditOf($user)];
        [$item, $otherItem] = [AuditItem::factory()->create(['audit_id' => $audit->id]), AuditItem::factory()->create(['audit_id' => $other->id])];
        $request = DataRequest::factory()->create(['audit_id' => $audit->id, 'audit_item_id' => $item->id]);
        $url = "/api/data-requests/{$request->id}";

        $this->putJson($url, ['audit_item_id' => $otherItem->id])->assertJsonValidationErrorFor('audit_item_id');
        $this->putJson($url, ['audit_id' => $other->id])->assertJsonValidationErrorFor('audit_item_id');
        $this->putJson($url, ['audit_id' => $other->id, 'audit_item_id' => $otherItem->id])->assertOk();
        $this->assertSame([$other->id, $otherItem->id], [$request->fresh()->audit_id, $request->fresh()->audit_item_id]);
        $this->putJson($url, ['audit_item_id' => null])->assertOk();
        $this->assertNull($request->fresh()->audit_item_id);

        // Items linked on the web.
        $request->auditItems()->attach($otherItem);
        $this->putJson($url, ['audit_id' => $audit->id])->assertJsonValidationErrorFor('audit_id');
        $this->assertSame($other->id, $request->fresh()->audit_id);
    }

    #[Test]
    public function a_request_keeps_an_assignee_who_was_deactivated_later(): void
    {
        $user = $this->actAsUserWith('Update DataRequests');
        $request = $this->requestOn($this->auditOf($user));
        User::findOrFail($request->assigned_to_id)->delete();

        $this->putJson("/api/data-requests/{$request->id}", ['assigned_to_id' => $request->assigned_to_id, 'details' => 'Changed'])->assertOk();
        $this->assertSame('Changed', $request->fresh()->details);
    }

    #[Test]
    public function data_requests_are_searched_by_details_and_code_and_sorted_by_code(): void
    {
        $this->actAsUserWith('List DataRequests');
        $b = DataRequest::factory()->create(['code' => 'B-1', 'details' => 'Firewall export']);
        $a = DataRequest::factory()->create(['code' => 'A-Firewall', 'details' => 'Rules']);
        DataRequest::factory()->create(['code' => 'C-1', 'details' => 'Payroll']);

        $ids = $this->getJson('/api/data-requests?search=Firewall&sort=code&direction=asc')->assertOk()->json('data.*.id');
        $this->assertSame([$a->id, $b->id], $ids);
    }

    // File attachments

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function the_requestee_and_the_reviewer_attach_a_file_to_a_response(bool $asRequestee): void
    {
        $user = $this->actAsUserWith('Create FileAttachments', ...$asRequestee ? [] : ['Update DataRequests']);
        $audit = $this->auditOf($asRequestee ? null : $user);
        $response = $this->responseOn($audit, $asRequestee ? ['requestee_id' => $user->id] : []);

        $data = $this->post('/api/file-attachments', ['file' => $this->file('../rules.pdf'), 'description' => 'The rules', 'data_request_response_id' => $response->id], self::JSON)
            ->assertCreated()
            ->json('data');

        $attachment = FileAttachment::sole();
        $this->assertSame(
            [$audit->id, $response->id, 'rules.pdf', '8', $user->id, 'The rules'],
            [$attachment->audit_id, $attachment->data_request_response_id, $attachment->file_name, (string) $attachment->file_size, $attachment->uploaded_by, $attachment->description],
        );
        $this->assertMatchesRegularExpression('~^data-request-attachments/[A-Za-z0-9]{40}\.\w+$~', $attachment->file_path);
        $this->assertSame('evidence', Storage::disk('private')->get($attachment->file_path));
        $this->assertSame('private', Storage::disk('private')->getVisibility($attachment->file_path));
        // No record the caller may not read is in the output.
        $this->assertEqualsCanonicalizing(['id', 'audit_id', 'created_at', 'data_request_response_id', 'description', 'file_name', 'file_path', 'file_size', 'updated_at', 'uploaded_by'], array_keys($data));
    }

    #[Test]
    public function a_member_of_the_audit_team_attaches_a_file_to_the_audit(): void
    {
        $user = $this->actAsUserWith('Create FileAttachments');
        $audit = $this->auditOf($user);

        $this->post('/api/file-attachments', ['file' => $this->file(), 'description' => 'Scope', 'audit_id' => $audit->id], self::JSON)->assertCreated();
        $this->assertSame([$audit->id, null], [FileAttachment::sole()->audit_id, FileAttachment::sole()->data_request_response_id]);
    }

    #[Test]
    public function a_member_of_another_audit_attaches_nothing(): void
    {
        $user = $this->actAsUserWith('Create FileAttachments', 'Update DataRequests');
        $this->auditOf($user);
        $theirs = $this->auditOf();
        $data = ['file' => $this->file(), 'description' => 'Fake evidence'];

        $this->post('/api/file-attachments', [...$data, 'audit_id' => $theirs->id], self::JSON)->assertForbidden();
        $this->post('/api/file-attachments', [...$data, 'data_request_response_id' => $this->responseOn($theirs)->id], self::JSON)->assertForbidden();
        $this->assertNoFileStored();
    }

    #[Test]
    public function an_attachment_takes_the_permission_as_well(): void
    {
        $user = $this->actAsUserWith('Read FileAttachments');
        $audit = $this->auditOf($user);
        $data = ['file' => $this->file(), 'description' => 'Evidence'];

        $this->post('/api/file-attachments', [...$data, 'audit_id' => $audit->id], self::JSON)->assertForbidden();
        $this->post('/api/file-attachments', [...$data, 'data_request_response_id' => $this->responseOn($audit, ['requestee_id' => $user->id])->id], self::JSON)->assertForbidden();
        $this->assertNoFileStored();
    }

    #[Test]
    public function an_attachment_never_takes_its_path_or_owner_from_the_client(): void
    {
        $user = $this->actAsUserWith('Create FileAttachments', 'Update FileAttachments');
        $audit = $this->auditOf($user);
        $attachment = FileAttachment::create(['audit_id' => $audit->id, 'file_path' => 'data-request-attachments/a.pdf', 'file_name' => 'a.pdf', 'description' => 'Mine', 'uploaded_by' => $user->id]);
        $before = $attachment->fresh()->getAttributes();
        $data = ['file' => $this->file(), 'description' => 'Evidence', 'audit_id' => $audit->id];
        $refused = ['filename', 'original_filename', 'path', 'mime_type', 'size', 'attachable_type', 'attachable_id', 'file_path', 'file_name', 'file_size', 'uploaded_by'];

        foreach ($refused as $field) {
            $this->post('/api/file-attachments', [...$data, $field => '1'], self::JSON)->assertJsonValidationErrorFor($field);
        }

        foreach ([...$refused, 'file', 'audit_id', 'data_request_response_id'] as $field) {
            $this->putJson("/api/file-attachments/{$attachment->id}", [$field => 1])->assertJsonValidationErrorFor($field);
        }

        $this->assertSame([1, []], [FileAttachment::count(), Storage::disk('private')->allFiles()]);
        $this->assertSame($before, $attachment->fresh()->getAttributes());

        $this->putJson("/api/file-attachments/{$attachment->id}", ['description' => 'Better'])->assertOk();
        $this->assertSame('Better', $attachment->fresh()->description);
    }

    #[Test]
    public function an_attachment_is_refused_when_it_is_incomplete_or_does_not_fit(): void
    {
        $user = $this->actAsUserWith('Create FileAttachments', 'Update FileAttachments', 'Update DataRequests');
        $audit = $this->auditOf($user);
        $data = ['file' => $this->file(), 'description' => 'Evidence', 'audit_id' => $audit->id];
        $post = fn (array $change) => $this->post('/api/file-attachments', [...$data, ...$change], self::JSON);

        $post(['file' => 'data-request-attachments/a.pdf'])->assertJsonValidationErrorFor('file');
        $post(['file' => null])->assertJsonValidationErrorFor('file');
        $post(['file' => UploadedFile::fake()->create('big.pdf', 10241)])->assertJsonValidationErrorFor('file');
        $post(['file' => $this->file(str_repeat('n', 252).'.pdf')])->assertJsonValidationErrorFor('file');
        $post(['file' => $this->file("\xC3\x28.pdf")])->assertJsonValidationErrorFor('file');
        $post(['description' => null])->assertJsonValidationErrorFor('description');
        $post(['description' => str_repeat('d', 1025)])->assertJsonValidationErrorFor('description');
        $post(['audit_id' => null])->assertJsonValidationErrorFor('data_request_response_id');
        $post(['audit_id' => 999])->assertJsonValidationErrorFor('audit_id');
        $post(['data_request_response_id' => $this->responseOn($audit)->id])->assertJsonValidationErrorFor('data_request_response_id');
        $this->assertNoFileStored();

        $post(['file' => $this->file(str_repeat('n', 251).'.pdf')])->assertCreated();
        $id = FileAttachment::sole()->id;
        $this->putJson("/api/file-attachments/$id", ['description' => null])->assertJsonValidationErrorFor('description');
        $this->putJson("/api/file-attachments/$id", ['description' => str_repeat('d', 1025)])->assertJsonValidationErrorFor('description');
    }

    #[Test]
    public function a_file_whose_record_cannot_be_saved_is_deleted(): void
    {
        $user = $this->actAsUserWith('Create FileAttachments');
        $stored = null;
        FileAttachment::creating(function (FileAttachment $attachment) use (&$stored): void {
            $stored = Storage::disk('private')->exists($attachment->file_path);

            throw new RuntimeException('The database is gone.');
        });

        $this->post('/api/file-attachments', ['file' => $this->file(), 'description' => 'Evidence', 'audit_id' => $this->auditOf($user)->id], self::JSON)->assertServerError();
        $this->assertTrue($stored);
        $this->assertNoFileStored();
    }

    #[Test]
    public function an_attachment_of_another_audit_is_not_changed(): void
    {
        $user = $this->actAsUserWith('Update FileAttachments');
        $this->auditOf($user);
        $attachment = FileAttachment::create(['audit_id' => $this->auditOf()->id, 'file_path' => 'data-request-attachments/a.pdf', 'description' => 'Theirs']);

        $this->putJson("/api/file-attachments/{$attachment->id}", ['description' => 'Changed'])->assertForbidden();
        $this->assertSame('Theirs', $attachment->fresh()->description);
    }

    #[Test]
    public function attachments_are_searched_and_sorted_by_name(): void
    {
        $this->actAsUserWith('List FileAttachments');
        $audit = $this->auditOf();
        $make = fn (string $name, string $description): int => FileAttachment::create(['audit_id' => $audit->id, 'file_path' => "data-request-attachments/$name", 'file_name' => $name, 'description' => $description])->id;
        [$b, $a] = [$make('b.pdf', 'Firewall export'), $make('a-firewall.pdf', 'Rules')];
        $make('c.pdf', 'Payroll');

        $ids = $this->getJson('/api/file-attachments?search=firewall&sort=file_name&direction=asc')->assertOk()->json('data.*.id');
        $this->assertSame([$a, $b], $ids);
    }

    // Reviewing a response

    #[Test]
    public function a_reviewer_judges_moves_and_reassigns_a_response_but_does_not_answer_it(): void
    {
        $user = $this->actAsUserWith('Update DataRequests');
        $response = $this->responseOn($this->auditOf($user));
        $url = "/api/data-request-responses/{$response->id}";

        $this->putJson($url, ['status' => 'Rejected', 'due_at' => '2032-01-15'])->assertOk();
        $this->assertSame([ResponseStatus::REJECTED, '2032-01-15'], [$response->fresh()->status, $response->fresh()->due_at->toDateString()]);

        foreach (['My own answer', null, ''] as $text) {
            $this->putJson($url, ['response' => $text, 'status' => 'Accepted'])->assertJsonValidationErrorFor('response');
        }
        $this->assertSame(['The answer', ResponseStatus::REJECTED], [$response->fresh()->response, $response->fresh()->status]);

        // A client may send the whole record back.
        $user->givePermissionTo(Permission::findOrCreate('Read DataRequestResponses', 'web'));
        $response->subscribe($user);
        $this->putJson($url, ['response' => 'The answer', 'status' => 'Accepted'])->assertOk();
        $this->assertSame(ResponseStatus::ACCEPTED, $response->fresh()->status);

        $next = User::factory()->create();
        $this->putJson($url, ['requestee_id' => $next->id])->assertOk();
        $this->assertSame([$next->id, ResponseStatus::PENDING], [$response->fresh()->requestee_id, $response->fresh()->status]);

        $this->putJson($url, ['requestee_id' => $user->id, 'status' => 'Rejected'])->assertOk();
        $this->assertSame([$user->id, ResponseStatus::REJECTED], [$response->fresh()->requestee_id, $response->fresh()->status]);

        // Now the reviewer is the one who was asked.
        $this->putJson($url, ['response' => 'My own answer', 'requestee_id' => $user->id])->assertOk();
        $this->assertSame(['My own answer', ResponseStatus::REJECTED], [$response->fresh()->response, $response->fresh()->status]);
    }

    #[Test]
    public function the_reviewer_does_not_see_the_audit_team_in_the_output(): void
    {
        $user = $this->actAsUserWith('Update DataRequests');
        $response = $this->responseOn($this->auditOf($user));

        $data = $this->putJson("/api/data-request-responses/{$response->id}", ['status' => 'Accepted'])->assertOk()->json('data');
        $this->assertArrayNotHasKey('data_request', $data);
    }

    #[Test]
    public function the_output_has_the_answer_only_for_who_may_read_it(): void
    {
        $user = $this->actAsUserWith('Update DataRequests');
        $response = $this->responseOn($this->auditOf($user), ['response' => 'The answer']);
        $url = "/api/data-request-responses/{$response->id}";
        $this->assertArrayNotHasKey('response', $this->putJson($url, ['status' => 'Accepted'])->assertOk()->json('data'));
        // Nor does it tell whether a guess is right.
        $this->putJson($url, ['response' => 'The answer'])->assertJsonValidationErrorFor('response');

        $response->update(['requestee_id' => $user->id]);
        $this->putJson($url, [])->assertOk()->assertJsonPath('data.response', 'The answer');

        $response->update(['requestee_id' => User::factory()->create()->id]);
        $follower = $this->actAsUserWith('Update DataRequests', 'Read DataRequestResponses');
        $follower->audits()->attach($response->dataRequest->audit_id);
        $response->subscribe($follower);
        $this->putJson($url, [])->assertOk()->assertJsonPath('data.response', 'The answer');
    }

    #[Test]
    public function a_form_can_send_the_requestee_back_as_text(): void
    {
        $user = $this->actAsUserWith();
        $response = $this->responseOn($this->auditOf(), ['requestee_id' => $user->id]);

        $this->putJson("/api/data-request-responses/{$response->id}", ['requestee_id' => (string) $user->id, 'response' => 'Mine'])->assertOk();
        $this->assertSame(['Mine', $user->id], [$response->fresh()->response, $response->fresh()->requestee_id]);
    }

    #[Test]
    public function an_update_locks_the_record_that_it_checks(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite has no row locks.');
        }

        $user = $this->actAsUserWith('Update DataRequests');
        $response = $this->responseOn($this->auditOf($user));
        DB::enableQueryLog();
        $this->putJson("/api/data-request-responses/{$response->id}", ['status' => 'Accepted'])->assertOk();

        $this->assertNotEmpty(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'from `data_request_responses`') && str_ends_with($query['query'], 'for update')));
    }

    #[Test]
    public function an_answer_longer_than_the_column_is_refused(): void
    {
        $user = $this->actAsUserWith('Update DataRequests', 'Create DataRequests', 'Create DataRequestResponses');
        $response = $this->responseOn($audit = $this->auditOf($user), ['requestee_id' => $user->id]);
        $long = str_repeat('a', 65536);

        $this->putJson("/api/data-request-responses/{$response->id}", ['response' => $long])->assertJsonValidationErrorFor('response');
        $this->postJson('/api/data-request-responses', ['data_request_id' => $response->data_request_id, 'requestee_id' => $user->id, 'response' => $long])->assertJsonValidationErrorFor('response');
        $this->putJson("/api/data-requests/{$response->data_request_id}", ['details' => $long])->assertJsonValidationErrorFor('details');
        $this->postJson('/api/data-requests', ['audit_id' => $audit->id, 'assigned_to_id' => $user->id, 'details' => $long])->assertJsonValidationErrorFor('details');
    }

    #[Test]
    public function the_files_of_a_request_move_with_it(): void
    {
        $user = $this->actAsUserWith('Update DataRequests');
        $response = $this->responseOn($from = $this->auditOf($user));
        $file = ['audit_id' => $from->id, 'file_path' => 'attachments/a.pdf', 'file_name' => 'a.pdf', 'description' => 'Rules', 'uploaded_by' => $user->id];
        $moved = FileAttachment::create([...$file, 'data_request_response_id' => $response->id]);
        $kept = FileAttachment::create($file);
        $to = $this->auditOf($user);

        $this->putJson("/api/data-requests/{$response->data_request_id}", ['audit_id' => $to->id])->assertOk();

        $this->assertSame([$to->id, $from->id], [$moved->fresh()->audit_id, $kept->fresh()->audit_id]);
    }

    #[Test]
    public function one_audit_date_is_compared_with_the_stored_other_one(): void
    {
        $user = $this->actAsUserWith('Update Audits');
        $audit = $this->auditOf($user);
        $audit->update(['start_date' => '2031-01-15', 'end_date' => '2031-02-15']);

        $this->putJson("/api/audits/{$audit->id}", ['start_date' => '2031-03-01'])->assertJsonValidationErrorFor('end_date');
        $this->putJson("/api/audits/{$audit->id}", ['end_date' => 'January 1, 2031'])->assertJsonValidationErrorFor('end_date');
        $this->putJson("/api/audits/{$audit->id}", ['end_date' => '2031-01-15'])->assertOk();
        $this->assertSame(['2031-01-15', '2031-01-15'], [$audit->fresh()->start_date->toDateString(), $audit->fresh()->end_date->toDateString()]);

        // Audits from before the check can still be changed otherwise.
        $audit->update(['end_date' => '2030-01-15']);
        $this->putJson("/api/audits/{$audit->id}", ['title' => 'Renamed'])->assertOk();
    }

    #[Test]
    public function a_response_goes_only_to_an_active_user(): void
    {
        $user = $this->actAsUserWith('Update DataRequests', 'Create DataRequestResponses');
        $response = $this->responseOn($this->auditOf($user));
        $deactivated = User::factory()->create();
        $deactivated->delete();
        $before = $response->fresh()->getAttributes();

        foreach ([$deactivated->id, 999, null] as $id) {
            $this->putJson("/api/data-request-responses/{$response->id}", ['requestee_id' => $id])->assertJsonValidationErrorFor('requestee_id');
            $this->postJson('/api/data-request-responses', ['data_request_id' => $response->data_request_id, 'requestee_id' => $id])->assertJsonValidationErrorFor('requestee_id');
        }

        $this->assertSame($before, $response->fresh()->getAttributes());
        $this->assertSame(1, DataRequestResponse::count());
    }

    #[Test]
    public function a_member_of_another_audit_does_not_review_a_response(): void
    {
        $user = $this->actAsUserWith('Update DataRequests', 'Read DataRequestResponses');
        $this->auditOf($user);
        $response = $this->responseOn($this->auditOf());
        $before = $response->fresh()->getAttributes();

        foreach ([['status' => 'Accepted'], ['requestee_id' => $user->id], ['response' => 'Mine'], []] as $data) {
            $this->putJson("/api/data-request-responses/{$response->id}", $data)->assertForbidden();
        }

        $this->assertSame($before, $response->fresh()->getAttributes());
    }

    #[Test]
    public function a_member_without_the_permission_does_not_review_a_response(): void
    {
        $user = $this->actAsUserWith('Read DataRequestResponses');
        $response = $this->responseOn($this->auditOf($user));

        $this->putJson("/api/data-request-responses/{$response->id}", ['status' => 'Accepted'])->assertForbidden();
        $this->assertSame(ResponseStatus::RESPONDED, $response->fresh()->status);
    }

    #[Test]
    public function the_requestee_neither_accepts_nor_reassigns_the_response(): void
    {
        $user = $this->actAsUserWith('Read DataRequestResponses');
        $response = $this->responseOn($this->auditOf(), ['requestee_id' => $user->id]);
        $url = "/api/data-request-responses/{$response->id}";

        $this->putJson($url, ['status' => 'Accepted'])->assertJsonValidationErrorFor('status');
        $this->putJson($url, ['requestee_id' => User::factory()->create()->id])->assertForbidden();
        $this->assertSame([ResponseStatus::RESPONDED, $user->id], [$response->fresh()->status, $response->fresh()->requestee_id]);

        $this->putJson($url, ['response' => 'Better answer', 'status' => 'Pending'])->assertOk();
        $this->assertSame(['Better answer', ResponseStatus::PENDING], [$response->fresh()->response, $response->fresh()->status]);
    }

    // Audit dates

    #[Test]
    public function an_audit_date_is_stored_as_a_date_however_it_is_written(): void
    {
        $user = $this->actAsUserWith('Create Audits', 'Update Audits', 'Read Audits');
        $data = ['title' => 'Audit', 'audit_type' => 'controls', 'start_date' => 'January 15, 2031', 'end_date' => '2031-02-15T10:00:00+02:00'];

        $created = $this->postJson('/api/audits', $data)->assertCreated()->json('data');
        $this->assertSame(['2031-01-15', '2031-02-15'], [$created['start_date'], $created['end_date']]);
        $this->assertDatabaseHas('audits', ['start_date' => '2031-01-15', 'end_date' => '2031-02-15']);

        $audit = Audit::findOrFail($created['id']);
        $audit->members()->attach($user);
        $url = "/api/audits/{$audit->id}";
        $this->putJson($url, ['end_date' => '1 March 2031'])->assertOk()->assertJsonPath('data.end_date', '2031-03-01');
        $this->assertDatabaseHas('audits', ['id' => $audit->id, 'end_date' => '2031-03-01']);

        foreach (['start_date', 'end_date'] as $field) {
            $this->putJson($url, [$field => null])->assertJsonValidationErrorFor($field);
            $this->postJson('/api/audits', [...$data, $field => null])->assertJsonValidationErrorFor($field);
        }
        $this->assertSame('2031-01-15 2031-03-01', $audit->fresh()->start_date->toDateString().' '.$audit->fresh()->end_date->toDateString());
    }
}
