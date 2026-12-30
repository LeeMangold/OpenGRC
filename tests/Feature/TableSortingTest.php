<?php

namespace Tests\Feature;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Enums\ResponseStatus;
use App\Enums\SurveyStatus;
use App\Enums\SurveyType;
use App\Filament\Resources\AuditResource\Pages\ViewAudit;
use App\Filament\Resources\AuditResource\RelationManagers\AuditItemRelationManager;
use App\Filament\Resources\AuditResource\RelationManagers\DataRequestsRelationManager;
use App\Filament\Resources\PolicyResource\Pages\EditPolicy;
use App\Filament\Resources\PolicyResource\RelationManagers\ImplementationsRelationManager;
use App\Models\Asset;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorUser;
use Filament\Facades\Filament;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Throwable;

/**
 * Every column is sortable unless its table says otherwise (FilamentDefaultsServiceProvider), so a
 * column that the database cannot sort by has to say so.
 */
class TableSortingTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<class-string<Model>, Model> */
    private array $records = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Gate::before(fn (): bool => true);

        // SQLite reads "name" as text when there is no such column, but not `name`.
        $connection = DB::connection();
        $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
        {
            protected function wrapValue($value): string
            {
                return $value === '*' ? $value : '`'.str_replace('`', '``', $value).'`';
            }
        });
    }

    #[Test]
    #[TestWith(['app'])]
    #[TestWith(['admin'])]
    #[TestWith(['vendor'])]
    public function every_sortable_column_can_be_sorted(string $panel): void
    {
        Filament::setCurrentPanel($panel);
        $vendor = Vendor::factory()->create();
        $panel === 'vendor'
            ? $this->actingAs(VendorUser::create(['vendor_id' => $vendor->id, 'name' => 'Contact', 'email' => 'contact@vendor.test', 'password' => 'password-123456']), 'vendor')
            : $this->actingAs(User::factory()->create());

        $sorted = 0;
        $failures = [];

        foreach ($this->tables() as [$component, $parameters]) {
            $page = Livewire::test($component, $parameters)->assertOk()->call('loadTable');

            foreach ($page->instance()->getTable()->getColumns() as $name => $column) {
                if (! $column->isSortable() || $column->isHidden()) {
                    continue;
                }

                $sorted++;

                try {
                    $page->call('sortTable', $name, 'desc')->assertOk();

                    // The page skips a column that the user has not switched on.
                    $query = $page->instance()->getTable()->getQuery()->clone();
                    $column->applyRelationshipAggregates($query);
                    $column->applySort($query)->limit(1)->get();
                } catch (Throwable $exception) {
                    $failures[] = "{$component} {$name}: {$exception->getMessage()}";
                }
            }
        }

        $this->assertGreaterThan(0, $sorted);
        $this->assertSame([], $failures, 'Give the column a query, sortable(query: ...), or make it sortable(false).');
    }

    #[Test]
    public function audit_items_are_sorted_by_their_subject(): void
    {
        $this->actAsAdministrator();
        $audit = Audit::factory()->inProgress()->create();
        $item = fn (Model $subject): AuditItem => AuditItem::factory()->for($audit)->create(['auditable_type' => $subject::class, 'auditable_id' => $subject->getKey()]);
        // The ids of the subjects say the opposite of their codes and titles.
        $controlB = $item(Control::factory()->create(['code' => 'C-2', 'title' => 'Alarm']));
        $controlA = $item(Control::factory()->create(['code' => 'C-1', 'title' => 'Badge']));
        $implementationB = $item(Implementation::factory()->create(['code' => 'I-2', 'title' => 'Camera']));
        $implementationA = $item(Implementation::factory()->create(['code' => 'I-1', 'title' => 'Door']));

        $page = Livewire::test(AuditItemRelationManager::class, ['ownerRecord' => $audit, 'pageClass' => ViewAudit::class])->assertOk();

        $page->sortTable('code')->assertCanSeeTableRecords([$implementationA, $implementationB, $controlA, $controlB], inOrder: true);
        $page->sortTable('code', 'desc')->assertCanSeeTableRecords([$controlB, $controlA, $implementationB, $implementationA], inOrder: true);
        $page->sortTable('title')->assertCanSeeTableRecords([$implementationB, $implementationA, $controlB, $controlA], inOrder: true);

        $kinds = fn (): array => $page->instance()->getTableRecords()->pluck('auditable_type')->unique()->values()->all();
        $page->sortTable('auditable.type');
        $this->assertSame([Control::class, Implementation::class], $kinds());
        $page->sortTable('auditable.type', 'desc');
        $this->assertSame([Implementation::class, Control::class], $kinds());
    }

    #[Test]
    public function data_requests_are_sorted_by_their_response(): void
    {
        $this->actAsAdministrator();
        $audit = Audit::factory()->inProgress()->create();
        $request = function (string $name, string $dueAt, ResponseStatus $status) use ($audit): DataRequest {
            $request = DataRequest::factory()->create(['audit_id' => $audit->id, 'audit_item_id' => null]);
            DataRequestResponse::factory()->create(['data_request_id' => $request->id, 'requestee_id' => User::factory()->create(['name' => $name])->id, 'due_at' => $dueAt, 'status' => $status]);

            return $request;
        };
        $second = $request('Bob', '2030-01-01', ResponseStatus::ACCEPTED);
        $first = $request('Ann', '2030-02-01', ResponseStatus::RESPONDED);
        $third = $request('Cid', '2030-03-01', ResponseStatus::PENDING);

        $page = Livewire::test(DataRequestsRelationManager::class, ['ownerRecord' => $audit, 'pageClass' => ViewAudit::class])->assertOk();

        foreach ([
            'responses.requestee.name' => [$first, $second, $third],
            'responses.due_at' => [$second, $first, $third],
            'responses.status' => [$second, $third, $first],
        ] as $column => $order) {
            $page->sortTable($column)->assertCanSeeTableRecords($order, inOrder: true);
            $page->sortTable($column, 'desc')->assertCanSeeTableRecords(array_reverse($order), inOrder: true);
        }

        // Its value is put together from two relations.
        $page->assertTableColumnExists('auditItems', fn (TextColumn $column): bool => ! $column->isSortable());
    }

    #[Test]
    public function implementations_of_a_policy_show_and_sort_by_their_owner(): void
    {
        $this->actAsAdministrator();
        $policy = Policy::factory()->create();
        [$bob, $ann] = array_map(fn (string $name): Implementation => Implementation::factory()->create(['implementation_owner_id' => User::factory()->create(['name' => $name])->id]), ['Bob', 'Ann']);
        $policy->implementations()->attach([$bob->id, $ann->id]);

        Livewire::test(ImplementationsRelationManager::class, ['ownerRecord' => $policy, 'pageClass' => EditPolicy::class])->assertOk()
            ->assertTableColumnFormattedStateSet('implementationOwner.name', 'Bob', $bob)
            ->sortTable('implementationOwner.name')->assertCanSeeTableRecords([$ann, $bob], inOrder: true);
    }

    private function actAsAdministrator(): void
    {
        Filament::setCurrentPanel('app');
        $this->actingAs(User::factory()->create());
    }

    /**
     * Every list page, relation manager, page and widget with a table in the current panel.
     *
     * @return list<array{class-string, array<string, mixed>}>
     */
    private function tables(): array
    {
        $tables = [];

        foreach (Filament::getCurrentPanel()->getResources() as $resource) {
            foreach ($resource::getPages() as $page) {
                if (is_subclass_of($page->getPage(), HasTable::class)) {
                    $tables[] = [$page->getPage(), []];
                }
            }

            foreach ($resource::getRelations() as $manager) {
                $tables[] = [$manager, ['ownerRecord' => $this->record($resource::getModel()), 'pageClass' => ($resource::getPages()['edit'] ?? $resource::getPages()['view'])->getPage()]];
            }
        }

        $components = [...Filament::getCurrentPanel()->getPages(), ...Filament::getCurrentPanel()->getWidgets()];

        // Pages place some widgets themselves, without the panel knowing them.
        if (Filament::getCurrentPanel()->getId() === 'app') {
            foreach ([...File::allFiles(app_path('Filament/Widgets')), ...File::allFiles(app_path('Livewire'))] as $file) {
                $components[] = 'App\\'.strtr(substr($file->getPathname(), strlen(app_path()) + 1, -4), '/', '\\');
            }
        }

        foreach (array_unique($components) as $component) {
            if (is_subclass_of($component, HasTable::class)) {
                $tables[] = [$component, []];
            }
        }

        return $tables;
    }

    /** @param  class-string<Model>  $model */
    private function record(string $model): Model
    {
        $creator = User::factory()->create();
        $template = fn (): SurveyTemplate => SurveyTemplate::create(['title' => 'Template', 'created_by_id' => $creator->id, 'type' => SurveyType::VENDOR_ASSESSMENT]);

        return $this->records[$model] ??= match ($model) {
            Asset::class => Asset::factory()->create(['asset_tag' => 'LAP-1', 'name' => 'Laptop']),
            Taxonomy::class => Taxonomy::whereNull('parent_id')->firstOrFail(),
            Role::class => Role::create(['name' => 'Role '.fake()->unique()->word(), 'guard_name' => 'web']),
            SurveyTemplate::class => $template(),
            Survey::class => Survey::create(['survey_template_id' => $template()->id, 'title' => 'Survey', 'created_by_id' => $creator->id, 'type' => SurveyType::VENDOR_ASSESSMENT, 'status' => SurveyStatus::SENT]),
            default => $model::factory()->create(),
        };
    }
}
