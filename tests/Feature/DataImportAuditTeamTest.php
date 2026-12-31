<?php

namespace Tests\Feature;

use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use League\Csv\Reader;
use League\Csv\Writer;
use Livewire\Livewire;
use Modules\DataManager\Filament\Admin\Pages\Import;
use Modules\DataManager\Services\ExportService;
use Modules\DataManager\Services\ImportService;
use Modules\DataManager\Services\SchemaInspector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Whoever may import data still needs the permission and the place on the audit
 * team that adding or changing the same record takes everywhere else.
 */
class DataImportAuditTeamTest extends TestCase
{
    use RefreshDatabase;

    private const string TITLE = 'Secret merger audit';

    private User $importer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->importer = User::factory()->create();
        $this->importer->givePermissionTo(Permission::findByName('Import Data', 'web'));
        $this->actingAs($this->importer);
    }

    /**
     * Each entity that belongs to an audit: its model, the name in its
     * permissions, and the column the tests change.
     *
     * @return array<string, array{string, class-string<Model>, string, string}>
     */
    public static function entities(): array
    {
        return [
            'audit item' => ['audit_items', AuditItem::class, 'AuditItems', 'auditor_notes'],
            'data request' => ['data_requests', DataRequest::class, 'DataRequests', 'details'],
            'file attachment' => ['file_attachments', FileAttachment::class, 'FileAttachments', 'description'],
        ];
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[Test]
    #[DataProvider('entities')]
    public function a_new_record_takes_a_place_on_the_team_of_its_audit(string $entity, string $model, string $permission, string $column): void
    {
        $this->grant("Create {$permission}", "Update {$permission}");
        $audit = $this->audit();

        $this->assertRefused($this->import($entity, [$this->newRow($entity, $audit)]), 'to this audit');
        $this->assertSame(0, $model::count());

        $audit->members()->attach($this->importer);

        $this->assertImported($this->import($entity, [$this->newRow($entity, $audit)]));
        $this->assertSame($audit->id, $model::query()->sole()->getAttribute('audit_id'));
        $this->assertSame('Imported', $model::query()->sole()->getAttribute($column));
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[Test]
    #[DataProvider('entities')]
    public function a_new_record_takes_the_permission_to_create_it(string $entity, string $model, string $permission, string $column): void
    {
        $this->grant("Read {$permission}", "Update {$permission}");
        $audit = $this->audit();
        $audit->update(['manager_id' => $this->importer->id]);

        $this->assertRefused($this->import($entity, [$this->newRow($entity, $audit)]), 'to this audit');
        // The answer is the same for an audit that does not exist.
        $this->assertRefused($this->import($entity, [[...$this->newRow($entity, $audit), 'audit_id' => 4711]]), 'to this audit');
        $this->assertSame(0, $model::count());

        $this->grant("Create {$permission}");

        $this->assertImported($this->import($entity, [$this->newRow($entity, $audit)]));
        $this->assertSame('Imported', $model::query()->sole()->getAttribute($column));
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[Test]
    #[DataProvider('entities')]
    public function a_changed_record_takes_a_place_on_the_team_of_its_audit(string $entity, string $model, string $permission, string $column): void
    {
        $this->grant("Create {$permission}", "Update {$permission}");
        $audit = $this->audit();
        $record = $model::create($this->newRow($entity, $audit));
        $before = $record->fresh()->getAttributes();
        [$row] = $this->exported($entity, $model);

        $this->assertRefused($this->import($entity, [[...$row, $column => 'Changed']]), 'cannot change');
        $this->assertSame($before, $record->fresh()->getAttributes());

        $audit->members()->attach($this->importer);

        $this->assertImported($this->import($entity, [[...$row, $column => 'Changed']]));
        $this->assertSame('Changed', $record->fresh()->getAttribute($column));
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[Test]
    #[DataProvider('entities')]
    public function a_changed_record_takes_the_permission_to_update_it(string $entity, string $model, string $permission, string $column): void
    {
        $this->grant("Read {$permission}", "Create {$permission}");
        $audit = $this->audit();
        $audit->members()->attach($this->importer);
        $record = $model::create($this->newRow($entity, $audit));
        $before = $record->fresh()->getAttributes();
        [$row] = $this->exported($entity, $model);

        $this->assertRefused($this->import($entity, [[...$row, $column => 'Changed']]), 'cannot change');
        $this->assertSame($before, $record->fresh()->getAttributes());

        $this->grant("Update {$permission}");

        $this->assertImported($this->import($entity, [[...$row, $column => 'Changed']]));
        $this->assertSame('Changed', $record->fresh()->getAttribute($column));
    }

    #[Test]
    public function a_refused_row_does_not_undo_the_others(): void
    {
        $this->grant('Create AuditItems');
        $own = $this->audit();
        $own->members()->attach($this->importer);
        $other = $this->audit();

        $result = $this->import('audit_items', [
            ...array_map(fn (): array => $this->newRow('audit_items', $own), range(1, 11)),
            $this->newRow('audit_items', $other),
        ]);

        $this->assertSame(11, $result['success_count']);
        $this->assertSame(1, $result['error_count']);
        $this->assertFalse($result['rolled_back']);
        $this->assertSame(11, $own->auditItems()->count());
        $this->assertSame(0, $other->auditItems()->count());
    }

    #[Test]
    public function a_file_for_a_response_comes_from_whoever_answers_or_reviews_it(): void
    {
        $this->grant('Create FileAttachments');
        $response = $this->response();
        $row = [...$this->newRow('file_attachments', $response->dataRequest->audit), 'data_request_response_id' => $response->id];

        $this->assertRefused($this->import('file_attachments', [$row]), 'to this response');
        $this->assertSame(0, FileAttachment::count());

        $response->update(['requestee_id' => $this->importer->id]);

        $this->assertImported($this->import('file_attachments', [$row]));
        $this->assertSame($response->id, FileAttachment::sole()->data_request_response_id);
    }

    #[Test]
    public function a_file_for_a_response_belongs_to_the_audit_of_that_response(): void
    {
        $this->grant('Create FileAttachments');
        $response = $this->response(['requestee_id' => $this->importer->id]);
        $own = $this->audit();
        $own->members()->attach($this->importer);

        $result = $this->import('file_attachments', [[...$this->newRow('file_attachments', $own), 'data_request_response_id' => $response->id]]);

        $this->assertRefused($result, 'does not belong to the audit');
        $this->assertSame(0, FileAttachment::count());
    }

    /**
     * @return array<string, array{string, string, Closure(): mixed, string}>
     */
    public static function wrongParents(): array
    {
        return [
            'no audit' => ['audit_items', 'audit_id', fn () => '', 'needs an existing audit'],
            'unknown audit of an item' => ['audit_items', 'audit_id', fn () => 4711, 'needs an existing audit'],
            'unknown audit of a request' => ['data_requests', 'audit_id', fn () => 4711, 'needs an existing audit'],
            'unknown audit of a file' => ['file_attachments', 'audit_id', fn () => 4711, 'needs an existing audit'],
            'unknown item' => ['data_requests', 'audit_item_id', fn () => 4711, 'audit item does not belong'],
            'item of another audit' => ['data_requests', 'audit_item_id', fn () => AuditItem::factory()->create()->id, 'audit item does not belong'],
            'unknown response' => ['file_attachments', 'data_request_response_id', fn () => 4711, 'response in this row does not exist'],
        ];
    }

    /**
     * @param  Closure(): mixed  $value
     */
    #[Test]
    #[DataProvider('wrongParents')]
    public function a_row_without_the_right_parent_says_so(string $entity, string $column, Closure $value, string $message): void
    {
        $this->grant('Create AuditItems', 'Create DataRequests', 'Create FileAttachments');
        $audit = $this->audit();
        $audit->members()->attach($this->importer);
        $row = $this->newRow($entity, $audit);

        $this->assertRefused($this->import($entity, [[...$row, $column => $value()]]), $message);
        $this->assertSame(0, $audit->auditItems()->count() + DataRequest::count() + FileAttachment::count());

        $this->assertImported($this->import($entity, [$row]));
    }

    #[Test]
    public function a_request_can_name_an_item_of_its_own_audit(): void
    {
        $this->grant('Create DataRequests');
        $audit = $this->audit();
        $audit->members()->attach($this->importer);
        $item = AuditItem::factory()->create(['audit_id' => $audit->id]);

        $this->assertImported($this->import('data_requests', [[...$this->newRow('data_requests', $audit), 'audit_item_id' => $item->id]]));

        $this->assertSame($item->id, DataRequest::sole()->audit_item_id);
    }

    #[Test]
    public function nobody_signed_in_means_nothing_is_written(): void
    {
        $audit = $this->audit();
        $rows = array_map(fn (array $entity): array => $this->newRow($entity[0], $audit), self::entities());
        Auth::logout();

        foreach (self::entities() as $name => [$entity, $model]) {
            $file = tempnam(sys_get_temp_dir(), 'import');
            file_put_contents($file, $this->csv([$rows[$name]]));

            // The page refuses a guest, so only another caller of the service gets this far.
            try {
                app(ImportService::class)->import(null, $entity, $file, array_keys($rows[$name]));
                $this->fail('The import was not refused.');
            } catch (AuthorizationException) {
                // The whole file is refused, before any row.
            }
            unlink($file);

            $this->assertSame(0, $model::count());
        }
    }

    #[Test]
    public function a_super_admin_restores_an_export_of_an_audit(): void
    {
        $this->importer->syncRoles(Role::findOrCreate('Super Admin', 'web'));
        $audit = $this->audit();
        $item = AuditItem::factory()->create(['audit_id' => $audit->id, 'auditor_notes' => 'Checked']);
        DataRequest::factory()->forAuditItem($item)->create();
        FileAttachment::create($this->newRow('file_attachments', $audit));
        $response = $this->response();
        FileAttachment::create([...$this->newRow('file_attachments', $response->dataRequest->audit), 'data_request_response_id' => $response->id]);

        $models = ['audits' => Audit::class, 'audit_items' => AuditItem::class, 'data_requests' => DataRequest::class, 'file_attachments' => FileAttachment::class];
        $before = array_map($this->stored(...), $models);
        $rows = [];
        foreach ($models as $entity => $model) {
            $rows[$entity] = $this->exported($entity, $model);
        }

        // One audit is gone with all it had, of the other only the file.
        $audit->delete();
        FileAttachment::query()->delete();
        $this->assertSame([1, 0, 1, 0], array_map(fn (string $model): int => $model::count(), array_values($models)));

        foreach ($rows as $entity => $exported) {
            $this->assertImported($this->import($entity, $exported), count($exported));
        }
        $this->assertEquals($before, array_map($this->stored(...), $models));
    }

    #[Test]
    public function a_manager_imports_an_audit_and_then_its_items(): void
    {
        $this->grant('Create Audits', 'Create AuditItems');

        $this->assertImported($this->import('audits', [[
            'title' => 'New audit', 'audit_type' => 'implementations', 'status' => 'Not Started',
            'start_date' => '2031-01-01', 'end_date' => '2031-02-01', 'manager_id' => $this->importer->id,
        ]]));
        $audit = Audit::sole();
        $this->assertImported($this->import('audit_items', [$this->newRow('audit_items', $audit), $this->newRow('audit_items', $audit)]), 2);

        $this->assertSame(2, $audit->auditItems()->count());
    }

    private function grant(string ...$permissions): void
    {
        foreach ($permissions as $permission) {
            $this->importer->givePermissionTo(Permission::findByName($permission, 'web'));
        }
    }

    private function audit(): Audit
    {
        return Audit::factory()->create(['title' => self::TITLE, 'manager_id' => User::factory()->create()->id]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function response(array $attributes = []): DataRequestResponse
    {
        return DataRequestResponse::factory()->create([
            'data_request_id' => $attributes['data_request_id'] ?? DataRequest::factory()->create(['audit_id' => $this->audit()->id])->id,
            ...$attributes,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function newRow(string $entity, Audit $audit): array
    {
        return ['audit_id' => $audit->id, ...match ($entity) {
            'audit_items' => [
                'auditable_type' => Control::class, 'auditable_id' => Control::factory()->create()->id, 'auditor_notes' => 'Imported',
                'status' => 'Not Started', 'effectiveness' => 'Not Assessed', 'applicability' => 'Unknown',
            ],
            'data_requests' => [
                'code' => 'DR-1', 'details' => 'Imported', 'status' => 'Pending',
                'created_by_id' => $this->importer->id, 'assigned_to_id' => $this->importer->id,
            ],
            default => ['description' => 'Imported', 'file_name' => 'x.pdf', 'file_path' => 'data-request-attachments/'.fake()->uuid().'.pdf'],
        }];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function csv(array $rows): string
    {
        $csv = Writer::createFromString();
        $csv->insertOne(array_keys($rows[0]));
        $csv->insertAll(array_map(array_values(...), $rows));

        return $csv->toString();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function import(string $entity, array $rows): array
    {
        $page = Livewire::test(Import::class);
        $page->assertOk();
        $page->set('entity_type', $entity);
        $page->set('upload_file', [UploadedFile::fake()->createWithContent('import.csv', $this->csv($rows))]);
        $page->call('save');
        $result = $page->get('import_result');
        $this->assertIsArray($result);

        return $result;
    }

    /**
     * The rows of the entity as the export page writes them, every column included.
     *
     * @param  class-string<Model>  $model
     * @return list<array<string, string>>
     */
    private function exported(string $entity, string $model): array
    {
        $columns = array_keys(app(SchemaInspector::class)->getExportableFields($model, true));
        $csv = app(ExportService::class)->export(User::factory()->create()->assignRole(Role::findOrCreate('Super Admin', 'web')), $entity, $columns);

        return array_values(iterator_to_array(Reader::createFromString($csv)->setHeaderOffset(0)->getRecords()));
    }

    /**
     * What the table holds, without the timestamps an import does not write.
     *
     * @param  class-string<Model>  $model
     * @return list<array<string, mixed>>
     */
    private function stored(string $model): array
    {
        return $model::query()->orderBy('id')->get()
            ->map(fn (Model $record): array => collect($record->getAttributes())->except(['created_at', 'updated_at'])->all())
            ->all();
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function assertRefused(array $result, string $message): void
    {
        $this->assertSame(0, $result['success_count']);
        $this->assertSame(1, $result['error_count']);
        $error = (string) reset($result['errors']);
        $this->assertStringContainsString($message, $error);
        $this->assertStringNotContainsString(self::TITLE, $error);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function assertImported(array $result, int $rows = 1): void
    {
        $this->assertSame([], $result['errors']);
        $this->assertSame($rows, $result['success_count']);
        $this->assertFalse($result['rolled_back']);
    }
}
