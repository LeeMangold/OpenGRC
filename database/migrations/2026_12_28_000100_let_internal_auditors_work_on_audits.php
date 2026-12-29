<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    /**
     * Audit pages and actions check these permissions. Upgrades do not re-seed, so the role gets them
     * here; on a new install the role does not exist yet and RolePermissionSeeder grants them.
     */
    public function up(): void
    {
        $internalAuditor = Role::where('name', 'Internal Auditor')->where('guard_name', 'web')->first();

        if ($internalAuditor === null) {
            return;
        }

        $permissions = [
            'List AuditItems' => 'AuditItems',
            'Read AuditItems' => 'AuditItems',
            'Update AuditItems' => 'AuditItems',
            'List DataRequests' => 'DataRequests',
            'Read DataRequests' => 'DataRequests',
            'Update DataRequests' => 'DataRequests',
            'List FileAttachments' => 'FileAttachments',
        ];

        foreach ($permissions as $name => $category) {
            $internalAuditor->givePermissionTo(
                Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web'], ['category' => $category])
            );
        }
    }

    public function down(): void
    {
        // Left in place: an administrator may have granted these permissions independently.
    }
};
