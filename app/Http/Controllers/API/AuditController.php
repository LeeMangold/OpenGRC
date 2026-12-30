<?php

namespace App\Http\Controllers\API;

use App\Models\Audit;
use App\Models\AuditItem;
use App\Support\ColumnRange;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class AuditController extends BaseApiController
{
    protected string $modelClass = Audit::class;

    protected string $resourceName = 'Audits';

    protected array $indexRelations = ['manager', 'standard'];

    protected array $showRelations = ['manager', 'standard', 'auditItems'];

    protected array $allowedWith = [
        'manager',
        'standard',
        'program',
        'members',
        'auditItems',
        'auditItems.auditable',
        'auditItems.dataRequests',
        'auditItems.dataRequests.responses',
        'dataRequest',
        'dataRequest.responses',
    ];

    protected array $morphTargets = [
        'auditItems.auditable' => AuditItem::AUDITABLE_TYPES,
    ];

    /**
     * Relations loaded by the legacy with_details parameter.
     *
     * @var list<string>
     */
    protected array $detailRelations = [
        'auditItems.auditable',
        'auditItems.dataRequests.responses',
        'dataRequest.responses',
        'manager',
        'standard',
    ];

    protected array $searchableFields = ['title', 'description', 'audit_type'];

    protected array $sortableFields = ['id', 'title', 'audit_type', 'status', 'start_date', 'end_date', 'created_at', 'updated_at'];

    /**
     * Display the specified audit resource.
     *
     * Returns a single audit. If the `with_details` query parameter is set to true, returns the audit with all related AuditItems (with their Controls, Implementations, DataRequests, and DataRequestResponses), as well as DataRequests (with their DataRequestResponses).
     *
     * @group Audit
     *
     * @urlParam id int required The ID of the audit. Example: 1
     *
     * @queryParam with_details boolean Return all related audit items, controls, implementations, data requests, and responses. Example: true
     *
     * @response scenario=basic {"id": 1, "title": "Q2 Audit", ...}
     * @response scenario=with_details {"id": 1, "title": "Q2 Audit", "audit_items": [{"id": 10, "control": {...}, "implementation": {...}, "data_requests": [{"id": 100, "responses": [{...}]}]}], "data_request": [{"id": 200, "responses": [{...}]}]}
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $resource = $this->baseQuery()->findOrFail($id);

        $this->authorize('view', $resource);

        // Support the legacy with_details parameter
        $defaults = $request->query('with_details') ? $this->detailRelations : $this->showRelations;

        // Default relations plus any requested via ?with=, each authorized for the caller
        $this->loadAuthorizedRelations($request, $resource, $defaults, acceptRequested: true);

        return response()->json([
            'data' => $resource,
        ], JsonResponse::HTTP_OK);
    }

    protected function validateStore(Request $request): array
    {
        return $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'audit_type' => 'required|string|in:controls,implementations',
            'status' => 'nullable|string',
            'start_date' => 'required|'.ColumnRange::DATE_RULES,
            'end_date' => 'required|after_or_equal:start_date|'.ColumnRange::DATE_RULES,
            'manager_id' => 'nullable|exists:users,id',
            'sid' => 'nullable|exists:standards,id',
        ]);
    }

    /**
     * @param  Audit  $resource
     */
    protected function validateUpdate(Request $request, Model $resource): array
    {
        $validated = $request->validate([
            'title' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'audit_type' => 'sometimes|string|in:controls,implementations',
            'status' => 'nullable|string',
            'start_date' => 'sometimes|'.ColumnRange::DATE_RULES,
            'end_date' => 'sometimes|'.ColumnRange::DATE_RULES,
            'manager_id' => 'nullable|exists:users,id',
            'sid' => 'nullable|exists:standards,id',
        ]);

        // Either date can come alone, so compare them the way they would be stored.
        $changed = (new Audit)->forceFill([
            'start_date' => $validated['start_date'] ?? $resource->start_date,
            'end_date' => $validated['end_date'] ?? $resource->end_date,
        ]);

        if (Arr::hasAny($validated, ['start_date', 'end_date']) && $changed->end_date?->lt($changed->start_date)) {
            throw ValidationException::withMessages(['end_date' => 'The end date must be a date after or equal to the start date.']);
        }

        return $validated;
    }
}
