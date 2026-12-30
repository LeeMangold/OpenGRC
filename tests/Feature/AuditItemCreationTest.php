<?php

namespace Tests\Feature;

use App\Enums\Applicability;
use App\Enums\Effectiveness;
use App\Enums\WorkflowStatus;
use App\Filament\Resources\AuditItemResource;
use App\Filament\Resources\AuditItemResource\Pages\CreateAuditItem;
use App\Filament\Resources\AuditItemResource\Pages\EditAuditItem;
use App\Filament\Resources\AuditItemResource\Pages\ListAuditItems;
use App\Filament\Resources\AuditResource\Pages\ViewAudit;
use App\Filament\Resources\AuditResource\RelationManagers\AuditItemRelationManager;
use App\Filament\Resources\AuditResource\RelationManagers\DataRequestsRelationManager;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\Implementation;
use App\Models\Program;
use App\Models\Risk;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Laravel\Sanctum\Sanctum;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * An audit item is about a control or an implementation that fits its audit, and only the team of
 * that audit adds one, whether on the web, through the API or through MCP.
 */
class AuditItemCreationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('app');
    }

    private function userWith(string ...$permissions): User
    {
        $user = User::factory()->create(['password_reset_required' => false]);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    /** A member of another audit, who may create audit items but is not on the team of the audit under test. */
    private function memberOfAnotherAudit(): User
    {
        $user = $this->userWith('List AuditItems', 'Read AuditItems', 'Create AuditItems', 'Update AuditItems');
        $this->auditOf($user);

        return $user;
    }

    private function auditOf(?User $member = null, string $type = 'standards'): Audit
    {
        $audit = Audit::factory()->inProgress()->withManager()->create(['audit_type' => $type]);

        if ($member !== null) {
            $audit->members()->attach($member);
        }

        return $audit;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Audit $audit, Control|Implementation $subject): array
    {
        return ['audit_id' => $audit->id, 'auditable_type' => $subject::class, 'auditable_id' => $subject->id];
    }

    #[Test]
    #[TestWith(['member'])]
    #[TestWith(['manager'])]
    public function a_team_member_creates_an_item_that_can_be_opened(string $place): void
    {
        $user = $this->userWith('List AuditItems', 'Read AuditItems', 'Create AuditItems', 'Update AuditItems');
        $audit = $this->auditOf($place === 'member' ? $user : null);
        $place === 'manager' && $audit->update(['manager_id' => $user->id]);
        $control = Control::factory()->create(['code' => 'CTRL-7', 'title' => 'Lock the door']);
        $this->actingAs($user);

        $page = Livewire::test(CreateAuditItem::class)
            ->fillForm(['audit_id' => $audit->id])
            ->fillForm(['auditable_id' => $control->id, 'user_id' => $user->id, 'auditor_notes' => '<p>First look</p>'])
            ->call('create')
            ->assertHasNoFormErrors();

        $item = AuditItem::sole();
        $page->assertRedirect(AuditItemResource::getUrl('view', ['record' => $item]));
        $this->assertSame([$audit->id, Control::class, $control->id, $user->id], [$item->audit_id, $item->auditable_type, (int) $item->auditable_id, $item->user_id]);
        $this->assertSame([WorkflowStatus::NOTSTARTED, Effectiveness::UNKNOWN, Applicability::APPLICABLE], [$item->status, $item->effectiveness, $item->applicability]);
        $this->assertStringContainsString('First look', $item->auditor_notes);

        $this->get(AuditItemResource::getUrl('view', ['record' => $item]))->assertOk()->assertSee(['CTRL-7', 'First look']);
        $this->get(AuditItemResource::getUrl('edit', ['record' => $item]))->assertOk()->assertSee('CTRL-7');
        Livewire::test(ListAuditItems::class)->loadTable()->assertOk()->assertSee('CTRL-7');
    }

    #[Test]
    public function the_audit_decides_what_an_item_can_be_about(): void
    {
        $user = $this->userWith('Create AuditItems', 'List AuditItems');
        $this->actingAs($user);
        $program = Program::factory()->create();
        [$inProgram, $throughStandard, $other] = Control::factory()->count(3)->create();
        $program->controls()->attach($inProgram);
        $program->standards()->attach($throughStandard->standard_id);
        $implementation = Implementation::factory()->create();

        foreach ([
            'standards' => [$inProgram, $throughStandard, $other],
            'implementations' => [$implementation],
            'program' => [$inProgram, $throughStandard],
        ] as $type => $subjects) {
            $audit = $this->auditOf($user, $type);
            $audit->update(['program_id' => $type === 'program' ? $program->id : null]);

            $options = Livewire::test(CreateAuditItem::class)
                ->fillForm(['audit_id' => $audit->id])
                ->instance()->form->getComponent('auditable_id')->getOptions();
            $this->assertEqualsCanonicalizing(array_map(fn ($subject) => $subject->id, $subjects), array_keys($options), $type);

            $last = end($subjects);
            Livewire::test(CreateAuditItem::class)
                ->fillForm(['audit_id' => $audit->id])
                ->fillForm(['auditable_id' => $last->id])
                ->call('create')
                ->assertHasNoFormErrors();
            $this->assertTrue($audit->auditItems()->sole()->auditable->is($last), $type);

            // What is already an item of the audit is not offered again.
            Livewire::test(CreateAuditItem::class)
                ->fillForm(['audit_id' => $audit->id])
                ->fillForm(['auditable_id' => $last->id])
                ->call('create')
                ->assertHasFormErrors(['auditable_id' => 'in']);
            $this->assertSame(1, $audit->auditItems()->count(), $type);
        }
    }

    #[Test]
    public function choosing_another_audit_clears_the_subject(): void
    {
        $user = $this->userWith('List AuditItems', 'Create AuditItems');
        $this->actingAs($user);
        $audit = $this->auditOf($user);

        Livewire::test(CreateAuditItem::class)
            ->fillForm(['audit_id' => $audit->id])
            ->fillForm(['auditable_id' => Control::factory()->create()->id])
            ->fillForm(['audit_id' => $this->auditOf($user, 'implementations')->id])
            ->assertSchemaStateSet(['auditable_id' => null])
            ->call('create')
            ->assertHasFormErrors(['auditable_id' => 'required']);
    }

    #[Test]
    public function an_audit_of_another_team_is_not_offered(): void
    {
        $audit = $this->auditOf();
        $user = $this->memberOfAnotherAudit();
        $this->actingAs($user);
        $control = Control::factory()->create();

        $page = Livewire::test(CreateAuditItem::class)->assertOk();
        $this->assertSame($user->audits()->pluck('audits.id')->all(), array_keys($page->instance()->form->getComponent('audit_id')->getOptions()));

        $page->fillForm(['audit_id' => $audit->id])
            ->fillForm(['auditable_id' => $control->id])
            ->call('create')
            ->assertHasFormErrors(['audit_id' => 'in']);
        $this->assertSame(0, AuditItem::count());

        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('Super Admin', 'web'));
        $this->actingAs($admin);
        Livewire::test(CreateAuditItem::class)
            ->fillForm(['audit_id' => $audit->id])
            ->fillForm(['auditable_id' => $control->id])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame($audit->id, AuditItem::sole()->audit_id);
    }

    #[Test]
    public function the_page_itself_checks_the_team_when_it_saves(): void
    {
        $user = $this->userWith('List AuditItems', 'Create AuditItems');
        $audit = $this->auditOf($user);
        $this->actingAs($user);
        $control = Control::factory()->create();

        // The form accepted the audit, and the user left the team before the item was saved.
        Livewire::test(CreateAuditItemAfterLeaving::class)
            ->fillForm(['audit_id' => $audit->id])
            ->fillForm(['auditable_id' => $control->id])
            ->call('create')
            ->assertForbidden();

        $this->assertSame(0, AuditItem::count());
    }

    #[Test]
    public function the_page_itself_checks_the_subject_when_it_saves(): void
    {
        $user = $this->userWith('List AuditItems', 'Create AuditItems');
        $audit = $this->auditOf($user);
        $this->actingAs($user);

        // The form accepted the control, and it was deleted before the item was saved.
        $this->assertThrows(fn () => Livewire::test(CreateAuditItemWithDeletedSubject::class)
            ->fillForm(['audit_id' => $audit->id])
            ->fillForm(['auditable_id' => Control::factory()->create()->id])
            ->call('create'), ModelNotFoundException::class);

        $this->assertSame(0, AuditItem::count());
    }

    #[Test]
    public function a_forged_request_cannot_choose_the_subject(): void
    {
        $user = $this->userWith('List AuditItems', 'Create AuditItems');
        $audit = $this->auditOf($user);
        $this->actingAs($user);
        $control = Control::factory()->create();
        $implementation = Implementation::factory()->create(['id' => 5000]);
        Risk::factory()->create(['id' => $control->id]);

        foreach ([$implementation->id, 999999, "{$control->id}abc", [$control->id], ''] as $id) {
            Livewire::test(CreateAuditItem::class)
                ->fillForm(['audit_id' => $audit->id])
                ->set('data.auditable_type', Implementation::class)
                ->set('data.auditable_id', $id)
                ->call('create')
                ->assertHasFormErrors(['auditable_id']);
        }

        foreach ([999999, "{$audit->id}abc", [$audit->id], ''] as $id) {
            Livewire::test(CreateAuditItem::class)
                ->set('data.audit_id', $id)
                ->set('data.auditable_id', $control->id)
                ->call('create')
                ->assertHasFormErrors(['audit_id']);
        }

        $this->assertSame(0, AuditItem::count());

        Livewire::test(CreateAuditItem::class)
            ->fillForm(['audit_id' => $audit->id])
            ->set('data.auditable_type', Risk::class)
            ->set('data.auditable_id', $control->id)
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame(Control::class, AuditItem::sole()->auditable_type);
    }

    #[Test]
    #[TestWith(['status', 'Not Tested'])]
    #[TestWith(['effectiveness', 'Unknown'])]
    #[TestWith(['applicability', 'Sometimes'])]
    #[TestWith(['status', null])]
    #[TestWith(['effectiveness', null])]
    #[TestWith(['applicability', null])]
    #[TestWith(['user_id', 999999])]
    public function the_form_refuses_a_value_that_is_not_an_option(string $field, mixed $value): void
    {
        $user = $this->userWith('List AuditItems', 'Create AuditItems');
        $audit = $this->auditOf($user);
        $this->actingAs($user);

        Livewire::test(CreateAuditItem::class)
            ->fillForm(['audit_id' => $audit->id])
            ->fillForm(['auditable_id' => Control::factory()->create()->id])
            ->set("data.{$field}", $value)
            ->call('create')
            ->assertHasFormErrors([$field]);

        $this->assertSame(0, AuditItem::count());
    }

    #[Test]
    public function every_field_of_the_form_is_stored(): void
    {
        $user = $this->userWith('List AuditItems', 'Create AuditItems');
        $audit = $this->auditOf($user);
        $this->actingAs($user);
        $control = Control::factory()->create();

        $page = Livewire::test(CreateAuditItem::class)->fillForm(['audit_id' => $audit->id])->fillForm([
            'auditable_id' => $control->id,
            'user_id' => $user->id,
            'status' => WorkflowStatus::COMPLETED,
            'effectiveness' => Effectiveness::PARTIAL,
            'applicability' => Applicability::NOTAPPLICABLE,
            'auditor_notes' => '<p>'.str_repeat('a', 65536).'</p>',
        ]);
        $page->call('create')->assertHasFormErrors(['auditor_notes']);
        $page->fillForm(['auditor_notes' => '<p>First look</p>'])->call('create')->assertHasNoFormErrors();

        $item = AuditItem::sole();
        $this->assertTrue($item->audit->is($audit) && $item->auditable->is($control) && $item->user->is($user));
        $this->assertSame([WorkflowStatus::COMPLETED, Effectiveness::PARTIAL, Applicability::NOTAPPLICABLE, '<p>First look</p>'], [$item->status, $item->effectiveness, $item->applicability, $item->auditor_notes]);
    }

    #[Test]
    public function the_form_refuses_a_deleted_control_or_user(): void
    {
        $user = $this->userWith('List AuditItems', 'Create AuditItems');
        $audit = $this->auditOf($user);
        $this->actingAs($user);
        [$control, $deletedControl] = Control::factory()->count(2)->create();
        $deletedUser = User::factory()->create();
        $deletedControl->delete();
        $deletedUser->delete();

        Livewire::test(CreateAuditItem::class)
            ->fillForm(['audit_id' => $audit->id])
            ->fillForm(['auditable_id' => $deletedControl->id, 'user_id' => $deletedUser->id])
            ->call('create')
            ->assertHasFormErrors(['auditable_id' => 'in', 'user_id' => 'in']);
        $this->assertSame(0, AuditItem::count());

        Livewire::test(CreateAuditItem::class)
            ->fillForm(['audit_id' => $audit->id])
            ->fillForm(['auditable_id' => $control->id])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertNull(AuditItem::sole()->user_id);
    }

    #[Test]
    #[TestWith(['control'])]
    #[TestWith(['implementation'])]
    public function an_audit_associates_a_control_or_implementation(string $type): void
    {
        [$audit, $page] = $this->associate();
        [$subject, $deleted, $present] = ($type === 'control' ? Control::class : Implementation::class)::factory()->count(3)->create();
        $deleted->delete();
        AuditItem::factory()->for($audit)->create(['auditable_type' => $present::class, 'auditable_id' => $present->id]);
        $other = ($type === 'control' ? Implementation::class : Control::class)::factory()->create(['id' => 5000]);

        foreach ([999999, $deleted->id, $present->id, $other->id, "{$subject->id}abc"] as $id) {
            $page->fillForm(['auditable_type' => $type])->fillForm(['auditable_id' => $id])->callMountedAction()->assertHasFormErrors(['auditable_id' => 'in']);
        }
        $page->fillForm(['auditable_id' => null])->callMountedAction()->assertHasFormErrors(['auditable_id' => 'required']);
        $page->fillForm(['auditable_id' => [$subject->id]])->callMountedAction()->assertHasFormErrors(['auditable_id']);

        foreach (['risk' => 'in', $subject::class => 'in', '' => 'required'] as $unknown => $rule) {
            $page->fillForm(['auditable_type' => $unknown])->fillForm(['auditable_id' => $subject->id])->callMountedAction()->assertHasFormErrors(['auditable_type' => $rule]);
        }
        $this->assertSame(1, AuditItem::count());

        $page->fillForm(['auditable_type' => $type])->fillForm(['auditable_id' => $subject->id])->callMountedAction()->assertHasNoFormErrors();

        $item = AuditItem::latest('id')->firstOrFail();
        $this->assertTrue($item->audit->is($audit) && $item->auditable->is($subject) && $item->user->is($audit->manager));
        $this->assertSame([WorkflowStatus::NOTSTARTED, Effectiveness::UNKNOWN, Applicability::APPLICABLE], [$item->status, $item->effectiveness, $item->applicability]);
        $this->assertSame(2, AuditItem::count());
    }

    #[Test]
    public function choosing_another_type_clears_what_was_to_be_associated(): void
    {
        [, $page] = $this->associate();
        $control = Control::factory()->create(['id' => 7000]);
        Implementation::factory()->create(['id' => 7000]);

        $page->fillForm(['auditable_id' => $control->id])
            ->fillForm(['auditable_type' => 'implementation'])
            ->callMountedAction()
            ->assertHasFormErrors(['auditable_id' => 'required']);
        $this->assertSame(0, AuditItem::count());
    }

    #[Test]
    public function an_item_without_a_subject_does_not_hide_what_can_be_associated(): void
    {
        [$audit, $page] = $this->associate();
        AuditItem::factory()->for($audit)->create(['auditable_type' => Control::class, 'auditable_id' => null]);

        $page->fillForm(['auditable_id' => Control::factory()->create()->id])->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame(2, AuditItem::count());
    }

    /**
     * An audit, and its page with the form to associate a control or implementation opened by a member.
     *
     * @return array{Audit, Testable}
     */
    private function associate(): array
    {
        $user = $this->userWith('List Audits', 'Read Audits', 'List AuditItems', 'Read AuditItems', 'Create AuditItems');
        $audit = $this->auditOf($user);
        $this->actingAs($user);
        $page = Livewire::test(AuditItemRelationManager::class, ['ownerRecord' => $audit, 'pageClass' => ViewAudit::class]);
        $page->assertOk();

        return [$audit, $page->mountAction(TestAction::make('create')->table())];
    }

    #[Test]
    public function the_create_page_needs_the_permission(): void
    {
        $user = $this->userWith('List AuditItems', 'Read AuditItems', 'Update AuditItems');
        $this->auditOf($user);

        $this->actingAs($user)->get(AuditItemResource::getUrl('create'))->assertForbidden();
    }

    #[Test]
    #[TestWith(['no subject'])]
    #[TestWith(['no audit'])]
    public function an_item_that_misses_a_parent_can_still_be_opened(string $missing): void
    {
        // Without an audit there is no team, so only a Super Admin opens the edit page.
        $user = $this->userWith('List AuditItems', 'Read AuditItems', 'Update AuditItems', 'Create DataRequests');
        $missing === 'no audit' && $user->assignRole(Role::findOrCreate('Super Admin', 'web'));
        $audit = $this->auditOf($user);
        $item = AuditItem::factory()->create(match ($missing) {
            'no subject' => ['audit_id' => $audit->id, 'auditable_id' => null, 'auditable_type' => null],
            'no audit' => ['audit_id' => null],
        });
        $this->actingAs($user);

        Livewire::test(ListAuditItems::class)->loadTable()->assertOk()->assertCanSeeTableRecords([$item]);
        $this->get(AuditItemResource::getUrl('view', ['record' => $item]))->assertOk();
        $this->get(AuditItemResource::getUrl('edit', ['record' => $item]))->assertOk();
        Livewire::test(EditAuditItem::class, ['record' => $item->id])
            ->fillForm(['status' => WorkflowStatus::COMPLETED])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(WorkflowStatus::COMPLETED, $item->fresh()->status);
    }

    #[Test]
    public function the_list_can_be_sorted_and_searched(): void
    {
        $this->actingAs($this->userWith('List AuditItems'));
        $first = AuditItem::factory()->forControl(Control::factory()->create(['code' => 'AAA-1']))->create();
        $second = AuditItem::factory()->create(['auditable_type' => Implementation::class, 'auditable_id' => Implementation::factory()->create(['code' => 'BBB-2'])->id]);

        $page = Livewire::test(ListAuditItems::class)->loadTable()->assertCanSeeTableRecords([$first, $second])->assertSee(['AAA-1', 'BBB-2']);

        foreach ($page->instance()->getTable()->getColumns() as $column) {
            if ($column->isSortable()) {
                $page->sortTable($column->getName())->assertOk()->assertCanSeeTableRecords([$first, $second]);
            }
        }

        $page->sortTable('id')->searchTable('BBB')->assertCanSeeTableRecords([$second])->assertCanNotSeeTableRecords([$first]);
    }

    #[Test]
    public function the_api_only_adds_items_for_the_team(): void
    {
        $audit = $this->auditOf();
        $payload = $this->payload($audit, Control::factory()->create());

        Sanctum::actingAs($this->memberOfAnotherAudit());
        $this->postJson('/api/audit-items', $payload)->assertForbidden();
        $this->assertSame(0, AuditItem::count());

        // The permission is still needed on top of the place on the team.
        $member = $this->userWith('Read AuditItems', 'Update AuditItems');
        $audit->members()->attach($member);
        Sanctum::actingAs($member);
        $this->postJson('/api/audit-items', $payload)->assertForbidden();
        $this->assertSame(0, AuditItem::count());

        $member = $this->userWith('Create AuditItems', 'Read AuditItems');
        $audit->members()->attach($member);
        Sanctum::actingAs($member);
        $id = $this->postJson('/api/audit-items', [...$payload, 'user_id' => $member->id, 'auditor_notes' => 'Look at the lock'])->assertCreated()->json('data.id');

        $item = AuditItem::sole();
        $this->assertSame([$audit->id, $member->id, 'Look at the lock'], [$item->audit_id, $item->user_id, $item->auditor_notes]);
        // What the request leaves out gets a value that the model can read back.
        $this->getJson("/api/audit-items/{$id}")->assertOk()->assertJsonPath('data.status', 'Not Started')->assertJsonPath('data.effectiveness', 'Not Assessed');
    }

    #[Test]
    public function the_api_does_not_move_an_item_to_the_audit_of_another_team(): void
    {
        $user = $this->userWith('Update AuditItems');
        [$own, $alsoOwn, $foreign] = [$this->auditOf($user), $this->auditOf($user), $this->auditOf()];
        $item = AuditItem::factory()->for($own)->create();
        Sanctum::actingAs($user);

        $this->putJson("/api/audit-items/{$item->id}", ['audit_id' => $foreign->id])->assertForbidden();
        $this->assertSame($own->id, $item->fresh()->audit_id);

        $this->putJson("/api/audit-items/{$item->id}", ['audit_id' => $alsoOwn->id])->assertOk();
        $this->assertSame($alsoOwn->id, $item->fresh()->audit_id);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function the_api_does_not_move_an_item_away_from_its_data_requests(bool $linkedInTheTable): void
    {
        $user = $this->userWith('Update AuditItems');
        $item = AuditItem::factory()->for($own = $this->auditOf($user))->create();
        $request = DataRequest::factory()->create(['audit_id' => $own->id, 'audit_item_id' => $linkedInTheTable ? null : $item->id]);
        $linkedInTheTable && $request->auditItems()->attach($item);
        Sanctum::actingAs($user);

        $this->putJson("/api/audit-items/{$item->id}", ['audit_id' => $this->auditOf($user)->id])->assertJsonValidationErrorFor('audit_id');
        $this->putJson("/api/audit-items/{$item->id}", ['audit_id' => $own->id, 'auditor_notes' => 'Same audit'])->assertOk();
        $this->assertSame([$own->id, 'Same audit'], [$item->fresh()->audit_id, $item->fresh()->auditor_notes]);
    }

    #[Test]
    #[TestWith(['notes', 'Lost'])]
    #[TestWith(['status', 'Not Tested'])]
    #[TestWith(['status', null])]
    #[TestWith(['effectiveness', 'Unknown'])]
    #[TestWith(['effectiveness', null])]
    #[TestWith(['applicability', 'Sometimes'])]
    #[TestWith(['applicability', null])]
    #[TestWith(['user_id', 999999])]
    #[TestWith(['user_id', [1]])]
    #[TestWith(['audit_id', [1]])]
    #[TestWith(['audit_id', null])]
    public function the_api_refuses_a_value_that_cannot_be_stored(string $field, mixed $value): void
    {
        $user = $this->userWith('Create AuditItems', 'Update AuditItems');
        $audit = $this->auditOf($user);
        $item = AuditItem::factory()->for($audit)->notStarted()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/audit-items', [...$this->payload($audit, Control::factory()->create()), $field => $value])->assertJsonValidationErrorFor($field);
        $this->putJson("/api/audit-items/{$item->id}", [$field => $value])->assertJsonValidationErrorFor($field);

        $this->assertSame([$item->id], AuditItem::pluck('id')->all());
        $this->assertEquals($item->fresh()->getAttributes(), [...$item->fresh()->getAttributes(), ...$item->getAttributes()]);
    }

    #[Test]
    public function the_api_writes_and_searches_the_auditor_notes(): void
    {
        $user = $this->userWith('List AuditItems', 'Update AuditItems');
        [$item, $other] = AuditItem::factory()->count(2)->for($this->auditOf($user))->create(['auditor_notes' => 'Nothing']);
        Sanctum::actingAs($user);

        $this->putJson("/api/audit-items/{$item->id}", ['auditor_notes' => 'The lock is broken', 'status' => 'Completed'])->assertOk();

        $this->getJson('/api/audit-items?search=broken')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $item->id);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function the_buttons_of_an_audit_only_add_things_for_its_team(bool $onTeam): void
    {
        $user = $this->userWith('List Audits', 'Read Audits', 'List AuditItems', 'Read AuditItems', 'Create AuditItems', 'List DataRequests', 'Read DataRequests', 'Create DataRequests');
        $this->auditOf($user);
        $audit = $this->auditOf($onTeam ? $user : null);
        $item = AuditItem::factory()->forControl(Control::factory()->create())->create(['audit_id' => $audit->id]);
        $control = Control::factory()->create();
        $this->actingAs($user);
        $parameters = ['ownerRecord' => $audit, 'pageClass' => ViewAudit::class];

        $items = Livewire::test(AuditItemRelationManager::class, $parameters);
        $items->assertOk();
        $requests = Livewire::test(DataRequestsRelationManager::class, $parameters);
        $requests->assertOk();

        if (! $onTeam) {
            $items->assertActionHidden(TestAction::make('create')->table());
            $requests->assertActionHidden(TestAction::make('create')->table());
        }

        // As a client that ignores what the page shows.
        $items->call('mountAction', 'create', [], ['table' => true])
            ->set('mountedActions.0.data.auditable_type', 'control')
            ->set('mountedActions.0.data.auditable_id', $control->id)
            ->call('callMountedAction');
        $requests->call('mountAction', 'create', [], ['table' => true])
            ->set('mountedActions.0.data.audit_items', [$item->id])
            ->set('mountedActions.0.data.details', '<p>Send the policy</p>')
            ->set('mountedActions.0.data.assigned_to_id', $user->id)
            ->set('mountedActions.0.data.due_at', '2031-01-15')
            ->call('callMountedAction');

        $this->assertSame($onTeam ? 2 : 1, $audit->auditItems()->count());
        $this->assertSame($onTeam ? 1 : 0, DataRequest::where('audit_id', $audit->id)->count());
    }

    #[Test]
    public function the_audit_page_lists_an_item_without_a_subject(): void
    {
        $audit = $this->auditOf();
        $item = AuditItem::factory()->create(['audit_id' => $audit->id, 'auditable_id' => null, 'auditable_type' => null]);
        $this->actingAs($this->userWith('List Audits', 'Read Audits', 'List AuditItems', 'Read AuditItems'));

        Livewire::test(AuditItemRelationManager::class, ['ownerRecord' => $audit, 'pageClass' => ViewAudit::class])
            ->assertOk()
            ->assertCanSeeTableRecords([$item]);
    }

    #[Test]
    public function the_upgrade_repairs_items_with_values_the_application_does_not_know(): void
    {
        $id = DB::table('audit_items')->insertGetId(['audit_id' => $this->auditOf()->id]);
        $kept = AuditItem::factory()->create(['status' => WorkflowStatus::COMPLETED, 'effectiveness' => Effectiveness::PARTIAL]);

        (require database_path('migrations/2026_12_30_000000_replace_unknown_audit_item_values.php'))->up();

        $item = AuditItem::findOrFail($id);
        $this->assertSame([WorkflowStatus::NOTSTARTED, Effectiveness::UNKNOWN, Applicability::UNKNOWN], [$item->status, $item->effectiveness, $item->applicability]);
        $this->assertSame([WorkflowStatus::COMPLETED, Effectiveness::PARTIAL], [$kept->fresh()->status, $kept->fresh()->effectiveness]);
    }

    #[Test]
    public function mcp_does_not_move_an_item_away_from_its_data_requests(): void
    {
        $user = $this->userWith('Read AuditItems', 'Update AuditItems');
        [$from, $to] = [$this->auditOf($user), $this->auditOf($user)];
        [$linked, $free] = AuditItem::factory()->for($from)->count(2)->create();
        DataRequest::factory()->create(['audit_id' => $from->id, 'audit_item_id' => $linked->id]);
        setting(['mcp.enabled' => true]);
        Passport::actingAs($user, ['mcp:use']);

        $this->callMcp(['action' => 'update', 'id' => $linked->id, 'data' => ['audit_id' => $to->id]])->assertSee('linked to a data request');
        $this->callMcp(['action' => 'update', 'id' => $linked->id, 'data' => ['audit_id' => $from->id, 'auditor_notes' => 'Same audit']]);
        $this->callMcp(['action' => 'update', 'id' => $free->id, 'data' => ['audit_id' => $to->id]]);

        // Only a Super Admin gets past the team check without an audit.
        $user->assignRole(Role::findOrCreate('Super Admin', 'web'));
        $this->callMcp(['action' => 'update', 'id' => $linked->id, 'data' => ['audit_id' => null]])->assertSee('data.audit_id');

        $this->assertSame([$from->id, 'Same audit', $to->id], [$linked->fresh()->audit_id, $linked->fresh()->auditor_notes, $free->fresh()->audit_id]);
    }

    #[Test]
    public function mcp_only_adds_items_for_the_team(): void
    {
        setting(['mcp.enabled' => true]);
        $audit = $this->auditOf();
        $payload = [
            'audit_id' => $audit->id,
            'auditable_type' => Control::class,
            'auditable_id' => Control::factory()->create()->id,
            'auditor_notes' => 'Look at the lock',
        ];

        Passport::actingAs($this->memberOfAnotherAudit(), ['mcp:use']);
        $this->createThroughMcp($payload)->assertSee('You do not have permission to add an item to this audit');
        $this->assertSame(0, AuditItem::count());

        // An item outside every audit would belong to no team at all.
        foreach ([null, 999999, [$audit->id], "{$audit->id}abc"] as $id) {
            $this->createThroughMcp([...$payload, 'audit_id' => $id])->assertSee('audit_id');
        }
        $this->createThroughMcp(array_diff_key($payload, ['audit_id' => true]))->assertSee('audit_id');
        $this->assertSame(0, AuditItem::count());

        $member = $this->userWith('Create AuditItems');
        $audit->members()->attach($member);
        Passport::actingAs($member, ['mcp:use']);
        $this->createThroughMcp($payload)->assertSee('created successfully');
        $this->assertSame($audit->id, AuditItem::sole()->audit_id);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createThroughMcp(array $data): TestResponse
    {
        return $this->callMcp(['action' => 'create', 'data' => $data]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function callMcp(array $arguments): TestResponse
    {
        return $this->postJson('/mcp/opengrc', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'ManageAuditItem', 'arguments' => $arguments],
        ])->assertOk();
    }
}

class CreateAuditItemAfterLeaving extends CreateAuditItem
{
    protected function afterValidate(): void
    {
        DB::table('audit_user')->where('user_id', auth()->id())->delete();
    }
}

class CreateAuditItemWithDeletedSubject extends CreateAuditItem
{
    protected function afterValidate(): void
    {
        Control::query()->delete();
    }
}
