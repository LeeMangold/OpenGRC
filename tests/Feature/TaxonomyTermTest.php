<?php

namespace Tests\Feature;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Filament\Admin\Resources\TaxonomyResource\Pages\EditTaxonomy;
use App\Filament\Admin\Resources\TaxonomyResource\RelationManagers\TaxonomyChildrenRelationManager;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class TaxonomyTermTest extends TestCase
{
    use RefreshDatabase;

    private Taxonomy $colors;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['List Taxonomy', 'Read Taxonomy', 'Create Taxonomy', 'Update Taxonomy'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $this->actingAs(User::factory()->create()->givePermissionTo(['List Taxonomy', 'Read Taxonomy', 'Create Taxonomy', 'Update Taxonomy']));
        Filament::setCurrentPanel('admin');
        $this->colors = Taxonomy::create(['name' => 'Color', 'type' => 'color']);
    }

    private function term(string $name): Taxonomy
    {
        return Taxonomy::create(['name' => $name, 'type' => 'color', 'parent_id' => $this->colors->id]);
    }

    private function terms(): Testable
    {
        return Livewire::test(TaxonomyChildrenRelationManager::class, ['ownerRecord' => $this->colors, 'pageClass' => EditTaxonomy::class])->assertOk();
    }

    #[Test]
    public function a_term_can_take_the_name_of_a_deleted_term(): void
    {
        $deleted = $this->term('Red');
        $deleted->delete();
        $term = $this->term('Blue');

        $this->terms()->callAction(TestAction::make('edit')->table($term), ['name' => 'Red'])->assertHasNoActionErrors();

        // The deleted term keeps its slug, so this one gets a number.
        $this->assertSame(['Red', 'red-1'], [$term->fresh()->name, $term->fresh()->slug]);
        $this->assertSame('red', $deleted->fresh()->slug);
        $this->assertTrue($deleted->fresh()->trashed());
    }

    #[Test]
    public function a_taxonomy_can_take_the_name_of_a_deleted_term_of_its_type(): void
    {
        $this->term('Red')->delete();

        Livewire::test(EditTaxonomy::class, ['record' => $this->colors->id])->assertOk()
            ->fillForm(['name' => 'Red'])->call('save')->assertHasNoFormErrors();

        $this->assertSame('red-1', $this->colors->fresh()->slug);
    }

    #[Test]
    public function a_new_term_with_the_name_of_a_deleted_term_restores_it(): void
    {
        $deleted = $this->term('Red');
        $deleted->delete();

        $this->terms()->callAction(TestAction::make('create')->table(), ['name' => 'Red'])->assertHasNoActionErrors();

        $this->assertSame([$deleted->id], $this->colors->children()->pluck('id')->all());
        $this->assertSame('red', $deleted->fresh()->slug);
    }

    #[Test]
    public function the_server_decides_the_slug_and_the_type_of_a_term(): void
    {
        $this->terms()->mountAction(TestAction::make('create')->table())->fillForm(['name' => 'Red'])
            ->set('mountedActions.0.data.slug', 'forged')->set('mountedActions.0.data.type', 'forged')
            ->callMountedAction()->assertHasNoFormErrors();

        $term = $this->colors->children()->sole();
        $this->assertSame(['red', 'color'], [$term->slug, $term->type]);

        $this->terms()->mountAction(TestAction::make('edit')->table($term))->fillForm(['description' => 'Warm'])
            ->set('mountedActions.0.data.slug', 'forged')->set('mountedActions.0.data.type', 'forged')
            ->callMountedAction()->assertHasNoFormErrors();

        $this->assertSame(['red', 'color', 'Warm'], [$term->fresh()->slug, $term->fresh()->type, $term->fresh()->description]);
    }
}
