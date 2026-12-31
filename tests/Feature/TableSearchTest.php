<?php

namespace Tests\Feature;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Enums\SurveyStatus;
use App\Enums\SurveyType;
use App\Filament\Admin\Pages\ActivityLog;
use App\Filament\Admin\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\ImplementationResource\Pages\EditImplementation;
use App\Filament\Resources\ImplementationResource\RelationManagers\AssetsRelationManager;
use App\Filament\Resources\PermissionResource\Pages\ListPermissions;
use App\Filament\Resources\RiskResource\Pages\ViewRisk;
use App\Filament\Resources\RiskResource\RelationManagers\ImplementationsRelationManager as RiskImplementations;
use App\Filament\Resources\SurveyResource\Pages\ListSurveys;
use App\Filament\Resources\VendorResource\Pages\EditVendor;
use App\Filament\Resources\VendorResource\RelationManagers\ImplementationsRelationManager as VendorImplementations;
use App\Filament\Widgets\SurveysTableWidget;
use App\Models\Asset;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\Implementation;
use App\Models\Risk;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorUser;
use Database\Seeders\AssetTaxonomySeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\WalksTables;
use Tests\TestCase;
use Throwable;

/**
 * Every column is searchable unless its table says otherwise (FilamentDefaultsServiceProvider), and one
 * column that the database cannot search breaks the search of its whole table.
 */
class TableSearchTest extends TestCase
{
    use RefreshDatabase;
    use WalksTables;

    protected function setUp(): void
    {
        parent::setUp();

        $this->refuseUnknownColumns();
    }

    #[Test]
    #[TestWith(['app'])]
    #[TestWith(['admin'])]
    #[TestWith(['vendor'])]
    public function every_table_can_be_searched(string $panel): void
    {
        $this->openPanel($panel);

        // The kinds of a morph relation come from the records.
        activity()->causedBy(User::factory()->create())->performedOn(Control::factory()->create())->log('Tested');
        activity()->causedBy(VendorUser::create(['vendor_id' => Vendor::factory()->create()->id, 'name' => 'Contact', 'email' => 'other@vendor.test', 'password' => 'password-123456']))->log('Tested');
        AuditItem::factory()->create(['auditable_type' => Control::class, 'auditable_id' => Control::factory()]);
        AuditItem::factory()->create(['auditable_type' => Implementation::class, 'auditable_id' => Implementation::factory()]);

        $searched = 0;
        $failures = [];

        foreach ($this->tables() as [$component, $parameters]) {
            $page = Livewire::test($component, $parameters)->assertOk()->call('loadTable');

            // Column by column first, to name the one that fails.
            foreach ($page->instance()->getTable()->getColumns() as $name => $column) {
                if (! $column->isSearchable()) {
                    continue;
                }

                $searched++;

                try {
                    $query = $page->instance()->getTable()->getQuery()->clone();
                    // SQLite searches the alias of a count or a computed column, MySQL does not.
                    $query->select($query->getModel()->qualifyColumn('*'));
                    $isFirst = true;
                    $column->applySearchConstraint($query, 'needle', $isFirst)->limit(1)->get();

                    if ($column->isIndividuallySearchable()) {
                        $page->searchTableColumns([$name => 'needle'])->assertOk()->searchTableColumns([$name => null]);
                    }
                } catch (Throwable $exception) {
                    $failures[] = "{$component} {$name}: {$exception->getMessage()}";
                }
            }

            try {
                $page->searchTable('needle')->assertOk();
            } catch (Throwable $exception) {
                $failures[] = "{$component}: {$exception->getMessage()}";
            }
        }

        $this->assertGreaterThan(0, $searched);
        $this->assertSame([], $failures, 'Give the column a query, searchable(query: ...), or make it searchable(false).');
    }

    #[Test]
    #[TestWith([ListSurveys::class, true])]
    #[TestWith([SurveysTableWidget::class, false])]
    public function surveys_are_found_by_the_respondent_that_they_show(string $table, bool $showsEmailWithName): void
    {
        $this->openPanel('app');
        // The list of all surveys also searches the name of the creator.
        auth()->user()->update(['name' => 'Max Reed']);
        $template = SurveyTemplate::create(['title' => 'Template', 'created_by_id' => auth()->id(), 'type' => SurveyType::VENDOR_ASSESSMENT]);
        $assignee = User::factory()->create(['name' => 'Zoe Hall']);
        $survey = fn (array $values): Survey => Survey::create(['survey_template_id' => $template->id, 'title' => 'Survey', 'created_by_id' => auth()->id(), 'assigned_to_id' => $assignee->id, 'type' => SurveyType::VENDOR_ASSESSMENT, 'status' => SurveyStatus::SENT, ...$values]);
        $named = $survey(['respondent_name' => 'Ann Lee', 'respondent_email' => 'first@vendor.test']);
        $emailed = $survey(['respondent_email' => 'second@vendor.test']);
        $assigned = $survey([]);

        $page = Livewire::test($table)->assertOk()->call('loadTable');
        $found = fn (string $search): array => $page->searchTable($search)->instance()->getTableRecords()->pluck('id')->sort()->values()->all();

        $this->assertSame([$named->id], $found('Ann'));
        $this->assertSame([$emailed->id], $found('second@'));
        $this->assertSame($showsEmailWithName ? [$named->id] : [], $found('first@'));
        // The assignee of the others is not shown.
        $this->assertSame([$assigned->id], $found('Zoe'));
    }

    #[Test]
    public function users_and_permissions_are_found_by_their_roles(): void
    {
        $role = Role::create(['name' => 'Night Watch', 'guard_name' => 'web']);
        $permission = Permission::findOrCreate('Open Doors', 'web')->assignRole($role);
        $this->openPanel('admin');
        $watch = User::factory()->create()->assignRole($role);

        Livewire::test(ListUsers::class)->assertOk()->call('loadTable')->searchTable('Night W')
            ->assertCanSeeTableRecords([$watch])->assertCountTableRecords(1);

        Filament::setCurrentPanel('app');
        Livewire::test(ListPermissions::class)->assertOk()->call('loadTable')->searchTable('Night W')
            ->assertCanSeeTableRecords([$permission])->assertCountTableRecords(1);
    }

    #[Test]
    public function activities_are_found_by_who_did_them(): void
    {
        $this->openPanel('admin');
        $vendor = Vendor::factory()->create();
        $by = fn (Model $causer): Model => activity()->causedBy($causer)->log('Tested');
        $user = $by(User::factory()->create(['name' => 'Zoe Hall']));
        $contact = $by(VendorUser::create(['vendor_id' => $vendor->id, 'name' => 'Max Reed', 'email' => 'max@vendor.test', 'password' => 'password-123456']));
        $leaver = User::factory()->create(['name' => 'Ida Moss']);
        $left = $by($leaver);
        $leaver->delete();

        foreach (['Zoe Hall' => $user, 'Max Reed' => $contact, 'Ida Moss' => $left] as $name => $activity) {
            $page = Livewire::test(ActivityLog::class)->assertOk()->searchTable($name)
                ->assertCanSeeTableRecords([$activity])
                ->assertTableColumnFormattedStateSet('causer.name', $activity->is($left) ? 'Ida Moss (Deactivated)' : $name, $activity);
            $this->assertSame([$activity->id], $page->instance()->getTableRecords()->pluck('id')->all());
        }
    }

    #[Test]
    public function assets_of_an_implementation_show_and_are_found_by_what_they_are(): void
    {
        $this->openPanel('app');
        $this->seed(AssetTaxonomySeeder::class);
        $term = fn (string $slug, string $name): int => Taxonomy::firstOrCreate(['slug' => $slug], ['name' => $slug, 'type' => $slug])->children()->create(['name' => $name, 'type' => $slug])->id;
        $implementation = Implementation::factory()->create();
        $asset = Asset::factory()->create([
            'asset_tag' => 'A-1', 'name' => 'First', 'asset_type_id' => $term('asset-type', 'Mainframe'), 'status_id' => $term('asset-status', 'Mothballed'),
            'location_id' => $term('asset-location', 'Basement'), 'assigned_to_user_id' => User::factory()->create(['name' => 'Zoe Hall'])->id, 'current_value' => 1234,
        ]);
        $other = Asset::factory()->create(['asset_tag' => 'A-2', 'name' => 'Second']);
        $implementation->assets()->attach([$asset->id, $other->id]);

        $page = Livewire::test(AssetsRelationManager::class, ['ownerRecord' => $implementation, 'pageClass' => EditImplementation::class])->assertOk()
            ->assertTableColumnFormattedStateSet('current_value', '$1,234.00', $asset);

        foreach (['assetType.name' => 'Mainframe', 'status.name' => 'Mothballed', 'location.name' => 'Basement', 'assignedToUser.name' => 'Zoe Hall'] as $column => $value) {
            $page->assertTableColumnStateSet($column, $value, $asset)
                ->searchTable($value)->assertCanSeeTableRecords([$asset])->assertCanNotSeeTableRecords([$other]);
        }
    }

    #[Test]
    #[TestWith([RiskImplementations::class, Risk::class, ViewRisk::class])]
    #[TestWith([VendorImplementations::class, Vendor::class, EditVendor::class])]
    public function implementations_are_found_by_when_they_were_created_and_not_when_they_were_linked(string $table, string $model, string $page): void
    {
        $this->openPanel('app');
        $owner = $model::factory()->create();
        $old = Implementation::factory()->create(['created_at' => '2019-03-04 10:00:00', 'updated_at' => '2019-03-04 10:00:00']);
        $new = Implementation::factory()->create();
        $owner->implementations()->attach($old, ['created_at' => '2021-05-06 10:00:00']);
        $owner->implementations()->attach($new, ['created_at' => '2019-03-04 10:00:00']);

        Livewire::test($table, ['ownerRecord' => $owner, 'pageClass' => $page])->assertOk()->searchTable('2019-03-04')
            ->assertCanSeeTableRecords([$old])->assertCanNotSeeTableRecords([$new])
            ->searchTable('2021-05-06')->assertCanNotSeeTableRecords([$old, $new]);
    }
}
