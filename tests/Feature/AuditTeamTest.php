<?php

namespace Tests\Feature;

use App\Enums\WorkflowStatus;
use App\Filament\Resources\AuditResource\Pages\EditAudit;
use App\Models\Audit;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CallsMcpTools;
use Tests\TestCase;

/**
 * The manager of an audit decides who is on its team, on the web page, in the REST API and over MCP.
 */
class AuditTeamTest extends TestCase
{
    use CallsMcpTools;
    use RefreshDatabase;

    private const HELP = 'Only the audit manager can change this.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->setUpMcp(seeded: false);
        Filament::setCurrentPanel('app');
    }

    #[Test]
    #[TestWith(['api'])]
    #[TestWith(['mcp'])]
    public function somebody_else_does_not_change_the_manager(string $surface): void
    {
        $manager = User::factory()->create();
        $member = $this->userWithPermissions(['Update Audits']);
        $audit = $this->audit($manager, $member);

        foreach ([$member->id, User::factory()->create()->id, null] as $managerId) {
            $this->change($surface, $member, $audit, ['title' => 'After', 'manager_id' => $managerId], allowed: false);
            $this->assertSame(['Before', $manager->id], [$audit->refresh()->title, $audit->manager_id]);
        }

        // Sending the manager back is no change.
        $this->change($surface, $member, $audit, ['title' => 'After', 'manager_id' => (string) $manager->id]);
        $this->assertSame(['After', $manager->id], [$audit->refresh()->title, $audit->manager_id]);
    }

    #[Test]
    #[TestWith(['api'])]
    #[TestWith(['mcp'])]
    public function the_manager_hands_the_audit_over_together_with_other_changes(string $surface): void
    {
        $manager = $this->userWithPermissions(['Update Audits']);
        $successor = User::factory()->create();
        $audit = $this->audit($manager);

        $this->change($surface, $manager, $audit, ['title' => 'After', 'status' => 'In Progress', 'manager_id' => $successor->id]);
        $this->assertSame(['After', WorkflowStatus::INPROGRESS, $successor->id], [$audit->refresh()->title, $audit->status, $audit->manager_id]);

        // From here on the successor decides.
        $this->change($surface, $manager, $audit, ['manager_id' => $manager->id], allowed: false);
        $this->assertSame($successor->id, $audit->refresh()->manager_id);
    }

    #[Test]
    #[TestWith(['api'])]
    #[TestWith(['mcp'])]
    public function an_audit_without_a_manager_gets_one_from_whoever_may_update_it(string $surface): void
    {
        $user = $this->userWithPermissions(['Update Audits']);
        $audit = $this->audit(null);

        $this->change($surface, $user, $audit, ['manager_id' => $user->id]);

        $this->assertSame($user->id, $audit->refresh()->manager_id);
    }

    #[Test]
    public function the_edit_page_keeps_the_team_for_somebody_else(): void
    {
        $manager = User::factory()->create();
        $member = $this->userWithPermissions(['Update Audits', 'Read Audits', 'List Audits']);
        $audit = $this->audit($manager, $member);
        $this->actingAs($member);

        Livewire::test(EditAudit::class, ['record' => $audit->getRouteKey()])
            ->assertFormFieldDisabled('manager_id')
            ->assertFormFieldDisabled('members')
            ->assertSee(self::HELP)
            // What a browser can send, whatever the page looks like.
            ->set('data.title', 'After')
            ->set('data.manager_id', $member->id)
            ->set('data.members', [User::factory()->create()->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['After', $manager->id], [$audit->refresh()->title, $audit->manager_id]);
        $this->assertSame([$member->id], $audit->members()->pluck('users.id')->all());
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function the_edit_page_changes_the_team_for_the_manager_or_when_there_is_none(bool $isManager): void
    {
        $user = $this->userWithPermissions(['Update Audits', 'Read Audits', 'List Audits']);
        [$successor, $member] = User::factory()->count(2)->create();
        $audit = $this->audit($isManager ? $user : null);
        $this->actingAs($user);

        Livewire::test(EditAudit::class, ['record' => $audit->getRouteKey()])
            ->assertFormFieldEnabled('manager_id')
            ->assertFormFieldEnabled('members')
            ->assertDontSee(self::HELP)
            ->fillForm(['title' => 'After', 'manager_id' => $successor->id, 'members' => [$member->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['After', $successor->id], [$audit->refresh()->title, $audit->manager_id]);
        $this->assertSame([$member->id], $audit->members()->pluck('users.id')->all());
    }

    #[Test]
    public function a_page_opened_before_the_handover_does_not_take_the_audit_back(): void
    {
        $manager = $this->userWithPermissions(['Update Audits', 'Read Audits', 'List Audits']);
        $successor = User::factory()->create();
        $audit = $this->audit($manager);
        $this->actingAs($manager);
        $page = Livewire::test(EditAudit::class, ['record' => $audit->getRouteKey()])->assertFormFieldEnabled('manager_id');

        $audit->update(['manager_id' => $successor->id]);
        $page->fillForm(['title' => 'After', 'members' => [$manager->id]])->call('save')->assertHasNoFormErrors();

        $this->assertSame(['After', $successor->id], [$audit->refresh()->title, $audit->manager_id]);
        $this->assertSame([], $audit->members()->pluck('users.id')->all());
    }

    #[Test]
    public function a_manager_who_is_set_while_another_page_is_saved_stays(): void
    {
        $manager = User::factory()->create();
        $audit = $this->audit(null);
        $user = $this->userWithPermissions(['Update Audits', 'Read Audits', 'List Audits']);
        $this->actingAs($user);
        $page = Livewire::test(EditAudit::class, ['record' => $audit->getRouteKey()])
            ->fillForm(['title' => 'After', 'manager_id' => $user->id, 'members' => [$user->id]]);

        // The request has read the audit by the time its transaction begins.
        $isSet = false;
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        Event::listen(TransactionBeginning::class, function () use (&$isSet, $audit, $manager): void {
            if (! $isSet) {
                $isSet = true;
                Audit::whereKey($audit->id)->update(['manager_id' => $manager->id, 'description' => 'Theirs']);
            }
        });
        $page->call('save')->assertHasNoFormErrors();

        $this->assertTrue($isSet);
        $this->assertSame(['After', $manager->id, 'Theirs'], [$audit->refresh()->title, $audit->manager_id, $audit->description]);
        $this->assertSame([], $audit->members()->pluck('users.id')->all());

        // SQLite has no locks on rows.
        if (DB::getDriverName() === 'mysql') {
            $this->assertNotEmpty(preg_grep('/^select \* from `audits` .* for update$/', $queries));
        }
    }

    private function audit(?User $manager, User ...$members): Audit
    {
        $audit = Audit::factory()->create(['title' => 'Before', 'description' => 'Before', 'manager_id' => $manager?->id, 'status' => WorkflowStatus::NOTSTARTED]);
        $audit->members()->attach(collect($members)->pluck('id'));

        return $audit;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function change(string $surface, User $user, Audit $audit, array $values, bool $allowed = true): void
    {
        if ($surface === 'mcp') {
            $result = $this->callTool($user, 'ManageAudit', ['action' => 'update', 'id' => $audit->id, 'data' => $values], $allowed);

            if (! $allowed) {
                $this->assertStringStartsWith('You do not have permission to update this Audit', $result['error']);
            }

            return;
        }

        Sanctum::actingAs($user);
        $this->putJson("/api/audits/{$audit->id}", $values)->assertStatus($allowed ? 200 : 403);
    }
}
