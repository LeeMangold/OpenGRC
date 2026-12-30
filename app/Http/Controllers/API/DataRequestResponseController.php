<?php

namespace App\Http\Controllers\API;

use App\Enums\ResponseStatus;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\User;
use App\Rules\FitsTextColumn;
use App\Support\ColumnRange;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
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
            'requestee_id' => ['required', 'integer', User::assignableRule()],
            ...self::RENAMED_FIELDS,
            'response' => ['nullable', 'string', new FitsTextColumn(html: true)],
            'status' => ['sometimes', 'string', Rule::enum(ResponseStatus::class)],
            'due_at' => 'nullable|'.ColumnRange::TIMESTAMP_RULES,
        ]);

        // Asking someone for a response is a change to the request.
        $this->authorize('update', DataRequest::findOrFail($validated['data_request_id']));

        $validated['requester_id'] = $request->user()->id;

        return $validated;
    }

    /**
     * A list has the responses that the caller may open. Whoever reads the request finds all its
     * responses there, as on the web page.
     */
    protected function applyIndexFilters($query, Request $request)
    {
        return $request->user()->can('Read DataRequestResponses')
            ? $query->visibleTo($request->user())
            : $query->whereRaw('1 = 0');
    }

    /**
     * The requestee answers, whoever may change the request reviews.
     *
     * @param  DataRequestResponse  $record
     */
    protected function authorizeUpdate(Model $record): void
    {
        if (! Gate::allows('review', $record)) {
            $this->authorize('update', $record);
        }
    }

    /**
     * @param  DataRequestResponse  $resource
     */
    protected function validateUpdate(Request $request, $resource): array
    {
        // Accepting or rejecting a response, moving its due date or giving it to someone else is
        // for those who may change the request, not for the person who answers it.
        $user = $request->user();
        $reviews = $user->can('review', $resource->withoutRelations());
        $answers = $user->can('update', $resource->withoutRelations());
        // Reviewing does not include reading the answer, which takes a permission of its own.
        $reads = $answers || $user->can('view', $resource->withoutRelations());
        $statuses = $reviews
            ? array_column(ResponseStatus::cases(), 'value')
            : [ResponseStatus::PENDING->value, ResponseStatus::RESPONDED->value, $resource->status?->value];

        // Requests arrive trimmed, with null for an empty text.
        $text = $request->input('response');
        $sameText = ($text === null || is_string($text)) && trim((string) $text) === trim((string) $resource->response);

        $validated = $request->validate([
            ...self::RENAMED_FIELDS,
            'data_request_id' => ['sometimes', Rule::in([$resource->data_request_id])],
            'requestee_id' => ['sometimes', 'integer', User::assignableRule($resource->requestee_id)],
            'response' => $answers || ($reads && $sameText) ? ['nullable', 'string', new FitsTextColumn(html: true)] : 'missing',
            'status' => ['sometimes', 'string', Rule::in($statuses)],
            'due_at' => $reviews
                ? 'nullable|'.ColumnRange::TIMESTAMP_RULES
                : [Rule::when($resource->due_at === null, 'nullable'), 'bail', 'date', function (string $attribute, mixed $value, Closure $fail) use ($resource): void {
                    if (! $resource->due_at?->equalTo(Carbon::parse($value))) {
                        $fail('Only someone who may change the data request can change the due date.');
                    }
                }],
        ], ['response.missing' => 'Only the person who was asked for this response can change its text.']);

        if (isset($validated['requestee_id'])) {
            // The policy compares it with the ID of the user, and a form sends text.
            $validated['requestee_id'] = (int) $validated['requestee_id'];

            // Someone else is asked now, so the response is open again unless the reviewer says otherwise.
            if ($reviews && $validated['requestee_id'] !== $resource->requestee_id) {
                $validated['status'] ??= ResponseStatus::PENDING->value;
            }
        }

        if (! $reads) {
            $resource->makeHidden('response');
        }

        return Arr::except($validated, array_filter([
            $sameText ? 'response' : null,
            // The same moment can be written as another date, and only the date as written is stored.
            $reviews ? null : 'due_at',
        ]));
    }
}
