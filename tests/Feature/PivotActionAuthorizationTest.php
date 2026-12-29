<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\RoleResource\Pages\EditRole;
use App\Filament\Admin\Resources\RoleResource\RelationManagers as RoleManagers;
use App\Filament\Admin\Resources\UserResource\Pages\EditUser;
use App\Filament\Admin\Resources\UserResource\RelationManagers as UserManagers;
use App\Filament\Resources\ApplicationResource\Pages\ViewApplication;
use App\Filament\Resources\ApplicationResource\RelationManagers as ApplicationManagers;
use App\Filament\Resources\AssetResource\Pages\ViewAsset;
use App\Filament\Resources\AssetResource\RelationManagers as AssetManagers;
use App\Filament\Resources\ControlResource\Pages\ViewControl;
use App\Filament\Resources\ControlResource\RelationManagers as ControlManagers;
use App\Filament\Resources\ImplementationResource\Pages\ViewImplementations;
use App\Filament\Resources\ImplementationResource\RelationManagers as ImplementationManagers;
use App\Filament\Resources\PolicyResource\Pages\ViewPolicy;
use App\Filament\Resources\PolicyResource\RelationManagers as PolicyManagers;
use App\Filament\Resources\ProgramResource\Pages\ProgramPage;
use App\Filament\Resources\ProgramResource\RelationManagers as ProgramManagers;
use App\Filament\Resources\RiskResource\Pages\ViewRisk;
use App\Filament\Resources\RiskResource\RelationManagers as RiskManagers;
use App\Filament\Resources\VendorResource\Pages\ViewVendor;
use App\Filament\Resources\VendorResource\RelationManagers as VendorManagers;
use App\Models\Application;
use App\Models\Asset;
use App\Models\Control;
use App\Models\Implementation;
use App\Models\Policy;
use App\Models\Program;
use App\Models\Risk;
use App\Models\Standard;
use App\Models\User;
use App\Models\Vendor;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\ActionCase;
use Tests\Support\CallsFilamentActions;
use Tests\TestCase;

/**
 * Attaching and detaching changes the record whose tab you are on, so it needs update on that record.
 */
class PivotActionAuthorizationTest extends TestCase
{
    use CallsFilamentActions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFilamentActions();
    }

    /**
     * Relation manager, page, owner, related, permission, and which detach buttons the tab has.
     *
     * @return array<string, array{class-string, class-string, class-string<Model>, class-string<Model>, string, array<string>}>
     */
    public static function tabs(): array
    {
        $both = ['detach', 'bulk detach'];

        return [
            'application implementations' => [ApplicationManagers\ImplementationsRelationManager::class, ViewApplication::class, Application::class, Implementation::class, 'Update Applications', $both],
            'asset implementations' => [AssetManagers\ImplementationsRelationManager::class, ViewAsset::class, Asset::class, Implementation::class, 'Update Assets', $both],
            'asset risks' => [AssetManagers\RisksRelationManager::class, ViewAsset::class, Asset::class, Risk::class, 'Update Assets', $both],
            'control implementations' => [ControlManagers\ImplementationRelationManager::class, ViewControl::class, Control::class, Implementation::class, 'Update Controls', ['bulk detach']],
            'control policies' => [ControlManagers\PoliciesRelationManager::class, ViewControl::class, Control::class, Policy::class, 'Update Controls', $both],
            'implementation applications' => [ImplementationManagers\ApplicationsRelationManager::class, ViewImplementations::class, Implementation::class, Application::class, 'Update Implementations', $both],
            'implementation assets' => [ImplementationManagers\AssetsRelationManager::class, ViewImplementations::class, Implementation::class, Asset::class, 'Update Implementations', $both],
            'implementation controls' => [ImplementationManagers\ControlsRelationManager::class, ViewImplementations::class, Implementation::class, Control::class, 'Update Implementations', ['bulk detach']],
            'implementation policies' => [ImplementationManagers\PoliciesRelationManager::class, ViewImplementations::class, Implementation::class, Policy::class, 'Update Implementations', $both],
            'implementation risks' => [ImplementationManagers\RisksRelationManager::class, ViewImplementations::class, Implementation::class, Risk::class, 'Update Implementations', $both],
            'implementation vendors' => [ImplementationManagers\VendorsRelationManager::class, ViewImplementations::class, Implementation::class, Vendor::class, 'Update Implementations', $both],
            'policy controls' => [PolicyManagers\ControlsRelationManager::class, ViewPolicy::class, Policy::class, Control::class, 'Update Policies', $both],
            'policy implementations' => [PolicyManagers\ImplementationsRelationManager::class, ViewPolicy::class, Policy::class, Implementation::class, 'Update Policies', $both],
            'policy risks' => [PolicyManagers\RisksRelationManager::class, ViewPolicy::class, Policy::class, Risk::class, 'Update Policies', $both],
            'program controls' => [ProgramManagers\ControlsRelationManager::class, ProgramPage::class, Program::class, Control::class, 'Update Programs', ['bulk detach']],
            'program risks' => [ProgramManagers\RisksRelationManager::class, ProgramPage::class, Program::class, Risk::class, 'Update Programs', $both],
            'program standards' => [ProgramManagers\StandardsRelationManager::class, ProgramPage::class, Program::class, Standard::class, 'Update Programs', $both],
            'risk assets' => [RiskManagers\AssetsRelationManager::class, ViewRisk::class, Risk::class, Asset::class, 'Update Risks', $both],
            'risk implementations' => [RiskManagers\ImplementationsRelationManager::class, ViewRisk::class, Risk::class, Implementation::class, 'Update Risks', $both],
            'risk policies' => [RiskManagers\PoliciesRelationManager::class, ViewRisk::class, Risk::class, Policy::class, 'Update Risks', $both],
            'vendor implementations' => [VendorManagers\ImplementationsRelationManager::class, ViewVendor::class, Vendor::class, Implementation::class, 'Update Vendors', $both],
        ];
    }

    /**
     * Nobody without 'Manage Users' gets to these tabs, so only a tab that was already open can be refused.
     *
     * @return array<string, array{class-string, class-string, class-string<Model>, class-string<Model>, string, array<string>}>
     */
    public static function accountTabs(): array
    {
        return [
            'user roles' => [UserManagers\RolesRelationManager::class, EditUser::class, User::class, Role::class, 'Manage Users', ['detach']],
            'role users' => [RoleManagers\UsersRelationManager::class, EditRole::class, Role::class, User::class, 'Manage Users', ['detach']],
            'role permissions' => [RoleManagers\PermissionsRelationManager::class, EditRole::class, Role::class, Permission::class, 'Manage Users', ['detach']],
        ];
    }

    /**
     * @param  class-string  $manager
     * @param  class-string  $page
     * @param  class-string<Model>  $owner
     * @param  class-string<Model>  $related
     * @param  array<string>  $detach
     */
    #[Test]
    #[DataProvider('tabs')]
    public function attaching_needs_update_on_the_owner(string $manager, string $page, string $owner, string $related, string $permission, array $detach): void
    {
        $owner = $this->make($owner);
        $related = $this->make($related);
        $case = $this->pivotCase($manager, $page, $owner, TestAction::make('attach')->table(), $permission,
            fn () => $this->assertTrue($this->isAttached($manager, $owner, $related)));
        $case->data = ['recordId' => $related->getKey()];

        $this->assertActionRefused($case);
        $this->assertActionPermitted($case);
    }

    /**
     * @param  class-string  $manager
     * @param  class-string  $page
     * @param  class-string<Model>  $owner
     * @param  class-string<Model>  $related
     * @param  array<string>  $detach
     */
    #[Test]
    #[DataProvider('accountTabs')]
    public function roles_and_permissions_are_only_assigned_by_somebody_who_still_manages_users(string $manager, string $page, string $owner, string $related, string $permission, array $detach): void
    {
        $owner = $this->make($owner);
        [$attached, $other] = [$this->make($related), $this->make($related)];
        $owner->{$manager::getRelationshipName()}()->attach($attached);
        $case = $this->pivotCase($manager, $page, $owner, TestAction::make('attach')->table(), $permission, fn () => null);

        $user = $this->regularUser([$permission]);
        $open = [$this->open($case, $user), $this->open($case, $user)];
        $user->revokePermissionTo($permission);
        $this->actingAs($user->fresh());
        $before = $this->databaseFingerprint();

        $this->forceAction($open[0], TestAction::make('attach')->table(), ['recordId' => $other->getKey()]);
        $this->forceAction($open[1], TestAction::make('detach')->table($attached));
        $this->assertDatabaseUnchanged($before);

        $this->grant($user, [$permission]);
        $page = $this->open($case, $user->fresh());
        $page->callAction(TestAction::make('attach')->table(), ['recordId' => $other->getKey()]);
        $page->callAction(TestAction::make('detach')->table($attached));
        $this->assertTrue($this->isAttached($manager, $owner, $other));
        $this->assertFalse($this->isAttached($manager, $owner, $attached));
    }

    /**
     * @param  class-string  $manager
     * @param  class-string  $page
     * @param  class-string<Model>  $owner
     * @param  class-string<Model>  $related
     * @param  array<string>  $detach
     */
    #[Test]
    #[DataProvider('tabs')]
    public function detaching_needs_update_on_the_owner(string $manager, string $page, string $owner, string $related, string $permission, array $detach): void
    {
        $owner = $this->make($owner);

        foreach ($detach as $button) {
            $attached = $this->make($related);
            $owner->{$manager::getRelationshipName()}()->attach($attached);
            $case = $this->pivotCase(
                $manager, $page, $owner,
                $button === 'detach' ? TestAction::make('detach')->table($attached) : TestAction::make('detach')->table()->bulk(),
                $permission,
                fn () => $this->assertFalse($this->isAttached($manager, $owner, $attached)),
            );
            $case->selected = $button === 'detach' ? null : [$attached];

            $this->assertActionRefused($case);
            $this->assertActionPermitted($case);
        }
    }

    protected function pivotCase(string $manager, string $page, Model $owner, TestAction $action, string $permission, \Closure $succeeded): ActionCase
    {
        return new ActionCase(
            $manager, $action, [$permission], $succeeded,
            ['ownerRecord' => $owner, 'pageClass' => $page],
            panel: str_contains($manager, '\\Admin\\') ? 'admin' : 'app',
        );
    }

    /**
     * @param  class-string  $manager
     */
    protected function isAttached(string $manager, Model $owner, Model $related): bool
    {
        return $owner->{$manager::getRelationshipName()}()->whereKey($related->getKey())->exists();
    }

    /**
     * @param  class-string<Model>  $model
     */
    protected function make(string $model): Model
    {
        return match ($model) {
            Asset::class => Asset::factory()->create(['name' => 'Laptop', 'asset_tag' => fake()->unique()->bothify('AST-####')]),
            Role::class => Role::create(['name' => fake()->unique()->word(), 'guard_name' => 'web']),
            Permission::class => Permission::create(['name' => fake()->unique()->word(), 'guard_name' => 'web', 'category' => 'Test']),
            default => $model::factory()->create(),
        };
    }
}
