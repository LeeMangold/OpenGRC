<?php

namespace App\Services;

use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Decides whether an import may add or change a record of an audit.
 *
 * The permission to import does not put anyone on an audit team, so the policy of
 * the record is asked the same question as on the web and in the API.
 */
class AuditImportGuard
{
    /**
     * @var array<class-string<Model>, string>
     */
    private const NAMES = [
        AuditItem::class => 'audit items',
        DataRequest::class => 'data requests',
        FileAttachment::class => 'file attachments',
    ];

    /**
     * Whether this guard judges the records of the model.
     *
     * @param  class-string<Model>  $modelClass
     */
    public static function covers(string $modelClass): bool
    {
        return isset(self::NAMES[$modelClass]);
    }

    /**
     * Whether the user adds or changes such records at all, on whatever audit.
     *
     * @param  class-string<Model>  $modelClass
     */
    public function allowsSome(User $user, string $modelClass): bool
    {
        return $this->allows($user, 'create', $modelClass)
            // The policy refuses an update that has no record to judge.
            || $this->allows($user, 'Update '.Str::plural(class_basename($modelClass)));
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $data  the values to write, by column
     * @param  Model|null  $record  the record they are written to, null for a new one
     *
     * @throws InvalidArgumentException when the row is refused
     */
    public function check(User $user, string $modelClass, array $data, ?Model $record): void
    {
        $name = self::NAMES[$modelClass] ?? null;

        if ($name === null) {
            return;
        }

        if ($record !== null) {
            if (! $this->allows($user, 'update', $record)) {
                throw new InvalidArgumentException("You cannot change {$name} of this audit. That takes the permission and a place on the audit team.");
            }

            return;
        }

        $refusal = "You cannot add {$name} to this audit. That takes the permission and a place on the audit team.";

        // Before anything is said about the audits that exist.
        if (! $this->allows($user, 'create', $modelClass)) {
            throw new InvalidArgumentException($refusal);
        }

        $audit = Audit::find($data['audit_id'] ?? null);

        if ($audit === null) {
            throw new InvalidArgumentException('This row needs an existing audit in its audit_id column.');
        }

        // As in the API: a file with a response is judged by that response, anything else by its audit.
        if ($modelClass === FileAttachment::class && isset($data['data_request_response_id'])) {
            $this->checkFileOfResponse($user, $data['data_request_response_id'], $audit);

            return;
        }

        if (! $this->allows($user, 'create', [$modelClass, $audit])) {
            throw new InvalidArgumentException($refusal);
        }

        if (isset($data['audit_item_id']) && AuditItem::find($data['audit_item_id'])?->audit_id !== $audit->id) {
            throw new InvalidArgumentException('The audit item does not belong to the audit of this row.');
        }
    }

    private function checkFileOfResponse(User $user, mixed $responseId, Audit $audit): void
    {
        $response = DataRequestResponse::find($responseId);

        if ($response === null) {
            throw new InvalidArgumentException('The data request response in this row does not exist. Leave data_request_response_id empty to add the file to the audit.');
        }

        if (! $this->allows($user, 'create', [FileAttachment::class, $response])) {
            throw new InvalidArgumentException('You cannot add file attachments to this response. That takes the permission, and the right to answer or review the response.');
        }

        if (DataRequest::find($response->data_request_id)?->audit_id !== $audit->id) {
            throw new InvalidArgumentException('The data request response does not belong to the audit of this row.');
        }
    }

    private function allows(User $user, string $ability, mixed $arguments = []): bool
    {
        return Gate::forUser($user)->allows($ability, $arguments);
    }
}
