<?php

namespace Tests\Feature;

use App\Filament\Pages\Import as ControlImport;
use App\Models\Control;
use App\Models\Standard;
use BackedEnum;
use Closure;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use League\Csv\SyntaxError;
use League\Csv\Writer;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\DataManager\Filament\Admin\Pages\Export;
use Modules\DataManager\Filament\Admin\Pages\Import;
use Modules\DataManager\Services\ExportService;
use Modules\DataManager\Services\ImportService;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\WorksWithChecklists;
use Tests\TestCase;
use Throwable;

/**
 * The import and export pages show the messages that were written for users. Any other error is
 * reported and becomes a plain sentence.
 */
class DataImportErrorsTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithChecklists;

    private const string UNEXPECTED = 'This row could not be saved. Check that every id in it belongs to an existing record and that no text is too long.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->userWith('Import Data', 'Export Data', 'List Standards', 'Read Standards', 'Create Standards', 'Update Standards', 'Create Controls', 'Update Controls'));
    }

    #[Test]
    public function a_database_error_is_reported_and_the_other_rows_are_saved(): void
    {
        Exceptions::fake();
        $standard = Standard::factory()->create();
        $row = fn (string $code, int $standardId): array => [
            'code' => $code, 'title' => $code, 'description' => 'Text', 'standard_id' => $standardId,
            ...Control::factory()->make(['standard_id' => $standardId])->only(['type', 'category', 'enforcement', 'effectiveness', 'applicability']),
        ];
        $page = $this->upload('controls', [$row('C-BROKEN', 4711), ...array_map(fn (int $i): array => $row("C-{$i}", $standard->id), range(1, 11))]);
        $level = DB::transactionLevel();

        $this->assertSame([], $page->get('mapping_errors'));
        $page->call('save');

        $result = $page->get('import_result');
        $this->assertSame([1 => self::UNEXPECTED], $result['errors']);
        $this->assertSame(11, $result['success_count']);
        $this->assertFalse($result['rolled_back']);
        $this->assertSame($level, DB::transactionLevel());
        $this->assertSame(11, Control::count());
        $page->assertDontSee('SQLSTATE');
        Exceptions::assertReported(QueryException::class);
    }

    #[Test]
    public function a_row_that_fails_after_it_was_written_leaves_nothing(): void
    {
        Exceptions::fake();
        $this->failingRow(fn () => new RuntimeException('Secret detail'));

        $page = $this->upload('standards', self::rows())->call('save');

        $this->assertSame([self::UNEXPECTED], array_values($page->get('import_result')['errors']));
        $page->assertDontSee('Secret detail');
        $this->assertSame(11, Standard::count());
        $this->assertFalse(Standard::where('code', 'STD-BROKEN')->exists());
        Exceptions::assertReported(RuntimeException::class);
    }

    /**
     * @return array<string, array{Closure(): Throwable, string}>
     */
    public static function errors(): array
    {
        return [
            'a refused value' => [fn () => new InvalidArgumentException('Say why.'), 'Say why.'],
            'a refused action' => [fn () => new AuthorizationException('Say why.'), 'Say why.'],
            'a failed validation' => [fn () => ValidationException::withMessages(['name' => 'Say why.']), 'Say why.'],
            // A library may throw a kind of the first, with a text for developers.
            'a kind of these' => [fn () => new class('Secret detail') extends InvalidArgumentException {}, self::UNEXPECTED],
        ];
    }

    /**
     * @param  Closure(): Throwable  $error
     */
    #[Test]
    #[DataProvider('errors')]
    public function only_a_message_for_users_is_shown(Closure $error, string $message): void
    {
        Exceptions::fake();
        $this->failingRow($error);

        $result = $this->upload('standards', self::rows())->call('save')->get('import_result');

        $this->assertSame([$message], array_values($result['errors']));
        $this->assertSame(11, $result['success_count']);
        Exceptions::assertReportedCount($message === self::UNEXPECTED ? 1 : 0);
    }

    /**
     * MySQL undoes the whole transaction then, so the rows before it are gone and the ones after it
     * would be saved without them.
     */
    #[Test]
    public function a_deadlock_stops_the_import(): void
    {
        Exceptions::fake();
        $this->failingRow(fn () => new QueryException('sqlite', 'insert', [], new PDOException('Deadlock found when trying to get lock')));
        $level = DB::transactionLevel();

        $page = $this->upload('standards', self::rows())->call('save');

        $page->assertSee('The import stopped because of an unexpected error. No changes were saved.');
        $this->assertTrue($page->get('import_result')['rolled_back']);
        $this->assertSame($level, DB::transactionLevel());
        $this->assertSame(0, Standard::count());
    }

    #[Test]
    public function an_error_of_the_import_itself_is_reported(): void
    {
        Exceptions::fake();
        $page = $this->upload('standards', self::rows());
        $this->mock(ImportService::class)->shouldReceive('import')->andThrow(new RuntimeException('Secret detail'));

        $page->call('save');

        $page->assertNotified('Import failed');
        $page->assertDontSee('Secret detail');
        $this->assertSame(['The import stopped because of an unexpected error. No changes were saved.'], $page->get('import_result')['errors']);
        Exceptions::assertReported(RuntimeException::class);
    }

    #[Test]
    public function a_file_that_cannot_be_read_says_what_to_check(): void
    {
        Exceptions::fake();
        $page = $this->page('standards');

        $page->set('upload_file', [UploadedFile::fake()->createWithContent('import.csv', "code,code\nSTD-1,STD-2\n")]);

        $this->assertSame(
            ['The file could not be read as CSV. Check that its first row names every column once.'],
            $page->errors()->get('upload_file'),
        );
        Exceptions::assertReported(SyntaxError::class);
    }

    #[Test]
    public function an_error_of_an_export_is_reported(): void
    {
        Exceptions::fake();
        $page = Livewire::test(Export::class);
        $page->assertOk();
        $page->set('entity_type', 'standards')->set('selected_fields', ['code']);
        $this->partialMock(ExportService::class)->shouldReceive('export')->andThrow(new RuntimeException('Secret detail'));

        $page->call('save');

        $page->assertNotified(Notification::make()->title('Export failed')->body('The export stopped because of an unexpected error.')->danger());
        Exceptions::assertReported(RuntimeException::class);
    }

    #[Test]
    #[TestWith(['controls', "code,title,standard_code,code\nA,B,C,D\n"])]
    #[TestWith(['controls', "Code,title,standard_code\nA,B,C\n"])]
    #[TestWith(['implementations', "code,title,title\nA,B,C\n"])]
    #[TestWith(['implementations', "title\nA\n"])]
    public function the_import_of_controls_and_implementations_does_not_show_errors_either(string $type, string $content): void
    {
        Exceptions::fake();
        Storage::fake('private');
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->actingAs($this->userWith('Create Controls', 'Update Controls', 'Create Implementations', 'Update Implementations'));
        $page = Livewire::test(ControlImport::class);
        $page->assertOk();

        $page->set('import_type', $type)->set('data_file', [UploadedFile::fake()->createWithContent('import.csv', $content)]);

        $this->assertSame(
            ['The file could not be read. Check that it is a CSV file and that its first row has the column names listed above, in lower case.'],
            $page->errors()->get('data_file'),
        );
        Exceptions::assertReportedCount(1);
    }

    /**
     * @param  Closure(): Throwable  $error
     */
    private function failingRow(Closure $error): void
    {
        Standard::created(fn (Standard $standard) => $standard->code === 'STD-BROKEN' ? throw $error() : null);
    }

    /**
     * Enough good rows for one bad one not to undo the file.
     *
     * @return list<array<string, string>>
     */
    private static function rows(): array
    {
        return array_map(fn (string $code): array => [
            'code' => $code, 'name' => "Name {$code}", 'authority' => 'Somebody', 'description' => 'Text', 'status' => 'Draft',
        ], ['STD-1', 'STD-BROKEN', ...array_map(fn (int $i): string => "STD-{$i}", range(2, 11))]);
    }

    private function page(string $entity): Testable
    {
        $page = Livewire::test(Import::class);
        $page->assertOk();

        return $page->set('entity_type', $entity);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function upload(string $entity, array $rows): Testable
    {
        $csv = Writer::createFromString();
        $csv->insertOne(array_keys($rows[0]));
        $csv->insertAll(array_map(fn (array $row): array => array_map(
            fn (mixed $value): mixed => $value instanceof BackedEnum ? $value->value : $value, array_values($row),
        ), $rows));

        return $this->page($entity)->set('upload_file', [UploadedFile::fake()->createWithContent('import.csv', $csv->toString())]);
    }
}
