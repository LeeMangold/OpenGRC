<?php

namespace Tests\Feature;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Filament\Admin\Resources\TaxonomyResource\Pages\CreateTaxonomy;
use App\Filament\Admin\Resources\TaxonomyResource\Pages\EditTaxonomy;
use App\Filament\Admin\Resources\TaxonomyResource\Pages\ListTaxonomies;
use App\Filament\Admin\Resources\TaxonomyResource\RelationManagers\TaxonomyChildrenRelationManager;
use App\Models\User;
use Database\Seeders\AssetTaxonomySeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\CallsMcpTools;
use Tests\TestCase;

class ProtectedTaxonomyTest extends TestCase
{
    use CallsMcpTools;
    use RefreshDatabase;

    private const array PERMISSIONS = ['List Taxonomy', 'Read Taxonomy', 'Create Taxonomy', 'Update Taxonomy', 'Delete Taxonomy'];

    private Taxonomy $assetTypes;

    private Taxonomy $colors;

    private Taxonomy $red;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::PERMISSIONS as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $this->actingAs(User::factory()->create()->givePermissionTo(self::PERMISSIONS));
        Filament::setCurrentPanel('admin');
        $this->seed(AssetTaxonomySeeder::class);
        $this->assetTypes = Taxonomy::where('slug', 'asset-type')->firstOrFail();
        $this->colors = Taxonomy::create(['name' => 'Color', 'type' => 'color']);
        $this->red = Taxonomy::create(['name' => 'Red', 'type' => 'color', 'parent_id' => $this->colors->id]);
    }

    /** The gate allows a Super Admin everything, so the policy alone does not protect a taxonomy. */
    private function actAsSuperAdmin(): void
    {
        Role::findOrCreate('Super Admin', 'web');
        $this->actingAs(User::factory()->create()->assignRole('Super Admin'));
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function a_protected_taxonomy_cannot_be_deleted(bool $isSuperAdmin): void
    {
        if ($isSuperAdmin) {
            $this->actAsSuperAdmin();
        }

        $terms = $this->assetTypes->children()->count();

        Livewire::test(EditTaxonomy::class, ['record' => $this->assetTypes->id])->assertOk()
            ->assertActionHidden('delete')->call('mountAction', 'delete')->call('callMountedAction');
        Livewire::test(ListTaxonomies::class)->assertOk()
            ->assertActionHidden(TestAction::make('delete')->table($this->assetTypes))
            ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => $this->assetTypes->id])->call('callMountedAction');

        $this->assertFalse($this->assetTypes->fresh()->trashed());
        $this->assertGreaterThan(0, $terms);
        $this->assertSame($terms, $this->assetTypes->children()->count());
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function a_bulk_delete_leaves_protected_taxonomies_and_says_so(bool $isSuperAdmin): void
    {
        if ($isSuperAdmin) {
            $this->actAsSuperAdmin();
        }

        Livewire::test(ListTaxonomies::class)->assertOk()
            ->selectTableRecords([$this->assetTypes->id, $this->colors->id])->callAction(TestAction::make('delete')->table()->bulk())
            ->assertNotified('Deleted 1 of 2');

        $this->assertFalse($this->assetTypes->fresh()->trashed());
        $this->assertTrue($this->colors->fresh()->trashed());
        $this->assertTrue($this->red->fresh()->trashed());
    }

    #[Test]
    #[TestWith([ListTaxonomies::class])]
    #[TestWith([EditTaxonomy::class])]
    public function deleting_a_taxonomy_deletes_its_terms_and_creating_it_again_restores_them(string $page): void
    {
        $shade = Taxonomy::create(['name' => 'Crimson', 'type' => 'color', 'parent_id' => $this->red->id]);

        Livewire::test($page, $page === EditTaxonomy::class ? ['record' => $this->colors->id] : [])->assertOk()
            ->callAction($page === EditTaxonomy::class ? 'delete' : TestAction::make('delete')->table($this->colors))
            ->assertNotified();

        foreach ([$this->colors, $this->red, $shade] as $taxonomy) {
            $this->assertTrue($taxonomy->fresh()->trashed(), $taxonomy->name);
        }

        Livewire::test(CreateTaxonomy::class)->fillForm(['name' => 'Color'])->call('create')->assertHasNoFormErrors();

        $this->assertFalse($this->colors->fresh()->trashed());
        $this->assertSame([$this->red->id], $this->colors->children()->pluck('id')->all());
        $this->assertSame([$shade->id], $this->red->children()->pluck('id')->all());
    }

    #[Test]
    public function terms_of_a_protected_taxonomy_can_be_deleted(): void
    {
        [$first, $second, $third] = $this->assetTypes->children()->take(3)->get();
        // A term can have the name of a protected taxonomy.
        $scope = Taxonomy::create(['name' => 'Scope', 'type' => 'color', 'parent_id' => $this->colors->id]);
        $terms = fn (Taxonomy $owner) => Livewire::test(TaxonomyChildrenRelationManager::class, ['ownerRecord' => $owner, 'pageClass' => EditTaxonomy::class])->assertOk();

        $terms($this->assetTypes)->callAction(TestAction::make('delete')->table($first));
        $terms($this->assetTypes)->selectTableRecords([$second->id, $third->id])->callAction(TestAction::make('delete')->table()->bulk());
        $terms($this->colors)->callAction(TestAction::make('delete')->table($scope));

        foreach ([$first, $second, $third, $scope] as $term) {
            $this->assertTrue($term->fresh()->trashed(), $term->name);
        }
    }

    #[Test]
    public function a_protected_taxonomy_keeps_its_slug_under_another_name(): void
    {
        foreach ([$this->assetTypes, $this->colors] as $taxonomy) {
            Livewire::test(EditTaxonomy::class, ['record' => $taxonomy->id])->assertOk()
                ->fillForm(['name' => 'Kind '.$taxonomy->id])->call('save')->assertHasNoFormErrors();
        }

        $this->assertSame(['Kind '.$this->assetTypes->id, 'asset-type'], [$this->assetTypes->fresh()->name, $this->assetTypes->fresh()->slug]);
        $this->assertSame('kind-'.$this->colors->id, $this->colors->fresh()->slug);
    }

    #[Test]
    public function the_mcp_tool_protects_the_same_taxonomies(): void
    {
        $this->setUpMcp(seeded: false);
        $user = $this->userWithPermissions(self::PERMISSIONS);
        $scope = Taxonomy::create(['name' => 'Scope', 'type' => 'color', 'parent_id' => $this->colors->id]);
        $shade = Taxonomy::create(['name' => 'Crimson', 'type' => 'color', 'parent_id' => $this->red->id]);
        $criticality = Taxonomy::where('slug', 'asset-criticality')->firstOrFail();
        $criticality->children()->get()->each->delete();
        $delete = fn (Taxonomy $taxonomy, bool $succeeds = true): array => $this->callTool($user, 'ManageTaxonomy', ['action' => 'delete', 'id' => $taxonomy->id, 'confirm' => true], $succeeds);

        $this->assertTrue($delete($criticality, false)['is_protected'] ?? false);
        $delete($scope);
        $delete($this->red);

        $this->assertFalse($criticality->fresh()->trashed());
        foreach ([$scope, $this->red, $shade] as $term) {
            $this->assertTrue($term->fresh()->trashed(), $term->name);
        }
    }

    #[Test]
    public function only_a_user_who_may_delete_taxonomies_can(): void
    {
        $user = User::factory()->create()->givePermissionTo(['List Taxonomy', 'Read Taxonomy', 'Update Taxonomy']);
        $this->actingAs($user);

        Livewire::test(EditTaxonomy::class, ['record' => $this->colors->id])->assertOk()
            ->assertActionHidden('delete')->call('mountAction', 'delete')->call('callMountedAction');

        $this->assertFalse($this->colors->fresh()->trashed());
        $this->assertFalse($user->can('delete', $this->colors));
        $user->givePermissionTo('Delete Taxonomy');
        $this->assertTrue($user->can('delete', $this->colors));
        $this->assertTrue($user->can('delete', $this->red));
        $this->assertFalse($user->can('delete', $this->assetTypes));
        $this->assertFalse($user->can('forceDelete', $this->assetTypes));
    }

    #[Test]
    public function every_taxonomy_that_the_application_finds_by_its_slug_is_protected(): void
    {
        $slugs = [];

        foreach (File::allFiles(app_path()) as $file) {
            preg_match_all("/Taxonomy::(?:whereNull\('parent_id'\)->)?where\('slug', '([a-z-]+)'\)|termOptions\('([a-z-]+)'|taxonomySelect\('[^']+', '([a-z-]+)'|TaxonomyColumn::make\('([a-z-]+)'|taxonomyType\('([a-z-]+)'/", $file->getContents(), $matches);
            $slugs = [...$slugs, ...array_filter(array_merge(...array_slice($matches, 1)))];
        }

        $slugs = array_unique($slugs);
        $this->assertContains('asset-type', $slugs);
        $this->assertContains('department', $slugs);
        $user = auth()->user();

        foreach ($slugs as $slug) {
            $this->assertFalse($user->can('delete', new Taxonomy(['name' => $slug, 'slug' => $slug, 'type' => $slug])), $slug);
        }
    }
}
