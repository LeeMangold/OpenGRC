<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InternalAuditorPermissionMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const GRANTED = [
        'List AuditItems', 'Read AuditItems', 'Update AuditItems',
        'List DataRequests', 'Read DataRequests', 'Update DataRequests',
        'List FileAttachments',
    ];

    #[Test]
    public function an_existing_role_gains_the_seven_permissions_and_keeps_its_own(): void
    {
        $role = $this->customizedRole();
        $user = User::factory()->create()->assignRole($role);
        // Also fills the permission cache, which must not outlive the migration.
        $this->assertFalse($user->can('Update AuditItems'));

        $this->runMigration();

        $this->assertEqualsCanonicalizing(['Custom Permission', ...self::GRANTED], $role->fresh()->permissions->pluck('name')->all());

        foreach (self::GRANTED as $permission) {
            $this->assertTrue($user->fresh()->can($permission), $permission);
        }

        $this->runMigration();

        $this->assertCount(8, $role->fresh()->permissions);
    }

    #[Test]
    public function missing_permissions_are_created_with_their_category(): void
    {
        $role = $this->customizedRole();
        Permission::whereIn('name', self::GRANTED)->get()->each->delete();

        $this->runMigration();

        $this->assertEqualsCanonicalizing(['Custom Permission', ...self::GRANTED], $role->fresh()->permissions->pluck('name')->all());

        foreach (self::GRANTED as $permission) {
            $this->assertSame(explode(' ', $permission)[1], Permission::findByName($permission, 'web')->getAttribute('category'));
        }
    }

    #[Test]
    public function without_the_role_nothing_happens(): void
    {
        $this->assertFalse(Role::where('name', 'Internal Auditor')->exists());
        $grants = DB::table('role_has_permissions')->count();

        $this->runMigration();

        $this->assertFalse(Role::where('name', 'Internal Auditor')->exists());
        $this->assertSame($grants, DB::table('role_has_permissions')->count());
    }

    private function customizedRole(): Role
    {
        $role = Role::create(['name' => 'Internal Auditor', 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::create(['name' => 'Custom Permission', 'guard_name' => 'web', 'category' => 'other']));

        return $role;
    }

    private function runMigration(): void
    {
        (require database_path('migrations/2026_12_28_000100_let_internal_auditors_work_on_audits.php'))->up();
    }
}
