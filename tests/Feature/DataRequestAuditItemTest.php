<?php

namespace Tests\Feature;

use App\Enums\Applicability;
use App\Enums\Effectiveness;
use App\Enums\WorkflowStatus;
use App\Filament\Resources\AuditResource\Pages\ViewAudit;
use App\Filament\Resources\AuditResource\RelationManagers\DataRequestsRelationManager;
use App\Filament\Resources\DataRequestResource\Pages\EditDataRequest;
use App\Filament\Resources\DataRequestResource\Pages\ViewDataRequest;
use App\Filament\Resources\DataRequestResponseResource\Pages\ViewDataRequestResponse;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\Implementation;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * A data request names its audit item in a column, or its audit items in a table of their own, or
 * none at all, and the control or implementation of an item can be in the trash.
 */
class DataRequestAuditItemTest extends TestCase
{
    use RefreshDatabase;

    private Audit $audit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Filament::setCurrentPanel('app');
        $this->audit = Audit::factory()->inProgress()->withManager()->create(['audit_type' => 'standards']);
    }

    private function actAsUserWith(string ...$permissions): void
    {
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $this->actingAs(User::factory()->create()->givePermissionTo($permissions));
    }

    private function item(Model $subject, ?Audit $audit = null): AuditItem
    {
        return AuditItem::factory()->for($audit ?? $this->audit)->create([
            'auditable_type' => $subject::class,
            'auditable_id' => $subject->getKey(),
            'status' => WorkflowStatus::INPROGRESS,
            'effectiveness' => Effectiveness::EFFECTIVE,
            'applicability' => Applicability::APPLICABLE,
        ]);
    }

    /** @param  list<AuditItem>  $items */
    private function request(array $items, bool $inColumn = false, ?Audit $audit = null): DataRequest
    {
        $request = DataRequest::factory()->create(['audit_id' => ($audit ?? $this->audit)->id, 'audit_item_id' => $inColumn ? $items[0]->id : null]);
        $inColumn || $request->auditItems()->attach(array_column($items, 'id'));

        return $request;
    }

    #[Test]
    #[TestWith(['column', 'item'])]
    #[TestWith(['table', 'item'])]
    #[TestWith(['table with two', 'audit'])]
    #[TestWith(['no item', 'audit'])]
    public function the_pages_link_back_to_the_audit_item_or_the_audit(string $link, string $target): void
    {
        $item = $this->item(Control::factory()->create());
        $request = match ($link) {
            'column' => $this->request([$item], true),
            'table' => $this->request([$item]),
            'table with two' => $this->request([$item, $this->item(Control::factory()->create())]),
            'no item' => $this->request([]),
        };
        $this->actAsUserWith('List DataRequestResponses', 'Read DataRequestResponses', 'List DataRequests', 'Read DataRequests', 'Update DataRequests');
        $this->audit->members()->attach(auth()->id());
        $response = DataRequestResponse::factory()->create(['data_request_id' => $request->id, 'requestee_id' => auth()->id()]);
        [$label, $url] = match ($target) {
            'item' => ['Back to Audit Item', url("/app/audit-items/{$item->id}/edit")],
            'audit' => ['Back to Audit', url("/app/audits/{$this->audit->id}")],
        };

        foreach ([
            [ViewDataRequestResponse::class, $response->id],
            [ViewDataRequest::class, $request->id],
            [EditDataRequest::class, $request->id],
        ] as [$page, $id]) {
            $page = Livewire::test($page, ['record' => $id])->assertOk();
            $page->assertActionHasUrl('back', $url)->assertActionHasLabel('back', $label);
        }
    }

    #[Test]
    #[TestWith([Control::class, true])]
    #[TestWith([Control::class, false])]
    #[TestWith([Implementation::class, true])]
    #[TestWith([Implementation::class, false])]
    public function the_pages_open_when_the_subject_is_in_the_trash(string $model, bool $inColumn): void
    {
        $item = $this->item($subject = $model::factory()->create());
        $request = $this->request([$item], $inColumn);
        $this->actAsUserWith('List DataRequestResponses', 'Read DataRequestResponses', 'List DataRequests', 'Read DataRequests', 'Update DataRequests', 'List AuditItems', 'Read AuditItems', 'Update AuditItems');
        $this->audit->members()->attach(auth()->id());
        $response = DataRequestResponse::factory()->create(['data_request_id' => $request->id, 'requestee_id' => auth()->id()]);
        $subject->delete();

        foreach (["data-request-responses/{$response->id}", "data-request-responses/{$response->id}/edit", "data-requests/{$request->id}", "data-requests/{$request->id}/edit", "audit-items/{$item->id}", "audit-items/{$item->id}/edit"] as $path) {
            $this->get("/app/{$path}")->assertOk();
        }
    }

    #[Test]
    public function requests_of_an_audit_are_found_by_the_code_of_their_audit_items(): void
    {
        $this->actAsUserWith('List Audits', 'Read Audits', 'List DataRequests', 'Read DataRequests');
        $control = Control::factory()->create(['code' => 'FIND-CTRL']);
        $implementation = Implementation::factory()->create(['code' => 'FIND-IMPL']);
        $request = $this->request([$this->item(Control::factory()->create(['code' => 'OTHER-1'])), $this->item($control)]);
        $inColumn = $this->request([$this->item($implementation)], true);
        $other = $this->request([$this->item(Control::factory()->create(['code' => 'OTHER-2']))]);
        $elsewhere = Audit::factory()->inProgress()->create();
        $foreign = [
            $this->request([$this->item($control, $elsewhere)], false, $elsewhere),
            $this->request([$this->item($implementation, $elsewhere)], true, $elsewhere),
        ];

        $page = Livewire::test(DataRequestsRelationManager::class, ['ownerRecord' => $this->audit, 'pageClass' => ViewAudit::class])
            ->assertCanSeeTableRecords([$request, $inColumn, $other])
            ->assertCanNotSeeTableRecords($foreign);

        $page->searchTable('FIND-')->assertCanSeeTableRecords([$request, $inColumn])->assertCanNotSeeTableRecords([$other, ...$foreign]);
        $page->searchTable('FIND-CTRL')->assertCanSeeTableRecords([$request])->assertCanNotSeeTableRecords([$inColumn, $other, ...$foreign]);
        $page->searchTable('FIND-IMPL')->assertCanSeeTableRecords([$inColumn])->assertCanNotSeeTableRecords([$request, $other, ...$foreign]);
        $page->searchTable($other->code)->assertCanSeeTableRecords([$other])->assertCanNotSeeTableRecords([$request, $inColumn, ...$foreign]);
    }

    #[Test]
    public function an_audit_can_be_completed_when_a_subject_is_in_the_trash(): void
    {
        Storage::fake(config('filesystems.default'));
        $this->actAsUserWith('List Audits', 'Read Audits', 'Update Audits');
        $this->audit->update(['manager_id' => auth()->id()]);
        [$trashed, $kept] = Control::factory()->count(2)->create();
        [$first, $second] = [$this->item($trashed), $this->item($kept)];
        $trashed->delete();

        Livewire::test(ViewAudit::class, ['record' => $this->audit->id])->assertOk()->callAction('complete_audit')->assertHasNoErrors();

        $this->assertSame(WorkflowStatus::COMPLETED, $this->audit->fresh()->status);
        $this->assertSame([WorkflowStatus::COMPLETED, WorkflowStatus::COMPLETED], [$first->fresh()->status, $second->fresh()->status]);
        $this->assertSame(Applicability::APPLICABLE->value, $kept->fresh()->applicability);
        Storage::disk(config('filesystems.default'))->assertExists("audit_reports/AuditReport-{$this->audit->id}.pdf");
    }

    #[Test]
    #[TestWith(['reports.audit'])]
    #[TestWith(['reports.implementation-report'])]
    public function a_report_names_every_kind_of_item(string $view): void
    {
        $trashedControl = Control::factory()->create(['code' => 'CTRL-OLD', 'description' => 'Lock the old door']);
        $implementation = Implementation::factory()->create(['code' => 'IMPL-1', 'details' => 'The door is locked']);
        $trashedImplementation = Implementation::factory()->create(['code' => 'IMPL-OLD']);
        $withoutStandard = Control::factory()->create(['code' => 'CTRL-2']);

        foreach ([$trashedControl, $implementation, $trashedImplementation, $withoutStandard] as $subject) {
            $this->item($subject);
        }
        AuditItem::factory()->for($this->audit)->create(['auditable_type' => null, 'auditable_id' => null]);
        $trashedControl->delete();
        $trashedImplementation->delete();
        $withoutStandard->standard->delete();

        $html = view($view, ['audit' => $this->audit, 'auditItems' => $this->audit->auditItems()->get()])->render();

        foreach (['CTRL-OLD', 'Lock the old door', 'IMPL-1', 'The door is locked', 'IMPL-OLD', 'CTRL-2', 'N/A'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }
}
