<?php

namespace Tests\Feature;

use App\Enums\SurveyType;
use App\Enums\VendorDocumentStatus;
use App\Enums\VendorDocumentType;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\Policy;
use App\Models\PolicyException;
use App\Models\Program;
use App\Models\Risk;
use App\Models\Standard;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use Closure;
use Error;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use League\Csv\Reader;
use League\Csv\Writer;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\DataManager\Filament\Admin\Pages\Import;
use Modules\DataManager\Services\ExportService;
use Modules\DataManager\Services\SchemaInspector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * An import updates the record a row stands for, and cannot hand an existing
 * record to somebody else.
 */
class DataImportOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private User $importer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->importer = User::factory()->create();
        $this->importer->givePermissionTo('Import Data');
        // The rules here hold for somebody who may create and update the records. Those of an audit get their grants per test.
        foreach (['Standards', 'Controls', 'Policies', 'Audits', 'Risks', 'Surveys', 'Checklists', 'SurveyTemplates', 'ChecklistTemplates'] as $name) {
            $this->importer->givePermissionTo("Create {$name}", "Update {$name}");
        }
        $this->actingAs($this->importer);
    }

    /**
     * Each column that decides who may read or act on a record: the entity, a
     * record of it, the column, its new value, and another column of the row.
     *
     * @return array<string, array{string, Closure(): Model, string, Closure(): mixed, string}>
     */
    public static function ownershipColumns(): array
    {
        $vendor = fn (): int => Vendor::factory()->create()->id;
        $user = fn (): int => User::factory()->create()->id;
        $audit = fn (): int => Audit::factory()->create()->id;
        $blank = fn (): string => '';

        return [
            'vendor document vendor' => ['vendor_documents', fn () => self::document(), 'vendor_id', $vendor, 'description'],

            'survey vendor' => ['surveys', fn () => self::survey(), 'vendor_id', $vendor, 'description'],
            'survey vendor removed' => ['surveys', fn () => self::survey(), 'vendor_id', $blank, 'description'],
            'survey vendor added' => ['surveys', fn () => self::survey(['vendor_id' => null]), 'vendor_id', $vendor, 'description'],
            'survey respondent' => ['surveys', fn () => self::survey(), 'respondent_email', fn () => 'other@example.com', 'description'],
            'survey respondent removed' => ['surveys', fn () => self::survey(), 'respondent_email', $blank, 'description'],
            'survey respondent added' => ['surveys', fn () => self::survey(['respondent_email' => null]), 'respondent_email', fn () => 'other@example.com', 'description'],
            'survey type' => ['surveys', fn () => self::survey(), 'type', fn () => 'internal_checklist', 'description'],
            'checklist type' => ['surveys', fn () => self::survey(['type' => SurveyType::INTERNAL_CHECKLIST]), 'type', fn () => 'questionnaire', 'description'],
            'checklist approver' => ['surveys', fn () => self::survey(['type' => SurveyType::INTERNAL_CHECKLIST, 'approver_id' => $user()]), 'approver_id', $user, 'description'],
            'internal assessment assignee removed' => ['surveys', fn () => self::survey(['respondent_email' => null, 'assigned_to_id' => $user()]), 'assigned_to_id', $blank, 'description'],
            'template type' => ['survey_templates', fn () => self::template(), 'type', fn () => 'internal_checklist', 'description'],

            'audit manager' => ['audits', fn () => Audit::factory()->create(['manager_id' => $user()]), 'manager_id', $user, 'description'],
            'audit manager added' => ['audits', fn () => Audit::factory()->create(['manager_id' => null]), 'manager_id', $user, 'description'],

            'audit item audit' => ['audit_items', fn () => AuditItem::factory()->create(), 'audit_id', $audit, 'auditor_notes'],
            'audit item audit removed' => ['audit_items', fn () => AuditItem::factory()->create(), 'audit_id', $blank, 'auditor_notes'],
            'audit item audit added' => ['audit_items', fn () => AuditItem::factory()->create(['audit_id' => null]), 'audit_id', $audit, 'auditor_notes'],

            'data request audit' => ['data_requests', fn () => DataRequest::factory()->create(), 'audit_id', $audit, 'details'],
            'uncoded data request audit' => ['data_requests', fn () => DataRequest::factory()->create(['code' => null]), 'audit_id', $audit, 'details'],
            'data request audit item' => ['data_requests', fn () => DataRequest::factory()->forAuditItem(AuditItem::factory()->create())->create(), 'audit_item_id', fn () => AuditItem::factory()->create()->id, 'details'],
            'data request audit item added' => ['data_requests', fn () => DataRequest::factory()->create(), 'audit_item_id', fn () => AuditItem::factory()->create()->id, 'details'],

            'attachment audit' => ['file_attachments', fn () => self::attachment(), 'audit_id', $audit, 'description'],
            'attachment response' => ['file_attachments', fn () => self::attachment(), 'data_request_response_id', fn () => DataRequestResponse::factory()->create()->id, 'description'],
            'attachment response removed' => ['file_attachments', fn () => self::attachment(), 'data_request_response_id', $blank, 'description'],
            'attachment response added' => ['file_attachments', fn () => self::attachment(['data_request_response_id' => null]), 'data_request_response_id', fn () => DataRequestResponse::factory()->create()->id, 'description'],
        ];
    }

    /**
     * Enough other rows succeed for the file to be committed, so the refused row
     * is not undone by the rollback of a file with many errors.
     *
     * @param  Closure(): Model  $make
     * @param  Closure(): mixed  $value
     */
    #[Test]
    #[DataProvider('ownershipColumns')]
    public function an_existing_record_keeps_its_owner(string $entity, Closure $make, string $column, Closure $value, string $other): void
    {
        $target = $make();
        $siblings = array_map(fn () => $make(), range(1, 11));
        $before = $target->fresh()->getAttributes();
        $this->letTheImporterUpdate($target);

        $rows = array_map(fn (array $row): array => [...$row, $other => 'Changed'], $this->exported($entity, $target));
        $this->assertImported($this->import($entity, $rows), 12);
        $this->assertSame('Changed', $target->fresh()->getAttribute($other));

        DB::table($target->getTable())->where('id', $target->id)->update($before);
        $rows = array_map(fn (array $row): array => [...$row, $other => 'Changed again'], $rows);
        $index = array_search((string) $target->id, array_column($rows, 'id'), true);
        $rows[$index][$column] = $value();

        $result = $this->import($entity, $rows);

        $this->assertSame(["The {$column} column cannot be changed on an existing record."], array_values($result['errors']));
        $this->assertSame(11, $result['success_count']);
        $this->assertFalse($result['rolled_back']);
        $this->assertSame($before, $target->fresh()->getAttributes());
        $this->assertSame('Changed again', $siblings[0]->fresh()->getAttribute($other));
    }

    /**
     * The token is neither exported nor offered, and a mapping that names it is ignored.
     */
    #[Test]
    public function the_link_of_a_survey_cannot_be_imported(): void
    {
        $survey = self::survey();
        $token = $survey->access_token;
        [$row] = $this->exported('surveys', $survey);
        $this->assertArrayNotHasKey('access_token', $row);
        $new = [...$row, 'id' => '', 'title' => 'New'];

        foreach ([[...$row, 'title' => 'Renamed'], $new] as $values) {
            $page = $this->upload('surveys', [[...$values, 'access_token' => 'known-to-the-importer']]);
            $index = array_search('access_token', $page->get('csv_headers'), true);
            $this->assertNull($page->get('column_mapping')[$index]);
            $this->assertArrayNotHasKey('access_token', $page->get('db_fields'));

            $page->call('updateMapping', $index, 'access_token');
            $page->call('save');
            $this->assertImported($page->get('import_result'));
        }

        $this->assertSame('Renamed', $survey->fresh()->title);
        $this->assertSame($token, $survey->fresh()->access_token);

        $created = Survey::where('title', 'New')->sole();
        $this->assertSame(64, strlen($created->access_token));
        $this->assertNotSame($token, $created->access_token);
    }

    /**
     * Whoever may change a record of an audit still cannot move it, so the refusal in the test is
     * about the owner and not about the audit team.
     */
    private function letTheImporterUpdate(Model $record): void
    {
        if (! in_array($record::class, [AuditItem::class, DataRequest::class, FileAttachment::class], true)) {
            return;
        }

        if ($record->getAttribute('audit_id') === null) {
            // An item without an audit has no team, so only a Super Admin changes it.
            $this->importer->assignRole(Role::findOrCreate('Super Admin', 'web'));

            return;
        }

        $this->importer->givePermissionTo(Permission::findByName('Update '.class_basename($record).'s', 'web'));
        Audit::all()->each(fn (Audit $audit) => $audit->members()->attach($this->importer));
    }

    /**
     * The page of the audit has rules for it: who may do it, and that a completed audit stays so.
     */
    #[Test]
    #[TestWith(['Not Started', 'In Progress'])]
    #[TestWith(['In Progress', 'Completed'])]
    #[TestWith(['Completed', 'In Progress'])]
    public function an_existing_audit_keeps_its_status(string $status, string $other): void
    {
        $audit = Audit::factory()->create(['status' => $status, 'manager_id' => $this->importer->id]);
        $item = AuditItem::factory()->create(['audit_id' => $audit->id]);
        [$row] = $this->exported('audits', $audit);
        $before = [$audit->fresh()->getAttributes(), $item->fresh()->getAttributes()];

        $result = $this->import('audits', [[...$row, 'title' => 'Renamed', 'status' => $other]]);

        $this->assertSame(['The status of an existing audit cannot be changed by an import. Start or complete the audit on its page.'], array_values($result['errors']));
        $this->assertSame($before, [$audit->fresh()->getAttributes(), $item->fresh()->getAttributes()]);

        $this->assertImported($this->import('audits', [[...$row, 'title' => 'Renamed']]));
        $this->assertSame('Renamed', $audit->fresh()->title);
        $this->assertSame($status, $audit->fresh()->status->value);

        // An audit that was finished elsewhere comes in as it is.
        $this->assertImported($this->import('audits', [[...$row, 'id' => '', 'title' => 'New', 'status' => $other]]));
        $this->assertSame($other, Audit::where('title', 'New')->sole()->status->value);
    }

    #[Test]
    public function an_unmapped_owner_is_not_a_change(): void
    {
        $audit = Audit::factory()->create(['manager_id' => User::factory()->create()->id]);
        [$row] = $this->exported('audits', $audit);
        unset($row['manager_id']);

        $this->assertImported($this->import('audits', [[...$row, 'title' => 'Renamed']]));

        $this->assertSame('Renamed', $audit->fresh()->title);
        $this->assertSame($audit->manager_id, $audit->fresh()->manager_id);
    }

    #[Test]
    public function a_respondent_written_in_another_case_is_the_same_respondent(): void
    {
        $survey = self::survey(['respondent_email' => 'Someone@example.com']);
        $token = $survey->access_token;
        [$row] = $this->exported('surveys', $survey);

        $this->assertImported($this->import('surveys', [[...$row, 'respondent_email' => ' someone@EXAMPLE.com ', 'title' => 'Renamed']]));

        $this->assertSame('Renamed', $survey->fresh()->title);
        $this->assertSame($token, $survey->fresh()->access_token);
    }

    #[Test]
    public function an_assessment_can_be_given_to_another_colleague(): void
    {
        $survey = self::survey(['respondent_email' => null, 'assigned_to_id' => User::factory()->create()->id]);
        [$row] = $this->exported('surveys', $survey);
        $colleague = User::factory()->create();

        $this->assertImported($this->import('surveys', [[...$row, 'assigned_to_id' => $colleague->id]]));

        $this->assertSame($colleague->id, $survey->fresh()->assigned_to_id);

        // The respondent already has the survey, so removing the assignee opens nothing.
        $survey->update(['respondent_email' => 'respondent@example.com']);
        [$row] = $this->exported('surveys', $survey);
        $this->assertImported($this->import('surveys', [[...$row, 'assigned_to_id' => '']]));
        $this->assertNull($survey->fresh()->assigned_to_id);

        // A vendor never sees a checklist, with or without an assignee.
        $checklist = self::survey(['type' => SurveyType::INTERNAL_CHECKLIST, 'respondent_email' => null]);
        [$row] = $this->exported('surveys', $checklist);
        $this->assertImported($this->import('surveys', [[...$row, 'title' => 'Renamed checklist']]));
        $this->assertSame('Renamed checklist', $checklist->fresh()->title);
    }

    #[Test]
    public function two_vendors_can_have_a_document_of_the_same_name(): void
    {
        $document = self::document(['name' => 'SOC 2 Report']);
        $before = $document->fresh()->getAttributes();
        $vendor = Vendor::factory()->create();
        $row = [
            'vendor_id' => $vendor->id, 'document_type' => 'other', 'name' => 'SOC 2 Report', 'status' => 'pending',
            'file_path' => 'vendor-documents/new.pdf', 'file_name' => 'new.pdf',
        ];

        $this->assertImported($this->import('vendor_documents', [$row]));
        $created = VendorDocument::where('vendor_id', $vendor->id)->sole();
        $this->assertSame('vendor-documents/new.pdf', $created->file_path);

        // The second time the row stands for the record the first one made.
        $this->assertImported($this->import('vendor_documents', [[...$row, 'file_name' => 'renamed.pdf']]));
        $this->assertSame('renamed.pdf', $created->fresh()->file_name);
        $this->assertSame(2, VendorDocument::count());
        $this->assertSame($before, $document->fresh()->getAttributes());
    }

    #[Test]
    public function two_standards_can_have_a_control_with_the_same_code(): void
    {
        $control = Control::factory()->create(['code' => 'AC-1']);
        $before = $control->fresh()->getAttributes();
        $standard = Standard::factory()->create();

        $this->assertImported($this->import('controls', [[
            'code' => 'AC-1', 'standard_id' => $standard->id, 'title' => 'Second', 'description' => 'Text',
            'type' => 'Other', 'category' => 'Other', 'enforcement' => 'Mandatory', 'effectiveness' => 'Not Assessed', 'applicability' => 'Applicable',
        ]]));

        $this->assertSame('Second', Control::where('standard_id', $standard->id)->sole()->title);
        $this->assertSame($before, $control->fresh()->getAttributes());
    }

    #[Test]
    public function two_policies_can_have_an_exception_of_the_same_name(): void
    {
        $exception = PolicyException::factory()->create(['name' => 'Legacy server']);
        $before = $exception->fresh()->getAttributes();
        $policy = Policy::factory()->create();

        $this->assertImported($this->import('policy_exceptions', [[
            'name' => 'Legacy server', 'policy_id' => $policy->id, 'description' => 'Second', 'status' => $exception->status->value,
        ]]));

        $this->assertSame('Second', PolicyException::where('policy_id', $policy->id)->sole()->description);
        $this->assertSame($before, $exception->fresh()->getAttributes());
    }

    #[Test]
    public function two_audits_can_have_a_request_with_the_same_code(): void
    {
        $this->importer->givePermissionTo(Permission::findByName('Create DataRequests', 'web'));
        $request = DataRequest::factory()->create(['code' => 'DR-1', 'details' => 'First']);
        $audit = Audit::factory()->create(['manager_id' => $this->importer->id]);

        $this->assertImported($this->import('data_requests', [[
            'code' => 'DR-1', 'audit_id' => $audit->id, 'details' => 'Second', 'status' => 'Pending',
            'created_by_id' => $this->importer->id, 'assigned_to_id' => $this->importer->id,
        ]]));

        $this->assertSame('Second', DataRequest::where('audit_id', $audit->id)->sole()->details);
        $this->assertSame('First', $request->fresh()->details);
        $this->assertSame($request->audit_id, $request->fresh()->audit_id);
    }

    #[Test]
    public function an_unknown_id_does_not_replace_the_id_of_the_matched_record(): void
    {
        $standard = self::standard('STD-1');

        $this->assertImported($this->import('standards', [self::standardRow('STD-1', 'After', $standard->id + 100)]));

        $this->assertSame($standard->id, Standard::sole()->id);
        $this->assertSame('After', $standard->fresh()->name);
    }

    #[Test]
    public function a_new_record_keeps_the_id_of_its_row(): void
    {
        $this->assertImported($this->import('standards', [self::standardRow('STD-1', 'New', 4711)]));

        $this->assertSame('STD-1', Standard::findOrFail(4711)->code);
    }

    #[Test]
    #[TestWith(['STD-2'])]
    #[TestWith(['STD-NEW'])]
    public function an_id_and_a_code_of_different_records_are_refused(string $code): void
    {
        self::standard('STD-1');
        $other = self::standard('STD-2');
        $before = Standard::orderBy('id')->get()->toArray();
        $id = Standard::where('code', 'STD-1')->sole()->id;

        $rows = [...self::newStandards(), self::standardRow($code, 'After', $id)];
        $result = $this->import('standards', $rows);

        $this->assertSame(['The id in this row belongs to a record with a different code.'], array_values($result['errors']));
        $this->assertFalse($result['rolled_back']);
        $this->assertSame($before, Standard::where('id', '<=', $other->id)->orderBy('id')->get()->toArray());
        $this->assertSame(13, Standard::count());
    }

    #[Test]
    public function the_id_decides_between_records_with_the_same_name(): void
    {
        $first = self::document(['name' => 'Report']);
        $second = self::document(['name' => 'Report', 'vendor_id' => $first->vendor_id]);
        [$row] = $this->exported('vendor_documents', $second);

        $this->assertImported($this->import('vendor_documents', [[...$row, 'description' => 'Changed']]));

        $this->assertNull($first->fresh()->description);
        $this->assertSame('Changed', $second->fresh()->description);
    }

    #[Test]
    public function a_code_of_two_records_is_refused_without_an_id(): void
    {
        self::standard('STD-1');
        self::standard('STD-1');
        $before = Standard::orderBy('id')->get()->toArray();

        $result = $this->import('standards', [...self::newStandards(), self::standardRow('STD-1', 'After')]);

        $this->assertSame(['More than one record has this code. Add the id column to say which one the row is for.'], array_values($result['errors']));
        $this->assertFalse($result['rolled_back']);
        $this->assertSame($before, Standard::orderBy('id')->limit(2)->get()->toArray());
        $this->assertSame(13, Standard::count());
    }

    #[Test]
    public function a_name_with_spaces_around_it_can_be_imported_again(): void
    {
        $document = self::document(['name' => ' Report ']);
        [$row] = $this->exported('vendor_documents', $document);

        $this->assertImported($this->import('vendor_documents', [[...$row, 'description' => 'Changed']]));

        $this->assertSame('Changed', $document->fresh()->description);
    }

    #[Test]
    public function a_deleted_record_is_neither_updated_nor_replaced(): void
    {
        $deleted = self::standard('STD-1');
        $deleted->delete();
        $before = Standard::withTrashed()->findOrFail($deleted->id)->getAttributes();

        $result = $this->import('standards', [...self::newStandards(), self::standardRow('STD-1', 'After', $deleted->id)]);

        $this->assertSame(['The id in this row belongs to a deleted record.'], array_values($result['errors']));
        $this->assertSame($before, Standard::withTrashed()->findOrFail($deleted->id)->getAttributes());

        // Without the id the row stands for a new record.
        $this->assertImported($this->import('standards', [self::standardRow('STD-1', 'After')]));
        $this->assertSame('After', Standard::where('code', 'STD-1')->sole()->name);
        $this->assertSame($before, Standard::withTrashed()->findOrFail($deleted->id)->getAttributes());
    }

    #[Test]
    public function relationship_columns_of_an_export_are_ignored(): void
    {
        $member = User::factory()->create();
        $audit = Audit::factory()->create();
        $audit->members()->attach($member);
        [$row] = $this->exported('audits', $audit, ['members']);
        $this->assertSame((string) $member->id, $row['members_ids']);

        foreach ([$row['members_ids'], (string) $this->importer->id, ''] as $i => $ids) {
            $page = $this->upload('audits', [[...$row, 'title' => "Import {$i}", 'members_ids' => $ids]]);
            $index = array_search('members_ids', $page->get('csv_headers'), true);
            $this->assertNull($page->get('column_mapping')[$index]);
            $this->assertArrayNotHasKey('members_ids', $page->get('db_fields'));

            // The browser can still ask for it.
            $page->call('updateMapping', $index, $i === 0 ? 'members_ids' : 'members');
            $page->call('save');

            $this->assertImported($page->get('import_result'));
            $this->assertSame("Import {$i}", $audit->fresh()->title);
            $this->assertSame([$member->id], $audit->fresh()->members->modelKeys());
        }
    }

    #[Test]
    public function a_file_with_every_relationship_column_can_be_imported_again(): void
    {
        $risk = Risk::factory()->create();
        $program = Program::factory()->create();
        $risk->programs()->attach($program);
        [$row] = $this->exported('risks', $risk, ['implementations', 'policies', 'programs', 'assets']);

        $this->assertImported($this->import('risks', [[...$row, 'description' => 'Changed']]));

        $this->assertSame('Changed', $risk->fresh()->description);
        $this->assertSame([$program->id], $risk->fresh()->programs->modelKeys());
    }

    #[Test]
    public function an_error_undoes_the_whole_file_and_is_shown(): void
    {
        Exceptions::fake();
        Standard::creating(function (Standard $standard): void {
            if ($standard->code === 'STD-BROKEN') {
                throw new Error('Secret detail');
            }
        });
        $page = $this->upload('standards', [...self::newStandards(), self::standardRow('STD-BROKEN', 'Broken'), self::standardRow('STD-LAST', 'Last')]);
        $level = DB::transactionLevel();

        $page->call('save');

        $page->assertOk();
        $this->assertSame($level, DB::transactionLevel());
        $this->assertSame(0, Standard::count());
        $this->assertTrue($page->get('import_result')['rolled_back']);
        $page->assertNotified('Import failed');
        $page->assertSee('The import stopped because of an unexpected error.');
        $page->assertDontSee('Secret detail');
        $page->assertDontSee('high error rate');
        Exceptions::assertReported(Error::class);
    }

    #[Test]
    public function a_file_with_many_errors_is_still_undone(): void
    {
        self::standard('STD-1');
        self::standard('STD-1');

        $result = $this->import('standards', [...array_slice(self::newStandards(), 0, 8), self::standardRow('STD-1', 'After')]);

        $this->assertTrue($result['rolled_back']);
        $this->assertSame(1, $result['error_count']);
        $this->assertSame(2, Standard::count());
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function upload(string $entity, array $rows): Testable
    {
        $csv = Writer::createFromString();
        $csv->insertOne(array_keys($rows[0]));
        $csv->insertAll(array_map(array_values(...), $rows));

        $page = Livewire::test(Import::class);
        $page->assertOk();
        $page->set('entity_type', $entity);
        $page->set('upload_file', [UploadedFile::fake()->createWithContent('import.csv', $csv->toString())]);

        return $page;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function import(string $entity, array $rows): array
    {
        $page = $this->upload($entity, $rows);
        $page->call('save');
        $result = $page->get('import_result');
        $this->assertIsArray($result);

        return $result;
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

    /**
     * The rows of the entity as the export page writes them, every column included.
     *
     * @param  list<string>  $relationships
     * @return list<array<string, string>>
     */
    private function exported(string $entity, Model $record, array $relationships = []): array
    {
        $columns = array_keys(app(SchemaInspector::class)->getExportableFields($record::class, true));
        $csv = app(ExportService::class)->export(User::factory()->create()->assignRole(Role::findOrCreate('Super Admin', 'web')), $entity, $columns, $relationships);
        $rows = array_values(iterator_to_array(Reader::createFromString($csv)->setHeaderOffset(0)->getRecords()));

        // The other tests of one record look at the last one, which is the record they made last.
        return count($rows) === 12 ? $rows : [end($rows)];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function document(array $attributes = []): VendorDocument
    {
        return VendorDocument::create([
            'vendor_id' => $attributes['vendor_id'] ?? Vendor::factory()->create()->id,
            'document_type' => VendorDocumentType::OTHER,
            'name' => 'SOC 2',
            'file_path' => 'vendor-documents/'.fake()->uuid().'.pdf',
            'file_name' => 'soc2.pdf',
            'status' => VendorDocumentStatus::PENDING,
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function survey(array $attributes = []): Survey
    {
        return Survey::create([
            'survey_template_id' => self::template()->id,
            'title' => 'Review',
            'type' => SurveyType::VENDOR_ASSESSMENT,
            'vendor_id' => Vendor::factory()->create()->id,
            'respondent_email' => 'respondent@example.com',
            'created_by_id' => User::factory()->create()->id,
            ...$attributes,
        ]);
    }

    private static function template(): SurveyTemplate
    {
        return SurveyTemplate::create([
            'title' => 'Review',
            'type' => SurveyType::VENDOR_ASSESSMENT,
            'created_by_id' => User::factory()->create()->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function attachment(array $attributes = []): FileAttachment
    {
        return FileAttachment::create([
            'audit_id' => Audit::factory()->create()->id,
            'data_request_response_id' => DataRequestResponse::factory()->create()->id,
            'description' => 'Evidence',
            'file_name' => 'evidence.pdf',
            'file_path' => 'data-request-attachments/'.fake()->uuid().'.pdf',
            ...$attributes,
        ]);
    }

    private static function standard(string $code): Standard
    {
        return Standard::factory()->create(['code' => $code, 'name' => 'Before']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function standardRow(string $code, string $name, ?int $id = null): array
    {
        return ['id' => $id, 'code' => $code, 'name' => $name, 'authority' => 'Somebody', 'description' => 'Text', 'status' => 'Draft'];
    }

    /**
     * Eleven rows that succeed.
     *
     * @return list<array<string, mixed>>
     */
    private static function newStandards(): array
    {
        return array_map(fn (int $i): array => self::standardRow("NEW-{$i}", "New {$i}"), range(1, 11));
    }
}
