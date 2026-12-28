<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    /**
     * Audit actions now check these permissions. Upgrades do not re-seed, so the role gets them here;
     * on a new install the role does not exist yet and RolePermissionSeeder grants them.
     */
    public function up(): void
    {
        $internalAuditor = Role::where('name', 'Internal Auditor')->where('guard_name', 'web')->first();

        if ($internalAuditor === null) {
            return;
        }

        $internalAuditor->givePermissionTo([
            Permission::firstOrCreate(['name' => 'Update AuditItems', 'guard_name' => 'web'], ['category' => 'AuditItems']),
            Permission::firstOrCreate(['name' => 'Update DataRequests', 'guard_name' => 'web'], ['category' => 'DataRequests']),
        ]);
    }

    public function down(): void
    {
        // Left in place: an administrator may have granted these permissions independently.
    }
};
