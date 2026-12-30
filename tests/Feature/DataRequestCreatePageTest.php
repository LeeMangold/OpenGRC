<?php

namespace Tests\Feature;

use App\Filament\Resources\DataRequestResource\Pages\EditDataRequest;
use App\Filament\Resources\DataRequestResource\Pages\ListDataRequests;
use App\Models\AuditItem;
use App\Models\DataRequest;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * A data request belongs to an audit and is created on the page of that audit or of an audit item.
 * There is no page or button to create one alone, also not for someone who may create requests.
 */
class DataRequestCreatePageTest extends TestCase
{
    use RefreshDatabase;

    private DataRequest $dataRequest;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Filament::setCurrentPanel('app');

        $user = User::factory()->create();
        foreach (['List', 'Read', 'Create', 'Update'] as $ability) {
            $user->givePermissionTo(Permission::findOrCreate("{$ability} DataRequests", 'web'));
        }
        $this->actingAs($user);

        $item = AuditItem::factory()->create();
        $item->audit->members()->attach($user);
        $this->dataRequest = DataRequest::factory()->create(['audit_id' => $item->audit_id, 'audit_item_id' => $item->id, 'details' => '<p>Logs</p>']);
    }

    #[Test]
    public function there_is_no_create_page(): void
    {
        $this->get('/app/data-requests/create')->assertNotFound();

        $this->get("/app/data-requests/{$this->dataRequest->id}")->assertOk()->assertSee('Logs');
        $this->get("/app/data-requests/{$this->dataRequest->id}/edit")->assertOk()->assertSee('Logs');
    }

    #[Test]
    public function the_list_offers_no_create_button(): void
    {
        $this->assertTrue(auth()->user()->can('create', DataRequest::class));

        $this->get('/app/data-requests')->assertOk()->assertDontSee('data-requests/create');

        $page = Livewire::test(ListDataRequests::class)->assertOk()->call('loadTable');
        $page->assertActionDoesNotExist('create')->assertTableActionDoesNotExist('create');

        // Without the button, a request that names the action opens nothing either.
        $page->call('mountAction', 'create')->assertOk()->assertSet('mountedActions', []);
    }

    /**
     * The edit page only shows the request. What a client adds to its state is not saved.
     */
    #[Test]
    public function the_edit_page_changes_nothing(): void
    {
        $before = $this->dataRequest->fresh()->getAttributes();

        Livewire::test(EditDataRequest::class, ['record' => $this->dataRequest->id])->assertOk()
            ->set('data.audit_item_id', AuditItem::factory()->create()->id)
            ->set('data.audit_id', AuditItem::factory()->create()->audit_id)
            ->set('data.details', 'Forged')
            ->call('save')->assertHasNoErrors();

        $this->assertSame($before, $this->dataRequest->fresh()->getAttributes());
    }
}
