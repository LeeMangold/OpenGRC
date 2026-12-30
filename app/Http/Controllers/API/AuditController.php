<?php

namespace App\Http\Controllers\API;

use App\Enums\WorkflowStatus;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\User;
use App\Support\ColumnRange;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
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

    /**
     * The types of the web interface, and "controls", the name that the API had for "standards".
     */
    private const AUDIT_TYPES = ['standards', 'implementations', 'program', 'controls'];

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
        $validated = $request->validate([
            ...$this->rules(),
            'end_date' => 'required|after_or_equal:start_date|'.ColumnRange::DATE_RULES,
        ]);

        $managerId = $validated['manager_id'] ?? null;
        $this->authorizeStatus($validated, (new Audit)->forceFill([
            'status' => WorkflowStatus::NOTSTARTED,
            'manager_id' => $managerId === null ? null : (int) $managerId,
        ]));

        return $validated;
    }

    /**
     * @param  Audit  $resource
     */
    protected function validateUpdate(Request $request, Model $resource): array
    {
        $validated = $request->validate($this->rules($resource));
        $this->authorizeStatus($validated, $resource);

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

    /**
     * Another status than the audit has takes the ability that the web interface asks for. A new
     * audit has not started.
     *
     * @param  array<string, mixed>  $validated
     *
     * @throws AuthorizationException
     */
    private function authorizeStatus(array $validated, Audit $audit): void
    {
        if (isset($validated['status']) && $validated['status'] !== $audit->status->value) {
            $this->authorize('transition', $audit);
        }
    }

    /**
     * The fields that a new and a changed audit share. A new one needs the required fields.
     *
     * @return array<string, mixed>
     */
    private function rules(?Audit $audit = null): array
    {
        $required = $audit === null ? 'required' : 'sometimes';

        return [
            'title' => [$required, 'string', 'max:255'],
            'description' => 'nullable|string',
            'audit_type' => [$required, 'string', Rule::in([...self::AUDIT_TYPES, $audit?->audit_type])],
            'status' => ['sometimes', 'string', Rule::enum(WorkflowStatus::class)],
            'start_date' => $required.'|'.ColumnRange::DATE_RULES,
            'end_date' => $required.'|'.ColumnRange::DATE_RULES,
            'manager_id' => ['nullable', 'integer', User::assignableRule($audit?->manager_id)],
            'program_id' => 'nullable|integer|exists:programs,id',
            'sid' => ['nullable', 'integer', $this->existsRule('standards', $audit?->getAttribute('sid'))],
        ];
    }
}
