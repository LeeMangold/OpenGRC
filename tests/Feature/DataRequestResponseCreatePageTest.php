<?php

namespace Tests\Feature;

use App\Filament\Resources\DataRequestResponseResource\Pages\ListDataRequestResponses;
use App\Models\AuditItem;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * A response belongs to a data request and is created with it. There is no page or button to
 * create one alone, also not for someone who may create responses through the API.
 */
class DataRequestResponseCreatePageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Filament::setCurrentPanel('app');

        $this->user = User::factory()->create();
        foreach (['List', 'Read', 'Create'] as $ability) {
            $this->user->givePermissionTo(Permission::findOrCreate("{$ability} DataRequestResponses", 'web'));
        }
        $this->actingAs($this->user);
    }

    #[Test]
    public function there_is_no_create_page(): void
    {
        $item = AuditItem::factory()->create();
        $response = DataRequestResponse::factory()->create([
            'requestee_id' => $this->user->id,
            'data_request_id' => DataRequest::factory()->create(['audit_id' => $item->audit_id, 'audit_item_id' => $item->id])->id,
        ]);

        $this->get('/app/data-request-responses/create')->assertNotFound();

        $this->get("/app/data-request-responses/{$response->id}")->assertOk();
        $this->get("/app/data-request-responses/{$response->id}/edit")->assertOk();
        $this->assertSame(1, DataRequestResponse::count());
    }

    #[Test]
    public function the_list_offers_no_create_button(): void
    {
        $this->assertTrue($this->user->can('create', DataRequestResponse::class));

        $this->get('/app/data-request-responses')->assertOk()->assertDontSee('data-request-responses/create');

        $page = Livewire::test(ListDataRequestResponses::class)->assertOk()->call('loadTable');
        $page->assertActionDoesNotExist('create')->assertTableActionDoesNotExist('create');

        // Without the button, a request that names the action opens nothing either.
        $page->call('mountAction', 'create')->assertOk()->assertSet('mountedActions', []);
    }
}
