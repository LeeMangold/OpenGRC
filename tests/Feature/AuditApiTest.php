<?php

namespace Tests\Feature;

use App\Enums\WorkflowStatus;
use App\Filament\Resources\AuditResource\Pages\CreateAudit;
use App\Models\Audit;
use App\Models\Control;
use App\Models\Standard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AuditApiTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_AUDIT = ['title' => 'Audit', 'audit_type' => 'standards', 'start_date' => '2025-01-01', 'end_date' => '2025-06-01'];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(config('filesystems.default'));
    }

    #[Test]
    public function an_audit_comes_with_its_standard_for_a_caller_who_may_list_standards(): void
    {
        $this->actAsUserWith('List Audits', 'Read Audits', 'List Standards');
        $audit = $this->auditOf($standard = Standard::factory()->create(['name' => 'Named standard']));

        foreach (["/api/audits/$audit->id", "/api/audits/$audit->id?with=standard", "/api/audits/$audit->id?with_details=1"] as $url) {
            $this->getJson($url)->assertOk()->assertJsonPath('data.standard.id', $standard->id)->assertJsonPath('data.standard.name', 'Named standard');
        }

        $this->getJson('/api/audits')->assertOk()->assertJsonPath('data.0.standard.id', $standard->id);
    }

    #[Test]
    public function an_audit_does_not_show_its_standard_to_a_caller_who_may_not_list_standards(): void
    {
        $this->actAsUserWith('List Audits', 'Read Audits', 'Create Audits', 'Update Audits');
        $audit = $this->auditOf($standard = Standard::factory()->create(['name' => 'Named standard']));

        $this->getJson("/api/audits/$audit->id?with=standard")->assertForbidden()->assertDontSee('Named standard');

        $responses = [
            $this->getJson('/api/audits')->assertOk(),
            $this->getJson("/api/audits/$audit->id")->assertOk(),
            $this->getJson("/api/audits/$audit->id?with_details=1")->assertOk(),
            $this->putJson("/api/audits/$audit->id", ['title' => 'Renamed'])->assertOk(),
            $this->postJson('/api/audits', [...self::NEW_AUDIT, 'sid' => $standard->id])->assertCreated(),
        ];

        foreach ($responses as $response) {
            $response->assertDontSee('Named standard');
            $this->assertArrayNotHasKey('standard', $response->json('data.0') ?? $response->json('data'));
        }
    }

    #[Test]
    public function an_audit_of_a_deleted_standard_has_none(): void
    {
        $this->actAsUserWith('Read Audits', 'List Standards');
        $audit = $this->auditOf($standard = Standard::factory()->create());
        $standard->delete();

        $this->getJson("/api/audits/$audit->id")->assertOk()->assertJsonPath('data.standard', null);
    }

    #[Test]
    #[TestWith([WorkflowStatus::NOTSTARTED, 'In Progress'])]
    #[TestWith([WorkflowStatus::INPROGRESS, 'Completed'])]
    #[TestWith([WorkflowStatus::INPROGRESS, 'Not Started'])]
    public function only_the_manager_changes_the_status_of_an_audit(WorkflowStatus $current, string $status): void
    {
        $user = $this->actAsUserWith('Read Audits', 'Update Audits');
        $audit = Audit::factory()->create(['status' => $current, 'manager_id' => User::factory()->create()->id]);
        $audit->refresh()->members()->attach($user);
        $url = "/api/audits/$audit->id";

        $this->putJson($url, ['status' => $status, 'title' => 'Renamed'])->assertForbidden();
        // The manager is who it was before the call.
        $this->putJson($url, ['status' => $status, 'manager_id' => $user->id])->assertForbidden();
        $this->assertEquals($audit->getAttributes(), $audit->fresh()->getAttributes());

        // The same status is not a change.
        $this->putJson($url, ['status' => $current->value, 'title' => 'Renamed'])->assertOk();
        $this->putJson($url, $this->getJson($url)->assertOk()->json('data'))->assertOk();
        $this->assertSame([$current, 'Renamed'], [$audit->refresh()->status, $audit->title]);

        $audit->update(['manager_id' => $user->id]);
        $this->putJson($url, ['status' => $status])->assertOk()->assertJsonPath('data.status', $status);
        $this->assertSame($status, $audit->refresh()->status->value);
    }

    #[Test]
    public function the_manager_still_needs_the_permission_to_update_audits(): void
    {
        $user = $this->actAsUserWith('Read Audits');
        $audit = Audit::factory()->create(['status' => WorkflowStatus::NOTSTARTED, 'manager_id' => $user->id]);

        $this->putJson("/api/audits/$audit->id", ['status' => 'In Progress'])->assertForbidden();
        $this->assertSame(WorkflowStatus::NOTSTARTED, $audit->refresh()->status);
    }

    #[Test]
    public function only_the_manager_creates_an_audit_that_has_started(): void
    {
        $user = $this->actAsUserWith('Create Audits');
        $other = User::factory()->create();

        foreach (['In Progress', 'Completed', 'Unknown'] as $status) {
            $this->postJson('/api/audits', [...self::NEW_AUDIT, 'status' => $status])->assertForbidden();
            $this->postJson('/api/audits', [...self::NEW_AUDIT, 'status' => $status, 'manager_id' => $other->id])->assertForbidden();
        }
        $this->assertSame(0, Audit::count());

        $this->postJson('/api/audits', [...self::NEW_AUDIT, 'manager_id' => $other->id])->assertCreated();
        $this->postJson('/api/audits', [...self::NEW_AUDIT, 'status' => 'Not Started', 'manager_id' => $other->id])->assertCreated();
        $this->postJson('/api/audits', [...self::NEW_AUDIT, 'status' => 'In Progress', 'manager_id' => $user->id])->assertCreated();
        $this->postJson('/api/audits', [...self::NEW_AUDIT, 'status' => 'In Progress', 'manager_id' => (string) $user->id])->assertCreated();

        $this->assertSame(
            [WorkflowStatus::NOTSTARTED, WorkflowStatus::NOTSTARTED, WorkflowStatus::INPROGRESS, WorkflowStatus::INPROGRESS],
            Audit::orderBy('id')->get()->map(fn (Audit $audit): mixed => $audit->status)->all(),
        );
    }

    #[Test]
    public function an_audit_from_the_web_form_has_not_started(): void
    {
        $user = $this->userWith('List Audits', 'Read Audits', 'Create Audits');
        $control = Control::factory()->for(Standard::factory()->create(['status' => 'In Scope']))->create();
        $form = [...self::NEW_AUDIT, 'sid' => $control->standard_id, 'manager_id' => User::factory()->create()->id, 'controls' => [$control->id]];

        Livewire::actingAs($user)
            ->test(CreateAudit::class)
            ->fillForm(['audit_type' => 'standards'])
            ->fillForm($form)
            ->set('data.status', 'Completed')
            ->call('create')
            ->assertHasNoFormErrors();

        $audit = Audit::sole();
        $this->assertSame([WorkflowStatus::NOTSTARTED, 1], [$audit->status, $audit->auditItems()->count()]);
    }

    private function auditOf(Standard $standard): Audit
    {
        return Audit::factory()->create(['sid' => $standard->id]);
    }

    private function actAsUserWith(string ...$permissions): User
    {
        Sanctum::actingAs($user = $this->userWith(...$permissions));

        return $user;
    }

    private function userWith(string ...$permissions): User
    {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }
}
