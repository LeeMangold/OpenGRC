<?php

namespace Modules\DataManager\Services;

use App\Enums\SurveyType;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Policies\ChecklistPolicy;
use App\Policies\ChecklistTemplatePolicy;
use App\Services\AuditImportGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Decides what a user may import: the records the user can add or change elsewhere,
 * and nothing without the Import Data permission.
 */
class ImportAccess
{
    /**
     * Checklists and their templates are stored with the surveys, but have their own
     * permissions. The Gate knows one policy per model, which for these is the one for surveys.
     *
     * @var array<class-string<Model>, array{policy: class-string, name: string}>
     */
    private const CHECKLISTS = [
        Survey::class => ['policy' => ChecklistPolicy::class, 'name' => 'checklists'],
        SurveyTemplate::class => ['policy' => ChecklistTemplatePolicy::class, 'name' => 'checklist templates'],
    ];

    public function __construct(
        protected EntityRegistry $entityRegistry,
        protected AuditImportGuard $auditGuard
    ) {}

    /**
     * Whether the user may add or change any record of the entity.
     */
    public function allows(?User $user, string $entityKey): bool
    {
        $modelClass = $this->entityRegistry->getModel($entityKey);
        $ruleModel = $modelClass === null ? null : $this->entityRegistry->ruleModel($modelClass);

        if ($user === null || $ruleModel === null || ! Gate::forUser($user)->allows('Import Data')) {
            return false;
        }

        // The policy of a record of an audit asks for its audit, which an empty record does not have.
        if (AuditImportGuard::covers($ruleModel)) {
            return $this->auditGuard->allowsSome($user, $ruleModel);
        }

        // An empty record stands for the entity as a whole.
        $kinds = [new $ruleModel];
        if (isset(self::CHECKLISTS[$ruleModel])) {
            $kinds[] = (new $ruleModel)->forceFill(['type' => SurveyType::INTERNAL_CHECKLIST]);
        }

        // Adding a record that another model's policy covers changes the record it belongs to.
        $abilities = $ruleModel === $modelClass ? ['create', 'update'] : ['update'];

        foreach ($kinds as $record) {
            foreach ($abilities as $ability) {
                if ($this->judge($user, $ability, $record)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The entities the user may import.
     *
     * @return list<string>
     */
    public function entityKeys(?User $user): array
    {
        return array_values(array_filter(
            $this->entityRegistry->keys(),
            fn (string $key): bool => $this->allows($user, $key)
        ));
    }

    /**
     * @throws AuthorizationException when the user may not import the entity at all
     */
    public function authorize(?User $user, string $entityKey): User
    {
        if ($user === null || ! $this->allows($user, $entityKey)) {
            throw new AuthorizationException('You are not allowed to import this data.');
        }

        return $user;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $data  the values of the new record, by column
     *
     * @throws InvalidArgumentException when the user may not add this record
     */
    public function checkNew(User $user, string $modelClass, array $data): void
    {
        if (AuditImportGuard::covers($modelClass)) {
            $this->auditGuard->check($user, $modelClass, $data, null);

            return;
        }

        $this->check($user, 'create', (new $modelClass)->forceFill($data));
    }

    /**
     * Judge a record as it is now. This comes before any message that says something about it.
     *
     * @throws InvalidArgumentException when the user may not change this record
     */
    public function checkExisting(User $user, Model $record): void
    {
        if (AuditImportGuard::covers($record::class)) {
            $this->auditGuard->check($user, $record::class, [], $record);

            return;
        }

        $this->check($user, 'update', $record);
    }

    /**
     * Judge a record as it would be with the new values, when these give it to another record.
     * RecordOwnerImportGuard has refused any other change that a policy looks at.
     *
     * @param  array<string, mixed>  $data  the values to write, by column
     *
     * @throws InvalidArgumentException when the user may not change the record to this
     */
    public function checkMove(User $user, Model $record, array $data): void
    {
        $column = $this->entityRegistry->ruleColumn($record::class);

        if ($column !== null && array_key_exists($column, $data) && $data[$column] !== $record->getAttribute($column)) {
            $this->check($user, 'update', $record->replicate()->forceFill([$column => $data[$column]]));
        }
    }

    private function check(User $user, string $ability, Model $record): void
    {
        $action = $ability === 'create' ? 'add' : 'change';
        $column = $this->entityRegistry->ruleColumn($record::class);

        if ($column === null) {
            if (! $this->judge($user, $ability, $record)) {
                throw new InvalidArgumentException("You cannot {$action} {$this->name($record)}. That takes the permission to {$ability} them.");
            }

            return;
        }

        /** @var class-string<Survey|SurveyTemplate> $ruleModel */
        $ruleModel = $this->entityRegistry->ruleModel($record::class);
        $parent = $ruleModel::withTrashed()->find($record->getAttribute($column));

        // One answer for both, or it would say which ids exist.
        if ($parent === null || ! $this->judge($user, 'update', $parent)) {
            $parentName = str(class_basename($ruleModel))->snake(' ');

            throw new InvalidArgumentException("You cannot {$action} {$this->name($record)} of this {$parentName}. That takes an existing {$parentName} that you may change.");
        }
    }

    /**
     * Ask the policy that decides about this record.
     */
    private function judge(User $user, string $ability, Model $record): bool
    {
        if ($this->isChecklist($record)) {
            return app(self::CHECKLISTS[$record::class]['policy'])->{$ability}($user, $record);
        }

        return Gate::forUser($user)->allows($ability, $ability === 'create' ? $record::class : $record);
    }

    private function isChecklist(Model $record): bool
    {
        return isset(self::CHECKLISTS[$record::class]) && $record->getAttribute('type') === SurveyType::INTERNAL_CHECKLIST;
    }

    private function name(Model $record): string
    {
        return $this->isChecklist($record)
            ? self::CHECKLISTS[$record::class]['name']
            : (string) str(class_basename($record))->plural()->snake(' ');
    }
}
