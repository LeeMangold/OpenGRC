<?php

namespace Tests\Feature;

use App\Enums\ResponseStatus;
use App\Filament\Resources\DataRequestResponseResource\Pages\EditDataRequestResponse;
use App\Models\DataRequestResponse;
use App\Models\DataRequestResponsePolicy;
use App\Models\FileAttachment;
use App\Models\Policy;
use App\Models\User;
use Closure;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * A save never overwrites what someone else changed after the page was opened. Records that were added
 * or deleted in the meantime are in StaleRepeaterSaveTest.
 */
class StaleResponsePageTest extends TestCase
{
    use RefreshDatabase;

    private const NOTICE = 'Nothing was saved';

    private User $requestee;

    private DataRequestResponse $response;

    private FileAttachment $attachment;

    private DataRequestResponsePolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        config(['filesystems.default' => 'private']);
        Storage::fake('private');
        Storage::disk('private')->put('data-request-attachments/own.pdf', 'own');
        Storage::disk('private')->put('data-request-attachments/other.pdf', 'other');

        $this->requestee = User::factory()->create();
        $this->requestee->givePermissionTo('List DataRequestResponses', 'Read DataRequestResponses');
        $this->response = DataRequestResponse::factory()->create(['requestee_id' => $this->requestee->id, 'status' => ResponseStatus::PENDING, 'response' => '<p>Before</p>']);
        $this->attachment = $this->response->attachments()->create([
            'audit_id' => $this->response->dataRequest->audit_id,
            'file_path' => 'data-request-attachments/own.pdf',
            'file_name' => 'own.pdf',
            'description' => 'File',
        ]);
        $this->policy = $this->response->policyAttachments()->create(['policy_id' => Policy::factory()->create()->id, 'description' => 'Policy']);
    }

    /**
     * @return array<string, array{Closure(self): mixed}>
     */
    public static function changes(): array
    {
        return [
            'text' => [fn (self $test) => $test->response->fresh()->update(['response' => '<p>Theirs</p>'])],
            'status' => [fn (self $test) => $test->response->fresh()->update(['status' => ResponseStatus::REJECTED])],
            'description of a file' => [fn (self $test) => $test->attachment->fresh()->update(['description' => 'Theirs'])],
            'file' => [fn (self $test) => $test->attachment->fresh()->update(['file_path' => 'data-request-attachments/other.pdf'])],
            'name of a file' => [fn (self $test) => $test->attachment->fresh()->update(['file_name' => 'theirs.pdf'])],
            'policy' => [fn (self $test) => $test->policy->fresh()->update(['policy_id' => Policy::factory()->create()->id])],
            'description of a policy' => [fn (self $test) => $test->policy->fresh()->update(['description' => 'Theirs'])],
        ];
    }

    #[Test]
    #[DataProvider('changes')]
    public function a_save_is_refused_after_someone_else_changed_what_the_page_shows(Closure $change): void
    {
        $page = $this->fillPage($this->editPage());
        $change($this);
        $before = $this->stored();

        // A second attempt without a reload is refused too.
        foreach (['save', 'submit', 'save'] as $action) {
            $this->{$action}($page);

            $page->assertHasNoErrors()->assertNotified(self::NOTICE)->assertNoRedirect();
            $this->assertEquals($before, $this->stored());
            $this->assertFilledIn($page);
        }

        // A page that is opened now shows the change, so it can be saved.
        $page = $this->fillPage($this->editPage());
        $this->save($page);
        $page->assertHasNoErrors()->assertNotNotified(self::NOTICE);
        $this->assertSaved();
    }

    #[Test]
    #[TestWith(['save'])]
    #[TestWith(['submit'])]
    public function a_change_while_the_page_saves_is_seen(string $action): void
    {
        $page = $this->fillPage($this->editPage());
        $before = null;
        Event::listen(function (TransactionBeginning $event) use (&$before): void {
            if ($before === null) {
                $before = [];
                $this->response->fresh()->update(['response' => '<p>Theirs</p>']);
                $before = $this->stored();
            }
        });

        $this->{$action}($page);

        $this->assertNotNull($before);
        $page->assertNotified(self::NOTICE);
        $this->assertEquals($before, $this->stored());
    }

    /**
     * MySQL shows a transaction the data as it was at its first read that takes no lock.
     */
    #[Test]
    public function the_transaction_of_a_save_first_locks_the_response(): void
    {
        $page = $this->editPage();
        $outside = DB::transactionLevel();
        $first = null;
        DB::listen(function (QueryExecuted $query) use (&$first, $outside): void {
            if ($first === null && DB::transactionLevel() > $outside && ! str_starts_with(strtolower($query->sql), 'savepoint')) {
                $first = $query->sql;
            }
        });

        $this->save($page);

        $this->assertMatchesRegularExpression('/^select \* from .data_request_responses. where .data_request_responses.\..id. = \? limit 1/', (string) $first);

        // SQLite has no locks on rows.
        if (DB::getDriverName() === 'mysql') {
            $this->assertStringEndsWith(' for update', (string) $first);
        }
    }

    #[Test]
    public function a_page_from_before_the_upgrade_has_to_be_reloaded(): void
    {
        $page = $this->fillPage($this->editPage());
        $before = $this->stored();

        // Such a page was filled without a record of what it shows.
        $page->instance()->shownContent = [];
        $page->instance()->save(false);

        Notification::assertNotified(self::NOTICE);
        $this->assertEquals($before, $this->stored());
    }

    #[Test]
    public function one_page_can_be_saved_again_and_again(): void
    {
        $page = $this->fillPage($this->editPage());
        $this->save($page);
        $page->assertHasNoErrors();
        $this->assertSaved();

        // The own save changed all of it, and stored a file and a policy that were not there.
        $this->save($page);
        $page->set('data.response', '<p>Second</p>');
        $this->save($page);
        $page->assertHasNoErrors()->assertNotNotified(self::NOTICE);
        $this->assertSame('<p>Second</p>', $this->response->fresh()->response);

        $new = $this->response->attachments()->where('description', 'New file')->sole();
        $page->set("data.attachments.record-{$new->id}.description", 'Renamed');
        $this->save($page);
        $page->assertNotNotified(self::NOTICE);
        $this->assertSame('Renamed', $new->fresh()->description);

        // What the page stored itself is guarded from then on.
        $new->fresh()->update(['description' => 'Theirs']);
        $page->set('data.response', '<p>Third</p>');
        $this->save($page);
        $page->assertNotified(self::NOTICE);
        $this->assertSame(['<p>Second</p>', 'Theirs'], [$this->response->fresh()->response, $new->fresh()->description]);
    }

    #[Test]
    public function taking_back_an_acceptance_does_not_count_as_a_change_by_someone_else(): void
    {
        $this->response->update(['status' => ResponseStatus::ACCEPTED]);
        $page = $this->editPage()->set("data.attachments.record-{$this->attachment->id}.description", 'Mine');

        $this->save($page);
        $this->assertSame(ResponseStatus::RESPONDED, $this->response->fresh()->status);

        $page->set('data.response', '<p>Mine</p>');
        $this->save($page);
        $page->assertNotNotified(self::NOTICE);
        $this->assertSame('<p>Mine</p>', $this->response->fresh()->response);
    }

    /**
     * The editor and the sanitizer write such text in another way than it is stored.
     */
    #[Test]
    public function text_that_the_editor_writes_differently_is_not_a_change_by_someone_else(): void
    {
        DB::table('data_request_responses')->update(['response' => "Q&A <b>bold</b>\n<script>x</script>"]);
        $page = $this->editPage();

        $this->save($page);
        $page->assertHasNoErrors()->assertNotNotified(self::NOTICE);
        $this->assertStringNotContainsString('script', $this->response->fresh()->response);

        $page->set('data.response', '<p>Mine</p>');
        $this->save($page);
        $page->assertHasNoErrors()->assertNotNotified(self::NOTICE);
        $this->assertSame('<p>Mine</p>', $this->response->fresh()->response);
    }

    #[Test]
    public function the_browser_cannot_change_what_the_page_has_shown(): void
    {
        $page = $this->editPage();

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $page->set('shownContent', []);
    }

    private function editPage(): Testable
    {
        return Livewire::actingAs($this->requestee)->test(EditDataRequestResponse::class, ['record' => $this->response->getRouteKey()])->assertOk();
    }

    private function fillPage(Testable $page): Testable
    {
        return $page
            ->set('data.response', '<p>Mine</p>')
            ->set("data.attachments.record-{$this->attachment->id}.description", 'My file')
            ->set("data.policyAttachments.record-{$this->policy->id}.description", 'My policy')
            ->set('data.attachments.new', ['description' => 'New file', 'file_path' => []])
            ->set('data.attachments.new.file_path', [UploadedFile::fake()->create('new.pdf', 10, 'application/pdf')]);
    }

    /**
     * Everything the user typed is still there, and the chosen file still waits to be stored.
     */
    private function assertFilledIn(Testable $page): void
    {
        $this->assertStringContainsString('Mine', json_encode($page->get('data.response')));
        $this->assertSame('My file', $page->get("data.attachments.record-{$this->attachment->id}.description"));
        $this->assertSame('My policy', $page->get("data.policyAttachments.record-{$this->policy->id}.description"));
        $this->assertSame('New file', $page->get('data.attachments.new.description'));
        $this->assertContainsOnlyInstancesOf(TemporaryUploadedFile::class, $page->get('data.attachments.new.file_path'));
        $this->assertCount(1, $page->get('data.attachments.new.file_path'));
    }

    private function assertSaved(): void
    {
        $this->assertSame('<p>Mine</p>', $this->response->fresh()->response);
        $this->assertSame(['My file', 'New file'], $this->response->attachments()->orderBy('id')->pluck('description')->all());
        $this->assertSame('My policy', $this->policy->fresh()->description);
    }

    private function save(Testable $page): void
    {
        $page->call('save', false);
    }

    private function submit(Testable $page): void
    {
        $page->callAction(TestAction::make('submit')->schemaComponent('form-actions', schema: 'content'));
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        return [
            'response' => $this->response->fresh()->getAttributes(),
            'attachments' => DB::table('file_attachments')->orderBy('id')->get()->all(),
            'policies' => DB::table('data_request_response_policy')->orderBy('id')->get()->all(),
            'files' => Storage::disk('private')->allFiles('data-request-attachments'),
        ];
    }
}
