<?php

namespace Tests\Feature;

use App\Models\Role;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminCustomerTest extends TestCase
{
    public function test_only_roles_with_customer_permissions_can_look_at_customers(): void
    {
        $customer = $this->makeCustomer();

        $this->getJson('/api/v1/admin/customers')->assertUnauthorized();

        // Customers, order staff and product managers hold no customer permission
        foreach ([$this->makeCustomer(), $this->makeStaff('order_staff'), $this->makeStaff('product_manager')] as $user) {
            Sanctum::actingAs($user);

            $this->getJson('/api/v1/admin/customers')->assertForbidden();
            $this->getJson("/api/v1/admin/customers/{$customer->id}")->assertForbidden();
        }

        foreach (['customer_support', 'store_manager', 'super_admin'] as $role) {
            Sanctum::actingAs($this->makeStaff($role));

            $this->getJson('/api/v1/admin/customers')->assertOk();
            $this->getJson("/api/v1/admin/customers/{$customer->id}")->assertOk();
        }
    }

    public function test_only_the_super_admin_can_change_an_account_status(): void
    {
        $customer = $this->makeCustomer();

        foreach ([$this->makeCustomer(), $this->makeStaff('customer_support'), $this->makeStaff('store_manager')] as $user) {
            Sanctum::actingAs($user);

            $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => false])->assertForbidden();
        }

        $this->assertTrue((bool) $customer->fresh()->is_active);

        Sanctum::actingAs($this->makeStaff('super_admin'));

        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => false])->assertOk();

        $this->assertFalse((bool) $customer->fresh()->is_active);
    }

    public function test_the_list_shows_customers_with_their_order_figures(): void
    {
        $alice = $this->makeCustomer(['name' => 'Alice Tan', 'email' => 'alice@test.com']);
        $bob = $this->makeCustomer(['name' => 'Bob Lee', 'email' => 'bob@test.com']);
        $this->makeCustomer(['name' => 'Carol Quiet', 'email' => 'carol@test.com']); // never ordered
        $this->makeStaff('order_staff');                                              // never listed
        $product = $this->makeProduct(['price' => 10, 'stock_quantity' => 100]);

        $this->placeOrder($alice, $product, 2);                     // 2 x 10 plus 1.50 = 21.50
        $cancelled = $this->placeOrder($alice, $product, 1);        // 11.50, then cancelled
        $cancelled->update(['status' => 'cancelled']);
        $this->placeOrder($bob, $product, 1);                       // 11.50

        Sanctum::actingAs($this->makeStaff('customer_support'));

        $response = $this->getJson('/api/v1/admin/customers')->assertOk()->assertJsonCount(3, 'data');
        $rows = collect($response->json('data'))->keyBy('email');

        // Staff accounts are never listed
        $this->assertSame(['alice@test.com', 'bob@test.com', 'carol@test.com'], $rows->keys()->sort()->values()->all());

        // Every order is counted, but cancelled and returned ones are left out of the money
        $this->assertSame(2, $rows['alice@test.com']['orders_count']);
        $this->assertEquals(21.5, $rows['alice@test.com']['total_ordered']);
        $this->assertNotNull($rows['alice@test.com']['last_order_at']);

        $this->assertSame(1, $rows['bob@test.com']['orders_count']);
        $this->assertEquals(11.5, $rows['bob@test.com']['total_ordered']);

        $this->assertSame(0, $rows['carol@test.com']['orders_count']);
        $this->assertEquals(0, $rows['carol@test.com']['total_ordered']);
        $this->assertNull($rows['carol@test.com']['last_order_at']);

        $response->assertJsonMissingPath('data.0.password');
    }

    public function test_a_user_with_another_role_is_not_a_customer(): void
    {
        $both = $this->makeCustomer(['email' => 'both@test.com']);
        $both->roles()->attach(Role::where('name', 'order_staff')->value('id'));
        $plain = $this->makeCustomer(['email' => 'plain@test.com']);

        Sanctum::actingAs($this->makeStaff('super_admin'));

        $this->getJson('/api/v1/admin/customers')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'plain@test.com');

        $this->getJson("/api/v1/admin/customers/{$both->id}")->assertNotFound();
        $this->patchJson("/api/v1/admin/customers/{$both->id}/status", ['is_active' => false])->assertNotFound();

        $this->assertTrue((bool) $both->fresh()->is_active);
        $this->getJson("/api/v1/admin/customers/{$plain->id}")->assertOk();
    }

    public function test_customers_can_be_searched_by_name_email_or_phone(): void
    {
        $this->makeCustomer(['name' => 'Alice Tan', 'email' => 'alice@test.com', 'phone' => '012 111 222']);
        $this->makeCustomer(['name' => 'Bob Lee', 'email' => 'bob@test.com', 'phone' => '099 333 444']);

        Sanctum::actingAs($this->makeStaff('customer_support'));

        $cases = [
            'Tan'            => 'alice@test.com',   // part of a name
            'bob@test'       => 'bob@test.com',     // part of an email
            '099 333'        => 'bob@test.com',     // part of a phone number
            'ALICE'          => 'alice@test.com',   // letter case does not matter
        ];

        foreach ($cases as $search => $expectedEmail) {
            $this->getJson('/api/v1/admin/customers?search=' . urlencode($search))
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.email', $expectedEmail);
        }

        $this->getJson('/api/v1/admin/customers?search=nobody')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_list_can_show_only_active_or_only_disabled_accounts(): void
    {
        $this->makeCustomer(['email' => 'active@test.com']);
        $this->makeCustomer(['email' => 'disabled@test.com', 'is_active' => false]);

        Sanctum::actingAs($this->makeStaff('customer_support'));

        $this->getJson('/api/v1/admin/customers?is_active=1')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'active@test.com');

        // "0" is a real filter, not an empty one
        $this->getJson('/api/v1/admin/customers?is_active=0')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'disabled@test.com');

        $this->getJson('/api/v1/admin/customers')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/admin/customers?is_active=banana')->assertUnprocessable();
    }

    public function test_the_list_can_be_sorted(): void
    {
        $charlie = $this->makeCustomer(['name' => 'Charlie', 'email' => 'charlie@test.com']);
        $alice = $this->makeCustomer(['name' => 'Alice', 'email' => 'alice@test.com']);
        $bob = $this->makeCustomer(['name' => 'Bob', 'email' => 'bob@test.com']);

        // Bob orders the most, then Alice, and Charlie never orders
        $product = $this->makeProduct(['price' => 10, 'stock_quantity' => 100]);
        $this->placeOrder($bob, $product, 3);
        $this->placeOrder($alice, $product, 1);

        Sanctum::actingAs($this->makeStaff('customer_support'));

        $emails = fn(string $sort) => collect($this->getJson("/api/v1/admin/customers?sort={$sort}")->assertOk()->json('data'))
            ->pluck('email')->all();

        $this->assertSame(['bob@test.com', 'alice@test.com', 'charlie@test.com'], $emails('newest'));
        $this->assertSame(['charlie@test.com', 'alice@test.com', 'bob@test.com'], $emails('oldest'));
        $this->assertSame(['alice@test.com', 'bob@test.com', 'charlie@test.com'], $emails('name'));
        $this->assertSame(['bob@test.com', 'alice@test.com', 'charlie@test.com'], $emails('ordered_desc'));

        $this->getJson('/api/v1/admin/customers?sort=banana')->assertUnprocessable();
    }

    public function test_the_list_is_paged(): void
    {
        foreach (range(1, 3) as $number) {
            $this->makeCustomer(['email' => "customer{$number}@test.com"]);
        }

        Sanctum::actingAs($this->makeStaff('customer_support'));

        $this->getJson('/api/v1/admin/customers?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);

        $this->getJson('/api/v1/admin/customers?per_page=500')->assertUnprocessable();
    }

    public function test_a_customer_page_shows_the_profile_addresses_and_figures(): void
    {
        $customer = $this->makeCustomer(['name' => 'Alice Tan', 'email' => 'alice@test.com', 'phone' => '012 111 222']);
        $this->makeAddress($customer, ['label' => 'Home']);
        $this->makeAddress($customer, ['label' => 'Office', 'province' => 'Siem Reap', 'is_default' => false]);
        $order = $this->placeOrder($customer, $this->makeProduct(['price' => 10]), 2);

        Sanctum::actingAs($this->makeStaff('customer_support'));

        $response = $this->getJson("/api/v1/admin/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.name', 'Alice Tan')
            ->assertJsonPath('data.email', 'alice@test.com')
            ->assertJsonPath('data.phone', '012 111 222')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.orders_count', 1)
            ->assertJsonCount(2, 'data.addresses')
            ->assertJsonCount(1, 'data.recent_orders')
            ->assertJsonPath('data.recent_orders.0.order_number', $order->order_number)
            ->assertJsonPath('data.recent_orders.0.status', 'pending')
            ->assertJsonMissingPath('data.password');

        $this->assertEquals(21.5, $response->json('data.total_ordered'));
        $this->assertEquals(21.5, $response->json('data.recent_orders.0.total'));
    }

    public function test_a_customer_page_shows_only_the_ten_newest_orders(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['stock_quantity' => 100]);

        $newest = $this->placeManyOrders($customer, $product, 11);

        Sanctum::actingAs($this->makeStaff('customer_support'));

        $response = $this->getJson("/api/v1/admin/customers/{$customer->id}")->assertOk();

        // The count says 11, the list shows the 10 newest, newest first
        $this->assertSame(11, $response->json('data.orders_count'));
        $this->assertCount(10, $response->json('data.recent_orders'));
        $this->assertSame($newest->order_number, $response->json('data.recent_orders.0.order_number'));
    }

    public function test_a_staff_account_or_an_unknown_id_gives_a_404(): void
    {
        $staff = $this->makeStaff('order_staff');

        Sanctum::actingAs($this->makeStaff('super_admin'));

        $this->getJson("/api/v1/admin/customers/{$staff->id}")->assertNotFound();
        $this->patchJson("/api/v1/admin/customers/{$staff->id}/status", ['is_active' => false])->assertNotFound();
        $this->getJson('/api/v1/admin/customers/99999')->assertNotFound();
        $this->patchJson('/api/v1/admin/customers/99999/status', ['is_active' => false])->assertNotFound();

        // The staff account was not touched
        $this->assertTrue((bool) $staff->fresh()->is_active);
    }

    public function test_deactivating_an_account_signs_the_customer_out_everywhere(): void
    {
        $customer = $this->makeCustomer(['email' => 'alice@test.com', 'password' => 'Password123']);
        $token = $customer->createToken('auth-token')->plainTextToken;
        $customer->createToken('phone');
        $this->assertSame(2, $customer->tokens()->count());

        Sanctum::actingAs($this->makeStaff('super_admin'));

        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJson(['message' => 'Account deactivated. The customer was signed out.']);

        $this->assertFalse((bool) $customer->fresh()->is_active);

        // Every token is gone, so the customer is signed out at once
        $this->assertSame(0, $customer->tokens()->count());

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/cart')->assertUnauthorized();

        // And a new sign-in is refused too
        $this->withToken('')->postJson('/api/v1/auth/login', ['email' => 'alice@test.com', 'password' => 'Password123'])
            ->assertForbidden();
    }

    public function test_a_deactivated_account_keeps_its_orders_and_can_be_activated_again(): void
    {
        $customer = $this->makeCustomer(['email' => 'alice@test.com', 'password' => 'Password123']);
        $order = $this->placeOrder($customer, $this->makeProduct(), 1);

        Sanctum::actingAs($this->makeStaff('super_admin'));

        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => false])->assertOk();

        // Their orders are untouched, and staff can still see them
        $this->assertSame('pending', $order->fresh()->status);
        $this->getJson('/api/v1/admin/orders')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/admin/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.orders_count', 1);

        // Activating the account lets the customer sign in again
        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('data.is_active', true)
            ->assertJson(['message' => 'Account activated']);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => 'alice@test.com', 'password' => 'Password123'])->assertOk();
    }

    public function test_changing_the_status_twice_is_safe(): void
    {
        $customer = $this->makeCustomer();

        Sanctum::actingAs($this->makeStaff('super_admin'));

        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => false])->assertOk();
        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => false])->assertOk();
        $this->assertFalse((bool) $customer->fresh()->is_active);

        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => true])->assertOk();
        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => true])->assertOk();
        $this->assertTrue((bool) $customer->fresh()->is_active);
    }

    public function test_the_status_request_is_validated(): void
    {
        $customer = $this->makeCustomer();

        Sanctum::actingAs($this->makeStaff('super_admin'));

        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", [])
            ->assertUnprocessable()->assertJsonValidationErrors('is_active');

        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => 'banana'])
            ->assertUnprocessable()->assertJsonValidationErrors('is_active');

        $this->assertTrue((bool) $customer->fresh()->is_active);
    }
}
