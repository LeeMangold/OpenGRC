<?php

namespace Tests\Feature;

use App\Enums\Applicability;
use App\Enums\Effectiveness;
use App\Enums\WorkflowStatus;
use App\Filament\Resources\AuditResource;
use App\Filament\Resources\AuditResource\Pages\ViewAudit;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\Support\CallsMcpTools;
use Tests\TestCase;

/**
 * The status of an audit follows the same rules on the web page, in the REST API and over MCP.
 */
class AuditStatusTest extends TestCase
{
    use CallsMcpTools;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->setUpMcp(seeded: false);
        Filament::setCurrentPanel('app');
        Storage::fake(config('filesystems.default'));
    }

    #[Test]
    #[TestWith(['api'])]
    #[TestWith(['mcp'])]
    public function completing_an_audit_completes_its_items_and_stores_the_report(string $surface): void
    {
        [$manager, $audit, $item, $control] = $this->audit(WorkflowStatus::INPROGRESS);
        $report = [];
        View::composer('reports.audit', function (\Illuminate\View\View $view) use (&$report): void {
            $data = $view->getData();
            $report = [$data['audit']->title, $data['auditItems']->pluck('status')->all()];
        });

        $this->assertNull($this->change($surface, $manager, $audit, ['status' => 'Completed', 'title' => 'Renamed', 'description' => 'Final']));

        $audit->refresh();
        $this->assertSame([WorkflowStatus::COMPLETED, 'Renamed', 'Final'], [$audit->status, $audit->title, $audit->description]);
        $this->assertSame(WorkflowStatus::COMPLETED, $item->refresh()->status);
        $this->assertSame([Effectiveness::EFFECTIVE, Applicability::APPLICABLE->value], [$control->refresh()->effectiveness, $control->applicability]);
        $this->assertStringStartsWith('%PDF', (string) $this->report($audit));
        $this->assertSame(['Renamed', [WorkflowStatus::COMPLETED]], $report);
    }

    #[Test]
    #[TestWith(['api', WorkflowStatus::NOTSTARTED])]
    #[TestWith(['api', WorkflowStatus::UNKNOWN])]
    #[TestWith(['mcp', WorkflowStatus::NOTSTARTED])]
    #[TestWith(['mcp', WorkflowStatus::UNKNOWN])]
    public function only_an_audit_in_progress_can_be_completed(string $surface, WorkflowStatus $current): void
    {
        [$manager, $audit, $item] = $this->audit($current);

        $this->assertSame('Only an audit that is in progress can be completed.', $this->change($surface, $manager, $audit, ['status' => 'Completed', 'title' => 'Renamed']));

        $this->assertUnchanged($audit, $item);
        $this->assertNull($this->report($audit));

        // The manager still starts it, and then completes it.
        $this->assertNull($this->change($surface, $manager, $audit, ['status' => 'In Progress']));
        $this->assertNull($this->change($surface, $manager, $audit, ['status' => 'Completed']));
        $this->assertSame(WorkflowStatus::COMPLETED, $audit->refresh()->status);
    }

    #[Test]
    #[TestWith(['api'])]
    #[TestWith(['mcp'])]
    public function the_manager_does_not_reopen_a_completed_audit(string $surface): void
    {
        [$manager, $audit, $item] = $this->audit(WorkflowStatus::COMPLETED);

        foreach (['In Progress', 'Not Started', 'Unknown'] as $status) {
            $this->assertSame('Only a Super Admin can change the status of a completed audit.', $this->change($surface, $manager, $audit, ['status' => $status, 'title' => 'Renamed']));
            $this->assertUnchanged($audit, $item);
        }

        // The same status is no change: the text is saved, and the report stays as it was.
        $this->assertNull($this->change($surface, $manager, $audit, ['status' => 'Completed', 'title' => 'Renamed']));
        $this->assertSame([WorkflowStatus::COMPLETED, 'Renamed'], [$audit->refresh()->status, $audit->title]);
        $this->assertSame(WorkflowStatus::NOTSTARTED, $item->refresh()->status);
        $this->assertNull($this->report($audit));
    }

    #[Test]
    #[TestWith(['api'])]
    #[TestWith(['mcp'])]
    public function a_super_admin_reopens_an_audit_and_completes_one_that_has_not_started(string $surface): void
    {
        [, $audit, $item] = $this->audit(WorkflowStatus::COMPLETED);
        $admin = $this->userWithPermissions([]);
        $admin->assignRole(Role::findOrCreate('Super Admin', 'web'));

        $this->assertNull($this->change($surface, $admin, $audit, ['status' => 'Not Started']));
        $this->assertSame(WorkflowStatus::NOTSTARTED, $audit->refresh()->status);

        $this->assertNull($this->change($surface, $admin, $audit, ['status' => 'Completed']));
        $this->assertSame([WorkflowStatus::COMPLETED, WorkflowStatus::COMPLETED], [$audit->refresh()->status, $item->refresh()->status]);
        $this->assertNotNull($this->report($audit));
    }

    #[Test]
    #[TestWith(['api'])]
    #[TestWith(['mcp'])]
    public function an_audit_whose_report_fails_is_not_changed_at_all(string $surface): void
    {
        [$manager, $audit, $item, $control] = $this->audit(WorkflowStatus::INPROGRESS);
        Pdf::shouldReceive('loadView')->once()->andThrow(new RuntimeException('No memory left at /srv/app'));
        Exceptions::fake();

        $error = $this->change($surface, $manager, $audit, ['status' => 'Completed', 'title' => 'Renamed'], 500);

        $this->assertStringContainsString($surface === 'api' ? 'The final audit report could not be made or saved' : 'The error was logged for an administrator', (string) $error);
        $this->assertStringNotContainsString('/srv/app', (string) $error);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'No memory left at /srv/app');
        Exceptions::assertReportedCount(1);
        $this->assertUnchanged($audit, $item);
        $this->assertSame(Effectiveness::UNKNOWN, $control->refresh()->effectiveness);
    }

    #[Test]
    public function an_audit_is_completed_with_its_items_as_they_are_now(): void
    {
        [, $audit, $item, $control] = $this->audit(WorkflowStatus::INPROGRESS);
        $audit->load('auditItems');
        AuditItem::findOrFail($item->id)->update(['effectiveness' => Effectiveness::INEFFECTIVE]);
        $added = AuditItem::factory()->for($audit)->forControl(Control::factory()->create())->notStarted()->create();

        AuditResource::completeAudit($audit);

        $this->assertSame(Effectiveness::INEFFECTIVE, $control->refresh()->effectiveness);
        $this->assertSame([WorkflowStatus::COMPLETED, WorkflowStatus::COMPLETED], [$item->refresh()->status, $added->refresh()->status]);
    }

    /**
     * Another request changes the audit after this one has read it.
     */
    #[Test]
    #[TestWith(['ActionsButton', WorkflowStatus::NOTSTARTED])]
    #[TestWith(['complete_audit', WorkflowStatus::INPROGRESS])]
    public function the_web_page_goes_by_the_status_that_the_audit_has_now(string $action, WorkflowStatus $shown): void
    {
        [$manager, $audit, $item] = $this->audit($shown);
        $page = Livewire::actingAs($manager)->test(ViewAudit::class, ['record' => $audit->id]);
        $page->assertOk();
        $page->mountAction($action);
        $this->assertCount(1, $page->instance()->mountedActions);

        // The page reads its record twice before it runs the action.
        $completed = false;
        DB::listen(function (QueryExecuted $query) use ($audit, &$completed): void {
            if (! $completed && preg_match('/^select \* from .audits. where .id. = /', $query->sql)) {
                $completed = true;
                DB::table('audits')->where('id', $audit->id)->update(['status' => 'Completed']);
            }
        });
        $page->callMountedAction()->assertNotified('The status was not changed')->assertNoRedirect();

        $this->assertTrue($completed);
        $this->assertSame([WorkflowStatus::COMPLETED, WorkflowStatus::NOTSTARTED], [$audit->refresh()->status, $item->refresh()->status]);
        $this->assertNull($this->report($audit));
    }

    /**
     * Completing takes the items and makes the report, which nobody can do for an audit that is not there yet.
     */
    #[Test]
    #[TestWith(['api'])]
    #[TestWith(['mcp'])]
    public function a_new_audit_is_not_completed(string $surface): void
    {
        $manager = $this->userWithPermissions(['List Audits', 'Read Audits', 'Create Audits']);

        foreach ([$manager, User::factory()->create()->assignRole(Role::findOrCreate('Super Admin', 'web'))] as $user) {
            foreach (['Completed' => 0, 'In Progress' => 1] as $status => $count) {
                Audit::query()->delete();
                $values = ['title' => 'New', 'audit_type' => 'standards', 'status' => $status, 'manager_id' => $user->id, 'start_date' => '2031-01-01', 'end_date' => '2031-02-01'];

                if ($surface === 'mcp') {
                    $response = $this->callMcp($user, 'tools/call', ['name' => 'ManageAudit', 'arguments' => ['action' => 'create', 'data' => $values]]);
                    $errors = json_decode((string) $response->json('result.content.0.text'), true)['validation_errors']['data.status'] ?? [];
                } else {
                    Sanctum::actingAs($user);
                    $errors = $this->postJson('/api/audits', $values)->json('errors.status') ?? [];
                }

                $this->assertCount(1 - $count, $errors);
                $this->assertDatabaseCount('audits', $count);
            }
        }
    }

    /**
     * An audit whose manager may only read and update audits, with one assessed control.
     *
     * @return array{User, Audit, AuditItem, Control}
     */
    private function audit(WorkflowStatus $status): array
    {
        $manager = $this->userWithPermissions(['List Audits', 'Read Audits', 'Update Audits']);
        $audit = Audit::factory()->create(['title' => 'Audit', 'status' => $status, 'audit_type' => 'standards', 'manager_id' => $manager->id]);
        $control = Control::factory()->create(['effectiveness' => Effectiveness::UNKNOWN, 'applicability' => Applicability::UNKNOWN]);
        $item = AuditItem::factory()->for($audit)->forControl($control)->create([
            'status' => WorkflowStatus::NOTSTARTED, 'effectiveness' => Effectiveness::EFFECTIVE, 'applicability' => Applicability::APPLICABLE,
        ]);

        return [$manager, $audit->refresh(), $item->refresh(), $control];
    }

    /**
     * Update the audit through the REST API or the MCP tool.
     *
     * @param  array<string, mixed>  $values
     * @return string|null why it was refused
     */
    private function change(string $surface, User $user, Audit $audit, array $values, int $refusal = 422): ?string
    {
        if ($surface === 'mcp') {
            $response = $this->callMcp($user, 'tools/call', ['name' => 'ManageAudit', 'arguments' => ['action' => 'update', 'id' => $audit->id, 'data' => $values]]);
            $result = json_decode((string) $response->json('result.content.0.text'), true);

            return $result['success'] ? null : $result['validation_errors']['data.status'][0] ?? $result['error'];
        }

        Sanctum::actingAs($user);
        $response = $this->putJson("/api/audits/$audit->id", $values);

        if ($response->isOk()) {
            $this->assertSame($values['status'], $response->json('data.status'));

            return null;
        }

        return $response->assertStatus($refusal)->json('errors.status.0') ?? $response->json('message');
    }

    private function assertUnchanged(Audit $audit, AuditItem $item): void
    {
        $this->assertEquals($audit->getAttributes(), $audit->fresh()?->getAttributes());
        $this->assertEquals($item->getAttributes(), $item->fresh()?->getAttributes());
    }

    private function report(Audit $audit): ?string
    {
        return Storage::disk(config('filesystems.default'))->get("audit_reports/AuditReport-{$audit->id}.pdf");
    }
}
