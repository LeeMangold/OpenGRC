<?php

namespace App\Http\Controllers\API;

use App\Enums\ResponseStatus;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Support\ColumnRange;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class DataRequestResponseController extends BaseApiController
{
    protected string $modelClass = DataRequestResponse::class;

    protected string $resourceName = 'DataRequestResponses';

    protected array $indexRelations = ['dataRequest', 'requestee'];

    protected array $showRelations = ['dataRequest', 'requestee'];

    protected array $allowedWith = ['dataRequest', 'requestee', 'requester'];

    protected array $searchableFields = ['response'];

    protected array $sortableFields = ['id', 'status', 'due_at', 'created_at', 'updated_at'];

    /**
     * Names that never matched a column. Refuse them, so nobody thinks their value was saved.
     */
    private const RENAMED_FIELDS = ['response_text' => 'missing', 'due_date' => 'missing'];

    protected function validateStore(Request $request): array
    {
        $validated = $request->validate([
            'data_request_id' => 'required|integer|exists:data_requests,id',
            'requestee_id' => 'required|integer|exists:users,id',
            ...self::RENAMED_FIELDS,
            'response' => 'nullable|string',
            'status' => ['sometimes', 'string', Rule::enum(ResponseStatus::class)],
            'due_at' => 'nullable|'.ColumnRange::TIMESTAMP_RULES,
        ]);

        // Asking someone for a response is a change to the request.
        $this->authorize('update', DataRequest::findOrFail($validated['data_request_id']));

        $validated['requester_id'] = $request->user()->id;

        return $validated;
    }

    protected function validateUpdate(Request $request, $resource): array
    {
        // Accepting or rejecting a response, or moving its due date, is for those who may change
        // the request, not for the person who answered it.
        $reviews = $resource->dataRequest !== null && $request->user()->can('update', $resource->dataRequest);
        $statuses = $reviews
            ? array_column(ResponseStatus::cases(), 'value')
            : [ResponseStatus::PENDING->value, ResponseStatus::RESPONDED->value, $resource->status?->value];

        // What was accepted stays as it is, unless the request takes the acceptance back as well.
        $keepsApproval = ! $reviews
            && $resource->status === ResponseStatus::ACCEPTED
            && $request->input('status', ResponseStatus::ACCEPTED->value) === ResponseStatus::ACCEPTED->value;

        $validated = $request->validate([
            ...self::RENAMED_FIELDS,
            'data_request_id' => ['sometimes', Rule::in([$resource->data_request_id])],
            'requestee_id' => 'sometimes|integer|exists:users,id',
            'response' => $keepsApproval
                ? [Rule::when($resource->response === null, 'nullable'), 'string', function (string $attribute, mixed $value, Closure $fail) use ($resource): void {
                    if ($value !== $resource->response) {
                        $fail('An accepted response cannot be changed.');
                    }
                }]
                : 'nullable|string',
            'status' => ['sometimes', 'string', Rule::in($statuses)],
            'due_at' => $reviews
                ? 'nullable|'.ColumnRange::TIMESTAMP_RULES
                : [Rule::when($resource->due_at === null, 'nullable'), 'bail', 'date', function (string $attribute, mixed $value, Closure $fail) use ($resource): void {
                    if (! $resource->due_at?->equalTo(Carbon::parse($value))) {
                        $fail('Only someone who may change the data request can change the due date.');
                    }
                }],
        ], $keepsApproval ? ['response' => 'An accepted response cannot be changed.'] : []);

        // The same moment can be written as another date, and only the date as written is stored.
        return $reviews ? $validated : Arr::except($validated, 'due_at');
    }
}
