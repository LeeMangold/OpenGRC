<?php

namespace Tests\Feature;

use App\Support\ColumnRange;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Filters\Filter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FilamentActionScanner;
use Tests\TestCase;

/**
 * MySQL refuses a date, a long text or a string that its column cannot hold, and SQLite, which runs
 * these tests, does not. So every field that writes to such a column names its limit, and these
 * tests fail for one that does not. They read the source, because a form in an action is only built
 * when somebody opens it.
 */
class ColumnLimitsRatchetTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Pickers that are named differently from their column, and the column.
     */
    private const array DATES_BY_ANOTHER_NAME = [
        'new_due_date' => 'data_request_responses.due_at',
    ];

    /**
     * Pickers that write into a JSON column. They are limited as a date.
     */
    private const array DATES_IN_JSON = ['date' => 'policies.revision_history'];

    /**
     * Fields without a limit of their own, and the LONGTEXT or JSON column that holds them.
     */
    private const array UNLIMITED = [
        'Filament/Resources/AuditItemResource.php:auditor_notes' => 'audit_items.auditor_notes',
        'Filament/Resources/AuditItemResource/Pages/EditAuditItem.php:auditor_notes' => 'audit_items.auditor_notes',
        'Filament/Resources/AuditItemResource/Pages/EditAuditItem.php:details' => 'data_requests.details',
        'Filament/Resources/AuditResource/Pages/CreateAudit.php:description' => 'audits.description',
        'Filament/Resources/AuditResource/Pages/EditAudit.php:description' => 'audits.description',
        'Filament/Resources/AuditResource/RelationManagers/AuditItemRelationManager.php:auditor_notes' => 'audit_items.auditor_notes',
        'Filament/Resources/AuditResource/RelationManagers/DataRequestsRelationManager.php:details' => 'data_requests.details',
        'Filament/Resources/ApplicationResource.php:description' => 'applications.description',
        'Filament/Resources/ApplicationResource.php:notes' => 'applications.notes',
        'Filament/Resources/ChecklistResource.php:description' => 'surveys.description',
        'Filament/Resources/ChecklistTemplateResource.php:description' => 'survey_templates.description',
        'Filament/Resources/ControlResource.php:description' => 'controls.description',
        'Filament/Resources/ControlResource.php:discussion' => 'controls.discussion',
        'Filament/Resources/ControlResource.php:test' => 'controls.test',
        'Filament/Resources/DataRequestResource.php:details' => 'data_requests.details',
        'Filament/Resources/PolicyResource.php:body' => 'policies.body',
        'Filament/Resources/PolicyResource.php:changes' => 'policies.revision_history',
        'Filament/Resources/PolicyResource.php:policy_scope' => 'policies.policy_scope',
        'Filament/Resources/PolicyResource.php:purpose' => 'policies.purpose',
        'Filament/Resources/ProgramResource.php:description' => 'programs.description',
        'Filament/Resources/StandardResource.php:description' => 'standards.description',
        'Filament/Resources/SurveyResource.php:description' => 'surveys.description',
        'Filament/Resources/SurveyTemplateResource.php:description' => 'survey_templates.description',
        'Filament/Resources/TrustCenterContentBlockResource.php:content' => 'trust_center_content_blocks.content',
        'Filament/Resources/VendorResource.php:description' => 'vendors.description',
        'Filament/Resources/VendorResource.php:notes' => 'vendors.notes',
        'Filament/Resources/VendorResource/Pages/CreateVendor.php:description' => 'vendors.description',
        'Filament/Resources/VendorResource/Pages/CreateVendor.php:notes' => 'vendors.notes',
        // The answer to a question of a type that has no field of its own.
        'Filament/Resources/ChecklistResource/Pages/RespondToChecklist.php:' => 'survey_answers.answer_value',
        'Filament/Resources/SurveyResource/Pages/RespondToSurveyInternal.php:' => 'survey_answers.answer_value',
        'Filament/Vendor/Resources/SurveyResource/Pages/RespondToSurvey.php:' => 'survey_answers.answer_value',
        'Filament/Resources/ChecklistTemplateResource.php:label' => 'survey_questions.options',
        'Filament/Resources/SurveyTemplateResource.php:label' => 'survey_questions.options',
    ];

    /**
     * String fields whose column is longer than 255 characters, and the column.
     */
    private const array LONGER_STRINGS = [
        'Filament/Resources/ApplicationResource.php:url' => 'applications.url',
        'Filament/Resources/ControlResource.php:title' => 'controls.title',
        'Filament/Resources/VendorResource.php:url' => 'vendors.url',
        'Filament/Resources/VendorResource/Pages/CreateVendor.php:url' => 'vendors.url',
        // TEXT, and stored encrypted.
        'Filament/Resources/AssetResource.php:license_key' => 'assets.license_key',
        // TEXT.
        'Filament/Resources/ChecklistTemplateResource.php:question_text' => 'survey_questions.question_text',
        'Filament/Resources/SurveyTemplateResource.php:question_text' => 'survey_questions.question_text',
        // JSON.
        'Filament/Resources/ChecklistResource/Pages/RespondToChecklist.php:' => 'survey_answers.answer_value',
        'Filament/Resources/SurveyResource/Pages/RespondToSurveyInternal.php:' => 'survey_answers.answer_value',
        'Filament/Vendor/Resources/SurveyResource/Pages/RespondToSurvey.php:' => 'survey_answers.answer_value',
    ];

    /**
     * Text inputs that need no limit of their own, and why.
     */
    private const array NO_LIMIT_NEEDED = [
        'Filament/Resources/RiskResource/Pages/CreateRisk.php:code' => 'an integer in a string column',
        'Filament/Vendor/Pages/Auth/SurveyAccess.php:email' => 'looks up an account',
        'Filament/Vendor/Pages/Auth/SurveyAccess.php:password' => 'stored as a hash',
        'Filament/Vendor/Pages/Auth/SurveyAccess.php:password_confirmation' => 'only compared',
        'Filament/Vendor/Pages/Auth/SetPassword.php:password' => 'stored as a hash',
        'Filament/Vendor/Pages/Auth/SetPassword.php:passwordConfirmation' => 'only compared',
        'Livewire/PasswordResetPage.php:password' => 'stored as a hash',
        'Livewire/PasswordResetPage.php:password_confirmation' => 'only compared',
    ];

    #[Test]
    public function every_date_field_has_the_limits_of_its_column(): void
    {
        $types = [];

        foreach ($this->columns() as $column => $type) {
            $types[explode('.', $column)[1]][] = $type;
        }

        $wrong = [];

        foreach ($this->fields([DatePicker::class, DateTimePicker::class]) as $field) {
            $column = self::DATES_BY_ANOTHER_NAME[$field['name']] ?? null;
            $type = $column !== null ? [$this->columns()[$column]] : array_unique($types[$field['name']] ?? []);
            $type = isset(self::DATES_IN_JSON[$field['name']]) ? ['date'] : array_values($type);
            $range = match ($type) {
                ['date'] => 'DATE',
                ['timestamp'] => 'TIMESTAMP',
                default => null,
            };

            // An earliest date of its own, such as today, is fine.
            $earliest = $this->argument($field, 'minDate') ?? 'ColumnRange::';

            if ($range === null || (str_starts_with($earliest, 'ColumnRange::') && $earliest !== "ColumnRange::{$range}_MIN") || $this->argument($field, 'maxDate') !== "ColumnRange::{$range}_MAX") {
                $wrong[] = "{$field['key']} ({$field['line']})";
            }
        }

        $this->assertSame([], $wrong, 'Add ->minDate(ColumnRange::DATE_MIN)->maxDate(ColumnRange::DATE_MAX), or TIMESTAMP_ for a timestamp column.');
    }

    #[Test]
    public function every_long_text_field_has_the_limit_of_its_column(): void
    {
        $wrong = [];
        $columns = $this->columns();

        foreach ($this->fields([Textarea::class, RichEditor::class, MarkdownEditor::class]) as $field) {
            $column = self::UNLIMITED[$field['key']] ?? '';
            // Four bytes is the most that a character takes. A rich editor counts its text and not its markup.
            $fits = $field['class'] === Textarea::class && is_numeric($this->argument($field, 'maxLength')) && $this->argument($field, 'maxLength') * 4 <= ColumnRange::TEXT_BYTES;

            if (! $fits
                && ! $this->isDisabled($field)
                && $this->argument($field, 'rule') !== 'ColumnRange::textRule(...)'
                && ! in_array($columns[$column] ?? '', ['longtext', 'json'], true)) {
                $wrong[] = "{$field['key']} ({$field['line']})";
            }
        }

        $this->assertSame([], $wrong, 'Add ->rule(ColumnRange::textRule(...)), or name the LONGTEXT or JSON column in UNLIMITED.');
    }

    #[Test]
    public function every_text_input_has_the_limit_of_its_column(): void
    {
        $wrong = [];
        $columns = $this->columns();

        foreach ($this->fields([TextInput::class]) as $field) {
            $calls = $field['calls'];
            $length = $this->argument($field, 'maxLength');
            $column = $columns[self::LONGER_STRINGS[$field['key']] ?? self::UNLIMITED[$field['key']] ?? ''] ?? 'varchar(255)';
            $longest = match (true) {
                in_array($column, ['longtext', 'json'], true) => PHP_INT_MAX,
                $column === 'text' => intdiv(ColumnRange::TEXT_BYTES, 4),
                default => (int) filter_var($column, FILTER_SANITIZE_NUMBER_INT),
            };

            $fits = match (true) {
                is_numeric($length) => $length <= $longest,
                // The rule allows at most 254 characters.
                isset($calls['email']) => true,
                isset($calls['numeric']), isset($calls['integer']) => isset($calls['maxValue']),
                default => $longest === PHP_INT_MAX,
            };

            if (! $fits && ! $this->isDisabled($field) && ! isset(self::NO_LIMIT_NEEDED[$field['key']])) {
                $wrong[] = "{$field['key']} ({$field['line']})";
            }
        }

        $this->assertSame([], $wrong, 'Add ->maxLength() or ->maxValue(), or name the longer column in LONGER_STRINGS.');
    }

    #[Test]
    public function no_exception_outlives_its_field(): void
    {
        $keys = array_column($this->fields([DatePicker::class, DateTimePicker::class, Textarea::class, RichEditor::class, MarkdownEditor::class, TextInput::class]), 'key');

        $this->assertSame([], array_values(array_diff(array_keys(self::UNLIMITED + self::LONGER_STRINGS + self::NO_LIMIT_NEEDED), $keys)));
    }

    /**
     * SQLite calls every long text and JSON column "text". What MySQL makes of them is only in the migrations.
     */
    #[Test]
    public function the_migrations_were_read_correctly(): void
    {
        $columns = $this->columns();
        $expected = ['text' => ['text', 'longtext', 'mediumtext', 'json'], 'date' => ['date'], 'datetime' => ['timestamp', 'datetime']];
        $unread = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            foreach (Schema::getColumns($table) as $column) {
                $type = $columns["{$table}.{$column['name']}"] ?? null;

                if (isset($expected[$column['type_name']]) && $type !== null && ! in_array($type, $expected[$column['type_name']], true)) {
                    $unread[] = "{$table}.{$column['name']}: {$type}";
                }
            }
        }

        $this->assertSame([], $unread);
        $this->assertSame(
            ['longtext', 'text', 'json', 'date', 'timestamp', 'varchar(512)', 'varchar(255)'],
            array_map(fn (string $column): string => $columns[$column], ['programs.description', 'vendors.address', 'settings.value', 'surveys.due_date', 'assets.assigned_at', 'vendors.url', 'risks.name']),
        );
    }

    /**
     * The fields of these types in every form that writes: not those of a filter, and not the
     * settings, which are all kept in the JSON column of one table.
     *
     * @param  list<class-string>  $classes
     * @return list<array{key: string, class: string, name: string, calls: array<string, array<Node\Arg|Node\VariadicPlaceholder>>, line: int}>
     */
    private function fields(array $classes): array
    {
        $fields = [];

        foreach (['Filament', 'Livewire', 'Services'] as $folder) {
            foreach (File::allFiles(app_path($folder)) as $file) {
                $path = $folder.'/'.$file->getRelativePathname();

                if (str_starts_with($path, 'Filament/Admin/Pages/Settings/')) {
                    continue;
                }

                $chains = FilamentActionScanner::chains($file->getContents());
                $filters = array_merge(...array_map($this->positionsInside(...), array_filter($chains, fn (array $chain): bool => $chain['class'] === Filter::class)), ...[[]]);

                foreach ($chains as $chain) {
                    if (in_array($chain['class'], $classes, true) && ! in_array("{$chain['line']}:{$chain['name']}", $filters, true)) {
                        $fields[] = ['key' => "{$path}:{$chain['name']}", ...$chain];
                    }
                }
            }
        }

        $this->assertNotSame([], $fields);

        return $fields;
    }

    /**
     * @param  array{calls: array<string, array<Node\Arg|Node\VariadicPlaceholder>>}  $filter
     * @return list<string>
     */
    private function positionsInside(array $filter): array
    {
        $found = [];

        foreach ((new NodeFinder)->findInstanceOf(array_merge(...array_values($filter['calls']), ...[[]]), StaticCall::class) as $make) {
            $name = $make->args[0]->value ?? null;
            $found[] = $make->getStartLine().':'.($name instanceof Node\Scalar\String_ ? $name->value : '');
        }

        return $found;
    }

    /** @param  array{calls: array<string, array<Node\Arg|Node\VariadicPlaceholder>>}  $field */
    private function isDisabled(array $field): bool
    {
        return isset($field['calls']['disabled']) && $field['calls']['disabled'] === [] && ! isset($field['calls']['dehydrated']);
    }

    /**
     * What the field passes to this method, without the namespace.
     *
     * @param  array{calls: array<string, array<Node\Arg|Node\VariadicPlaceholder>>}  $field
     */
    private function argument(array $field, string $method): ?string
    {
        $argument = $field['calls'][$method][0]->value ?? null;

        if ($argument === null) {
            return null;
        }

        $value = str_replace('\\'.ColumnRange::class, 'ColumnRange', (new Standard)->prettyPrintExpr($argument));

        return $value === 'ColumnRange::TEXT_BYTES' ? (string) ColumnRange::TEXT_BYTES : $value;
    }

    /**
     * @return array<string, string> the type of each column in MySQL, by "table.column"
     */
    private function columns(): array
    {
        static $columns = null;

        if ($columns !== null) {
            return $columns;
        }

        foreach (File::files(database_path('migrations')) as $file) {
            $up = explode('function down', $file->getContents())[0];
            $tables = preg_split('/Schema::(?:create|table)\(\'(\w+)\'/', $up, flags: PREG_SPLIT_DELIM_CAPTURE);

            for ($i = 1; $i < count($tables); $i += 2) {
                preg_match_all('/\$table->(string|text|mediumText|longText|json|date|dateTime|timestamp)\(\'(\w+)\'(?:, (\d+))?\)/', $tables[$i + 1], $matches, PREG_SET_ORDER);

                if (str_contains($tables[$i + 1], '$table->timestamps()')) {
                    $columns["{$tables[$i]}.created_at"] = $columns["{$tables[$i]}.updated_at"] = 'timestamp';
                }

                foreach ($matches as $match) {
                    $columns["{$tables[$i]}.{$match[2]}"] = $match[1] === 'string' ? 'varchar('.($match[3] ?? 255).')' : strtolower($match[1]);
                }
            }
        }

        return $columns;
    }
}
