<?php

namespace Tests\Feature;

use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Models\Risk;
use App\Models\SurveyTemplate;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use League\Csv\Reader;
use League\Csv\Writer;
use Livewire\Livewire;
use Modules\DataManager\Filament\Admin\Pages\Import;
use Modules\DataManager\Services\ExportService;
use Modules\DataManager\Services\ImportService;
use Modules\DataManager\Services\SchemaInspector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * MySQL stores small numbers and yes/no values in the same type of column, so
 * an export must not turn one into the other.
 */
class DataManagerNumbersTest extends TestCase
{
    use RefreshDatabase;

    private const array SCORES = [
        'inherent_likelihood' => 4,
        'inherent_impact' => 5,
        'residual_likelihood' => 2,
        'residual_impact' => 3,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create()->givePermissionTo('Import Data', 'Create Risks', 'Update Risks', 'Create ChecklistTemplates', 'Update ChecklistTemplates'));
    }

    #[Test]
    public function risk_scores_survive_an_export_and_import(): void
    {
        $risk = Risk::factory()->create([...self::SCORES, 'is_active' => false]);
        $row = $this->exported('risks', $risk);

        $this->assertEquals(self::SCORES, array_intersect_key($row, self::SCORES));
        $this->assertSame('false', $row['is_active']);

        $risk->update([...array_fill_keys(array_keys(self::SCORES), 1), 'is_active' => true]);
        $result = $this->import('risks', $row);

        $this->assertSame([], $result['errors']);
        $this->assertEquals(self::SCORES, $risk->refresh()->only(array_keys(self::SCORES)));
        $this->assertFalse($risk->is_active);
    }

    #[Test]
    public function the_days_of_a_recurring_template_survive_an_export_and_import(): void
    {
        $days = ['recurrence_day_of_week' => 5, 'recurrence_day_of_month' => 28];
        $template = SurveyTemplate::create([
            'title' => 'Review',
            'type' => SurveyType::INTERNAL_CHECKLIST,
            'status' => SurveyTemplateStatus::ACTIVE,
            'created_by_id' => User::factory()->create()->id,
            ...$days,
        ]);
        $row = $this->exported('survey_templates', $template);

        $this->assertEquals($days, array_intersect_key($row, $days));

        $template->update(array_fill_keys(array_keys($days), 1));
        $result = $this->import('survey_templates', $row);

        $this->assertSame([], $result['errors']);
        $this->assertSame($days, $template->refresh()->only(array_keys($days)));
    }

    /**
     * An export from an older version says "true" where the score was.
     */
    #[Test]
    #[TestWith(['true'])]
    #[TestWith(['3 of 5'])]
    #[TestWith(['2.5'])]
    #[TestWith(['1e999'])]
    public function text_in_a_number_column_is_refused(string $value): void
    {
        $risk = Risk::factory()->create(self::SCORES);

        $result = $this->import('risks', [...$this->exported('risks', $risk), 'residual_impact' => $value]);

        $this->assertStringContainsString("'{$value}' is not a whole number", json_encode($result['errors'], JSON_UNESCAPED_SLASHES));
        $this->assertTrue($result['rolled_back']);
        $this->assertEquals(self::SCORES, $risk->refresh()->only(array_keys(self::SCORES)));
    }

    #[Test]
    public function a_whole_number_written_by_a_spreadsheet_is_accepted(): void
    {
        $risk = Risk::factory()->create(self::SCORES);

        $result = $this->import('risks', [...$this->exported('risks', $risk), 'residual_impact' => '1.0']);

        $this->assertSame([], $result['errors']);
        $this->assertEquals(1, $risk->refresh()->residual_impact);
    }

    #[Test]
    #[TestWith(['0', 0])]
    #[TestWith(['-1', -1])]
    #[TestWith(['007', 7])]
    #[TestWith(['9007199254740993.0', 9007199254740993])]
    #[TestWith(['9223372036854775807', PHP_INT_MAX])]
    #[TestWith(['9223372036854775808', null])]
    public function a_whole_number_is_read_exactly(string $value, ?int $expected): void
    {
        $importer = (new \ReflectionClass(ImportService::class))->newInstanceWithoutConstructor();
        $convert = new \ReflectionMethod($importer, 'convertInteger');

        if ($expected === null) {
            $this->expectException(\InvalidArgumentException::class);
        }

        $this->assertSame($expected, $convert->invoke($importer, $value));
    }

    /**
     * What Laravel reports for the columns of each database.
     *
     * @return array<string, array{array{type: string, type_name: string}, ?string, string}>
     */
    public static function columns(): array
    {
        return [
            'MySQL yes/no' => [['type_name' => 'tinyint', 'type' => 'tinyint(1)'], null, 'boolean'],
            'MySQL 8 score' => [['type_name' => 'tinyint', 'type' => 'tinyint unsigned'], null, 'integer'],
            'MariaDB score' => [['type_name' => 'tinyint', 'type' => 'tinyint(3) unsigned'], null, 'integer'],
            'MariaDB signed score' => [['type_name' => 'tinyint', 'type' => 'tinyint(4)'], null, 'integer'],
            'PostgreSQL yes/no' => [['type_name' => 'bool', 'type' => 'boolean'], null, 'boolean'],
            'PostgreSQL score' => [['type_name' => 'int2', 'type' => 'smallint'], null, 'integer'],
            'PostgreSQL id' => [['type_name' => 'int8', 'type' => 'bigint'], null, 'integer'],
            'PostgreSQL risk' => [['type_name' => 'float8', 'type' => 'double precision'], null, 'decimal'],
            'a cast decides' => [['type_name' => 'tinyint', 'type' => 'tinyint'], 'boolean', 'boolean'],
        ];
    }

    /**
     * @param  array{type: string, type_name: string}  $column
     */
    #[Test]
    #[DataProvider('columns')]
    public function a_small_number_is_told_from_a_yes_or_no(array $column, ?string $cast, string $expected): void
    {
        $inspector = new class extends SchemaInspector
        {
            /**
             * @param  array{type: string, type_name: string}  $column
             */
            public function fieldType(array $column, ?string $cast): string
            {
                return $this->mapColumnType($column['type_name'], $cast, $column['type']);
            }
        };

        $this->assertSame($expected, $inspector->fieldType($column, $cast));
    }

    /**
     * The only record of the entity as the export page writes it.
     *
     * @return array<string, string>
     */
    private function exported(string $entity, Risk|SurveyTemplate $record): array
    {
        $columns = array_keys(app(SchemaInspector::class)->getExportableFields($record::class, true));
        $csv = app(ExportService::class)->export(User::factory()->create()->assignRole(Role::findOrCreate('Super Admin', 'web')), $entity, $columns);
        $rows = iterator_to_array(Reader::createFromString($csv)->setHeaderOffset(0)->getRecords());

        return collect($rows)->firstOrFail('id', (string) $record->id);
    }

    /**
     * @param  array<string, string>  $row
     * @return array<string, mixed>
     */
    private function import(string $entity, array $row): array
    {
        $csv = Writer::createFromString();
        $csv->insertAll([array_keys($row), array_values($row)]);

        return Livewire::test(Import::class)
            ->set('entity_type', $entity)
            ->set('upload_file', [UploadedFile::fake()->createWithContent('import.csv', $csv->toString())])
            ->call('save')
            ->get('import_result');
    }
}
