<?php

namespace App\Validation;

use App\Models\Application;
use App\Models\Asset;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Control;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\Program;
use App\Models\Risk;
use App\Models\Standard;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;

/**
 * What a caller may write to a record of one type. The REST API and the MCP tools both ask here,
 * so neither accepts what the other refuses.
 *
 * @template TRecord of Model
 */
abstract class RecordRules
{
    private const OF = [
        Application::class => ApplicationRules::class,
        Asset::class => AssetRules::class,
        Audit::class => AuditRules::class,
        AuditItem::class => AuditItemRules::class,
        Control::class => ControlRules::class,
        Implementation::class => ImplementationRules::class,
        Policy::class => PolicyRules::class,
        Program::class => ProgramRules::class,
        Risk::class => RiskRules::class,
        Standard::class => StandardRules::class,
        Vendor::class => VendorRules::class,
    ];

    /**
     * @param  class-string<Model>  $modelClass
     * @return self<Model>|null
     */
    public static function of(string $modelClass): ?self
    {
        $rules = self::OF[$modelClass] ?? null;

        return $rules === null ? null : new $rules;
    }

    /**
     * The rules of a new record, or of a change to this one. A change may name some of the fields.
     *
     * @param  TRecord|null  $record
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    abstract protected function rules(?Model $record, array $input): array;

    /**
     * What to save of the input. Empty text must have been turned into null.
     *
     * @param  array<string, mixed>  $input
     * @param  TRecord|null  $record
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function validate(array $input, ?User $user, ?Model $record = null): array
    {
        $validated = Validator::make($input, $this->rules($record, $input))->validate();
        $this->authorize($validated, $user, $record);

        return $this->complete($validated, $record);
    }

    /**
     * Save the values that validate() gave for a change to this record.
     *
     * @param  TRecord  $record
     * @param  array<string, mixed>  $validated
     */
    public function save(Model $record, array $validated): void
    {
        $record->update($validated);
    }

    /**
     * The fields a caller may write, and whether a new record needs them.
     *
     * @return array<string, bool>
     */
    public function fields(): array
    {
        $fields = [];

        foreach ($this->rules(null, []) as $field => $rules) {
            $rules = is_string($rules) ? explode('|', $rules) : (array) $rules;

            // Rules such as "tags.*" are about what is inside a value.
            if (! str_contains($field, '.') && ! in_array('missing', $rules, true)) {
                $fields[$field] = in_array('required', $rules, true);
            }
        }

        return $fields;
    }

    /**
     * Values that take more than the permission to write the record.
     *
     * @param  array<string, mixed>  $validated
     * @param  TRecord|null  $record
     *
     * @throws AuthorizationException
     */
    protected function authorize(array $validated, ?User $user, ?Model $record): void {}

    /**
     * Check the values against each other and the stored ones, and add what follows from them.
     *
     * @param  array<string, mixed>  $validated
     * @param  TRecord|null  $record
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    protected function complete(array $validated, ?Model $record): array
    {
        return $validated;
    }

    /**
     * The validation rule for the ID of a soft-deletable record: one that is not in the trash, or
     * the one the record already names.
     */
    protected function existsRule(string $table, int|string|null $current = null): Exists
    {
        return Rule::exists($table, 'id')->where(
            fn (QueryBuilder $query) => $query->whereNull('deleted_at')->when($current !== null, fn (QueryBuilder $query) => $query->orWhere('id', $current)),
        );
    }
}
