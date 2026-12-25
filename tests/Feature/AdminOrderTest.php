<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\LoyaltyService;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminOrderTest extends TestCase
{
    private function patchStatus(Order $order, string $status, ?string $note = null): TestResponse
    {
        return $this->patchJson("/api/v1/admin/orders/{$order->id}/status", array_filter([
            'status' => $status,
            'note' => $note,
        ]));
    }

    // A staff member with a role that holds exactly these permissions
    private function makeStaffWith(array $permissions): User
    {
        $role = Role::create(['name' => 'custom-'.Str::random(6), 'display_name' => 'Custom']);
        $role->permissions()->attach(Permission::whereIn('name', $permissions)->pluck('id'));

        $user = User::factory()->create();
        $user->roles()->attach($role);

        return $user->fresh();
    }

    public function test_the_list_shows_orders_with_customers_and_can_be_filtered(): void
    {
        $alice = $this->makeCustomer(['name' => 'Alice Tan', 'email' => 'alice@test.com']);
        $bob = $this->makeCustomer(['name' => 'Bob Lee', 'email' => 'bob@test.com']);
        $product = $this->makeProduct();

        $cash = $this->placeOrder($alice, $product);
        $online = $this->placeOrder($bob, $product, 1, ['payment_method' => 'khqr']);

        Sanctum::actingAs($this->makeStaff('order_staff'));

        // Newest first, with the customer and the number of items
        $this->getJson('/api/v1/admin/orders')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.order_number', $online->order_number)
            ->assertJsonPath('data.0.customer.email', 'bob@test.com')
            ->assertJsonPath('data.0.items_count', 1);

        $this->getJson('/api/v1/admin/orders?sort=oldest')
            ->assertJsonPath('data.0.order_number', $cash->order_number);

        $this->getJson('/api/v1/admin/orders?payment_method=khqr')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_number', $online->order_number);

        $this->getJson('/api/v1/admin/orders?status=pending')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/admin/orders?status=shipped')->assertJsonCount(0, 'data');

        $this->getJson('/api/v1/admin/orders?search='.$cash->order_number)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_number', $cash->order_number);

        $this->getJson('/api/v1/admin/orders?search=alice@test.com')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_number', $cash->order_number);

        $this->getJson('/api/v1/admin/orders?search=Bob')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_number', $online->order_number);

        $this->getJson('/api/v1/admin/orders?status=banana')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
    }

    public function test_the_order_page_shows_everything_staff_need(): void
    {
        $customer = $this->makeCustomer(['email' => 'alice@test.com']);
        $order = $this->placeOrder($customer, $this->makeProduct(['name' => 'Blue Mug']), 2);

        Sanctum::actingAs($this->makeStaff('order_staff'));

        $this->getJson("/api/v1/admin/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.customer.email', 'alice@test.com')
            ->assertJsonPath('data.items.0.product_name', 'Blue Mug')
            ->assertJsonPath('data.allowed_next_statuses', ['confirmed', 'cancelled'])
            ->assertJsonPath('data.can_record_cod_payment', false)
            ->assertJsonPath('data.status_history.0.to_status', 'pending')
            ->assertJsonPath('data.status_history.0.changed_by', null)
            ->assertJsonCount(1, 'data.payments');

        $this->getJson('/api/v1/admin/orders/99999')->assertNotFound();
    }

    public function test_the_order_page_shows_the_coupon_and_the_points(): void
    {
        Coupon::create(['code' => 'TEN', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
        $customer = $this->makeCustomer();
        app(LoyaltyService::class)->adjust($this->makeStaff('super_admin'), $customer, 1000, 'Test points');

        // $100 - $10 coupon - $10 points (1000 points) = $80 of goods
        $order = $this->placeOrder($customer, $this->makeProduct(['price' => 100]), 1, [
            'coupon_code' => 'TEN',
            'redeem_points' => 1000,
        ]);

        Sanctum::actingAs($this->makeStaff('store_manager'));

        // Before delivery: the coupon and the points used, nothing earned yet
        $page = $this->getJson("/api/v1/admin/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.coupon_code', 'TEN')
            ->assertJsonPath('data.loyalty_points_used', 1000)
            ->assertJsonPath('data.loyalty_points_earned', 0);
        $this->assertEquals(10, $page->json('data.discount_total'));
        $this->assertEquals(10, $page->json('data.loyalty_discount'));

        foreach (['confirmed', 'processing', 'ready_to_ship', 'shipped'] as $status) {
            $this->patchStatus($order, $status)->assertOk();
        }

        // The answer to "delivered" already shows the points the order earned
        $this->patchStatus($order, 'delivered')
            ->assertOk()
            ->assertJsonPath('data.loyalty_points_earned', 80);

        // The list does not load the points history, so it leaves that field out
        $this->getJson('/api/v1/admin/orders')
            ->assertOk()
            ->assertJsonPath('data.0.coupon_code', 'TEN')
            ->assertJsonMissingPath('data.0.loyalty_points_earned');
    }

    public function test_staff_can_move_a_cash_order_through_its_whole_life(): void
    {
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct());
        $staff = $this->makeStaff('store_manager');

        Sanctum::actingAs($staff);

        $this->patchStatus($order, 'confirmed', 'Checked the stock')
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed');

        foreach (['processing', 'ready_to_ship', 'shipped', 'delivered'] as $status) {
            $this->patchStatus($order, $status)->assertOk()->assertJsonPath('data.status', $status);
        }

        // The order's first entry plus five changes
        $this->assertDatabaseCount('order_status_histories', 6);

        // Each change records who made it, and the note is kept
        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'to_status' => 'delivered',
            'changed_by' => $staff->id,
        ]);
        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'to_status' => 'confirmed',
            'note' => 'Checked the stock',
        ]);
    }

    public function test_an_order_cannot_skip_a_step_or_go_back(): void
    {
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct());

        Sanctum::actingAs($this->makeStaff('store_manager'));

        // Skipping steps
        $this->patchStatus($order, 'shipped')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchStatus($order, 'delivered')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('pending', $order->fresh()->status);

        // Going back
        $this->patchStatus($order, 'confirmed')->assertOk();
        $this->patchStatus($order, 'pending')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('confirmed', $order->fresh()->status);
    }

    public function test_an_unknown_status_is_refused(): void
    {
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct());

        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->patchStatus($order, 'banana')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_cancelled_and_returned_orders_are_final(): void
    {
        $cancelled = $this->placeOrder($this->makeCustomer(), $this->makeProduct());
        $returned = $this->placeOrder($this->makeCustomer(), $this->makeProduct());
        $returned->update(['status' => 'returned']);

        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->patchStatus($cancelled, 'cancelled')->assertOk();

        $this->patchStatus($cancelled, 'confirmed')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchStatus($cancelled, 'cancelled')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchStatus($returned, 'delivered')->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->assertSame('cancelled', $cancelled->fresh()->status);
        $this->assertSame('returned', $returned->fresh()->status);
    }

    // Review finding B3: an unpaid Cash on Delivery order that comes back (failed delivery)
    // puts its items back in stock, frees its coupon use and cancels the payment that will never come.
    // Review finding Q1: the date filter uses Phnom Penh days (UTC+7), not UTC days
    public function test_the_date_filter_uses_phnom_penh_days(): void
    {
        $product = $this->makeProduct();
        $early = $this->placeOrder($this->makeCustomer(), $product);   // 06:00 on the 12th in Phnom Penh
        $late = $this->placeOrder($this->makeCustomer(), $product);    // 01:00 on the 13th in Phnom Penh
        $early->forceFill(['created_at' => '2026-12-11 23:00:00'])->save();
        $late->forceFill(['created_at' => '2026-12-12 18:00:00'])->save();

        Sanctum::actingAs($this->makeStaff('store_manager'));

        $ids = fn (string $query) => collect($this->getJson("/api/v1/admin/orders?{$query}")->assertOk()->json('data'))
            ->pluck('id')->all();

        $this->assertSame([$early->id], $ids('date_from=2026-12-12&date_to=2026-12-12'));
        $this->assertSame([$late->id], $ids('date_from=2026-12-13&date_to=2026-12-13'));
        $this->assertSame([], $ids('date_to=2026-12-11'));
    }

    public function test_an_unpaid_cash_on_delivery_order_that_is_returned_restocks_and_frees_the_coupon(): void
    {
        Coupon::create(['code' => 'SAVE5', 'type' => 'fixed', 'value' => 5, 'is_active' => true]);
        $product = $this->makeProduct(['stock_quantity' => 100]);
        $order = $this->placeOrder($this->makeCustomer(), $product, 2, ['coupon_code' => 'SAVE5']);
        $order->update(['status' => 'shipped']);
        $staff = $this->makeStaff('store_manager');

        Sanctum::actingAs($staff);

        $this->patchStatus($order, 'returned', 'Nobody at home')
            ->assertOk()
            ->assertJsonPath('data.status', 'returned')
            ->assertJsonPath('data.payment_status', 'cancelled');

        $this->assertEquals(100, $product->fresh()->stock_quantity);
        $this->assertDatabaseHas('stock_movements', [
            'order_id' => $order->id,
            'product_id' => $product->id,
            'change' => 2,
            'reason' => 'order_returned',
            'user_id' => $staff->id,
        ]);
        $this->assertNotNull(CouponUsage::where('order_id', $order->id)->firstOrFail()->released_at);
        $this->assertSame('cancelled', $order->payments()->firstOrFail()->status);
    }

    public function test_a_returned_order_is_restocked_only_once(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 100]);
        $order = $this->placeOrder($this->makeCustomer(), $product, 2);
        $order->update(['status' => 'delivered']);

        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->patchStatus($order, 'returned')->assertOk();
        // "returned" is final: a second click is refused and changes nothing
        $this->patchStatus($order, 'returned')->assertUnprocessable();

        $this->assertEquals(100, $product->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::where('order_id', $order->id)->where('reason', 'order_returned')->count());
    }

    public function test_a_paid_order_that_is_returned_keeps_the_refund_flow(): void
    {
        // A paid order is only restocked by a refund (with the staff member's choice), as before
        $product = $this->makeProduct(['stock_quantity' => 100]);
        $order = $this->placeOrder($this->makeCustomer(), $product, 2);
        $order->update(['status' => 'delivered', 'payment_status' => 'paid']);
        $order->payments()->update(['status' => 'paid', 'paid_at' => now()]);

        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->patchStatus($order, 'returned')->assertOk()->assertJsonPath('data.payment_status', 'paid');

        $this->assertEquals(98, $product->fresh()->stock_quantity);
        $this->assertSame('paid', $order->payments()->firstOrFail()->status);
    }

    public function test_staff_cancelling_restores_the_stock_and_records_who_did_it(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 100]);
        $order = $this->placeOrder($this->makeCustomer(), $product, 2);
        $order->update(['status' => 'confirmed']);
        $staff = $this->makeStaff('order_staff');

        Sanctum::actingAs($staff);

        $this->patchStatus($order, 'cancelled', 'Customer called')
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.payment_status', 'cancelled');

        $this->assertEquals(100, $product->fresh()->stock_quantity);
        $this->assertSame('cancelled', $order->payments()->firstOrFail()->status);
        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'to_status' => 'cancelled',
            'note' => 'Customer called',
            'changed_by' => $staff->id,
        ]);
    }

    public function test_cancelling_without_a_note_gets_a_standard_note(): void
    {
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct());

        Sanctum::actingAs($this->makeStaff('order_staff'));

        $this->patchStatus($order, 'cancelled')->assertOk();

        $this->assertSame(
            'Cancelled by staff',
            $order->statusHistories()->where('to_status', 'cancelled')->firstOrFail()->note
        );
    }

    public function test_cancelling_needs_its_own_permission(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 100]);
        $order = $this->placeOrder($this->makeCustomer(), $product, 2);

        // A staff member who can change statuses, but not cancel
        Sanctum::actingAs($this->makeStaffWith(['orders.view', 'orders.update_status']));

        $this->patchStatus($order, 'confirmed')->assertOk();

        $this->patchStatus($order, 'cancelled')
            ->assertForbidden()
            ->assertJson(['message' => 'You do not have permission to cancel orders.']);

        $this->assertSame('confirmed', $order->fresh()->status);
        $this->assertEquals(98, $product->fresh()->stock_quantity);
    }

    public function test_a_paid_order_cannot_be_cancelled(): void
    {
        $product = $this->makeProduct(['price' => 10, 'stock_quantity' => 100]);
        $order = $this->placeOrder($this->makeCustomer(), $product, 2);
        $order->update(['status' => 'shipped']);

        Sanctum::actingAs($this->makeStaff('store_manager'));

        // The courier collected the cash
        $this->postJson("/api/v1/admin/orders/{$order->id}/payments/cod", ['amount' => (float) $order->total])
            ->assertOk();

        // A refund must come first (refunds are built in a later step)
        $this->patchStatus($order, 'cancelled')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertSame('shipped', $order->fresh()->status);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertEquals(98, $product->fresh()->stock_quantity);
    }

    public function test_an_unpaid_online_order_cannot_move_forward_but_can_be_cancelled(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 100]);
        $order = $this->placeOrder($this->makeCustomer(), $product, 1, ['payment_method' => 'khqr']);

        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->patchStatus($order, 'confirmed')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
        $this->assertSame('pending', $order->fresh()->status);

        // Cancelling is always allowed, and the stock comes back
        $this->patchStatus($order, 'cancelled')->assertOk();
        $this->assertEquals(100, $product->fresh()->stock_quantity);
    }

    public function test_an_online_order_can_move_forward_once_it_is_paid(): void
    {
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct(), 1, ['payment_method' => 'khqr']);

        $this->sendConfirmation($this->confirmationPayload($order->payments()->firstOrFail()))->assertOk();

        Sanctum::actingAs($this->makeStaff('order_staff'));

        $this->patchStatus($order, 'confirmed')->assertOk()->assertJsonPath('data.status', 'confirmed');
    }
}
