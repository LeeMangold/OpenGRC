<?php

namespace App\Http\Controllers\API;

use App\Enums\ResponseStatus;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\DataRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DataRequestController extends BaseApiController
{
    protected string $modelClass = DataRequest::class;

    protected string $resourceName = 'DataRequests';

    protected array $indexRelations = ['audit', 'auditItem'];

    protected array $showRelations = ['audit', 'auditItem', 'responses'];

    protected array $allowedWith = ['audit', 'auditItem', 'auditItems', 'responses', 'assignedTo', 'createdBy'];

    protected array $searchableFields = ['details', 'code'];

    protected array $sortableFields = ['id', 'code', 'status', 'created_at', 'updated_at'];

    /**
     * A name that never matched a column. Refuse it, so nobody thinks their value was saved.
     */
    private const RENAMED_FIELDS = ['request_text' => 'missing'];

    protected function validateStore(Request $request): array
    {
        $validated = $request->validate([
            ...self::RENAMED_FIELDS,
            'audit_id' => 'required_without:audit_item_id|nullable|integer|exists:audits,id',
            'audit_item_id' => 'nullable|integer|exists:audit_items,id',
            'assigned_to_id' => ['required', 'integer', User::assignableRule()],
            'details' => 'required|string|max:65535',
            'code' => 'nullable|string|max:255',
            'status' => ['sometimes', 'string', Rule::enum(ResponseStatus::class)],
        ]);

        if (isset($validated['audit_item_id'])) {
            $validated['audit_id'] ??= AuditItem::findOrFail($validated['audit_item_id'])->audit_id;
            $this->requireItemOfAudit($validated['audit_item_id'], $validated['audit_id']);
        }

        $this->authorize('create', [DataRequest::class, Audit::findOrFail($validated['audit_id'])]);

        $validated['created_by_id'] = $request->user()->id;
        $validated['status'] ??= ResponseStatus::PENDING->value;

        return $validated;
    }

    protected function createRecord(Request $request, array $validatedData): Model
    {
        $dataRequest = DataRequest::create($validatedData);
        $dataRequest->setDefaultCode();

        return $dataRequest;
    }

    /**
     * @param  DataRequest  $resource
     */
    protected function validateUpdate(Request $request, $resource): array
    {
        $validated = $request->validate([
            ...self::RENAMED_FIELDS,
            'audit_id' => 'sometimes|integer|exists:audits,id',
            'audit_item_id' => 'nullable|integer|exists:audit_items,id',
            'assigned_to_id' => ['sometimes', 'integer', User::assignableRule($resource->assigned_to_id)],
            'details' => 'sometimes|string|max:65535',
            'code' => 'nullable|string|max:255',
            'status' => ['sometimes', 'string', Rule::enum(ResponseStatus::class)],
        ]);

        // Another team's audit is refused as such, before anything is said about its items.
        $this->authorizeUpdate($resource->withoutRelations()->fill(Arr::only($validated, ['audit_id', 'audit_item_id'])));

        $auditId = (int) ($validated['audit_id'] ?? $resource->audit_id);
        $itemId = array_key_exists('audit_item_id', $validated) ? $validated['audit_item_id'] : $resource->audit_item_id;
        $movesAudit = $auditId !== $resource->audit_id;

        if ($itemId !== null && ($movesAudit || (int) $itemId !== $resource->audit_item_id)) {
            $this->requireItemOfAudit($itemId, $auditId);
        }

        // A request made on the web is linked to its audit items in a table of their own.
        if ($movesAudit && $resource->auditItems()->where('audit_items.audit_id', '!=', $auditId)->exists()) {
            throw ValidationException::withMessages(['audit_id' => 'The request is linked to items of another audit.']);
        }

        return $validated;
    }

    /**
     * @throws ValidationException
     */
    private function requireItemOfAudit(mixed $itemId, mixed $auditId): void
    {
        if ($auditId === null || AuditItem::findOrFail($itemId)->audit_id !== (int) $auditId) {
            throw ValidationException::withMessages(['audit_item_id' => 'The audit item does not belong to the audit of this request.']);
        }
    }
}
