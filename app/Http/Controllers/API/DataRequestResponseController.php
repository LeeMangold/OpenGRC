<?php

namespace App\Http\Controllers\API;

use App\Enums\ResponseStatus;
use App\Models\DataRequestResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DataRequestResponseController extends BaseApiController
{
    protected string $modelClass = DataRequestResponse::class;

    protected string $resourceName = 'DataRequestResponses';

    protected array $indexRelations = ['dataRequest', 'requestee'];

    protected array $showRelations = ['dataRequest', 'requestee'];

    protected array $allowedWith = ['dataRequest', 'requestee', 'requester'];

    protected array $searchableFields = ['response_text'];

    protected array $sortableFields = ['id', 'status', 'due_date', 'created_at', 'updated_at'];

    protected function validateStore(Request $request): array
    {
        return $request->validate([
            'data_request_id' => 'required|exists:data_requests,id',
            'requestee_id' => 'required|exists:users,id',
            'response_text' => 'nullable|string',
            'status' => 'nullable|string',
            'due_date' => 'nullable|date',
        ]);
    }

    protected function validateUpdate(Request $request, $resource): array
    {
        // Accepting or rejecting a response is for those who may change the request, not for the
        // person who answered it.
        $reviews = $resource->dataRequest !== null && $request->user()->can('update', $resource->dataRequest);
        $statuses = $reviews
            ? array_column(ResponseStatus::cases(), 'value')
            : [ResponseStatus::PENDING->value, ResponseStatus::RESPONDED->value, $resource->status?->value];

        return $request->validate([
            'data_request_id' => ['sometimes', Rule::in([$resource->data_request_id])],
            'requestee_id' => 'sometimes|exists:users,id',
            'response_text' => 'nullable|string',
            'status' => ['nullable', 'string', Rule::in($statuses)],
            'due_date' => 'nullable|date',
        ]);
    }
}
