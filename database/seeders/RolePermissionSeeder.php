<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        // 1. All permissions in the system: 'name' => ['group', 'friendly name']
        $permissions = [
            'products.view' => ['products', 'View products'],
            'products.create' => ['products', 'Create products'],
            'products.update' => ['products', 'Update products'],
            'products.delete' => ['products', 'Delete products'],

            'categories.view' => ['categories', 'View categories'],
            'categories.create' => ['categories', 'Create categories'],
            'categories.update' => ['categories', 'Update categories'],
            'categories.delete' => ['categories', 'Delete categories'],

            'inventory.view' => ['inventory', 'View inventory'],
            'inventory.update' => ['inventory', 'Update stock'],
            'inventory.adjust' => ['inventory', 'Adjust stock with a reason'],

            'orders.view' => ['orders', 'View orders'],
            'orders.update_status' => ['orders', 'Update order status'],
            'orders.cancel' => ['orders', 'Cancel orders'],

            'customers.view' => ['customers', 'View customers'],
            'customers.update' => ['customers', 'Update customers'],
            'loyalty.adjust' => ['customers', 'Adjust customer loyalty points'],

            'payments.view' => ['payments', 'View payments'],
            'payments.verify' => ['payments', 'Verify payments'],
            'payments.refund' => ['payments', 'Refund payments'],
            // Only super_admin (it gets every permission): mark a flagged payment as paid by hand
            'payments.confirm_manual' => ['payments', 'Confirm a flagged payment by hand'],

            'promotions.manage' => ['promotions', 'Manage coupons and campaigns'],
            'reports.view' => ['reports', 'View reports'],
            'reports.export' => ['reports', 'Export reports as CSV files'],

            'chat.view' => ['chat', 'View customer conversations'],
            'chat.reply' => ['chat', 'Reply to customers'],

            'staff.manage' => ['staff', 'Manage admin accounts'],
            'roles.manage' => ['staff', 'Manage roles and permissions'],
            'settings.manage' => ['settings', 'Manage store settings'],
            'audit.view' => ['audit', 'View the audit trail'],
            'reviews.moderate' => ['reviews', 'Approve, hide and delete product reviews'],
        ];

        foreach ($permissions as $name => [$group, $displayName]) {
            // updateOrCreate = create it, or update it if it already exists
            Permission::updateOrCreate(
                ['name' => $name],
                ['group' => $group, 'display_name' => $displayName]
            );
        }

        // 2. Roles and the permissions each role receives
        $roles = [
            'super_admin' => [
                'display_name' => 'Super Administrator',
                'description' => 'Full access to the entire system',
                'permissions' => '*', // '*' means every permission
            ],
            'store_manager' => [
                'display_name' => 'Store Manager',
                'description' => 'Manages products, orders, promotions and reports',
                'permissions' => [
                    'products.view',
                    'products.create',
                    'products.update',
                    'products.delete',
                    'categories.view',
                    'categories.create',
                    'categories.update',
                    'categories.delete',
                    'inventory.view',
                    'inventory.update',
                    'inventory.adjust',
                    'orders.view',
                    'orders.update_status',
                    'orders.cancel',
                    'customers.view',
                    'loyalty.adjust',
                    'payments.view',
                    'payments.verify',
                    'payments.refund',
                    'promotions.manage',
                    'reports.view',
                    'reports.export',
                    'reviews.moderate',
                    'chat.view',
                    'chat.reply',
                ],
            ],
            'product_manager' => [
                'display_name' => 'Product Manager',
                'description' => 'Manages products, categories and stock',
                'permissions' => [
                    'products.view',
                    'products.create',
                    'products.update',
                    'products.delete',
                    'categories.view',
                    'categories.create',
                    'categories.update',
                    'categories.delete',
                    'inventory.view',
                    'inventory.update',
                    'inventory.adjust',
                ],
            ],
            'order_staff' => [
                'display_name' => 'Order Staff',
                'description' => 'Processes orders and updates delivery status',
                'permissions' => [
                    'orders.view',
                    'orders.update_status',
                    'orders.cancel',
                    'payments.view',
                ],
            ],
            'customer_support' => [
                'display_name' => 'Customer Support',
                'description' => 'Answers customer chats and order questions',
                'permissions' => [
                    'chat.view',
                    'chat.reply',
                    'orders.view',
                    'customers.view',
                    'reviews.moderate',
                ],
            ],
            'customer' => [
                'display_name' => 'Customer',
                'description' => 'Regular shop customer (no admin access)',
                'permissions' => [],
            ],
        ];

        foreach ($roles as $name => $data) {
            $role = Role::updateOrCreate(
                ['name' => $name],
                ['display_name' => $data['display_name'], 'description' => $data['description']]
            );

            // Find the permission ids for this role
            $permissionIds = $data['permissions'] === '*'
                ? Permission::pluck('id')
                : Permission::whereIn('name', $data['permissions'])->pluck('id');

            // sync() makes the role have exactly these permissions
            $role->permissions()->sync($permissionIds);
        }
    }
}
