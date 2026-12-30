<?php

namespace App\Services;

use App\Enums\Effectiveness;
use App\Enums\WorkflowStatus;
use App\Exceptions\AuditReportException;
use App\Models\Audit;
use App\Models\Control;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The status changes of an audit, for the web page, the REST API and the MCP tools.
 */
class AuditWorkflow
{
    /**
     * Refuse a user who may not give the audit this other status.
     *
     * @throws AuthorizationException when somebody else runs the audit
     * @throws ValidationException when the audit cannot go there from the status it has
     */
    public static function authorize(Audit $audit, WorkflowStatus $status, ?User $user): void
    {
        Gate::forUser($user)->authorize('transition', $audit);

        $refusal = self::refusal($audit, $status, $user);

        if ($refusal !== null) {
            throw ValidationException::withMessages(['status' => $refusal]);
        }
    }

    /**
     * Why the audit cannot go from its status to this one, or null if it can.
     */
    public static function refusal(Audit $audit, WorkflowStatus $status, ?User $user): ?string
    {
        return match (true) {
            $user?->isSuperAdmin() === true => null,
            $audit->status === WorkflowStatus::COMPLETED => 'Only a Super Admin can change the status of a completed audit.',
            $status === WorkflowStatus::COMPLETED && $audit->status !== WorkflowStatus::INPROGRESS => 'Only an audit that is in progress can be completed.',
            default => null,
        };
    }

    /**
     * Give the audit another status, judged by the one it has now and not by the one a page showed.
     *
     * @throws AuditReportException
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public static function transition(Audit $audit, WorkflowStatus $status, ?User $user): void
    {
        DB::transaction(function () use ($audit, $status, $user): void {
            $current = Audit::query()->lockForUpdate()->findOrFail($audit->getKey());

            self::authorize($current, $status, $user);

            $status === WorkflowStatus::COMPLETED ? self::complete($current) : $current->update(['status' => $status]);
        });
    }

    /**
     * Complete the audit and its items, copy the results to what was audited and store the final report.
     *
     * @param  array<string, mixed>  $values  other columns to save with it, which the report then shows
     *
     * @throws AuditReportException
     */
    public static function complete(Audit $audit, array $values = []): void
    {
        // All or nothing: an error halfway, such as in the report, must not leave some items completed.
        DB::transaction(function () use ($audit, $values): void {
            $audit->update([...$values, 'status' => WorkflowStatus::COMPLETED]);

            // Not the loaded relation, which can be older than the last assessment.
            $auditItems = $audit->auditItems()->lockForUpdate()->get();

            foreach ($auditItems as $auditItem) {
                // If the audit item is not completed, mark it as completed
                $auditItem->update(['status' => WorkflowStatus::COMPLETED]);

                // We don't want to overwrite the effectiveness if it's already set AND we're not assessing
                $updateData = [];
                if ($auditItem->effectiveness !== Effectiveness::UNKNOWN) {
                    $updateData['effectiveness'] = $auditItem->effectiveness->value;
                }
                if ($auditItem->auditable_type == Control::class) {
                    $updateData['applicability'] = $auditItem->applicability->value;
                }

                // A control or implementation in the trash stays as it is.
                if (! empty($updateData)) {
                    $auditItem->auditable?->update($updateData);
                }
            }

            // Last, because the database cannot take a stored file back.
            try {
                $reportTemplate = $audit->audit_type == 'implementations' ? 'reports.implementation-report' : 'reports.audit';
                $pdf = Pdf::loadView($reportTemplate, ['audit' => $audit, 'auditItems' => $auditItems]);
                StoredFile::write(config('filesystems.default'), "audit_reports/AuditReport-{$audit->id}.pdf", $pdf->output());
            } catch (Throwable $exception) {
                report($exception);

                throw new AuditReportException($exception);
            }
        });
    }
}
