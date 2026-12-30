<?php

namespace Tests\Feature;

use App\Enums\ResponseStatus;
use App\Filament\Resources\AuditResource\Pages\ViewAudit;
use App\Filament\Resources\AuditResource\RelationManagers\AuditItemRelationManager;
use App\Filament\Resources\AuditResource\RelationManagers\DataRequestsRelationManager;
use App\Filament\Resources\PolicyResource\Pages\EditPolicy;
use App\Filament\Resources\PolicyResource\RelationManagers\ImplementationsRelationManager;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\User;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\WalksTables;
use Tests\TestCase;
use Throwable;

/**
 * Every column is sortable unless its table says otherwise (FilamentDefaultsServiceProvider), so a
 * column that the database cannot sort by has to say so.
 */
class TableSortingTest extends TestCase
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
    public function every_sortable_column_can_be_sorted(string $panel): void
    {
        $this->openPanel($panel);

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
        $this->openPanel('app');
        $audit = Audit::factory()->inProgress()->create();
        $item = fn (Model $subject): AuditItem => AuditItem::factory()->for($audit)->create(['auditable_type' => $subject::class, 'auditable_id' => $subject->getKey()]);
        // The ids of the subjects say the opposite of their codes, and the two kinds alternate.
        $fourth = $item(Control::factory()->create(['code' => 'A-4', 'title' => 'Alarm']));
        $second = $item(Control::factory()->create(['code' => 'A-2', 'title' => 'Camera']));
        $third = $item(Implementation::factory()->create(['code' => 'A-3', 'title' => 'Badge']));
        $first = $item(Implementation::factory()->create(['code' => 'A-1', 'title' => 'Door']));

        $page = Livewire::test(AuditItemRelationManager::class, ['ownerRecord' => $audit, 'pageClass' => ViewAudit::class])->assertOk();

        $page->sortTable('code')->assertCanSeeTableRecords([$first, $second, $third, $fourth], inOrder: true);
        $page->sortTable('code', 'desc')->assertCanSeeTableRecords([$fourth, $third, $second, $first], inOrder: true);
        $page->sortTable('title')->assertCanSeeTableRecords([$fourth, $third, $second, $first], inOrder: true);
        $page->sortTable('title', 'desc')->assertCanSeeTableRecords([$first, $second, $third, $fourth], inOrder: true);

        $kinds = fn (): array => $page->instance()->getTableRecords()->pluck('auditable_type')->unique()->values()->all();
        $page->sortTable('auditable.type');
        $this->assertSame([Control::class, Implementation::class], $kinds());
        $page->sortTable('auditable.type', 'desc');
        $this->assertSame([Implementation::class, Control::class], $kinds());
    }

    #[Test]
    public function data_requests_are_sorted_by_their_response(): void
    {
        $this->openPanel('app');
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
        $this->openPanel('app');
        $policy = Policy::factory()->create();
        [$bob, $ann] = array_map(fn (string $name): Implementation => Implementation::factory()->create(['implementation_owner_id' => User::factory()->create(['name' => $name])->id]), ['Bob', 'Ann']);
        $policy->implementations()->attach([$bob->id, $ann->id]);

        Livewire::test(ImplementationsRelationManager::class, ['ownerRecord' => $policy, 'pageClass' => EditPolicy::class])->assertOk()
            ->assertTableColumnFormattedStateSet('implementationOwner.name', 'Bob', $bob)
            ->sortTable('implementationOwner.name')->assertCanSeeTableRecords([$ann, $bob], inOrder: true);
    }
}
