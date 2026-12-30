<?php

namespace App\Http\Controllers\API;

use App\Enums\Applicability;
use App\Enums\Effectiveness;
use App\Enums\WorkflowStatus;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuditItemController extends BaseApiController
{
    protected string $modelClass = AuditItem::class;

    protected string $resourceName = 'AuditItems';

    protected array $indexRelations = ['audit', 'auditable'];

    protected array $showRelations = ['audit', 'auditable', 'dataRequests'];

    protected array $allowedWith = ['audit', 'auditable', 'dataRequests'];

    protected array $morphTargets = [
        'auditable' => AuditItem::AUDITABLE_TYPES,
    ];

    protected array $searchableFields = ['auditor_notes'];

    protected array $sortableFields = ['id', 'status', 'effectiveness', 'created_at', 'updated_at'];

    /**
     * A name that never matched a column. Refuse it, so nobody thinks their value was saved.
     */
    private const RENAMED_FIELDS = ['notes' => 'missing'];

    protected function validateStore(Request $request): array
    {
        $validated = $request->validate([
            'audit_id' => 'required|integer|exists:audits,id',
            'auditable_type' => ['required', 'string', Rule::in($this->morphTargets['auditable'])],
            'auditable_id' => ['required', 'integer', ...$this->auditableIdRules($request->input('auditable_type'))],
            ...$this->assessmentRules(),
        ]);

        // An item belongs to its audit: only the team of that audit adds one.
        $this->authorize('create', [AuditItem::class, Audit::findOrFail($validated['audit_id'])]);

        return $validated;
    }

    /**
     * @param  AuditItem  $resource
     */
    protected function validateUpdate(Request $request, Model $resource): array
    {
        // A new id is checked against the new type, or the stored one when only the id changes.
        $type = $request->input('auditable_type', $resource->getAttribute('auditable_type'));

        $validated = $request->validate([
            'audit_id' => 'sometimes|integer|exists:audits,id',
            'auditable_type' => ['sometimes', 'string', Rule::in($this->morphTargets['auditable'])],
            'auditable_id' => ['required_with:auditable_type', 'integer', ...$this->auditableIdRules($type)],
            ...$this->assessmentRules($resource),
        ]);

        // A data request and its items are of the same audit.
        if ((int) ($validated['audit_id'] ?? $resource->audit_id) !== $resource->audit_id && $resource->hasDataRequests()) {
            throw ValidationException::withMessages(['audit_id' => 'The audit item is linked to a data request of its audit.']);
        }

        return $validated;
    }

    /**
     * The fields that a new and a changed audit item share.
     *
     * @return array<string, mixed>
     */
    private function assessmentRules(?AuditItem $item = null): array
    {
        return [
            ...self::RENAMED_FIELDS,
            'user_id' => ['nullable', 'integer', User::assignableRule($item?->user_id)],
            'status' => ['sometimes', 'string', Rule::enum(WorkflowStatus::class)],
            'effectiveness' => ['sometimes', 'string', Rule::enum(Effectiveness::class)],
            'applicability' => ['sometimes', 'string', Rule::enum(Applicability::class)],
            'auditor_notes' => 'nullable|string|max:65535',
        ];
    }

    /**
     * The auditable_id must name an existing, non-deleted row of a declared auditable type.
     * The stored type is a class name (no morph map), matching how the app writes it.
     *
     * @return list<mixed>
     */
    private function auditableIdRules(mixed $type): array
    {
        if (! is_string($type) || ! in_array($type, $this->morphTargets['auditable'], true)) {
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
