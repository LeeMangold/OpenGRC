<?php

namespace App\Validation;

use App\Enums\Applicability;
use App\Enums\Effectiveness;
use App\Enums\WorkflowStatus;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * @extends RecordRules<AuditItem>
 */
class AuditItemRules extends RecordRules
{
    protected function rules(?Model $record, array $input): array
    {
        $required = $record === null ? 'required' : 'sometimes';
        // A new id is checked against the new type, or the stored one when only the id changes.
        $type = array_key_exists('auditable_type', $input) ? $input['auditable_type'] : $record?->getAttribute('auditable_type');

        return [
            'audit_id' => [$required, 'integer', 'exists:audits,id'],
            'auditable_type' => [$required, 'string', Rule::in(AuditItem::AUDITABLE_TYPES)],
            'auditable_id' => [$record === null ? 'required' : 'required_with:auditable_type', 'integer', ...$this->auditableIdRules($type)],
            // A name that never matched a column. Refuse it, so nobody thinks their value was saved.
            'notes' => 'missing',
            'user_id' => ['nullable', 'integer', User::assignableRule($record?->user_id)],
            'status' => ['sometimes', 'string', Rule::enum(WorkflowStatus::class)],
            'effectiveness' => ['sometimes', 'string', Rule::enum(Effectiveness::class)],
            'applicability' => ['sometimes', 'string', Rule::enum(Applicability::class)],
            'auditor_notes' => 'nullable|string|max:65535',
        ];
    }

    /**
     * An item belongs to its audit: only the team of that audit adds one.
     */
    protected function authorize(array $validated, ?User $user, ?Model $record): void
    {
        if ($record === null) {
            Gate::forUser($user)->authorize('create', [AuditItem::class, Audit::findOrFail($validated['audit_id'])]);
        }
    }

    protected function complete(array $validated, ?Model $record): array
    {
        // A data request and its items are of the same audit.
        if ($record !== null && (int) ($validated['audit_id'] ?? $record->audit_id) !== $record->audit_id && $record->hasDataRequests()) {
            throw ValidationException::withMessages(['audit_id' => 'The audit item is linked to a data request of its audit.']);
        }

        return $validated;
    }

    /**
     * The auditable_id must name an existing, non-deleted row of a declared auditable type.
     * The stored type is a class name (no morph map), matching how the app writes it.
     *
     * @return list<mixed>
     */
    private function auditableIdRules(mixed $type): array
    {
        if (! is_string($type) || ! in_array($type, AuditItem::AUDITABLE_TYPES, true)) {
            // The type rule reports the bad type; never look up an arbitrary class's table.
            return [Rule::in([])];
        }

        $model = new $type;
        $exists = Rule::exists($model->getTable(), $model->getKeyName());

        if (in_array(SoftDeletes::class, class_uses_recursive($type), true)) {
            $exists->whereNull('deleted_at');
        }

        return [$exists];
    }
}
