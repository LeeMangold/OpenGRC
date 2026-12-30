<?php

namespace App\Services;

use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\FileAttachment;
use App\Models\PolicyException;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\VendorDocument;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Keeps an import from handing an existing record to somebody else.
 *
 * ImportAccess has asked whether the user may change the record. The columns that
 * decide who may read it or act on it keep their value all the same, and so does
 * the status of an audit, which has rules of its own.
 * This class does not judge the owner of a new record.
 */
class RecordOwnerImportGuard
{
    /**
     * @var array<class-string<Model>, list<string>>
     */
    private const COLUMNS = [
        // The manager runs the audit and is on its team.
        Audit::class => ['manager_id'],
        AuditItem::class => ['audit_id'],
        DataRequest::class => ['audit_id', 'audit_item_id'],
        FileAttachment::class => ['audit_id', 'data_request_id', 'data_request_response_id'],
        // Whoever knows the token can open the survey as its respondent, checklists have
        // their own permissions, and only the approver can approve one.
        Survey::class => ['vendor_id', 'respondent_email', 'access_token', 'type', 'approver_id'],
        SurveyTemplate::class => ['type'],
        VendorDocument::class => ['vendor_id'],
    ];

    /**
     * The owner within which the code or name of a record identifies it.
     *
     * @var array<class-string<Model>, string>
     */
    private const PARENT_COLUMNS = [
        Control::class => 'standard_id',
        DataRequest::class => 'audit_id',
        PolicyException::class => 'policy_id',
        VendorDocument::class => 'vendor_id',
    ];

    /**
     * @param  class-string<Model>  $modelClass
     */
    public static function parentColumn(string $modelClass): ?string
    {
        foreach (self::PARENT_COLUMNS as $class => $column) {
            if (is_a($modelClass, $class, true)) {
                return $column;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data  the values to write, by column
     * @param  Model|null  $record  the record they are written to, null for a new one
     *
     * @throws InvalidArgumentException when a value would change who the record belongs to
     */
    public function check(array $data, ?Model $record): void
    {
        if ($record === null) {
            return;
        }

        foreach (self::COLUMNS as $class => $columns) {
            if (! $record instanceof $class) {
                continue;
            }

            foreach ($columns as $column) {
                if (array_key_exists($column, $data)
                    && $this->comparable($column, $data[$column]) !== $this->comparable($column, $record->getRawOriginal($column))) {
                    $this->refuse($column);
                }
            }
        }

        // The page of the audit starts and completes it, which takes the audit's manager and closes its items.
        if ($record instanceof Audit
            && array_key_exists('status', $data)
            && $this->comparable('status', $data['status']) !== $this->comparable('status', $record->getRawOriginal('status'))) {
            throw new InvalidArgumentException('The status of an existing audit cannot be changed by an import. Start or complete the audit on its page.');
        }

        // Without an assignee, an assessment that staff fill in opens to the vendor it is about.
        if ($record instanceof Survey
            && $record->vendor_id !== null
            && ! $record->isChecklist()
            && $record->isInternal()
            && array_key_exists('assigned_to_id', $data)
            && $data['assigned_to_id'] === null) {
            $this->refuse('assigned_to_id');
        }
    }

    private function comparable(string $column, mixed $value): ?string
    {
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

        if ($column === 'respondent_email') {
            return VendorSurveyAccess::normalizeEmail($value);
        }

        return blank($value) ? null : (string) $value;
    }

    private function refuse(string $column): never
    {
        throw new InvalidArgumentException("The {$column} column cannot be changed on an existing record.");
    }
}
