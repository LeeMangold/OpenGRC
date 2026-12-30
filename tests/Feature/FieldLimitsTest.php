<?php

namespace Tests\Feature;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Console\Commands\GenerateRecurringChecklists;
use App\Enums\AccessRequestStatus;
use App\Enums\MitigationType;
use App\Enums\QuestionType;
use App\Enums\RecurrenceFrequency;
use App\Enums\RiskImpact;
use App\Enums\SurveyStatus;
use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Enums\TrustLevel;
use App\Enums\WorkflowStatus;
use App\Filament\Admin\Resources\TaxonomyResource\Pages\CreateTaxonomy;
use App\Filament\Admin\Resources\TaxonomyResource\Pages\EditTaxonomy;
use App\Filament\Admin\Resources\TaxonomyResource\RelationManagers\TaxonomyChildrenRelationManager;
use App\Filament\Admin\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\AssetResource\Pages\CreateAsset;
use App\Filament\Resources\AssetResource\Pages\EditAsset;
use App\Filament\Resources\AuditResource\Pages\EditAudit;
use App\Filament\Resources\AuditResource\Pages\ImportIrl;
use App\Filament\Resources\CertificationResource\Pages\CreateCertification;
use App\Filament\Resources\CertificationResource\Pages\EditCertification;
use App\Filament\Resources\ChecklistResource\Pages\ApproveChecklist;
use App\Filament\Resources\ChecklistTemplateResource\Pages\CreateChecklistTemplate;
use App\Filament\Resources\DataRequestResource\Pages\ViewDataRequest;
use App\Filament\Resources\ImplementationResource\Pages\EditImplementation;
use App\Filament\Resources\PolicyResource\Pages\EditPolicy;
use App\Filament\Resources\PolicyResource\RelationManagers\ExceptionsRelationManager;
use App\Filament\Resources\RiskResource\Pages\CreateRisk;
use App\Filament\Resources\RiskResource\Pages\ViewRisk;
use App\Filament\Resources\RiskResource\RelationManagers\MitigationsRelationManager;
use App\Filament\Resources\SurveyTemplateResource\Pages\CreateSurveyTemplate;
use App\Filament\Resources\TrustCenterAccessRequestResource\Pages\ViewTrustCenterAccessRequest;
use App\Filament\Resources\TrustCenterContentBlockResource\Pages\CreateTrustCenterContentBlock;
use App\Filament\Resources\TrustCenterContentBlockResource\Pages\EditTrustCenterContentBlock;
use App\Filament\Resources\TrustCenterDocumentResource\Pages\CreateTrustCenterDocument;
use App\Filament\Resources\TrustCenterDocumentResource\Pages\EditTrustCenterDocument;
use App\Filament\Resources\VendorResource\Pages\EditVendor;
use App\Filament\Resources\VendorResource\Pages\ListVendors;
use App\Filament\Resources\VendorResource\Pages\ViewVendor;
use App\Filament\Widgets\TrustCenter\PendingAccessRequestsWidget;
use App\Models\Asset;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Certification;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\Risk;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\TrustCenterAccessRequest;
use App\Models\TrustCenterContentBlock;
use App\Models\TrustCenterDocument;
use App\Models\User;
use App\Models\Vendor;
use App\Services\VendorRiskScoringService;
use Closure;
use Database\Seeders\AssetTaxonomySeeder;
use DateTimeInterface;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A value that the column cannot hold is a message on the field, not an error page.
 */
class FieldLimitsTest extends TestCase
{
    use RefreshDatabase;

    private const TOO_LONG = 'IRL-0123456789012345678901234567890123456789012345678901234567890123456789012345678901234567890123456789012345678901234567890123456789012345678901234567890123456789012345678901234567890123456789012345678901234567890123456789012345678901234567890123456789012345678901234567890123456789';

    private const ASSET_DATES = [
        'purchase_date', 'warranty_start_date', 'warranty_end_date', 'support_expiry_date', 'received_date', 'deployment_date',
        'last_audit_date', 'next_audit_date', 'retirement_date', 'disposal_date', 'license_expiry_date',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-29 12:00:00');

        Filament::setCurrentPanel('app');
    }

    private function actAsUserWith(string ...$permissions): void
    {
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $this->actingAs(User::factory()->create()->givePermissionTo($permissions));
    }

    /** @return array<string, mixed> */
    private function asset(array $values): array
    {
        $this->seed(AssetTaxonomySeeder::class);
        $term = fn (string $slug) => Taxonomy::where('slug', $slug)->first()->children()->first()->id;

        // Only an asset of this type shows the fields of a license.
        $type = Taxonomy::where('slug', 'asset-type')->first()->children()->where('name', 'Software License')->sole()->id;

        return ['asset_tag' => 'LAP-1', 'name' => 'Laptop', 'asset_type_id' => $type, 'status_id' => $term('asset-status'), ...$values];
    }

    /** @return array<string, array{string, mixed}> */
    public static function valuesNoColumnHolds(): array
    {
        $cases = [];

        foreach ([
            'ram_gb' => ['-9223372036854775809', '2147483648'],
            'storage_capacity_gb' => ['99999999999'],
            'expected_life_years' => ['-2147483649', '2147483648'],
            'screen_size' => ['4294967296', '100'],
            'purchase_price' => ['-2147483649', '100000000'],
            'current_value' => ['2147483648', '-100000000'],
            'residual_value' => ['99999999999', '-100000000'],
            'cost_per_hour' => ['99999999999'],
            'depreciation_rate' => ['-9223372036854775809', '1000'],
            'assigned_at' => ['0999-12-31', '1969-12-31', '2038-06-01'],
            'last_maintenance_date' => ['0001-01-01 00:00:00', '2038-06-01 00:00:00'],
            'next_maintenance_date' => ['0999-12-31 23:59:00', '2038-06-01 00:00:00'],
            'last_security_scan' => ['0001-01-01 00:00:00', '2038-06-01 00:00:00'],
            'license_seats' => ['-1', '2147483648', '1.5'],
            ...array_fill_keys(self::ASSET_DATES, ['0999-12-31', '0001-01-01']),
            'maintenance_notes' => [str_repeat('a', 65536), str_repeat('é', 32768)],
            'notes' => [str_repeat('a', 65536), str_repeat('é', 32768)],
            'license_key' => [str_repeat('a', 8001)],
        ] as $field => $values) {
            foreach ($values as $value) {
                $cases["{$field} ".mb_strimwidth($value, 0, 22).' '.strlen($value)] = [$field, $value];
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('valuesNoColumnHolds')]
    public function the_asset_form_refuses_a_value_that_does_not_fit(string $field, mixed $value): void
    {
        $this->actAsUserWith('List Assets', 'Create Assets', 'Read Assets');

        Livewire::test(CreateAsset::class)
            ->fillForm($this->asset([$field => $value]))
            ->call('create')
            ->assertHasFormErrors([$field]);

        $this->assertSame(0, Asset::count());

        $this->actAsUserWith('List Assets', 'Read Assets', 'Update Assets');
        $asset = Asset::create($this->asset([]));

        Livewire::test(EditAsset::class, ['record' => $asset->id])
            ->assertOk()
            ->fillForm([$field => $value])
            ->call('save')
            ->assertHasFormErrors([$field]);

        $this->assertNull($asset->fresh()->getRawOriginal($field));
    }

    #[Test]
    public function every_text_field_of_an_asset_has_to_fit_its_column(): void
    {
        $this->actAsUserWith('List Assets', 'Create Assets', 'Read Assets');
        $page = Livewire::test(CreateAsset::class)->fillForm($this->asset([]));
        $columns = array_keys(array_filter(self::assetColumns(), fn (string $type): bool => $type === 'varchar'));
        // Set by the application, a list of files, and not on the form.
        $fields = array_values(array_diff($columns, ['image_url', 'qr_code']));
        $this->assertCount(27, $fields);

        $page->fillForm(array_fill_keys($fields, str_repeat('é', 256)))->call('create')
            ->assertHasFormErrors(array_fill_keys($fields, 'max'));
        $this->assertSame(0, Asset::count());

        $page->fillForm(array_fill_keys($fields, str_repeat('é', 255)))->call('create')->assertHasNoFormErrors();
        $this->assertSame(array_fill_keys($fields, str_repeat('é', 255)), Asset::sole()->only($fields));
    }

    #[Test]
    public function the_asset_form_stores_every_field(): void
    {
        $this->actAsUserWith('List Assets', 'Create Assets', 'Read Assets');
        $parent = Asset::create($this->asset(['asset_tag' => 'PARENT']));
        $term = fn (string $slug): int => (Taxonomy::where('slug', $slug)->first()
            ?? Taxonomy::create(['name' => $slug, 'slug' => $slug, 'type' => $slug]))->children()->firstOrCreate(['name' => "{$slug} term", 'type' => $slug])->id;
        $values = [
            ...array_fill_keys(self::ASSET_DATES, '1000-01-01'),
            'warranty_end_date' => '9999-12-31',
            'category_id' => $term('asset-category'),
            'location_id' => $term('asset-location'),
            'department_id' => $term('department'),
            'supplier_id' => $term('asset-supplier'),
            'condition_id' => $term('asset-condition'),
            'compliance_status_id' => $term('compliance-status'),
            'data_classification_id' => $term('data-classification'),
            'asset_exposure_id' => $term('asset-exposure'),
            'asset_criticality_id' => $term('asset-criticality'),
            'parent_asset_id' => $parent->id,
            'assigned_to_user_id' => auth()->id(),
            'license_key' => str_repeat('😀', 8000),
            'license_seats' => 0,
            'maintenance_notes' => str_repeat('a', 65535),
            'notes' => str_repeat('é', 32767),
            'encryption_enabled' => true,
            'antivirus_installed' => true,
            'is_active' => false,
            'tags' => ['laptop', 'loan'],
        ];

        Livewire::test(CreateAsset::class)
            ->fillForm($this->asset($values))
            ->call('create')
            ->assertHasNoFormErrors();

        $asset = Asset::where('asset_tag', 'LAP-1')->sole();
        foreach ($values as $field => $value) {
            $stored = $asset->getAttribute($field);
            $this->assertSame($value, $stored instanceof DateTimeInterface ? $stored->format('Y-m-d') : $stored, $field);
        }
        $this->assertLessThanOrEqual(65535, strlen($asset->getRawOriginal('license_key')));
    }

    #[Test]
    public function the_asset_form_refuses_what_is_missing_taken_or_not_offered(): void
    {
        $this->actAsUserWith('List Assets', 'Create Assets', 'Read Assets', 'Update Assets');
        $taken = Asset::create($this->asset(['asset_tag' => 'TAKEN']));
        $deleted = Asset::create($this->asset(['asset_tag' => 'DELETED']));
        $deleted->delete();
        $edited = Asset::create($this->asset(['asset_tag' => 'EDITED']))->fresh();
        $user = User::factory()->create();
        $user->delete();
        $term = Taxonomy::where('slug', 'department')->first()->children()->first();
        $deletedTerm = Taxonomy::where('slug', 'asset-type')->first()->children()->create(['name' => 'Gone', 'type' => 'asset-type']);
        $deletedTerm->delete();

        foreach ([
            ['asset_tag', null, 'required'], ['name', null, 'required'], ['asset_type_id', null, 'required'], ['status_id', null, 'required'],
            ['asset_tag', $taken->asset_tag, 'unique'], ['asset_tag', $deleted->asset_tag, 'unique'],
            ['parent_asset_id', $deleted->id, 'in'], ['parent_asset_id', 999999, 'in'],
            ['asset_type_id', $deletedTerm->id, 'in'], ['asset_type_id', $term->id, 'in'], ['asset_type_id', 999999, 'in'],
            ...array_map(fn (string $field): array => [$field, $taken->status_id, 'in'], [
                'category_id', 'location_id', 'department_id', 'supplier_id', 'condition_id', 'compliance_status_id',
                'data_classification_id', 'asset_exposure_id', 'asset_criticality_id',
            ]),
            ['assigned_to_user_id', 999999, 'in'],
        ] as [$field, $value, $rule]) {
            Livewire::test(CreateAsset::class)->fillForm($this->asset(['asset_tag' => 'NEW', $field => $value]))->call('create')->assertHasFormErrors([$field => $rule]);
            Livewire::test(EditAsset::class, ['record' => $edited->id])->fillForm([$field => $value])->call('save')->assertHasFormErrors([$field => $rule]);
        }
        Livewire::test(CreateAsset::class)->fillForm($this->asset(['assigned_to_user_id' => $user->id]))->call('create')->assertHasFormErrors(['assigned_to_user_id' => 'in']);

        $this->assertSame([$taken->id, $edited->id], Asset::pluck('id')->all());
        $this->assertSame($edited->getAttributes(), $edited->fresh()->getAttributes());
    }

    #[Test]
    public function an_asset_keeps_its_parent_and_terms_after_they_are_deleted(): void
    {
        $this->actAsUserWith('List Assets', 'Read Assets', 'Update Assets');
        $terms = [
            'asset_type_id' => 'asset-type', 'status_id' => 'asset-status', 'category_id' => 'asset-category', 'location_id' => 'asset-location',
            'department_id' => 'department', 'supplier_id' => 'asset-supplier', 'condition_id' => 'asset-condition',
            'compliance_status_id' => 'compliance-status', 'data_classification_id' => 'data-classification',
            'asset_exposure_id' => 'asset-exposure', 'asset_criticality_id' => 'asset-criticality',
        ];
        $asset = $this->asset([]);
        $deleted = fn (string $name): array => array_map(function (string $slug) use ($name): int {
            $term = Taxonomy::firstOrCreate(['slug' => $slug], ['name' => $slug, 'type' => $slug])->children()->create(['name' => $name, 'type' => $slug]);
            $term->delete();

            return $term->id;
        }, $terms);
        $parent = Asset::create([...$asset, 'asset_tag' => 'PARENT', 'name' => 'Rack']);
        $other = Asset::create([...$asset, 'asset_tag' => 'OTHER', 'name' => 'Shelf']);
        $stored = [...$deleted('Used'), 'parent_asset_id' => $parent->id];
        $refused = [...$deleted('Unused'), 'parent_asset_id' => $other->id];
        $edited = Asset::create([...$asset, ...$stored]);
        $parent->delete();
        $other->delete();

        $page = Livewire::test(EditAsset::class, ['record' => $edited->id])->assertOk();

        foreach (array_keys($stored) as $field) {
            $label = $field === 'parent_asset_id' ? 'Rack (Deleted)' : 'Used (Deleted)';
            $page->assertFormFieldExists($field, function (Select $select) use ($label, $stored, $refused, $field): bool {
                $options = $select->getOptions();
                $this->assertSame($label, $options[$stored[$field]] ?? null, $field);
                $this->assertArrayNotHasKey($refused[$field], $options, $field);

                return true;
            });
        }

        $page->fillForm(['name' => 'Renamed'])->call('save')->assertHasNoFormErrors();
        $this->assertSame(['name' => 'Renamed', ...$stored], $edited->fresh()->only(['name', ...array_keys($stored)]));

        // Another deleted one stays refused, and one that is no longer used cannot be chosen again.
        $page->fillForm($refused)->call('save')->assertHasFormErrors(array_fill_keys(array_keys($refused), 'in'));
        $this->assertSame($stored, $edited->fresh()->only(array_keys($stored)));
        $page->fillForm([...$stored, 'parent_asset_id' => null])->call('save')->assertHasNoFormErrors();
        $page->fillForm(['parent_asset_id' => $parent->id])->call('save')->assertHasFormErrors(['parent_asset_id' => 'in']);
    }

    #[Test]
    public function the_license_of_an_asset_of_a_deleted_type_can_be_edited(): void
    {
        $this->actAsUserWith('List Assets', 'Read Assets', 'Update Assets');
        $asset = Asset::create($this->asset([]));
        Taxonomy::findOrFail($asset->asset_type_id)->delete();

        Livewire::test(EditAsset::class, ['record' => $asset->id])->fillForm(['license_seats' => 7])->call('save')->assertHasNoFormErrors();

        $this->assertSame(7, $asset->fresh()->license_seats);
    }

    #[Test]
    public function an_asset_cannot_be_its_own_parent(): void
    {
        $this->actAsUserWith('List Assets', 'Read Assets', 'Update Assets');
        $asset = Asset::create($this->asset([]));
        $parent = Asset::create($this->asset(['asset_tag' => 'PARENT']));

        $page = Livewire::test(EditAsset::class, ['record' => $asset->id]);
        $page->fillForm(['parent_asset_id' => $asset->id])->call('save')->assertHasFormErrors(['parent_asset_id' => 'in']);
        $this->assertNull($asset->fresh()->parent_asset_id);

        $page->fillForm(['parent_asset_id' => $parent->id])->call('save')->assertHasNoFormErrors();
        $this->assertSame($parent->id, $asset->fresh()->parent_asset_id);
    }

    /** @return array<string, string> The type of every column of an asset. */
    private static function assetColumns(): array
    {
        return array_column(Schema::getColumns('assets'), 'type_name', 'name');
    }

    #[Test]
    public function every_date_of_an_asset_is_tested(): void
    {
        $dates = array_keys(array_filter(self::assetColumns(), fn (string $type): bool => $type === 'date'));

        $this->assertEqualsCanonicalizing(self::ASSET_DATES, $dates);
    }

    #[Test]
    public function the_asset_form_accepts_the_largest_values_that_fit(): void
    {
        $this->actAsUserWith('List Assets', 'Create Assets', 'Read Assets');

        Livewire::test(CreateAsset::class)
            ->fillForm($this->asset([
                'ram_gb' => '2147483647',
                'storage_capacity_gb' => '0',
                'expected_life_years' => '5',
                'screen_size' => '99.99',
                'purchase_price' => '-99999999.99',
                'current_value' => '-12.50',
                'residual_value' => '0',
                'cost_per_hour' => '0.05',
                'depreciation_rate' => '33.33',
                'assigned_at' => '1970-01-02',
                'last_maintenance_date' => '2026-01-02 03:04:05',
                'next_maintenance_date' => '2038-01-10 08:00:00',
                'purchase_date' => '1955-05-05',
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $asset = Asset::sole();
        $this->assertSame(2147483647, (int) $asset->ram_gb);
        $this->assertSame('-99999999.99', (string) $asset->purchase_price);
        $this->assertSame('-12.50', (string) $asset->current_value);
        $this->assertSame('1955-05-05', $asset->purchase_date->toDateString());
        $this->assertSame('2038-01-10 08:00', $asset->next_maintenance_date->format('Y-m-d H:i'));
    }

    /**
     * A page or action with a text field, and the field.
     *
     * @return array<string, array{Closure(): Testable, string, string}>
     */
    public static function textFieldsOfAStringColumn(): array
    {
        $respondent = fn (): array => [
            'survey_template_id' => self::surveyTemplate(SurveyType::VENDOR_ASSESSMENT)->id,
            'respondent_name' => 'Vendor',
            'respondent_email' => 'vendor@example.com',
        ];
        $editRisk = function (self $test): Testable {
            $test->actAsUserWith('List Risks', 'Read Risks', 'Update Risks');
            $risk = Risk::factory()->create(['code' => 'OLD-1']);

            return Livewire::test(ViewRisk::class, ['record' => $risk->id])->assertOk()->mountAction('Update Risk');
        };
        $inviteUser = function (self $test): Testable {
            $test->actAsUserWith('Manage Users');
            Role::findOrCreate('Regular User', 'web');
            Filament::setCurrentPanel('admin');

            return Livewire::test(ListUsers::class)->assertOk()->mountAction('create')->fillForm(['name' => 'New', 'email' => 'new@example.com', 'role' => 'Regular User']);
        };
        $sendSurvey = function (self $test) use ($respondent): Testable {
            $test->actAsUserWith('List Vendors', 'Read Vendors', 'Update Vendors');

            return Livewire::test(ListVendors::class)->assertOk()
                ->mountAction(TestAction::make('send_survey')->table(Vendor::factory()->create()))->fillForm($respondent());
        };
        $assessRisk = function (self $test) use ($respondent): Testable {
            $test->actAsUserWith('List Vendors', 'Read Vendors', 'Update Vendors');

            return Livewire::test(ViewVendor::class, ['record' => Vendor::factory()->create()->id])->assertOk()
                ->mountAction('assess_risk')->fillForm(['assessment_type' => 'external'])->fillForm($respondent());
        };
        $trustCenter = fn (string $page, array $values): Closure => function (self $test) use ($page, $values): Testable {
            $test->actAsUserWith('Manage Trust Center');

            return Livewire::test($page)->assertOk()->fillForm($values);
        };
        $template = fn (string $page): Closure => function (self $test) use ($page): Testable {
            $test->actAsUserWith('List SurveyTemplates', 'Create SurveyTemplates', 'List ChecklistTemplates', 'Create ChecklistTemplates');

            return Livewire::test($page)->assertOk()->fillForm(['title' => 'Template', 'questions' => ['first' => ['question_text' => 'Why?', 'question_type' => QuestionType::TEXT->value, 'risk_weight' => 0, 'risk_impact' => RiskImpact::NEUTRAL->value]]]);
        };
        $approve = function (self $test): Testable {
            $test->actAsUserWith('List Checklists', 'Read Checklists', 'Update Checklists');
            $checklist = Survey::create([
                'survey_template_id' => self::surveyTemplate(SurveyType::INTERNAL_CHECKLIST)->id,
                'title' => 'Checklist',
                'status' => SurveyStatus::COMPLETED,
                'type' => SurveyType::INTERNAL_CHECKLIST,
                'approver_id' => auth()->id(),
                'created_by_id' => auth()->id(),
            ]);

            return Livewire::test(ApproveChecklist::class, ['record' => $checklist->id])->assertOk();
        };

        return [
            'risk code' => [$editRisk, 'code', 'callMountedAction'],
            'risk name' => [$editRisk, 'name', 'callMountedAction'],
            'invited user name' => [$inviteUser, 'name', 'callMountedAction'],
            'survey respondent name' => [$sendSurvey, 'respondent_name', 'callMountedAction'],
            'assessment respondent name' => [$assessRisk, 'respondent_name', 'callMountedAction'],
            'certification icon' => [$trustCenter(CreateCertification::class, ['name' => 'One', 'code' => 'one']), 'icon', 'create'],
            'content block icon' => [$trustCenter(CreateTrustCenterContentBlock::class, ['title' => 'One', 'slug' => 'one', 'content' => 'Text']), 'icon', 'create'],
            'survey question help' => [$template(CreateSurveyTemplate::class), 'questions.first.help_text', 'create'],
            'checklist question help' => [$template(CreateChecklistTemplate::class), 'questions.first.help_text', 'create'],
            'checklist signature' => [$approve, 'approval_signature', 'approve'],
        ];
    }

    /**
     * SQLite stores text of any length, so only the form error shows that MySQL would refuse it.
     * Email fields are not listed: the email rule allows at most 254 characters.
     */
    #[Test]
    #[DataProvider('textFieldsOfAStringColumn')]
    public function text_has_to_fit_its_column(Closure $open, string $field, string $submit): void
    {
        Mail::fake();
        setting(['general.url' => 'https://grc.example.com']);
        $page = $open($this);
        $page->fillForm([$field => str_repeat('a', 256)])->call($submit)->assertHasFormErrors([$field => 'max']);
        $page->fillForm([$field => str_repeat('a', 255)])->call($submit)->assertHasNoFormErrors();
    }

    /**
     * Every form with such a field is listed by ColumnLimitsRatchetTest. These are one of each kind.
     *
     * @return array<string, array{Closure(): Testable, string, string}>
     */
    public static function fieldsOfATextColumn(): array
    {
        $action = fn (Testable $page, string|TestAction $action, array $values = []): Testable => $page->assertOk()->mountAction($action)->tap(fn (Testable $page) => $values === [] ?: $page->fillForm($values));
        $accessRequest = fn (): TrustCenterAccessRequest => TrustCenterAccessRequest::create([
            'requester_name' => 'Ann', 'requester_email' => 'ann@example.com', 'requester_company' => 'Example', 'nda_agreed' => true, 'status' => AccessRequestStatus::PENDING,
        ]);

        return [
            'risk in the edit action' => [function (self $test) use ($action): Testable {
                $test->actAsUserWith('List Risks', 'Read Risks', 'Update Risks');

                return $action(Livewire::test(ViewRisk::class, ['record' => Risk::factory()->create()->id]), 'Update Risk');
            }, 'description', 'callMountedAction'],
            'policy exception' => [function (self $test) use ($action): Testable {
                $test->actAsUserWith('List Policies', 'Read Policies', 'Update Policies');

                return $action(Livewire::test(ExceptionsRelationManager::class, ['ownerRecord' => Policy::factory()->create(), 'pageClass' => EditPolicy::class]), TestAction::make('create')->table(), ['name' => 'Legacy']);
            }, 'justification', 'callMountedAction'],
            'vendor' => [function (self $test): Testable {
                $test->actAsUserWith('List Vendors', 'Read Vendors', 'Update Vendors');

                return Livewire::test(EditVendor::class, ['record' => Vendor::factory()->create()->id])->assertOk();
            }, 'address', 'save'],
            'access request on its page' => [function (self $test) use ($action, $accessRequest): Testable {
                $test->actAsUserWith('Manage Trust Access');

                return $action(Livewire::test(ViewTrustCenterAccessRequest::class, ['record' => $accessRequest()->id]), 'reject');
            }, 'review_notes', 'callMountedAction'],
            'access request in the widget' => [function (self $test) use ($action, $accessRequest): Testable {
                $test->actAsUserWith('Manage Trust Access');

                return $action(Livewire::test(PendingAccessRequestsWidget::class), TestAction::make('reject')->table($accessRequest()));
            }, 'review_notes', 'callMountedAction'],
            'trust center document' => [function (self $test): Testable {
                $test->actAsUserWith('Manage Trust Center');
                Storage::fake('private');

                return Livewire::test(CreateTrustCenterDocument::class)->assertOk()
                    ->fillForm(['name' => 'One', 'trust_level' => TrustLevel::PUBLIC->value, 'file_path' => [UploadedFile::fake()->create('one.pdf', 1, 'application/pdf')]]);
            }, 'description', 'create'],
        ];
    }

    #[Test]
    #[DataProvider('fieldsOfATextColumn')]
    public function long_text_has_to_fit_its_column_in_bytes(Closure $open, string $field, string $submit): void
    {
        Mail::fake();
        $page = $open($this);

        // As many characters as the column has bytes would pass a limit on the number of characters.
        $page->fillForm([$field => str_repeat('é', 32768)])->call($submit)->assertHasFormErrors([$field]);
        $page->fillForm([$field => str_repeat('é', 32767)])->call($submit)->assertHasNoFormErrors();
    }

    /**
     * The limit of a rich text field counts its characters, and the column also holds the markup.
     */
    #[Test]
    public function rich_text_has_to_fit_its_column_with_its_markup(): void
    {
        $this->actAsUserWith('List Implementations', 'Read Implementations', 'Update Implementations');
        $implementation = Implementation::factory()->create(['details' => '<p>Before</p>', 'notes' => '<p>Before</p>']);
        $page = Livewire::test(EditImplementation::class, ['record' => $implementation->id])->assertOk();

        // Too long with its links, and too long as it is stored: "&" as "&amp;".
        $link = '<p><a href="https://example.com/'.str_repeat('a', 2000).'">Link</a></p>';
        foreach ([str_repeat($link, 35), '<p>'.str_repeat('&amp;', 14000).'</p>', '<p>'.str_repeat('é', 32768).'</p>'] as $html) {
            $page->fillForm(['details' => $html, 'notes' => $html])->call('save')->assertHasFormErrors(['details', 'notes']);
        }
        $this->assertSame('<p>Before</p>', $implementation->fresh()->details);

        $page->fillForm(['details' => '<p>'.str_repeat('a', 65000).'</p>', 'notes' => '<p>After</p>'])->call('save')->assertHasNoFormErrors();
        $this->assertSame(65007, strlen($implementation->fresh()->details));
    }

    /**
     * @return array<string, array{Closure(): Testable, string, string}>
     */
    public static function fieldsOfADateColumn(): array
    {
        return [
            'audit start' => [function (self $test): Testable {
                $test->actAsUserWith('List Audits', 'Read Audits', 'Update Audits');

                return Livewire::test(EditAudit::class, ['record' => Audit::factory()->create(['manager_id' => auth()->id()])->id])->assertOk();
            }, 'start_date', 'save'],
            'risk mitigation' => [function (self $test): Testable {
                $test->actAsUserWith('List Risks', 'Read Risks', 'Update Risks');

                return Livewire::test(MitigationsRelationManager::class, ['ownerRecord' => Risk::factory()->create(), 'pageClass' => ViewRisk::class])->assertOk()
                    ->mountAction(TestAction::make('create')->table())->fillForm(['description' => 'Fence', 'strategy' => MitigationType::MITIGATE->value]);
            }, 'date_implemented', 'callMountedAction'],
            'policy effective date' => [function (self $test): Testable {
                $test->actAsUserWith('List Policies', 'Read Policies', 'Update Policies');

                $status = Taxonomy::where('slug', 'policy-status')->sole()->children()->first();

                return Livewire::test(EditPolicy::class, ['record' => Policy::factory()->create(['status_id' => $status->id])->id])->assertOk();
            }, 'effective_date', 'save'],
            'vendor assessment due date' => [function (self $test): Testable {
                $test->actAsUserWith('List Vendors', 'Read Vendors', 'Update Vendors');

                return Livewire::test(ViewVendor::class, ['record' => Vendor::factory()->create()->id])->assertOk()
                    ->mountAction('assess_risk')->fillForm(['assessment_type' => 'external'])->fillForm([
                        'survey_template_id' => self::surveyTemplate(SurveyType::VENDOR_ASSESSMENT)->id,
                        'respondent_name' => 'Vendor',
                        'respondent_email' => 'vendor@example.com',
                    ]);
            }, 'due_date', 'callMountedAction'],
        ];
    }

    #[Test]
    #[DataProvider('fieldsOfADateColumn')]
    public function a_date_has_to_fit_its_column(Closure $open, string $field, string $submit): void
    {
        Mail::fake();
        setting(['general.url' => 'https://grc.example.com']);
        $page = $open($this);

        foreach (['0999-12-31', '+10000-01-01'] as $date) {
            $page->fillForm([$field => $date])->call($submit)->assertHasFormErrors([$field]);
        }
        $page->fillForm([$field => '2050-01-01'])->call($submit)->assertHasNoFormErrors();
    }

    #[Test]
    public function a_risk_keeps_a_code_that_is_not_a_number(): void
    {
        $this->actAsUserWith('List Risks', 'Read Risks', 'Update Risks');
        $risk = Risk::factory()->create(['code' => 'OLD-1']);

        Livewire::test(ViewRisk::class, ['record' => $risk->id])->assertOk()
            ->mountAction('Update Risk')->fillForm(['name' => 'Renamed'])->callMountedAction()->assertHasNoFormErrors();

        $this->assertSame(['OLD-1', 'Renamed'], [$risk->fresh()->code, $risk->fresh()->name]);
    }

    #[Test]
    public function a_new_risk_code_has_to_fit(): void
    {
        $this->actAsUserWith('List Risks', 'Read Risks', 'Create Risks');
        $create = fn (string $code): Testable => Livewire::test(CreateRisk::class)->assertOk()
            ->fillForm(['code' => $code, 'name' => 'Fire'])->call('create');

        foreach ([str_repeat('9', 256), str_repeat('9', 400), '1e300', str_repeat('0', 300).'7'] as $code) {
            $create($code)->assertHasFormErrors(['code' => 'integer']);
        }
        $this->assertSame(0, Risk::count());

        // Saved as a number, so without the spaces.
        $create(str_repeat(' ', 300).'7')->assertHasNoFormErrors();
        $this->assertSame('7', (string) Risk::sole()->code);
    }

    private static function surveyTemplate(SurveyType $type): SurveyTemplate
    {
        return SurveyTemplate::create([
            'title' => 'Template',
            'status' => SurveyTemplateStatus::ACTIVE,
            'type' => $type,
            'created_by_id' => User::factory()->create()->id,
        ]);
    }

    /**
     * The slug is made from the name. It can be longer, and gets a number when it is taken.
     */
    #[Test]
    public function a_taxonomy_name_has_to_leave_room_for_its_slug(): void
    {
        $this->actAsUserWith('List Taxonomy', 'Read Taxonomy', 'Create Taxonomy', 'Update Taxonomy');
        Filament::setCurrentPanel('admin');
        $tooLong = [str_repeat('ß', 130), str_repeat('a', 251), str_repeat('a', 256)];
        $create = fn (string $name): Testable => Livewire::test(CreateTaxonomy::class)->assertOk()->fillForm(['name' => $name])->call('create');

        foreach ($tooLong as $name) {
            $create($name)->assertHasFormErrors(['name']);
        }
        $this->assertFalse(Taxonomy::where('name', 'like', 'aaa%')->orWhere('name', 'like', 'ß%')->exists());

        $create(str_repeat('ß', 125))->assertHasNoFormErrors();
        $parent = Taxonomy::where('name', str_repeat('ß', 125))->sole();
        $this->assertSame(str_repeat('ss', 125), $parent->slug);

        $terms = Livewire::test(TaxonomyChildrenRelationManager::class, ['ownerRecord' => $parent, 'pageClass' => EditTaxonomy::class])->assertOk();
        $new = TestAction::make('create')->table();

        foreach ($tooLong as $name) {
            $terms->mountAction($new)->fillForm(['name' => $name])->callMountedAction()->assertHasFormErrors(['name'])->unmountAction();
        }
        $this->assertSame(0, $parent->children()->count());

        foreach ([1, 2] as $_) {
            $terms->callAction($new, ['name' => str_repeat('a', 250)])->assertHasNoFormErrors();
        }
        $this->assertSame([str_repeat('a', 250), str_repeat('a', 250).'-1'], $parent->children()->orderBy('id')->pluck('slug')->all());

        // The same limit on renaming. A longer name that is there already can stay.
        $term = $parent->children()->firstOrFail();
        $edit = TestAction::make('edit')->table($term);
        $terms->callAction($edit, ['name' => str_repeat('ß', 130)])->assertHasFormErrors(['name'])->unmountAction();
        $this->assertSame(str_repeat('a', 250), $term->fresh()->name);
        Taxonomy::whereKey($term->id)->update(['name' => str_repeat('b', 255), 'slug' => str_repeat('b', 255)]);
        $terms->callAction($edit, ['description' => 'Kept'])->assertHasNoFormErrors();
        $this->assertSame([str_repeat('b', 255), 'Kept'], [$term->fresh()->name, $term->fresh()->description]);
    }

    /** @return array<string, array{class-string}> */
    public static function formsWithASortOrder(): array
    {
        return [
            'certification' => [CreateCertification::class],
            'document' => [CreateTrustCenterDocument::class],
            'content block' => [CreateTrustCenterContentBlock::class],
        ];
    }

    #[Test]
    #[DataProvider('formsWithASortOrder')]
    public function a_sort_order_has_to_fit(string $page): void
    {
        $this->actAsUserWith('Manage Trust Center');

        foreach (['2147483648', '-2147483649'] as $value) {
            Livewire::test($page)->fillForm(['sort_order' => $value])->call('create')->assertHasFormErrors(['sort_order']);
        }

        Livewire::test($page)->fillForm(['sort_order' => '-2147483648'])->call('create')->assertHasNoFormErrors(['sort_order']);
    }

    #[Test]
    #[TestWith([EditCertification::class, Certification::class])]
    #[TestWith([EditTrustCenterDocument::class, TrustCenterDocument::class])]
    #[TestWith([EditTrustCenterContentBlock::class, TrustCenterContentBlock::class])]
    public function an_emptied_sort_order_becomes_zero(string $page, string $model): void
    {
        $this->actAsUserWith('Manage Trust Center');
        $record = match ($model) {
            Certification::class => Certification::create(['name' => 'One', 'code' => 'one', 'sort_order' => 5]),
            TrustCenterDocument::class => TrustCenterDocument::create(['name' => 'One', 'trust_level' => TrustLevel::PUBLIC, 'file_path' => 'one.pdf', 'file_name' => 'one.pdf', 'sort_order' => 5]),
            default => TrustCenterContentBlock::create(['title' => 'One', 'slug' => 'one', 'content' => 'Text', 'sort_order' => 5]),
        };
        $component = Livewire::test($page, ['record' => $record->id])->fillForm(['sort_order' => null]);

        if ($model === TrustCenterDocument::class) {
            Storage::fake(setting('storage.driver', 'private'));
            $component->fillForm(['file_path' => UploadedFile::fake()->create('one.pdf', 10, 'application/pdf')]);
        }

        $component->call('save')->assertHasNoFormErrors();

        $this->assertSame(0, (int) $record->fresh()->sort_order);
    }

    #[Test]
    public function the_due_date_of_a_request_has_to_fit(): void
    {
        $this->actAsUserWith('List Audits', 'Read Audits', 'Update Audits', 'List DataRequests', 'Read DataRequests', 'Update DataRequests');
        $audit = Audit::factory()->create(['manager_id' => auth()->id(), 'status' => WorkflowStatus::INPROGRESS]);
        $response = DataRequestResponse::factory()
            ->for(DataRequest::factory()->create(['audit_id' => $audit->id]), 'dataRequest')
            ->create(['due_at' => '2030-01-01']);
        $page = Livewire::test(ViewDataRequest::class, ['record' => $response->data_request_id])->assertOk();

        $page->callAction('change_due_date', ['new_due_date' => '2038-06-01'])->assertHasActionErrors(['new_due_date']);
        $this->assertSame('2030-01-01', $response->fresh()->due_at->toDateString());

        $page->setActionData(['new_due_date' => '2031-01-15'])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('2031-01-15', $response->fresh()->due_at->toDateString());
    }

    #[Test]
    public function a_template_that_repeats_past_2038_creates_one_checklist(): void
    {
        $template = SurveyTemplate::create([
            'title' => 'Every fifteen years',
            'type' => SurveyType::INTERNAL_CHECKLIST,
            'status' => SurveyTemplateStatus::ACTIVE,
            'recurrence_frequency' => RecurrenceFrequency::YEARLY,
            'recurrence_interval' => 15,
            'created_by_id' => User::factory()->create()->id,
        ]);

        $this->artisan(GenerateRecurringChecklists::class)->assertSuccessful();
        $this->artisan(GenerateRecurringChecklists::class)->assertSuccessful();

        $this->assertSame(1, Survey::count());
        $this->assertSame(now()->addYears(15)->toDateString(), Survey::sole()->due_date->toDateString());
        $this->assertSame('2038-01-17', $template->fresh()->next_checklist_due_at->toDateString());
    }

    #[Test]
    public function the_api_limits_how_far_apart_checklists_are(): void
    {
        $this->actAsUserWith('Create ChecklistTemplates', 'List ChecklistTemplates', 'Read ChecklistTemplates');
        Sanctum::actingAs(auth()->user());

        $this->postJson('/api/checklist-templates', ['title' => 'Yearly', 'recurrence_interval' => 99999999999])
            ->assertJsonValidationErrors(['recurrence_interval']);
        $this->postJson('/api/checklist-templates', ['title' => 'Yearly', 'recurrence_interval' => 730])->assertCreated();
    }

    #[Test]
    public function an_evidence_request_import_refuses_a_due_date_that_does_not_fit(): void
    {
        $this->actAsUserWith('List Audits', 'Read Audits', 'Update Audits', 'Create DataRequests', 'Update DataRequests');
        $item = AuditItem::factory()
            ->for(Audit::factory()->inProgress()->state(['audit_type' => 'standards', 'manager_id' => auth()->id()]))
            ->forControl(Control::factory()->create())
            ->create();
        $row = [
            'Audit ID' => $item->audit_id,
            'Request ID' => null,
            'Request Code' => 'IRL-1',
            'Control Code' => $item->auditable->code,
            'Details' => 'Row',
            'Assigned To' => auth()->id(),
        ];

        foreach (['06/01/2038' => 'ERROR', '02/31/2031' => 'ERROR', '6/1/2031' => 'CREATE'] as $due => $action) {
            Livewire::test(ImportIrl::class, ['record' => $item->audit_id])
                ->set('irlData', [[...$row, 'Due On' => $due]])
                ->call('validateIrlFileData')
                ->assertOk()
                ->assertSet('finalData.0._ACTION', $action)
                ->assertSee($action);
        }
    }

    #[Test]
    public function an_invalid_import_row_does_not_mark_the_rows_after_it(): void
    {
        $this->actAsUserWith('List Audits', 'Read Audits', 'Update Audits', 'Create DataRequests', 'Update DataRequests');
        $item = AuditItem::factory()
            ->for(Audit::factory()->inProgress()->state(['audit_type' => 'standards', 'manager_id' => auth()->id()]))
            ->forControl(Control::factory()->create())
            ->create();
        $row = ['Audit ID' => $item->audit_id, 'Request ID' => null, 'Request Code' => 'IRL-1', 'Control Code' => $item->auditable->code, 'Details' => 'Row', 'Assigned To' => auth()->id()];

        $page = Livewire::test(ImportIrl::class, ['record' => $item->audit_id])
            ->set('irlData', [[...$row, 'Due On' => '02/31/2031'], [...$row, 'Due On' => '03/01/2031']])
            ->call('validateIrlFileData')
            ->assertReturned(false);

        $this->assertSame(['ERROR', 'CREATE'], array_column($page->get('finalData'), '_ACTION'));

        $page->call('save')->assertOk()->assertNoRedirect()->assertNotified();
        $this->assertSame(0, DataRequest::count());
    }

    #[Test]
    public function an_evidence_request_import_saves_all_rows_or_none(): void
    {
        $this->actAsUserWith('List Audits', 'Read Audits', 'Update Audits', 'Create DataRequests', 'Update DataRequests');
        $item = AuditItem::factory()
            ->for(Audit::factory()->inProgress()->state(['audit_type' => 'standards', 'manager_id' => auth()->id()]))
            ->forControl(Control::factory()->create())
            ->create();
        $row = ['_ACTION' => 'CREATE', 'Audit ID' => $item->audit_id, 'Request ID' => null, 'Request Code' => 'IRL-1', 'Control Code' => $item->auditable->code, 'Details' => 'Row', 'Assigned To' => auth()->user()->name, 'Assigned To ID' => auth()->id()];
        DataRequestResponse::creating(function (DataRequestResponse $response): void {
            throw_if($response->due_at->year === 2032, new RuntimeException('Refused'));
        });

        $this->assertThrows(fn () => Livewire::test(ImportIrl::class, ['record' => $item->audit_id])
            ->set('finalData', [[...$row, 'Due On' => '01/15/2031'], [...$row, 'Due On' => '01/15/2032']])
            ->call('save'), RuntimeException::class);

        $this->assertSame(0, DataRequest::count());
    }

    #[Test]
    #[TestWith(['CREATE'])]
    #[TestWith(['UPDATE'])]
    public function an_evidence_request_import_checks_due_dates_again_when_saving(string $action): void
    {
        $this->actAsUserWith('List Audits', 'Read Audits', 'Update Audits', 'Create DataRequests', 'Update DataRequests');
        $item = AuditItem::factory()
            ->for(Audit::factory()->inProgress()->state(['audit_type' => 'standards', 'manager_id' => auth()->id()]))
            ->forControl(Control::factory()->create())
            ->create();
        $request = DataRequest::factory()->create(['audit_id' => $item->audit_id, 'details' => 'Before']);
        DataRequestResponse::factory()->create(['data_request_id' => $request->id, 'due_at' => '2030-01-15']);
        $row = ['_ACTION' => $action, 'Audit ID' => $item->audit_id, 'Request ID' => $action === 'UPDATE' ? $request->id : null, 'Request Code' => 'IRL-1', 'Control Code' => $item->auditable->code, 'Details' => 'After', 'Assigned To' => auth()->user()->name, 'Assigned To ID' => auth()->id()];
        $page = Livewire::test(ImportIrl::class, ['record' => $item->audit_id]);

        foreach (['06/01/2038', '+10000-01-01', '20310115000000', 'soon', null] as $due) {
            $page->set('finalData', [[...$row, 'Due On' => $due]])->call('save')->assertOk()->assertNoRedirect();
            $this->assertSame(['Before'], DataRequest::pluck('details')->all());
            $this->assertSame('2030-01-15', DataRequestResponse::sole()->due_at->toDateString());
        }

        $page->set('finalData', [[...$row, 'Due On' => '01/17/2038']])->call('save')->assertRedirect();
        $this->assertSame(1, DataRequestResponse::whereDate('due_at', '2038-01-17')->count());
    }

    #[Test]
    #[TestWith(['control'])]
    #[TestWith(['person'])]
    public function an_evidence_request_import_notices_a_change_after_the_preview(string $change): void
    {
        $this->actAsUserWith('List Audits', 'Read Audits', 'Update Audits', 'Create DataRequests', 'Update DataRequests');
        $audit = Audit::factory()->inProgress()->create(['audit_type' => 'standards', 'manager_id' => auth()->id()]);
        [$first, $second] = collect(['CTRL-1', 'CTRL-2'])->map(fn (string $code): AuditItem => AuditItem::factory()->for($audit)->forControl(Control::factory()->create(['code' => $code]))->create())->all();
        $assignee = User::factory()->create(['name' => 'Before']);
        $row = ['Audit ID' => $audit->id, 'Request ID' => null, 'Request Code' => 'IRL-1', 'Control Code' => 'CTRL-1, CTRL-2', 'Details' => 'Row', 'Assigned To' => $assignee->id, 'Due On' => '01/15/2031'];
        $page = Livewire::test(ImportIrl::class, ['record' => $audit->id])->set('irlData', [$row])->call('validateIrlFileData')->assertReturned(true);

        $change === 'control' ? $second->delete() : $assignee->forceDelete();

        $page->call('save')->assertOk()->assertNoRedirect()->assertNotified();
        $this->assertSame(0, DataRequest::count());
    }

    #[Test]
    public function an_evidence_request_import_follows_a_person_who_was_renamed(): void
    {
        [$audit, $row] = $this->importRow();
        $assignee = User::factory()->create(['name' => 'Before']);
        $page = Livewire::test(ImportIrl::class, ['record' => $audit->id])->set('irlData', [[...$row, 'Assigned To' => $assignee->id]])->call('validateIrlFileData')->assertReturned(true);

        $assignee->update(['name' => 'After']);

        $page->call('save')->assertRedirect();
        $this->assertSame($assignee->id, DataRequest::sole()->assigned_to_id);
        $this->assertSame($assignee->id, DataRequestResponse::sole()->requestee_id);
    }

    #[Test]
    #[TestWith(['CREATE', null])]
    #[TestWith(['UPDATE', null])]
    #[TestWith(['CREATE', 'first'])]
    #[TestWith(['UPDATE', 'second'])]
    public function an_evidence_request_import_tells_people_of_the_same_name_apart(string $action, ?string $deactivated): void
    {
        [$audit, $row] = $this->importRow();
        $people = ['first' => User::factory()->create(['name' => 'Alex Smith']), 'second' => User::factory()->create(['name' => 'Alex Smith'])];
        $second = $people['second']->id;

        if ($action === 'UPDATE') {
            $request = DataRequest::factory()->create(['audit_id' => $audit->id, 'assigned_to_id' => auth()->id()]);
            DataRequestResponse::factory()->create(['data_request_id' => $request->id, 'requestee_id' => auth()->id()]);
            $row['Request ID'] = (string) $request->id;
        }

        $page = Livewire::test(ImportIrl::class, ['record' => $audit->id])
            ->set('irlData', [[...$row, 'Assigned To' => (string) $second]])
            ->call('validateIrlFileData')
            ->assertReturned(true)
            ->assertSet('finalData.0._ACTION', $action)
            ->assertSee("Alex Smith (ID {$second})");

        if ($deactivated !== null) {
            $people[$deactivated]->delete();
        }

        $page->call('save')->assertRedirect();
        $this->assertSame($second, DataRequest::sole()->assigned_to_id);
        $this->assertSame($second, DataRequestResponse::sole()->requestee_id);
    }

    #[Test]
    public function an_evidence_request_import_only_accepts_the_exact_id_of_a_person(): void
    {
        [$audit, $row] = $this->importRow();
        $id = auth()->id();

        foreach (["{$id}abc", " {$id}", "0{$id}", '', 'Alex Smith', null] as $value) {
            Livewire::test(ImportIrl::class, ['record' => $audit->id])
                ->set('irlData', [[...$row, 'Assigned To' => $value]])
                ->call('validateIrlFileData')
                ->assertOk()
                ->assertReturned(false)
                ->assertSet('finalData.0._ACTION', 'ERROR');
        }
    }

    #[Test]
    public function an_evidence_request_import_refuses_a_code_that_two_items_have(): void
    {
        [$audit, $row] = $this->importRow();
        $page = Livewire::test(ImportIrl::class, ['record' => $audit->id])->set('irlData', [$row])->call('validateIrlFileData')->assertReturned(true);

        // Codes are only unique within a standard.
        AuditItem::factory()->for($audit)->forControl(Control::factory()->create(['code' => $row['Control Code']]))->create();

        $page->call('save')->assertOk()->assertNoRedirect()->assertNotified(
            Notification::make()
                ->title('Nothing was imported, because the file has invalid rows.')
                ->body('More than one item of this audit has the code CTRL-1.')
                ->danger()
        );
        $this->assertSame(0, DataRequest::count());

        Livewire::test(ImportIrl::class, ['record' => $audit->id])
            ->set('irlData', [$row])
            ->call('validateIrlFileData')
            ->assertReturned(false)
            ->assertSet('error_string', 'Row 0: more than one item of this audit has the code(s): CTRL-1');
    }

    #[Test]
    public function an_evidence_request_import_does_not_mix_up_codes_that_look_like_numbers(): void
    {
        [$audit, $row] = $this->importRow('1.1');
        $row = [...$row, 'Control Code' => '1.10'];
        Livewire::test(ImportIrl::class, ['record' => $audit->id])->set('irlData', [$row])->call('validateIrlFileData')->assertReturned(false);

        $item = AuditItem::factory()->for($audit)->forControl(Control::factory()->create(['code' => '1.10']))->create();

        Livewire::test(ImportIrl::class, ['record' => $audit->id])->set('irlData', [$row])->call('validateIrlFileData')->assertReturned(true)->call('save')->assertRedirect();
        $this->assertSame([$item->id], DataRequest::sole()->auditItems->modelKeys());
    }

    #[Test]
    public function an_evidence_request_import_does_not_match_an_item_without_a_subject(): void
    {
        [$audit, $row] = $this->importRow();
        AuditItem::factory()->for($audit)->create(['auditable_id' => null, 'auditable_type' => null]);

        Livewire::test(ImportIrl::class, ['record' => $audit->id])
            ->set('irlData', [[...$row, 'Control Code' => '']])
            ->call('validateIrlFileData')
            ->assertReturned(false);
    }

    /**
     * An audit that the current user manages, with one control, and a row of the file for it.
     *
     * @return array{Audit, array<string, mixed>}
     */
    private function importRow(string $code = 'CTRL-1'): array
    {
        $this->actAsUserWith('List Audits', 'Read Audits', 'Update Audits', 'Create DataRequests', 'Update DataRequests');
        $audit = Audit::factory()->inProgress()->create(['audit_type' => 'standards', 'manager_id' => auth()->id()]);
        AuditItem::factory()->for($audit)->forControl(Control::factory()->create(['code' => $code]))->create();

        return [$audit, ['Audit ID' => $audit->id, 'Request ID' => null, 'Request Code' => 'IRL-1', 'Control Code' => $code, 'Details' => 'Row', 'Assigned To' => auth()->id(), 'Due On' => '01/15/2031']];
    }

    #[Test]
    #[TestWith(['Control Code', ['CTRL-1']])]
    #[TestWith(['Control Code', 'CTRL-1, GONE'])]
    #[TestWith(['Control Code', 'GONE'])]
    #[TestWith(['Assigned To ID', 999999])]
    #[TestWith(['Assigned To ID', '1abc'])]
    #[TestWith(['Assigned To ID', ''])]
    #[TestWith(['Assigned To ID', [1]])]
    #[TestWith(['Assigned To ID', null, true])]
    #[TestWith(['Request Code', self::TOO_LONG])]
    #[TestWith(['Due On', ['01/15/2031']])]
    #[TestWith(['Due On', null, true])]
    #[TestWith(['Details', null, true])]
    public function an_evidence_request_import_refuses_rows_that_no_longer_match(string $field, mixed $value, bool $remove = false): void
    {
        $this->actAsUserWith('List Audits', 'Read Audits', 'Update Audits', 'Create DataRequests', 'Update DataRequests');
        $item = AuditItem::factory()
            ->for(Audit::factory()->inProgress()->state(['audit_type' => 'standards', 'manager_id' => auth()->id()]))
            ->forControl(Control::factory()->create(['code' => 'CTRL-1']))
            ->create();
        $row = ['_ACTION' => 'CREATE', 'Audit ID' => $item->audit_id, 'Request ID' => null, 'Request Code' => 'IRL-1', 'Control Code' => 'CTRL-1', 'Details' => 'Row', 'Assigned To' => auth()->user()->name, 'Assigned To ID' => auth()->id(), 'Due On' => '01/15/2031'];
        $changed = $remove ? array_diff_key($row, [$field => true]) : [...$row, $field => $value];
        $page = Livewire::test(ImportIrl::class, ['record' => $item->audit_id]);

        $page->set('finalData', [$row, $changed])->call('save')->assertOk()->assertNoRedirect()->assertNotified();
        $this->assertSame(0, DataRequest::count());

        $page->set('finalData', [$row])->call('save')->assertRedirect();
        $this->assertSame([$item->id], DataRequest::sole()->auditItems->modelKeys());
    }

    #[Test]
    #[TestWith([-2, 0])]
    #[TestWith([40, 40])]
    #[TestWith([99999999999, 100])]
    #[TestWith([PHP_INT_MAX, 100])]
    public function a_survey_score_stays_between_0_and_100(int $optionScore, int $expected): void
    {
        foreach ([QuestionType::SINGLE_CHOICE, QuestionType::MULTIPLE_CHOICE] as $type) {
            $this->assertSame($expected, $this->surveyScore($type, $optionScore), $type->value);
        }
    }

    private function surveyScore(QuestionType $type, int $optionScore): ?int
    {
        $user = User::factory()->create();
        $template = SurveyTemplate::create(['title' => 'Survey', 'status' => SurveyTemplateStatus::ACTIVE, 'created_by_id' => $user->id]);
        $question = $template->questions()->create([
            'question_text' => 'Which?',
            'question_type' => $type,
            'options' => ['A'],
            'risk_weight' => 100,
            'risk_impact' => RiskImpact::NEGATIVE,
            'option_scores' => ['A' => $optionScore],
        ]);
        $survey = Survey::create(['survey_template_id' => $template->id, 'title' => 'Survey', 'created_by_id' => $user->id]);
        $survey->answers()->create(['survey_question_id' => $question->id, 'answer_value' => 'A']);

        app(VendorRiskScoringService::class)->calculateSurveyScore($survey);

        return $survey->fresh()->risk_score;
    }
}
