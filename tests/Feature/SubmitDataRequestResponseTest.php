<?php

namespace Tests\Feature;

use App\Enums\ResponseStatus;
use App\Filament\Resources\DataRequestResponseResource\Pages\EditDataRequestResponse;
use App\Models\DataRequestResponse;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SubmitDataRequestResponseTest extends TestCase
{
    use RefreshDatabase;

    protected User $requestee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('app'));

        $this->requestee = User::factory()->create();
        $this->requestee->assignRole(
            Role::create(['name' => 'Responder Only', 'guard_name' => 'web'])
                ->givePermissionTo(['List DataRequestResponses', 'Read DataRequestResponses'])
        );
    }

    protected function pendingResponse(): DataRequestResponse
    {
        return DataRequestResponse::factory()->pending()->create([
            'requestee_id' => $this->requestee->id,
        ]);
    }

    protected function submitAction(): TestAction
    {
        return TestAction::make('submit')->schemaComponent('form-actions', schema: 'content');
    }

    #[Test]
    public function submitting_without_a_response_shows_the_error_instead_of_opening_the_confirmation(): void
    {
        $response = $this->pendingResponse();

        Livewire::actingAs($this->requestee)
            ->test(EditDataRequestResponse::class, ['record' => $response->getRouteKey()])
            ->fillForm(['response' => null])
            ->mountAction($this->submitAction())
            ->assertHasErrors(['data.response'])
            ->assertActionNotMounted($this->submitAction());

        $this->assertSame(ResponseStatus::PENDING, $response->refresh()->status);
    }

    #[Test]
    public function submitting_with_a_response_marks_it_responded(): void
    {
        $response = $this->pendingResponse();

        Livewire::actingAs($this->requestee)
            ->test(EditDataRequestResponse::class, ['record' => $response->getRouteKey()])
            ->fillForm(['response' => '<p>Evidence attached.</p>'])
            ->callAction($this->submitAction())
            ->assertHasNoFormErrors();

        $response->refresh();
        $this->assertSame(ResponseStatus::RESPONDED, $response->status);
        $this->assertStringContainsString('Evidence attached.', (string) $response->response);
    }
}
