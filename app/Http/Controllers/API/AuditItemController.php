<?php

namespace App\Http\Controllers\API;

use App\Models\AuditItem;
use App\Models\Control;
use App\Models\Implementation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AuditItemController extends BaseApiController
{
    protected string $modelClass = AuditItem::class;

    protected string $resourceName = 'AuditItems';

    protected array $indexRelations = ['audit', 'auditable'];

    protected array $showRelations = ['audit', 'auditable', 'dataRequests'];

    protected array $allowedWith = ['audit', 'auditable', 'dataRequests'];

    protected array $morphTargets = [
        'auditable' => [Control::class, Implementation::class],
    ];

    protected array $searchableFields = ['notes'];

    protected array $sortableFields = ['id', 'status', 'effectiveness', 'created_at', 'updated_at'];

    protected function validateStore(Request $request): array
    {
        return $request->validate([
            'audit_id' => 'required|exists:audits,id',
            'auditable_type' => ['required', 'string', Rule::in($this->morphTargets['auditable'])],
            'auditable_id' => ['required', 'integer', ...$this->auditableIdRules($request->input('auditable_type'))],
            'status' => 'nullable|string',
            'effectiveness' => 'nullable|string',
            'applicability' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);
    }

    protected function validateUpdate(Request $request, Model $resource): array
    {
        // A new id is checked against the new type, or the stored one when only the id changes.
        $type = $request->input('auditable_type', $resource->getAttribute('auditable_type'));

        return $request->validate([
            'audit_id' => 'sometimes|exists:audits,id',
            'auditable_type' => ['sometimes', 'string', Rule::in($this->morphTargets['auditable'])],
            'auditable_id' => ['required_with:auditable_type', 'integer', ...$this->auditableIdRules($type)],
            'status' => 'nullable|string',
            'effectiveness' => 'nullable|string',
            'applicability' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);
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
