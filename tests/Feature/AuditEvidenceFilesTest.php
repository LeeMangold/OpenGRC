<?php

namespace Tests\Feature;

use App\Enums\ResponseStatus;
use App\Enums\WorkflowStatus;
use App\Filament\Resources\AuditResource\Pages\EditAudit;
use App\Filament\Resources\AuditResource\Pages\ViewAudit;
use App\Filament\Resources\AuditResource\RelationManagers\AttachmentsRelationManager;
use App\Filament\Resources\AuditResource\RelationManagers\AuditItemRelationManager;
use App\Filament\Resources\DataRequestResponseResource\Pages\EditDataRequestResponse;
use App\Filament\Resources\FileAttachmentResource\Pages\EditFileAttachment;
use App\Jobs\ExportAuditEvidenceJob;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\User;
use App\Services\StoredFileAuthorizer;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Queue\Job as QueuedJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use SplFileInfo;
use Tests\TestCase;
use ZipArchive;

/**
 * The files of audit evidence: all of them are in an export, and none outlives its record.
 */
class AuditEvidenceFilesTest extends TestCase
{
    use RefreshDatabase;

    private const EVIDENCE = 'data-request-attachments/abcd1234-evidence.txt';

    private Audit $audit;

    private User $member;

    private string $storagePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('app'));

        // The export writes its ZIP to the storage folder without asking the disk.
        $this->storagePath = sys_get_temp_dir().'/evidence_test_'.uniqid();
        $this->app->useStoragePath($this->storagePath);
        config(['filesystems.default' => 'private']);
        Storage::fake('private');

        $this->member = User::factory()->create();
        // The temporary folder of an export has this id. Test runs side by side each need their own.
        $this->audit = Audit::factory()->create(['id' => random_int(1_000_000, 1_000_000_000_000), 'status' => WorkflowStatus::INPROGRESS]);
        $this->audit->members()->attach($this->member);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storagePath);

        parent::tearDown();
    }

    private function allow(User $user, string ...$permissions): User
    {
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    private function response(array $request = [], array $response = []): DataRequestResponse
    {
        $request = DataRequest::factory()->create([
            'audit_id' => $this->audit->id,
            'audit_item_id' => AuditItem::factory()->create(['audit_id' => $this->audit->id])->id,
            ...$request,
        ]);

        return DataRequestResponse::factory()->create(['data_request_id' => $request->id, 'status' => ResponseStatus::RESPONDED, ...$response]);
    }

    private function attach(?DataRequestResponse $response, string $path = self::EVIDENCE, ?string $name = 'evidence.txt', string $contents = 'evidence', string $disk = 'private'): FileAttachment
    {
        Storage::disk($disk)->put($path, $contents);

        return FileAttachment::create([
            'audit_id' => $response?->dataRequest->audit_id ?? $this->audit->id,
            'data_request_response_id' => $response?->id,
            'file_path' => $path,
            'file_name' => $name,
            'description' => 'Evidence',
        ]);
    }

    /**
     * Run the export and read its ZIP.
     *
     * @return array<string, string> contents by name
     */
    private function export(string $disk = 'private'): array
    {
        (new ExportAuditEvidenceJob($this->audit->id, $this->member->id))->handle();

        $path = FileAttachment::where('description', 'Exported audit evidence ZIP')->sole()->file_path;
        $file = $disk === 'private' ? storage_path('app/private/'.$path) : Storage::disk($disk)->path($path);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file));
        $files = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $this->assertArrayNotHasKey($name, $files);
            $files[$name] = (string) $zip->getFromIndex($i);
        }

        $zip->close();

        return $files;
    }

    /**
     * @param  array<string, string>  $files
     */
    private function assertHashesMatch(array $files): void
    {
        $expected = '';

        foreach (array_diff_key($files, ['hashes.txt' => '']) as $name => $contents) {
            $expected .= hash('sha256', $contents).'  '.$name."\n";
        }

        $this->assertSame($expected, $files['hashes.txt']);
    }

    // Export

    #[Test]
    #[TestWith(['private'])]
    #[TestWith(['s3'])]
    public function an_export_holds_every_attachment_of_the_same_name(string $disk): void
    {
        setting(['storage.driver' => $disk]);
        Storage::fake($disk);
        $response = $this->response(['code' => 'FW-1']);
        $second = DataRequestResponse::factory()->create(['data_request_id' => $response->data_request_id]);

        foreach ([[$response, 'plan.txt', 'one'], [$response, 'plan.txt', 'two'], [$second, 'PLAN.TXT', 'three'], [$second, 'plan (2).txt', 'four'], [$second, 'other', 'five']] as [$owner, $name, $contents]) {
            $this->attach($owner, "data-request-attachments/{$contents}", $name, $contents, $disk);
        }

        $files = $this->export($disk);

        $this->assertSame([
            'data_request_FW-1_plan.txt' => 'one',
            'data_request_FW-1_plan (2).txt' => 'two',
            'data_request_FW-1_PLAN (3).TXT' => 'three',
            'data_request_FW-1_plan (2) (2).txt' => 'four',
            'data_request_FW-1_other' => 'five',
        ], array_diff_key($files, ['data_request_FW-1.pdf' => '', 'hashes.txt' => '']));
        $this->assertHashesMatch($files);
    }

    #[Test]
    public function requests_with_colliding_codes_each_keep_their_pdf_and_attachments(): void
    {
        foreach (['A.1', 'A/1', 'a/1'] as $i => $code) {
            $this->attach($this->response(['code' => $code]), "data-request-attachments/{$i}", 'plan.txt', $code);
        }

        // Its own PDF has the name a merge of the first request once used for a temporary file.
        $this->response(['code' => 'A.1_temp']);

        $files = $this->export();

        $this->assertSame([
            'data_request_A_1.pdf',
            'data_request_A_1_plan.txt',
            'data_request_A_1 (2).pdf',
            'data_request_A_1 (2)_plan.txt',
            'data_request_a_1 (3).pdf',
            'data_request_a_1 (3)_plan.txt',
            'data_request_A_1_temp.pdf',
            'hashes.txt',
        ], array_keys($files));
        $this->assertSame(['A.1', 'A/1', 'a/1'], array_values(array_filter($files, fn (string $name): bool => str_ends_with($name, '_plan.txt'), ARRAY_FILTER_USE_KEY)));
        $this->assertHashesMatch($files);
    }

    #[Test]
    public function an_exported_name_is_a_safe_file_name(): void
    {
        $response = $this->response(['code' => 'FW-1']);
        $long = str_repeat('é', 125).'.txt';

        foreach (['../../up.txt', '..\\back.txt', "tab\t:x.txt. ", $long, $long, null] as $i => $name) {
            $this->attach($response, "data-request-attachments/{$i}.txt", $name, "file {$i}");
        }

        $files = $this->export();
        $names = array_keys($files);

        $this->assertSame(['data_request_FW-1_.._.._up.txt', 'data_request_FW-1_.._back.txt', 'data_request_FW-1_tab__x.txt'], array_slice($names, 1, 3));
        $this->assertSame('data_request_FW-1_5.txt', $names[6]);
        $this->assertSame(['file 0', 'file 1', 'file 2', 'file 3', 'file 4', 'file 5'], array_slice(array_values($files), 1, 6));

        foreach ($names as $name) {
            $this->assertLessThanOrEqual(255, strlen($name));
            $this->assertTrue(mb_check_encoding($name, 'UTF-8'));
        }

        $this->assertHashesMatch($files);
    }

    #[Test]
    public function exported_names_still_differ_when_windows_drops_a_space_or_dot_at_the_end(): void
    {
        $response = $this->response(['code' => 'FW-1']);
        $extension = '.'.str_repeat('x', 38);
        // The start of a name without an extension that fits, with what the job puts before it.
        $stem = str_repeat('n', 199 - strlen('data_request_FW-1_'));

        foreach (["plan{$extension}", "plan{$extension} y", $stem, "{$stem} y"] as $i => $name) {
            $this->attach($response, "data-request-attachments/{$i}", $name, "file {$i}");
        }

        $files = $this->export();

        $this->assertSame([
            "data_request_FW-1_plan{$extension}" => 'file 0',
            "data_request_FW-1_plan (2){$extension}" => 'file 1',
            "data_request_FW-1_{$stem}" => 'file 2',
            "data_request_FW-1_{$stem}  (2)" => 'file 3',
        ], array_diff_key($files, ['data_request_FW-1.pdf' => '', 'hashes.txt' => '']));
    }

    /**
     * @param  array<string, string>  $broken  contents by name
     */
    #[Test]
    #[TestWith([['text.pdf' => 'not a PDF']])]
    #[TestWith([['broken.pdf' => "%PDF-1.4\nbroken"]])]
    #[TestWith([['empty.pdf' => '']])]
    #[TestWith([['no-pages.pdf' => "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\nxref\n0 3\n0000000000 65535 f \n0000000009 00000 n \n0000000058 00000 n \ntrailer\n<< /Size 3 /Root 1 0 R >>\nstartxref\n107\n%%EOF\n"]])]
    #[TestWith([['empty.pdf' => '', 'text.pdf' => 'not a PDF']])]
    public function a_pdf_that_cannot_be_merged_is_exported_as_its_own_file(array $broken): void
    {
        $response = $this->response(['code' => 'FW-1']);
        $good = Pdf::loadHTML('<p>Good</p>')->output();
        $merges = array_filter($broken) === [];

        foreach (['good.pdf' => $good, ...$broken] as $name => $contents) {
            $this->attach($response, "data-request-attachments/{$name}", $name, $contents);
        }

        $files = $this->export();

        $expected = $merges ? $broken : ['good.pdf' => $good, ...$broken];
        $separate = array_diff_key($files, ['data_request_FW-1.pdf' => '', 'hashes.txt' => '']);
        $this->assertEquals(array_combine(array_map(fn (string $name): string => "data_request_FW-1_{$name}", array_keys($expected)), $expected), $separate);
        $this->assertSame($merges ? 2 : 1, preg_match_all('~/Type\s*/Page\b~', $files['data_request_FW-1.pdf']));
        $this->assertHashesMatch($files);
    }

    #[Test]
    public function a_request_without_an_audit_item_is_exported_too(): void
    {
        $response = $this->response(['code' => 'FW-1', 'audit_item_id' => null], ['response' => '<p>The answer</p>']);
        $this->attach($response, name: 'plan.txt', contents: 'plan');
        $this->response(['code' => 'FW-2']);

        $files = $this->export();

        $this->assertSame(['data_request_FW-1.pdf', 'data_request_FW-1_plan.txt', 'data_request_FW-2.pdf', 'hashes.txt'], array_keys($files));
        $this->assertStringStartsWith('%PDF', $files['data_request_FW-1.pdf']);
        $this->assertHashesMatch($files);

        $page = view('pdf.audit-item', ['audit' => $this->audit, 'dataRequest' => $response->dataRequest, 'exportedBy' => $this->member])->render();
        $this->assertStringContainsString('The answer', $page);
        $this->assertStringNotContainsString('class="control-box"', $page);
    }

    #[Test]
    public function an_export_skips_evidence_whose_file_is_gone(): void
    {
        $response = $this->response(['code' => 'FW-1']);

        foreach (['plan.txt', 'plan.pdf', 'plan.png'] as $name) {
            $this->attach($response, "data-request-attachments/{$name}", $name);
            Storage::disk('private')->delete("data-request-attachments/{$name}");
        }

        $files = $this->export();

        $this->assertSame(['data_request_FW-1.pdf', 'hashes.txt'], array_keys($files));
        $this->assertHashesMatch($files);
    }

    /**
     * An export that makes no ZIP leaves an earlier one alone and does not offer it as the new one.
     */
    #[Test]
    #[TestWith(['private', false])]
    #[TestWith(['private', true])]
    #[TestWith(['s3', false])]
    #[TestWith(['s3', true])]
    public function an_export_without_data_requests_says_that_there_is_nothing_to_export(string $disk, bool $exportedBefore): void
    {
        setting(['storage.driver' => $disk]);
        Storage::fake($disk);

        if ($exportedBefore) {
            $response = $this->response(['code' => 'FW-1']);
            $this->export($disk);
            $response->dataRequest->delete();
            $this->member->notifications()->delete();
        }

        $before = [FileAttachment::all()->toArray(), $this->zips($disk)];
        $this->assertCount($exportedBefore ? 1 : 0, $before[1]);
        $this->travel(1)->minutes();
        ExportAuditEvidenceJob::dispatchSync($this->audit->id, $this->member->id);

        $this->assertSame($before, [FileAttachment::all()->toArray(), $this->zips($disk)]);
        $notification = $this->member->notifications()->sole()->data;
        $this->assertSame('Nothing to export', $notification['title']);
        $this->assertNotContains($notification['status'] ?? null, ['danger', 'success']);
        $this->assertStringNotContainsString('ready', $notification['body']);
        $this->assertSame([], $this->temporaryFolders());
    }

    #[Test]
    #[TestWith(['private'])]
    #[TestWith(['s3'])]
    public function an_export_whose_zip_cannot_be_made_fails(string $disk): void
    {
        setting(['storage.driver' => $disk]);
        Storage::fake($disk);
        $this->response(['code' => 'FW-1']);
        $zip = "audit_{$this->audit->id}_data_requests.zip";

        // A folder with the name of the ZIP is in the way, once the files for it are ready.
        Event::listen(function (MessageLogged $event) use ($disk, $zip): void {
            if (str_starts_with($event->message, 'Total files to include in zip')) {
                File::ensureDirectoryExists(($disk === 's3' ? $this->temporaryFolders()[0] : storage_path("app/private/exports/audit_{$this->audit->id}")).'/'.$zip);
            }
        });

        try {
            ExportAuditEvidenceJob::dispatchSync($this->audit->id, $this->member->id);
            $this->fail('The export was made.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('could not be opened', $exception->getMessage());
        }

        $this->assertSame([0, []], [FileAttachment::count(), $this->zips($disk)]);
        $this->assertSame(['The evidence export failed'], $this->member->notifications()->get()->pluck('data.title')->all());
        $this->assertSame([], $this->temporaryFolders());
    }

    /**
     * A worker stops the job when its time is up: handle() does not get to its end.
     */
    #[Test]
    public function an_export_that_ran_out_of_time_leaves_no_evidence_behind(): void
    {
        $job = new ExportAuditEvidenceJob($this->audit->id, $this->member->id);
        $job->setJob(Mockery::mock(QueuedJob::class, ['uuid' => 'job-uuid']));
        $folder = sys_get_temp_dir()."/audit_{$this->audit->id}_job-uuid";
        File::ensureDirectoryExists($folder);
        File::put($folder.'/evidence.txt', 'evidence');

        // A second worker that finds the job taken too often says nothing about the first.
        $job->failed(new MaxAttemptsExceededException);
        $this->assertFileExists($folder.'/evidence.txt');

        $job->failed(new TimeoutExceededException);
        $this->assertDirectoryDoesNotExist($folder);

        // The worker only calls failed() at once when the job says so, and never gives back its lock.
        config(['queue.default' => 'database']);
        dispatch(new ExportAuditEvidenceJob($this->audit->id, $this->member->id));
        $payload = json_decode(DB::table('jobs')->value('payload'), true);
        $this->assertTrue($payload['failOnTimeout']);
        $this->assertGreaterThan($payload['timeout'], $job->middleware()[0]->expiresAfter);
    }

    /**
     * @return list<string>
     */
    private function temporaryFolders(): array
    {
        return File::glob(sys_get_temp_dir()."/audit_{$this->audit->id}_*");
    }

    /**
     * @return array<string, string> hashes by path
     */
    private function zips(string $disk): array
    {
        $folder = $disk === 'private' ? storage_path('app/private/exports') : Storage::disk($disk)->path('exports');
        $files = File::isDirectory($folder) ? File::allFiles($folder) : [];

        return array_combine(array_map(strval(...), $files), array_map(fn (SplFileInfo $file): string => (string) hash_file('sha256', $file->getPathname()), $files));
    }

    // Deletion

    #[Test]
    #[TestWith(['response'])]
    #[TestWith(['response page'])]
    #[TestWith(['request'])]
    #[TestWith(['request api'])]
    #[TestWith(['item'])]
    #[TestWith(['item bulk'])]
    #[TestWith(['audit'])]
    #[TestWith(['audit page'])]
    #[TestWith(['requestee'])]
    public function deleting_a_response_with_its_parents_deletes_its_evidence(string $what): void
    {
        $response = $this->response(response: ['status' => ResponseStatus::ACCEPTED]);
        $request = $response->dataRequest;
        $this->attach($response);
        $this->attach($response, 'attachments/123-ab/old.txt');
        $this->attach($this->response(['audit_id' => Audit::factory()->create()->id, 'audit_item_id' => null]), 'data-request-attachments/kept.txt');
        $this->allow($this->member, 'List Audits', 'Read Audits', 'Update Audits', 'Delete Audits', 'List DataRequests', 'Read DataRequests', 'Delete DataRequests',
            'List AuditItems', 'Read AuditItems', 'Delete AuditItems', 'List DataRequestResponses', 'Read DataRequestResponses', 'Delete DataRequestResponses');
        $this->actingAs($this->member);

        match ($what) {
            'response' => $response->delete(),
            'response page' => tap($response)->update(['requestee_id' => $this->member->id])
                && Livewire::test(EditDataRequestResponse::class, ['record' => $response->id])->callAction(DeleteAction::class),
            'request' => $request->delete(),
            'request api' => [Sanctum::actingAs($this->member), $this->deleteJson("/api/data-requests/{$request->id}")->assertNoContent()],
            'item' => $request->auditItem->delete(),
            'item bulk' => Livewire::test(AuditItemRelationManager::class, ['ownerRecord' => $this->audit, 'pageClass' => ViewAudit::class])
                ->selectTableRecords([$request->auditItem])
                ->callAction(TestAction::make('bulk_delete')->table()->bulk()),
            'audit' => $this->audit->delete(),
            'audit page' => Livewire::test(EditAudit::class, ['record' => $this->audit->id])->callAction(DeleteAction::class),
            'requestee' => $response->requestee->forceDelete(),
        };

        $this->assertNull($response->fresh());
        $this->assertSame(['data-request-attachments/kept.txt'], FileAttachment::pluck('file_path')->all());
        $this->assertSame(['data-request-attachments/kept.txt'], Storage::disk('private')->allFiles());
        $this->assertSame(1, DataRequestResponse::count());
    }

    #[Test]
    public function deleting_an_audit_deletes_requests_that_only_its_items_hold(): void
    {
        $response = $this->response(['audit_id' => Audit::factory()->create()->id]);
        $this->attach($response);

        $this->audit->delete();

        $this->assertNull($response->fresh());
        Storage::disk('private')->assertMissing(self::EVIDENCE);
    }

    #[Test]
    public function deleting_an_audit_deletes_its_exports_but_not_those_of_another(): void
    {
        $other = Audit::factory()->create();
        $own = "exports/audit_{$this->audit->id}/audit_{$this->audit->id}_data_requests.zip";
        $foreign = "exports/audit_{$other->id}/audit_{$other->id}_data_requests.zip";
        $this->attach(null, $own);
        $this->attach(null, $foreign);

        $this->audit->delete();

        $this->assertSame(0, FileAttachment::count());
        Storage::disk('private')->assertMissing($own)->assertExists($foreign);
    }

    #[Test]
    public function a_rolled_back_deletion_keeps_the_file(): void
    {
        $response = $this->response();
        $this->attach($response);

        try {
            DB::transaction(function () use ($response): void {
                $response->delete();
                throw new RuntimeException;
            });
        } catch (RuntimeException) {
        }

        $this->assertSame([1, 1], [DataRequestResponse::count(), FileAttachment::count()]);
        Storage::disk('private')->assertExists(self::EVIDENCE);
    }

    #[Test]
    public function a_deletion_the_database_refuses_keeps_the_evidence(): void
    {
        $response = $this->response();
        $attachment = $this->attach($response);
        // A request of theirs still names them, which refuses the deletion of the user.
        DataRequest::factory()->create(['created_by_id' => $response->requestee_id]);

        $this->assertThrows(fn () => $response->requestee->forceDelete());

        $this->assertNotNull($response->fresh());
        $this->assertNotNull($attachment->fresh());
        Storage::disk('private')->assertExists(self::EVIDENCE);

        // Deactivating them deletes nothing.
        $response->requestee->fresh()->delete();
        $this->assertNotNull($response->fresh());
    }

    /**
     * The parent is deleted after its own listener has deleted the records under it.
     */
    #[Test]
    #[TestWith(['request'])]
    #[TestWith(['item'])]
    #[TestWith(['audit'])]
    #[TestWith(['requestee'])]
    public function a_deletion_a_listener_refuses_keeps_the_evidence(string $what): void
    {
        $response = $this->response();
        $attachment = $this->attach($response);
        $parent = match ($what) {
            'request' => $response->dataRequest,
            'item' => $response->dataRequest->auditItem,
            'audit' => $this->audit,
            'requestee' => $response->requestee,
        };
        $refuses = true;
        $parent::deleting(function () use (&$refuses): ?bool {
            return $refuses ? false : null;
        });

        $this->assertFalse($parent->forceDelete());

        $this->assertNotNull($parent->fresh());
        $this->assertNotNull($response->fresh());
        $this->assertNotNull($attachment->fresh());
        Storage::disk('private')->assertExists(self::EVIDENCE);

        $refuses = false;
        $this->assertTrue($parent->forceDelete());

        $this->assertSame([0, 0], [DataRequestResponse::count(), FileAttachment::count()]);
        Storage::disk('private')->assertMissing(self::EVIDENCE);
    }

    #[Test]
    public function a_file_that_a_data_request_lists_is_kept(): void
    {
        $path = 'data-request-attachments/Prüfung_1.txt';
        $request = DataRequest::factory()->create(['files' => ['data-request-attachments/other.txt', $path]]);
        $files = app(StoredFileAuthorizer::class);
        $this->assertTrue($files->isNamedByAnotherRecord($path, null));
        $this->assertFalse($files->isNamedByAnotherRecord($path, $request));
        $response = $this->response();

        $this->attach($response, $path)->delete();
        Storage::disk('private')->assertExists($path);

        // Another file that only has the same name.
        $request->update(['files' => ['attachments/Prüfung_1.txt']]);
        $this->attach($response, $path)->delete();
        Storage::disk('private')->assertMissing($path);
    }

    #[Test]
    public function a_file_that_another_record_names_is_kept_until_that_one_goes(): void
    {
        $response = $this->response();
        [$first, $second, $upper] = [$this->attach($response), $this->attach($response), $this->attach($response, strtoupper(self::EVIDENCE))];
        DB::table('file_attachments')->where('id', $upper->id)->update(['file_path' => 'data-request-attachments/ABCD1234-evidence.txt']);

        $first->delete();
        Storage::disk('private')->assertExists(self::EVIDENCE);

        $second->delete();
        Storage::disk('private')->assertMissing(self::EVIDENCE);
    }

    #[Test]
    #[TestWith(['vendor-documents/soc2.pdf'])]
    #[TestWith(['exports/audit_999/audit_999_data_requests.zip'])]
    #[TestWith(['rules.txt'])]
    #[TestWith(['data-request-attachments/../secret.txt'])]
    public function a_file_outside_the_evidence_folders_is_never_deleted(string $path): void
    {
        $response = $this->response();
        $stored = str_replace('data-request-attachments/../', '', $path);
        $attachment = $this->attach($response, $stored);
        DB::table('file_attachments')->where('id', $attachment->id)->update(['file_path' => $path]);

        $response->delete();

        $this->assertNull($attachment->fresh());
        Storage::disk('private')->assertExists($stored);
    }

    #[Test]
    public function an_export_named_by_a_response_is_not_deleted_with_it(): void
    {
        $response = $this->response();
        $path = "exports/audit_{$this->audit->id}/audit_{$this->audit->id}_data_requests.zip";
        $this->attach($response, $path);

        $response->delete();

        Storage::disk('private')->assertExists($path);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function a_storage_failure_is_reported_and_does_not_stop_the_deletion(bool $throws): void
    {
        Exceptions::fake();
        $attachment = $this->attach($this->response());
        $disk = $this->mock(Filesystem::class);
        $throws ? $disk->shouldReceive('delete')->once()->andThrow(new RuntimeException('Storage is down')) : $disk->shouldReceive('delete')->once()->andReturnFalse();
        Storage::set('private', $disk);

        $this->assertTrue($attachment->delete());

        $this->assertNull($attachment->fresh());
        Exceptions::assertReported(RuntimeException::class);
    }

    #[Test]
    public function an_attachment_deleted_through_the_api_takes_its_file_along(): void
    {
        $url = '/api/file-attachments/'.$this->attach($this->response())->id;

        Sanctum::actingAs($this->allow(User::factory()->create(), 'Delete FileAttachments'));
        $this->deleteJson($url)->assertForbidden();
        Storage::disk('private')->assertExists(self::EVIDENCE);

        Sanctum::actingAs($this->allow($this->member, 'Delete FileAttachments'));
        $this->deleteJson($url)->assertNoContent();
        Storage::disk('private')->assertMissing(self::EVIDENCE);
    }

    // Rows that older versions left behind

    #[Test]
    public function evidence_of_a_deleted_response_is_not_readable_but_can_be_removed(): void
    {
        $response = $this->response();
        $attachment = $this->attach($response);
        $this->allow($this->member, 'List Audits', 'Read Audits', 'List FileAttachments', 'Read FileAttachments', 'Update FileAttachments', 'Delete FileAttachments');
        $file = '/app/priv-storage/'.self::EVIDENCE;
        $this->actingAs($this->member)->get($file)->assertOk();
        $link = fn (): ?array => Livewire::test(EditFileAttachment::class, ['record' => $attachment->id])
            ->assertOk()
            ->instance()->form->getFlatFields()['file_path']->getUploadedFiles();
        $this->assertNotNull(array_values($link())[0]);

        DB::table('data_request_responses')->delete();
        $this->assertNotNull($attachment->fresh());

        $this->get($file)->assertNotFound();
        $this->assertNull(array_values($link())[0]);
        Livewire::test(AttachmentsRelationManager::class, ['ownerRecord' => $this->audit, 'pageClass' => ViewAudit::class])
            ->assertCanSeeTableRecords([$attachment])
            ->mountAction(TestAction::make('view')->table($attachment))
            ->assertOk()
            ->assertDontSee(basename(self::EVIDENCE).'?');

        Sanctum::actingAs($this->member);
        $this->getJson('/api/file-attachments')->assertOk()->assertJsonPath('data.0.id', $attachment->id);
        $this->getJson("/api/file-attachments/{$attachment->id}")->assertOk();
        $this->putJson("/api/file-attachments/{$attachment->id}", ['description' => 'Left over'])->assertOk();
        $this->deleteJson("/api/file-attachments/{$attachment->id}")->assertNoContent();
        Storage::disk('private')->assertMissing(self::EVIDENCE);
    }
}
