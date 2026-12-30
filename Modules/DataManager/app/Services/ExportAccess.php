<?php

namespace Modules\DataManager\Services;

use App\Enums\SurveyType;
use App\Models\Policy;
use App\Models\PolicyException;
use App\Models\Survey;
use App\Models\SurveyQuestion;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Policies\ChecklistPolicy;
use App\Policies\ChecklistTemplatePolicy;
use App\Services\RelationAuthorizer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Decides what a user may export: the entities, rows and related records the user can
 * already list and read elsewhere, and nothing without the Export Data permission.
 */
class ExportAccess
{
    /**
     * Entities without a policy of their own, and the model whose policy covers them. An
     * entity with neither cannot be exported by anyone.
     *
     * @var array<class-string<Model>, class-string<Model>>
     */
    private const COVERED_BY = [
        SurveyQuestion::class => SurveyTemplate::class,
        PolicyException::class => Policy::class,
    ];

    public function __construct(
        protected EntityRegistry $entityRegistry,
        protected SchemaInspector $schemaInspector
    ) {}

    public function allows(?User $user, string $entityKey): bool
    {
        $modelClass = $this->entityRegistry->getModel($entityKey);
        $ruleModel = $modelClass === null ? null : $this->ruleModel($modelClass);

        if ($user === null || $ruleModel === null) {
            return false;
        }

        $gate = Gate::forUser($user);

        // Some policies ask for a record in view(). An empty one stands for the entity as a whole.
        return $gate->allows('Export Data')
            && $gate->allows('viewAny', $ruleModel)
            && $gate->allows('view', new $ruleModel);
    }

    /**
     * The entities the user may export.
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
     * The rows of the entity the user may export.
     *
     * @return Builder<Model>
     *
     * @throws AuthorizationException
     */
    public function query(?User $user, string $entityKey): Builder
    {
        if ($user === null || ! $this->allows($user, $entityKey)) {
            throw new AuthorizationException('You are not allowed to export this data.');
        }

        /** @var class-string<Model> $modelClass */
        $modelClass = $this->entityRegistry->getModel($entityKey);
        $query = $modelClass::query();

        // Checklists and their templates are stored with the surveys, but have their own permissions.
        if (is_a($modelClass, Survey::class, true) && ! $this->mayReadChecklists($user)) {
            // Not the opposite of the checklists() scope: that one ignores a checklist made from
            // another kind of template.
            $query->where('type', '!=', SurveyType::INTERNAL_CHECKLIST);
        }

        if (is_a($modelClass, SurveyTemplate::class, true) && ! $this->mayReadChecklistTemplates($user)) {
            $query->where('type', '!=', SurveyType::INTERNAL_CHECKLIST);
        }

        if (is_a($modelClass, SurveyQuestion::class, true) && ! $this->mayReadChecklistTemplates($user)) {
            $query->whereNotIn('survey_template_id', SurveyTemplate::withTrashed()->checklists()->select('id'));
        }

        return $query;
    }

    /**
     * Whether the user may read this one record of an entity the user may export.
     */
    public function allowsRecord(User $user, Model $record): bool
    {
        // Another model's policy cannot judge this record, and has already allowed the entity.
        return $this->ruleModel($record::class) !== $record::class
            || Gate::forUser($user)->allows('view', $record);
    }

    /**
     * The many-to-many relationships whose related records the user may list, by the rule
     * the API has for relations.
     *
     * @return array<string, array{name: string, type: string, label: string}>
     */
    public function relationships(?User $user, string $entityKey): array
    {
        $modelClass = $this->entityRegistry->getModel($entityKey);

        if ($modelClass === null || ! $this->allows($user, $entityKey)) {
            return [];
        }

        $authorizer = new RelationAuthorizer($user, $modelClass);

        return array_filter(
            $this->schemaInspector->getManyToManyRelationships($modelClass),
            fn (array $relationship): bool => $authorizer->check($relationship['name'])[0] === 'allowed'
        );
    }

    /**
     * The model whose policy decides about the entity, or null when there is none.
     *
     * @param  class-string<Model>  $modelClass
     * @return class-string<Model>|null
     */
    private function ruleModel(string $modelClass): ?string
    {
        if (Gate::getPolicyFor($modelClass) !== null) {
            return $modelClass;
        }

        return self::COVERED_BY[$modelClass] ?? null;
    }

    // The Gate knows one policy per model, which for these two is the one for surveys.
    private function mayReadChecklists(User $user): bool
    {
        $policy = app(ChecklistPolicy::class);

        return $policy->viewAny($user) && $policy->view($user, new Survey);
    }

    private function mayReadChecklistTemplates(User $user): bool
    {
        $policy = app(ChecklistTemplatePolicy::class);

        return $policy->viewAny($user) && $policy->view($user, new SurveyTemplate);
    }
}
