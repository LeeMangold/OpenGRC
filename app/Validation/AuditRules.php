<?php

namespace App\Validation;

use App\Enums\WorkflowStatus;
use App\Models\Audit;
use App\Models\User;
use App\Services\AuditWorkflow;
use App\Support\ColumnRange;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * @extends RecordRules<Audit>
 */
class AuditRules extends RecordRules
{
    /**
     * The types of the web interface, and "controls", the name that the API had for "standards".
     */
    private const AUDIT_TYPES = ['standards', 'implementations', 'program', 'controls'];

    protected function rules(?Model $record, array $input): array
    {
        $required = $record === null ? 'required' : 'sometimes';

        return [
            'title' => [$required, 'string', 'max:255'],
            'description' => 'nullable|string',
            'audit_type' => [$required, 'string', Rule::in([...self::AUDIT_TYPES, $record?->audit_type])],
            'status' => ['sometimes', 'string', Rule::enum(WorkflowStatus::class)],
            'start_date' => $required.'|'.ColumnRange::DATE_RULES,
            // A change may bring either date alone, see complete().
            'end_date' => ($record === null ? 'required|after_or_equal:start_date|' : 'sometimes|').ColumnRange::DATE_RULES,
            'manager_id' => ['nullable', 'integer', User::assignableRule($record?->manager_id)],
            'program_id' => 'nullable|integer|exists:programs,id',
            'sid' => ['nullable', 'integer', $this->existsRule('standards', $record?->getAttribute('sid'))],
        ];
    }

    /**
     * Completing an audit is more than a status.
     */
    public function save(Model $record, array $validated): void
    {
        if (($validated['status'] ?? null) === WorkflowStatus::COMPLETED->value && $record->status !== WorkflowStatus::COMPLETED) {
            AuditWorkflow::complete($record, $validated);

            return;
        }

        parent::save($record, $validated);
    }

    /**
     * Another manager than the audit has is up to the one it has now. Whoever creates an audit
     * chooses its manager.
     *
     * Another status than the audit has follows the rules of the web interface. A new audit has not
     * started, and its manager may create it as in progress. Completing it takes its items and
     * makes its report, which a new audit cannot have yet.
     */
    protected function authorize(array $validated, ?User $user, ?Model $record): void
    {
        if ($record !== null && array_key_exists('manager_id', $validated) && (int) $validated['manager_id'] !== (int) $record->manager_id) {
            Gate::forUser($user)->authorize('manageTeam', $record);
        }

        $status = WorkflowStatus::tryFrom($validated['status'] ?? '');

        if ($status === null || $status === ($record->status ?? WorkflowStatus::NOTSTARTED)) {
            return;
        }

        if ($record !== null) {
            AuditWorkflow::authorize($record, $status, $user);

            return;
        }

        $managerId = $validated['manager_id'] ?? null;
        Gate::forUser($user)->authorize('transition', (new Audit)->forceFill([
            'status' => WorkflowStatus::NOTSTARTED,
            'manager_id' => $managerId === null ? null : (int) $managerId,
        ]));

        if ($status === WorkflowStatus::COMPLETED) {
            throw ValidationException::withMessages(['status' => 'A new audit cannot be completed yet. Create it first, and complete it when it is in progress.']);
        }
    }

    protected function complete(array $validated, ?Model $record): array
    {
        // Either date can come alone, so compare them the way they would be stored.
        $changed = (new Audit)->forceFill([
            'start_date' => $validated['start_date'] ?? $record?->start_date,
            'end_date' => $validated['end_date'] ?? $record?->end_date,
        ]);

        if (Arr::hasAny($validated, ['start_date', 'end_date']) && $changed->end_date?->lt($changed->start_date)) {
            throw ValidationException::withMessages(['end_date' => 'The end date must be a date after or equal to the start date.']);
        }

        return $validated;
    }
}
