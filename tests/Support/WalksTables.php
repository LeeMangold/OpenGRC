<?php

namespace Tests\Support;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Enums\SurveyStatus;
use App\Enums\SurveyType;
use App\Models\Asset;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorUser;
use Filament\Facades\Filament;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;

/**
 * Finds every table of a panel, to check what the database makes of its columns.
 */
trait WalksTables
{
    /** @var array<class-string<Model>, Model> */
    private array $records = [];

    /**
     * SQLite reads "name" as text when there is no such column, but not `name`.
     */
    private function refuseUnknownColumns(): void
    {
        $connection = DB::connection();
        $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
        {
            protected function wrapValue($value): string
            {
                return $value === '*' ? $value : '`'.str_replace('`', '``', $value).'`';
            }
        });
    }

    /** Open a panel as someone who is allowed everything: these tests are about the database. */
    private function openPanel(string $panel): void
    {
        $this->withoutVite();
        Gate::before(fn (): bool => true);
        Filament::setCurrentPanel($panel);

        $panel === 'vendor'
            ? $this->actingAs(VendorUser::create(['vendor_id' => Vendor::factory()->create()->id, 'name' => 'Contact', 'email' => 'contact@vendor.test', 'password' => 'password-123456']), 'vendor')
            : $this->actingAs(User::factory()->create());
    }

    /**
     * Every list page, relation manager, page and widget with a table in the current panel.
     *
     * @return list<array{class-string, array<string, mixed>}>
     */
    private function tables(): array
    {
        $tables = [];

        foreach (Filament::getCurrentPanel()->getResources() as $resource) {
            foreach ($resource::getPages() as $page) {
                if (is_subclass_of($page->getPage(), HasTable::class)) {
                    $tables[] = [$page->getPage(), []];
                }
            }

            foreach ($resource::getRelations() as $manager) {
                $tables[] = [$manager, ['ownerRecord' => $this->record($resource::getModel()), 'pageClass' => ($resource::getPages()['edit'] ?? $resource::getPages()['view'])->getPage()]];
            }
        }

        $components = [...Filament::getCurrentPanel()->getPages(), ...Filament::getCurrentPanel()->getWidgets()];

        // Pages place some widgets themselves, without the panel knowing them.
        if (Filament::getCurrentPanel()->getId() === 'app') {
            foreach ([...File::allFiles(app_path('Filament/Widgets')), ...File::allFiles(app_path('Livewire'))] as $file) {
                $components[] = 'App\\'.strtr(substr($file->getPathname(), strlen(app_path()) + 1, -4), '/', '\\');
            }
        }

        foreach (array_unique($components) as $component) {
            if (is_subclass_of($component, HasTable::class)) {
                $tables[] = [$component, []];
            }
        }

        return $tables;
    }

    /** @param  class-string<Model>  $model */
    private function record(string $model): Model
    {
        $creator = User::factory()->create();
        $template = fn (): SurveyTemplate => SurveyTemplate::create(['title' => 'Template', 'created_by_id' => $creator->id, 'type' => SurveyType::VENDOR_ASSESSMENT]);

        return $this->records[$model] ??= match ($model) {
            Asset::class => Asset::factory()->create(['asset_tag' => 'LAP-1', 'name' => 'Laptop']),
            Taxonomy::class => Taxonomy::whereNull('parent_id')->firstOrFail(),
            Role::class => Role::create(['name' => 'Role '.fake()->unique()->word(), 'guard_name' => 'web']),
            SurveyTemplate::class => $template(),
            Survey::class => Survey::create(['survey_template_id' => $template()->id, 'title' => 'Survey', 'created_by_id' => $creator->id, 'type' => SurveyType::VENDOR_ASSESSMENT, 'status' => SurveyStatus::SENT]),
            default => $model::factory()->create(),
        };
    }
}
