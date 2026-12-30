<?php

namespace App\Validation;

use App\Enums\WorkflowStatus;
use App\Models\Audit;
use App\Models\User;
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
     * Another status than the audit has takes the ability that the web interface asks for. A new
     * audit has not started.
     */
    protected function authorize(array $validated, ?User $user, ?Model $record): void
    {
        $managerId = $validated['manager_id'] ?? null;
        $audit = $record ?? (new Audit)->forceFill([
            'status' => WorkflowStatus::NOTSTARTED,
            'manager_id' => $managerId === null ? null : (int) $managerId,
        ]);

        if (isset($validated['status']) && $validated['status'] !== $audit->status->value) {
            Gate::forUser($user)->authorize('transition', $audit);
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
