<?php

namespace Modules\DataManager\Services;

use App\Models\Application;
use App\Models\Asset;
use App\Models\Audit;
use App\Models\AuditItem;
use App\Models\Checklist;
use App\Models\ChecklistTemplate;
use App\Models\Control;
use App\Models\DataRequest;
use App\Models\FileAttachment;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\PolicyException;
use App\Models\Program;
use App\Models\Risk;
use App\Models\Standard;
use App\Models\Survey;
use App\Models\SurveyQuestion;
use App\Models\SurveyTemplate;
use App\Models\Vendor;
use App\Models\VendorDocument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class EntityRegistry
{
    /**
     * Entities without a policy of their own: the model whose policy covers them, and the column
     * that names the record of it they belong to. An entity with neither cannot be imported or
     * exported by anyone.
     *
     * @var array<class-string<Model>, array{model: class-string<Model>, column: string}>
     */
    private const COVERED_BY = [
        SurveyQuestion::class => ['model' => SurveyTemplate::class, 'column' => 'survey_template_id'],
        PolicyException::class => ['model' => Policy::class, 'column' => 'policy_id'],
    ];

    /**
     * All registered entities for import/export.
     *
     * @var array<string, array{model: class-string, group: string, label: string}>
     */
    protected array $entities = [];

    public function __construct()
    {
        $this->registerEntities();
    }

    /**
     * Register all importable/exportable entities.
     */
    protected function registerEntities(): void
    {
        // Core GRC
        $this->register('standards', Standard::class, 'Core GRC');
        $this->register('controls', Control::class, 'Core GRC');
        $this->register('implementations', Implementation::class, 'Core GRC');
        $this->register('policies', Policy::class, 'Core GRC');
        $this->register('audits', Audit::class, 'Core GRC');
        $this->register('audit_items', AuditItem::class, 'Core GRC');
        $this->register('risks', Risk::class, 'Core GRC');
        $this->register('programs', Program::class, 'Core GRC');

        // Third-Party Management
        $this->register('vendors', Vendor::class, 'Third-Party');
        $this->register('applications', Application::class, 'Third-Party');
        $this->register('assets', Asset::class, 'Third-Party');
        $this->register('vendor_documents', VendorDocument::class, 'Third-Party');

        // Survey & Assessment
        $this->register('surveys', Survey::class, 'Survey & Assessment');
        $this->register('survey_templates', SurveyTemplate::class, 'Survey & Assessment');
        $this->register('survey_questions', SurveyQuestion::class, 'Survey & Assessment');

        // Only register Checklist entities if they exist (may not be implemented yet)
        if (class_exists(Checklist::class)) {
            $this->register('checklists', Checklist::class, 'Survey & Assessment');
        }
        if (class_exists(ChecklistTemplate::class)) {
            $this->register('checklist_templates', ChecklistTemplate::class, 'Survey & Assessment');
        }

        // Data Management
        $this->register('data_requests', DataRequest::class, 'Data Management');
        $this->register('file_attachments', FileAttachment::class, 'Data Management');
        $this->register('policy_exceptions', PolicyException::class, 'Data Management');
    }

    /**
     * Register a single entity.
     *
     * @param  class-string  $modelClass
     */
    public function register(string $key, string $modelClass, string $group): void
    {
        $this->entities[$key] = [
            'key' => $key,
            'model' => $modelClass,
            'group' => $group,
            'label' => str($key)->replace('_', ' ')->title()->toString(),
        ];
    }

    /**
     * Get all registered entities.
     *
     * @return array<string, array{model: class-string, group: string, label: string}>
     */
    public function all(): array
    {
        return $this->entities;
    }

    /**
     * Get a single entity by key.
     */
    public function get(string $key): ?array
    {
        return $this->entities[$key] ?? null;
    }

    /**
     * Get the model class for an entity key.
     *
     * @return class-string|null
     */
    public function getModel(string $key): ?string
    {
        return $this->entities[$key]['model'] ?? null;
    }

    /**
     * The model whose policy decides about the entity, or null when there is none.
     *
     * @param  class-string<Model>  $modelClass
     * @return class-string<Model>|null
     */
    public function ruleModel(string $modelClass): ?string
    {
        if (Gate::getPolicyFor($modelClass) !== null) {
            return $modelClass;
        }

        return self::COVERED_BY[$modelClass]['model'] ?? null;
    }

    /**
     * The column with the id of the record whose policy decides, or null when the entity has a
     * policy of its own.
     *
     * @param  class-string<Model>  $modelClass
     */
    public function ruleColumn(string $modelClass): ?string
    {
        return $this->ruleModel($modelClass) === $modelClass ? null : self::COVERED_BY[$modelClass]['column'] ?? null;
    }

    /**
     * Get entities grouped by their group name.
     *
     * @return array<string, array<string, array>>
     */
    public function grouped(): array
    {
        return collect($this->entities)
            ->groupBy('group')
            ->toArray();
    }

    /**
     * Get options formatted for a Filament Select component with option groups.
     *
     * @param  list<string>|null  $keys  the entities to offer, all of them by default
     * @return array<string, array<string, string>>
     */
    public function getGroupedOptions(?array $keys = null): array
    {
        return collect($this->entities)
            ->when($keys !== null, fn ($entities) => $entities->only($keys))
            ->groupBy('group')
            ->map(fn ($items) => $items->pluck('label', 'key')->toArray())
            ->toArray();
    }

    /**
     * Get flat options for a simple select.
     *
     * @return array<string, string>
     */
    public function getOptions(): array
    {
        return collect($this->entities)
            ->pluck('label', 'key')
            ->toArray();
    }

    /**
     * Check if an entity key exists.
     */
    public function has(string $key): bool
    {
        return isset($this->entities[$key]);
    }

    /**
     * Get all entity keys.
     *
     * @return array<string>
     */
    public function keys(): array
    {
        return array_keys($this->entities);
    }
}
