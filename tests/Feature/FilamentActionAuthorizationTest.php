<?php

namespace Tests\Feature;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Enums\DocumentType;
use App\Enums\MitigationType;
use App\Enums\StandardStatus;
use App\Filament\Pages\Import;
use App\Filament\Resources\ApplicationResource\Pages\ListApplications;
use App\Filament\Resources\AssetResource\Pages\ListAssets;
use App\Filament\Resources\ControlResource\Pages\ListControls;
use App\Filament\Resources\ImplementationResource\Pages\ListImplementations;
use App\Filament\Resources\PolicyResource\Pages\ListPolicies;
use App\Filament\Resources\PolicyResource\Pages\ViewPolicy;
use App\Filament\Resources\PolicyResource\Pages\ViewPolicyDetails;
use App\Filament\Resources\PolicyResource\RelationManagers\ExceptionsRelationManager;
use App\Filament\Resources\ProgramResource\Pages\ListPrograms;
use App\Filament\Resources\RiskResource\Pages\ListRisks;
use App\Filament\Resources\RiskResource\Pages\ViewRisk;
use App\Filament\Resources\RiskResource\RelationManagers\MitigationsRelationManager;
use App\Filament\Resources\StandardResource\Pages\ListStandards;
use App\Filament\Resources\VendorResource\Pages\ListVendors;
use App\Models\Application;
use App\Models\Asset;
use App\Models\Control;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\PolicyException;
use App\Models\Program;
use App\Models\Risk;
use App\Models\Standard;
use App\Models\User;
use App\Models\Vendor;
use Closure;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ActionCase;
use Tests\Support\CallsFilamentActions;
use Tests\TestCase;

class FilamentActionAuthorizationTest extends TestCase
{
    use CallsFilamentActions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFilamentActions();
    }

    /**
     * @return array<string, array{Closure(self): ActionCase}>
     */
    public static function actions(): array
    {
        return [
            'standard set_in_scope' => [function (): ActionCase {
                $standard = Standard::factory()->create(['status' => StandardStatus::DRAFT]);

                return new ActionCase(
                    ListStandards::class,
                    TestAction::make('set_in_scope')->table($standard),
                    ['Update Standards'],
                    fn () => self::assertSame(StandardStatus::IN_SCOPE, $standard->fresh()->status),
                );
            }],
            'standard set_out_scope' => [function (): ActionCase {
                $standard = Standard::factory()->create(['status' => StandardStatus::IN_SCOPE]);

                return new ActionCase(
                    ListStandards::class,
                    TestAction::make('set_out_scope')->table($standard),
                    ['Update Standards'],
                    fn () => self::assertSame(StandardStatus::DRAFT, $standard->fresh()->status),
                );
            }],
            'policy updateDocumentType' => [fn (): ActionCase => self::policyBulk(
                'updateDocumentType', 'document_type', DocumentType::Procedure->value,
            )],
            'policy updateStatus' => [fn (): ActionCase => self::policyBulk(
                'updateStatus', 'status_id', self::term('policy-status')->id,
            )],
            'policy updateDepartment' => [fn (): ActionCase => self::policyBulk(
                'updateDepartment', 'department_id', self::term('department')->id,
            )],
            'policy updateScope' => [fn (): ActionCase => self::policyBulk(
                'updateScope', 'scope_id', self::term('policy-scope')->id,
            )],
            'policy updateOwner' => [fn (): ActionCase => self::policyBulk(
                'updateOwner', 'owner_id', User::factory()->create()->id,
            )],
            'risk applyMitigation' => [function (): ActionCase {
                $risk = Risk::factory()->create();

                return new ActionCase(
                    ViewRisk::class,
                    'applyMitigation',
                    ['Update Risks'],
                    fn () => self::assertSame('Patch it', $risk->mitigations()->sole()->description),
                    ['record' => $risk->id],
                    ['description' => 'Patch it', 'strategy' => MitigationType::MITIGATE->value],
                );
            }],
            'risk mitigation create' => [function (): ActionCase {
                $risk = Risk::factory()->create();

                return new ActionCase(
                    MitigationsRelationManager::class,
                    TestAction::make('create')->table(),
                    ['Update Risks'],
                    fn () => self::assertSame(1, $risk->mitigations()->count()),
                    ['ownerRecord' => $risk, 'pageClass' => ViewRisk::class],
                    ['description' => 'Patch it', 'strategy' => MitigationType::MITIGATE->value],
                );
            }],
            'risk mitigation edit' => [function (): ActionCase {
                [$risk, $mitigation] = self::mitigation();

                return new ActionCase(
                    MitigationsRelationManager::class,
                    TestAction::make('edit')->table($mitigation),
                    ['Update Risks'],
                    fn () => self::assertSame('Rewritten', $mitigation->fresh()->description),
                    ['ownerRecord' => $risk, 'pageClass' => ViewRisk::class],
                    ['description' => 'Rewritten'],
                );
            }],
            'risk mitigation delete' => [function (): ActionCase {
                [$risk, $mitigation] = self::mitigation();

                return new ActionCase(
                    MitigationsRelationManager::class,
                    TestAction::make('delete')->table($mitigation),
                    ['Update Risks'],
                    fn () => self::assertModelGone($mitigation),
                    ['ownerRecord' => $risk, 'pageClass' => ViewRisk::class],
                );
            }],
            'risk mitigation bulk delete' => [function (): ActionCase {
                [$risk, $mitigation] = self::mitigation();

                return new ActionCase(
                    MitigationsRelationManager::class,
                    TestAction::make('delete')->table()->bulk(),
                    ['Update Risks'],
                    fn () => self::assertModelGone($mitigation),
                    ['ownerRecord' => $risk, 'pageClass' => ViewRisk::class],
                    selected: [$mitigation],
                );
            }],
            'policy exception delete' => [function (): ActionCase {
                $exception = PolicyException::factory()->create();

                return new ActionCase(
                    ExceptionsRelationManager::class,
                    TestAction::make('delete')->table($exception),
                    ['Update Policies'],
                    fn () => self::assertModelGone($exception),
                    ['ownerRecord' => $exception->policy, 'pageClass' => ViewPolicyDetails::class],
                );
            }],
            'policy exception bulk delete' => [function (): ActionCase {
                $exception = PolicyException::factory()->create();

                return new ActionCase(
                    ExceptionsRelationManager::class,
                    TestAction::make('delete')->table()->bulk(),
                    ['Update Policies'],
                    fn () => self::assertModelGone($exception),
                    ['ownerRecord' => $exception->policy, 'pageClass' => ViewPolicyDetails::class],
                    selected: [$exception],
                );
            }],
            'policy exception edit' => [function (): ActionCase {
                $exception = PolicyException::factory()->create();

                return new ActionCase(
                    ExceptionsRelationManager::class,
                    TestAction::make('edit')->table($exception),
                    ['Update Policies'],
                    fn () => self::assertSame('Rewritten', $exception->fresh()->name),
                    ['ownerRecord' => $exception->policy, 'pageClass' => ViewPolicyDetails::class],
                    ['name' => 'Rewritten'],
                );
            }],
        ];
    }

    /**
     * Bulk delete on every resource list. No role below Super Admin is seeded with a Delete permission.
     *
     * @return array<string, array{class-string, class-string<Model>, string}>
     */
    public static function bulkDeletes(): array
    {
        return [
            'standards' => [ListStandards::class, Standard::class, 'Delete Standards'],
            'controls' => [ListControls::class, Control::class, 'Delete Controls'],
            'implementations' => [ListImplementations::class, Implementation::class, 'Delete Implementations'],
            'policies' => [ListPolicies::class, Policy::class, 'Delete Policies'],
            'risks' => [ListRisks::class, Risk::class, 'Delete Risks'],
            'programs' => [ListPrograms::class, Program::class, 'Delete Programs'],
            'assets' => [ListAssets::class, Asset::class, 'Delete Assets'],
            'applications' => [ListApplications::class, Application::class, 'Delete Applications'],
            'vendors' => [ListVendors::class, Vendor::class, 'Delete Vendors'],
        ];
    }

    #[Test]
    #[DataProvider('actions')]
    public function an_action_is_refused_without_its_ability(Closure $case): void
    {
        $this->assertActionRefused($case($this));
    }

    #[Test]
    #[DataProvider('actions')]
    public function an_action_works_with_exactly_its_ability(Closure $case): void
    {
        $this->assertActionPermitted($case($this));
    }

    /**
     * @param  class-string  $page
     * @param  class-string<Model>  $model
     */
    #[Test]
    #[DataProvider('bulkDeletes')]
    public function bulk_delete_needs_the_delete_permission(string $page, string $model, string $permission): void
    {
        $records = collect([self::make($model), self::make($model)]);
        $case = new ActionCase(
            $page,
            TestAction::make('delete')->table()->bulk(),
            [$permission],
            fn () => $records->each(fn (Model $record) => self::assertModelGone($record)),
            selected: $records->all(),
        );

        $this->assertActionRefused($case);
        $this->assertActionPermitted($case);
    }

    /**
     * @param  class-string  $page
     * @param  class-string<Model>  $model
     */
    #[Test]
    #[DataProvider('trashedBulkActions')]
    public function bulk_restore_and_force_delete_need_their_permission(string $page, string $model, string $action, string $permission): void
    {
        $record = self::make($model);
        $record->delete();
        $case = new ActionCase(
            $page,
            TestAction::make($action)->table()->bulk(),
            [$permission],
            fn () => $action === 'restore'
                ? self::assertFalse($record->fresh()->trashed())
                : self::assertNull($model::withTrashed()->find($record->getKey())),
            selected: [$record],
        );

        $user = $this->regularUser();
        $page = $this->open($case, $user)->set('tableFilters.trashed.value', '0');
        $before = $this->databaseFingerprint();
        $this->forceAction($page, $case->action, selected: $case->selected);
        $this->assertDatabaseUnchanged($before);

        $this->grant($user, [$permission]);
        $page = $this->open($case, $user->fresh())->set('tableFilters.trashed.value', '0');
        $this->forceAction($page, $case->action, selected: $case->selected);
        ($case->succeeded)($user);
    }

    /**
     * @return array<string, array{class-string, class-string<Model>, string, string}>
     */
    public static function trashedBulkActions(): array
    {
        return [
            'standards restore' => [ListStandards::class, Standard::class, 'restore', 'Update Standards'],
            'standards force delete' => [ListStandards::class, Standard::class, 'forceDelete', 'Delete Standards'],
            'controls restore' => [ListControls::class, Control::class, 'restore', 'Update Controls'],
            'controls force delete' => [ListControls::class, Control::class, 'forceDelete', 'Delete Controls'],
            'implementations restore' => [ListImplementations::class, Implementation::class, 'restore', 'Update Implementations'],
            'implementations force delete' => [ListImplementations::class, Implementation::class, 'forceDelete', 'Delete Implementations'],
            'policies restore' => [ListPolicies::class, Policy::class, 'restore', 'Update Policies'],
            'policies force delete' => [ListPolicies::class, Policy::class, 'forceDelete', 'Delete Policies'],
            'assets restore' => [ListAssets::class, Asset::class, 'restore', 'Update Assets'],
            'assets force delete' => [ListAssets::class, Asset::class, 'forceDelete', 'Delete Assets'],
        ];
    }

    #[Test]
    public function the_import_page_needs_the_right_to_create_and_change_what_it_imports(): void
    {
        $this->actingAs($this->regularUser());
        Livewire::test(Import::class)->assertForbidden();

        // Passes the page gate for one type, and must still be refused the other.
        $this->actingAs($this->regularUser(['Create Controls', 'Update Controls']));
        $page = Livewire::test(Import::class);
        $page->assertOk();
        $before = $this->databaseFingerprint();

        $page->set('import_type', 'implementations')
            ->set('finalData', [['_ACTION' => 'CREATE', 'code' => 'IMP-1', 'title' => 'Planted', 'details' => 'x', 'notes' => '', 'status' => 'Full']])
            ->call('save')
            ->assertForbidden();

        $this->assertDatabaseUnchanged($before);
    }

    #[Test]
    public function the_import_page_only_reads_the_uploaded_file(): void
    {
        $this->actingAs($this->regularUser(['Create Controls', 'Update Controls']));
        $standard = Standard::factory()->create();
        $csv = "code,title,standard_code\nCTRL-1,Uploaded,{$standard->code}\n";

        Livewire::test(Import::class)
            ->set('data_file', [UploadedFile::fake()->createWithContent('controls.csv', $csv)])
            ->assertSet('isDataFileValid', true)
            ->assertSet('finalData.0.title', 'Uploaded')
            ->call('save');
        $this->assertSame('Uploaded', Control::where('code', 'CTRL-1')->sole()->title);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(Import::class)->set('data_file_path', base_path('.env'));
    }

    #[Test]
    public function a_reader_can_still_download_a_policy(): void
    {
        $policy = Policy::factory()->create();
        $this->actingAs($this->regularUser());

        Livewire::test(ViewPolicy::class, ['record' => $policy->id])
            ->assertActionVisible('download_policy')
            ->callAction('download_policy')
            ->assertFileDownloaded();
    }

    protected static function policyBulk(string $action, string $column, mixed $value): ActionCase
    {
        $policies = Policy::factory()->count(2)->create(['document_type' => DocumentType::Policy]);

        return new ActionCase(
            ListPolicies::class,
            TestAction::make($action)->table()->bulk(),
            ['Update Policies'],
            function () use ($policies, $column, $value): void {
                foreach ($policies as $policy) {
                    self::assertEquals($value, $policy->fresh()->getRawOriginal($column));
                }
            },
            data: [$column => $value],
            selected: $policies->all(),
        );
    }

    protected static function term(string $slug): Taxonomy
    {
        $parent = Taxonomy::where('slug', $slug)->first()
            ?? Taxonomy::create(['name' => $slug, 'slug' => $slug, 'type' => $slug]);

        return Taxonomy::create(['name' => "$slug term", 'slug' => "$slug-term", 'type' => $slug, 'parent_id' => $parent->id]);
    }

    /**
     * @return array{Risk, Model}
     */
    protected static function mitigation(): array
    {
        $risk = Risk::factory()->create();

        return [$risk, $risk->mitigations()->create([
            'description' => 'Original',
            'strategy' => MitigationType::MITIGATE,
            'date_implemented' => now(),
        ])];
    }

    /**
     * @param  class-string<Model>  $model
     */
    protected static function make(string $model): Model
    {
        // The asset factory leaves out the one column the table insists on.
        return $model::factory()->create($model === Asset::class ? ['name' => 'Laptop', 'asset_tag' => uniqid('AST-')] : []);
    }

    protected static function assertModelGone(Model $record): void
    {
        self::assertNull($record->newQuery()->find($record->getKey()));
    }
}
