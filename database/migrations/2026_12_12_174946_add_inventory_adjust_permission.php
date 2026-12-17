<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Adds the "inventory.adjust" permission (change stock by hand, with a reason) and gives it
     * to its default roles. Only ADDS rows: roles changed in the admin Roles screen keep their
     * other permissions (re-running RolePermissionSeeder would reset them, so we never do that
     * on an existing database). On a fresh database the roles do not exist yet; the seeder
     * then creates them with this permission.
     */
    private const PERMISSION = 'inventory.adjust';

    private const ROLES = ['super_admin', 'store_manager', 'product_manager'];

    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            'name' => self::PERMISSION,
            'display_name' => 'Adjust stock with a reason',
            'group' => 'inventory',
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
