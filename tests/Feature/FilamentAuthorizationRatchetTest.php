<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\About;
use App\Filament\Concerns\AuthorizesPivotActions;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\ToDo;
use App\Filament\Resources\PolicyResource\RelationManagers\ExceptionsRelationManager;
use App\Filament\Resources\RiskResource\RelationManagers\MitigationsRelationManager;
use App\Filament\Resources\SurveyResource\RelationManagers\AnswersRelationManager;
use App\Filament\Widgets\TrustCenter\Concerns\RequiresTrustCenterManagement;
use Filament\Actions\Action;
use Filament\Actions\AssociateAction;
use Filament\Actions\AttachAction;
use Filament\Actions\BulkAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\DetachAction;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\DissociateAction;
use Filament\Actions\DissociateBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\ImportAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Illuminate\Support\Facades\Gate;
use PhpParser\Node\Expr\ConstFetch;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\FilamentActionScanner;
use Tests\TestCase;

/**
 * Filament allows an action unless something says otherwise, and it does so silently. These tests
 * fail when an entry point is added without naming who may use it.
 */
class FilamentAuthorizationRatchetTest extends TestCase
{
    /**
     * Custom actions that may go without ->authorize(), and why.
     */
    private const array UNGUARDED_ACTIONS = [
        'Admin/Pages/Settings/StorageSettings.php:testS3Connection' => 'changes nothing; canAccess() is re-checked on every request',
        'Admin/Pages/Settings/StorageSettings.php:testDigitalOceanConnection' => 'changes nothing; canAccess() is re-checked on every request',
        'Resources/RiskResource.php:reset_filters' => 'clears filters in the browser',
    ];

    /**
     * Custom pages that every signed-in user may open, and why.
     */
    private const array OPEN_PAGES = [
        About::class => 'shows the version, the licence and the bill of materials',
        Dashboard::class => 'the landing page; each widget gates itself',
        ToDo::class => 'lists only the signed-in user\'s own work',
    ];

    /**
     * Relation managers whose records have no policy: each action there is authorized on the owner.
     */
    private const array OWNER_AUTHORIZED = [
        MitigationsRelationManager::class,
        ExceptionsRelationManager::class,
        AnswersRelationManager::class,
    ];

    private const array EXPORTS_AND_IMPORTS = [ExportAction::class, ExportBulkAction::class, ImportAction::class, ReplicateAction::class];

    private const array RECORD_ACTIONS = [
        CreateAction::class, EditAction::class, DeleteAction::class, DeleteBulkAction::class, RestoreAction::class,
        RestoreBulkAction::class, ForceDeleteAction::class, ForceDeleteBulkAction::class,
    ];

    private const array PIVOT_ACTIONS = [
        AttachAction::class, DetachAction::class, DetachBulkAction::class,
        AssociateAction::class, DissociateAction::class, DissociateBulkAction::class,
    ];

    #[Test]
    public function every_custom_action_names_its_ability(): void
    {
        $this->assertSame([], $this->unguarded(
            $this->sources(),
            fn (array $chain): bool => in_array($chain['class'], [Action::class, BulkAction::class], true) && isset($chain['calls']['action']),
        ), 'Add ->authorize() or ->authorizeIndividualRecords(), or justify the action in UNGUARDED_ACTIONS.');
    }

    #[Test]
    public function every_export_and_import_names_its_ability(): void
    {
        $this->assertSame([], $this->unguarded(
            $this->sources(),
            fn (array $chain): bool => in_array($chain['class'], self::EXPORTS_AND_IMPORTS, true),
        ), 'Filament checks no policy for these actions.');
    }

    /**
     * Resource pages and relation managers map these actions to the policy. Widgets and custom pages do not.
     */
    #[Test]
    public function record_actions_outside_resources_name_their_ability(): void
    {
        $sources = array_filter(
            $this->sources(),
            fn (string $path): bool => ! str_contains($path, 'Resource.php')
                && ! str_contains($path, 'RelationManager.php')
                && ! preg_match('~Resources/\w+/Pages/~', $path)
                && ! in_array(RequiresTrustCenterManagement::class, class_uses_recursive($this->className($path)), true),
            ARRAY_FILTER_USE_KEY,
        );

        $this->assertNotSame([], $sources);
        $this->assertSame([], $this->unguarded($sources, fn (array $chain): bool => in_array($chain['class'], self::RECORD_ACTIONS, true)));
    }

    #[Test]
    public function relation_managers_without_a_child_policy_authorize_on_the_owner(): void
    {
        foreach (self::OWNER_AUTHORIZED as $manager) {
            $source = (string) file_get_contents((string) (new ReflectionClass($manager))->getFileName());

            $this->assertSame([], $this->unguarded([$manager => $source], fn (array $chain): bool => in_array($chain['class'], self::RECORD_ACTIONS, true)));
        }
    }

    #[Test]
    public function relation_managers_that_attach_or_detach_authorize_the_owner(): void
    {
        $missing = [];

        foreach ($this->sources() as $path => $source) {
            $classes = array_column(FilamentActionScanner::chains($source), 'class');

            if (array_intersect($classes, self::PIVOT_ACTIONS) !== []
                && ! in_array(AuthorizesPivotActions::class, class_uses_recursive($this->className($path)), true)) {
                $missing[] = $path;
            }
        }

        $this->assertSame([], $missing, 'Use the AuthorizesPivotActions trait.');
    }

    #[Test]
    public function reordering_a_table_has_a_condition(): void
    {
        $missing = [];

        foreach ($this->sources() as $path => $source) {
            // A table names its column here; the repeaters that share the method name do not.
            if (preg_match('/->reorderable\(\s*[\'"](?!.*condition:)/', $source)) {
                $missing[] = $path;
            }
        }

        $this->assertSame([], $missing, 'reorderTable() checks nothing but this condition.');
    }

    #[Test]
    public function every_custom_page_decides_who_may_open_it(): void
    {
        $open = [];

        foreach (array_keys($this->sources()) as $path) {
            $class = $this->className($path);

            if (! is_subclass_of($class, Page::class) || is_subclass_of($class, ResourcePage::class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }

            if (! str_starts_with((new ReflectionMethod($class, 'canAccess'))->getDeclaringClass()->getName(), 'App\\') && ! isset(self::OPEN_PAGES[$class])) {
                $open[] = $class;
            }
        }

        $this->assertSame([], $open, 'Declare canAccess(), or justify the page in OPEN_PAGES.');
    }

    /**
     * Filament reads a missing policy method as permission.
     */
    #[Test]
    public function every_policy_answers_everything_filament_asks(): void
    {
        $missing = [];

        foreach (glob(app_path('Policies/*.php')) ?: [] as $file) {
            $policy = 'App\\Policies\\'.basename($file, '.php');

            foreach (['viewAny', 'view', 'create', 'update', 'delete', 'deleteAny', 'restore', 'restoreAny', 'forceDelete', 'forceDeleteAny'] as $ability) {
                if (! method_exists($policy, $ability)) {
                    $missing[] = "$policy::$ability";
                }
            }
        }

        $this->assertSame([], $missing);
    }

    #[Test]
    public function every_model_with_a_resource_or_tab_has_a_policy(): void
    {
        $missing = [];

        foreach (['app', 'admin'] as $panel) {
            /** @var class-string<resource> $resource */
            foreach (Filament::getPanel($panel)->getResources() as $resource) {
                $owner = $resource::getModel();

                if (Gate::getPolicyFor($owner) === null) {
                    $missing[] = $owner;
                }

                foreach ($resource::getRelations() as $manager) {
                    if (! is_string($manager) || ! is_subclass_of($manager, RelationManager::class) || in_array($manager, self::OWNER_AUTHORIZED, true)) {
                        continue;
                    }

                    $related = (new $owner)->{$manager::getRelationshipName()}()->getRelated()::class;

                    if (Gate::getPolicyFor($related) === null) {
                        $missing[] = "$manager: $related";
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)));
    }

    #[Test]
    public function the_allow_lists_hold_nothing_that_is_gone(): void
    {
        $existing = [];

        foreach ($this->sources() as $path => $source) {
            foreach (FilamentActionScanner::chains($source) as $chain) {
                $existing["$path:{$chain['name']}"] = true;
            }
        }

        $this->assertSame([], array_diff_key(self::UNGUARDED_ACTIONS, $existing));
    }

    #[Test]
    public function the_scanner_sees_what_it_should(): void
    {
        $source = <<<'PHP'
            <?php
            use Filament\Actions\Action as Button;
            use Filament\Actions\BulkAction;
            $a = [
                Button::make('open')->action(fn () => null)->visible(fn () => auth()->user()->can('x')),
                Button::make('always')->authorize(true)->action('save'),
                Button::make('guarded')->authorize('update')->action('save'),
                Button::make('link')->url('/'),
                BulkAction::make('nested')->schema([Button::make('inner')->action('go')])->authorizeIndividualRecords('update')->action('go'),
            ];
            PHP;

        $this->assertSame(['snippet.php:open (line 5)', 'snippet.php:always (line 6)', 'snippet.php:inner (line 9)'], $this->unguarded(
            ['snippet.php' => $source],
            fn (array $chain): bool => in_array($chain['class'], [Action::class, BulkAction::class], true) && isset($chain['calls']['action']),
        ));
    }

    /**
     * The vendor portal is its own panel with its own user table and rules.
     *
     * @return array<string, string>
     */
    protected function sources(): array
    {
        return array_filter(FilamentActionScanner::sources(), fn (string $path): bool => ! str_starts_with($path, 'Vendor/'), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @return class-string
     */
    protected function className(string $path): string
    {
        return 'App\\Filament\\'.str_replace(['/', '.php'], ['\\', ''], $path);
    }

    /**
     * @param  array<string, string>  $sources
     * @param  callable(array<string, mixed>): bool  $needsGuard
     * @return array<int, string>
     */
    protected function unguarded(array $sources, callable $needsGuard): array
    {
        $unguarded = [];

        foreach ($sources as $path => $source) {
            foreach (FilamentActionScanner::chains($source) as $chain) {
                if ($needsGuard($chain) && ! $this->isGuarded($chain) && ! isset(self::UNGUARDED_ACTIONS["$path:{$chain['name']}"])) {
                    $unguarded[] = "$path:{$chain['name']} (line {$chain['line']})";
                }
            }
        }

        return $unguarded;
    }

    /**
     * @param  array<string, mixed>  $chain
     */
    protected function isGuarded(array $chain): bool
    {
        foreach (['authorize', 'authorizeAny', 'authorizeIndividualRecords'] as $method) {
            $arguments = $chain['calls'][$method] ?? [];

            if ($arguments !== [] && ! $arguments[0]->value instanceof ConstFetch) {
                return true;
            }
        }

        return false;
    }
}
