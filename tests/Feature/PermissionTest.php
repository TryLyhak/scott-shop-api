<?php

namespace Tests\Feature;

use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PermissionTest extends TestCase
{
    public function test_visitors_cannot_use_the_admin_routes(): void
    {
        foreach (['/api/v1/admin/products', '/api/v1/admin/orders', '/api/v1/admin/dashboard'] as $path) {
            $this->getJson($path)->assertUnauthorized();
        }
    }

    public function test_visitors_cannot_use_the_customer_routes(): void
    {
        $routes = [
            ['GET', '/api/v1/cart'],
            ['POST', '/api/v1/cart/items'],
            ['GET', '/api/v1/addresses'],
            ['GET', '/api/v1/orders'],
            ['POST', '/api/v1/checkout'],
        ];

        foreach ($routes as [$method, $path]) {
            $this->json($method, $path)->assertUnauthorized();
        }
    }

    public function test_customers_cannot_use_the_admin_routes(): void
    {
        Sanctum::actingAs($this->makeCustomer());

        $paths = [
            '/api/v1/admin/products',
            '/api/v1/admin/orders',
            '/api/v1/admin/dashboard',
            '/api/v1/admin/delivery-zones',
        ];

        foreach ($paths as $path) {
            $this->getJson($path)->assertForbidden();
        }
    }

    public function test_order_staff_can_see_orders_but_nothing_else(): void
    {
        Sanctum::actingAs($this->makeStaff('order_staff'));

        $this->getJson('/api/v1/admin/orders')->assertOk();
        $this->getJson('/api/v1/admin/products')->assertForbidden();
        $this->getJson('/api/v1/admin/dashboard')->assertForbidden();
        $this->getJson('/api/v1/admin/delivery-zones')->assertForbidden();
    }

    public function test_a_product_manager_can_see_products_but_not_orders(): void
    {
        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->getJson('/api/v1/admin/products')->assertOk();
        $this->getJson('/api/v1/admin/orders')->assertForbidden();
        $this->getJson('/api/v1/admin/dashboard')->assertForbidden();
    }

    public function test_customer_support_can_look_at_orders_but_not_change_them(): void
    {
        Sanctum::actingAs($this->makeStaff('customer_support'));

        $this->getJson('/api/v1/admin/orders')->assertOk();

        // The permission is checked before the order is even looked up
        $this->patchJson('/api/v1/admin/orders/1/status', ['status' => 'confirmed'])->assertForbidden();
        $this->postJson('/api/v1/admin/orders/1/payments/cod', ['amount' => 10])->assertForbidden();
    }

    public function test_only_the_super_admin_can_change_the_delivery_zones(): void
    {
        Sanctum::actingAs($this->makeStaff('store_manager'));
        $this->getJson('/api/v1/admin/delivery-zones')->assertForbidden();

        Sanctum::actingAs($this->makeStaff('super_admin'));
        $this->getJson('/api/v1/admin/delivery-zones')->assertOk();
    }

    public function test_the_dashboard_is_for_roles_that_can_view_reports(): void
    {
        Sanctum::actingAs($this->makeStaff('store_manager'));
        $this->getJson('/api/v1/admin/dashboard')->assertOk();

        Sanctum::actingAs($this->makeStaff('order_staff'));
        $this->getJson('/api/v1/admin/dashboard')->assertForbidden();
    }

    public function test_a_disabled_staff_account_is_refused_even_with_a_valid_token(): void
    {
        $staff = $this->makeStaff('order_staff');
        $staff->update(['is_active' => false]);

        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/admin/orders')->assertForbidden();
    }
}
