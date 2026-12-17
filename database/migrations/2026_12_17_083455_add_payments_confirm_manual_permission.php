<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Adds "payments.confirm_manual" (mark a flagged payment as paid by hand) for super_admin ONLY.
     * Only ADDS rows: roles changed in the admin Roles screen keep their other permissions
     * (re-running RolePermissionSeeder would reset them, so we never do that on an existing
     * database). On a fresh database the seeder creates the roles with this permission.
     */
    private const PERMISSION = 'payments.confirm_manual';

    private const ROLES = ['super_admin'];

    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            'name' => self::PERMISSION,
            'display_name' => 'Confirm a flagged payment by hand',
            'group' => 'payments',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $permissionId = DB::table('permissions')->where('name', self::PERMISSION)->value('id');

        foreach (DB::table('roles')->whereIn('name', self::ROLES)->pluck('id') as $roleId) {
            DB::table('permission_role')->insertOrIgnore([
                'permission_id' => $permissionId,
                'role_id' => $roleId,
            ]);
        }
    }

    public function down(): void
    {
        // The permission_role rows go with it (cascade)
        DB::table('permissions')->where('name', self::PERMISSION)->delete();
    }
};
