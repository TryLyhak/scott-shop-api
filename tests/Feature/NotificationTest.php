<?php

namespace Tests\Feature;

use App\Models\AttributeValue;
use App\Models\Order;
use App\Models\ProductAttribute;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\LoyaltyService;
use App\Services\OrderService;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Step 34 Part A: in-app notifications (who receives what, and reading them)
class NotificationTest extends TestCase
{
    // The notification keys a user received, in A-Z order, e.g. ['order.placed', 'payment.confirmed'].
    // Sorted by name, not by time: rows made in the same second have no fixed time order.
    private function keysFor(User $user): array
    {
        return $user->notifications()->pluck('type')->sort()->values()->all();
    }

    // The params of the newest notification with this key
    private function paramsOf(User $user, string $key): array
    {
        return $user->notifications()->where('type', $key)->firstOrFail()->data['params'];
    }

    // Moves an order through the statuses as staff would
    private function moveTo(Order $order, string ...$statuses): Order
    {
        $staff = $this->makeStaff('store_manager');

        foreach ($statuses as $status) {
            $order = app(OrderService::class)->changeStatus($staff, $order->id, $status, null);
        }

        return $order->fresh();
    }

    // A KHQR order that waits for its online payment
    private function placeKhqrOrder(User $customer): Order
    {
        return $this->placeOrder($customer, $this->makeProduct(['price' => 20]), 1, ['payment_method' => 'khqr']);
    }

    // ---- Who receives what ----

    public function test_a_new_order_notifies_the_customer_and_only_staff_who_can_view_orders(): void
    {
        $customer = $this->makeCustomer(['name' => 'Dara']);
        $otherCustomer = $this->makeCustomer();

        $superAdmin = $this->makeStaff('super_admin');       // every permission
        $orderStaff = $this->makeStaff('order_staff');       // orders.view
        $support = $this->makeStaff('customer_support');     // orders.view
        $productManager = $this->makeStaff('product_manager'); // no orders.view
        $disabledStaff = $this->makeStaff('order_staff');
        $disabledStaff->update(['is_active' => false]);

        $order = $this->placeOrder($customer, $this->makeProduct(['price' => 12.5]), 2);

        // The customer: an order confirmation with the facts, not finished text
        $this->assertSame(['order.placed'], $this->keysFor($customer));
        $params = $this->paramsOf($customer, 'order.placed');
        $this->assertSame($order->id, $params['order_id']);
        $this->assertSame($order->order_number, $params['order_number']);
        $this->assertEquals(26.5, $params['total']); // 2 x 12.50 + 1.50 delivery

        // Staff with orders.view get "new order"
        foreach ([$superAdmin, $orderStaff, $support] as $staff) {
            $this->assertSame(['staff.order.new'], $this->keysFor($staff));
        }
        $this->assertSame('Dara', $this->paramsOf($orderStaff, 'staff.order.new')['customer_name']);

        // Nobody else
        $this->assertSame([], $this->keysFor($productManager));
        $this->assertSame([], $this->keysFor($disabledStaff));
        $this->assertSame([], $this->keysFor($otherCustomer));
    }

    public function test_an_online_payment_notifies_the_customer_and_payment_staff_only_once(): void
    {
        $customer = $this->makeCustomer();
        $orderStaff = $this->makeStaff('order_staff'); // payments.view
        $support = $this->makeStaff('customer_support'); // no payments.view

        $order = $this->placeKhqrOrder($customer);
        $payload = $this->confirmationPayload($order->payments()->firstOrFail());

        $this->sendConfirmation($payload)->assertOk();
        // The bank sends the same confirmation again: nothing new may be sent
        $this->sendConfirmation($payload)->assertOk();

        $this->assertSame(['order.placed', 'payment.confirmed'], $this->keysFor($customer));
        $this->assertSame('khqr', $this->paramsOf($customer, 'payment.confirmed')['method']);

        $this->assertSame(['staff.order.new', 'staff.payment.received'], $this->keysFor($orderStaff));
        $this->assertSame(['staff.order.new'], $this->keysFor($support));
    }

    public function test_each_status_change_by_staff_notifies_the_customer(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->placeOrder($customer, $this->makeProduct());

        $this->moveTo($order, 'confirmed', 'processing', 'ready_to_ship', 'shipped');

        $statuses = $customer->notifications()
            ->where('type', 'order.status_changed')
            ->reorder()->orderBy('created_at')
            ->get()
            ->map(fn ($notification) => $notification->data['params']['status'])
            ->all();

        // The order of rows with the same second is not guaranteed, so compare as sets
        $this->assertEqualsCanonicalizing(['confirmed', 'processing', 'ready_to_ship', 'shipped'], $statuses);
    }

    public function test_a_staff_cancel_notifies_the_customer_but_a_customer_cancel_does_not(): void
    {
        $customer = $this->makeCustomer();

        $byStaff = $this->placeOrder($customer, $this->makeProduct());
        $this->moveTo($byStaff, 'cancelled');

        $byCustomer = $this->placeOrder($customer, $this->makeProduct());
        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/orders/{$byCustomer->id}/cancel")->assertOk();

        $cancelled = $customer->notifications()->where('type', 'order.status_changed')->get();
        $this->assertCount(1, $cancelled);
        $this->assertSame($byStaff->id, $cancelled->first()->data['params']['order_id']);
        $this->assertSame('cancelled', $cancelled->first()->data['params']['status']);
    }

    public function test_an_expired_payment_window_tells_the_customer_why_the_order_was_cancelled(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->placeKhqrOrder($customer);
        $order->update(['payment_expires_at' => now()->subMinute()]);

        $this->assertTrue(app(OrderService::class)->expireUnpaid($order->id));

        $params = $this->paramsOf($customer, 'order.status_changed');
        $this->assertSame('cancelled', $params['status']);
        $this->assertSame('expired', $params['reason']);
    }

    public function test_recording_cod_cash_notifies_the_customer(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->moveTo($this->placeOrder($customer, $this->makeProduct()), 'confirmed', 'processing', 'ready_to_ship', 'shipped');

        app(OrderService::class)->recordCodPayment($this->makeStaff('order_staff'), $order->id, (float) $order->total, null);

        $params = $this->paramsOf($customer, 'payment.confirmed');
        $this->assertSame('cod', $params['method']);
        $this->assertEquals((float) $order->total, $params['amount']);
    }

    public function test_loyalty_points_changes_notify_the_customer_with_points_and_balance(): void
    {
        $customer = $this->makeCustomer();
        // $30 of goods: earns 30 points when delivered
        $order = $this->placeOrder($customer, $this->makeProduct(['price' => 30]));
        $this->moveTo($order, 'confirmed', 'processing', 'ready_to_ship', 'shipped', 'delivered');

        $earned = $this->paramsOf($customer, 'loyalty.points_changed');
        $this->assertSame('earned', $earned['kind']);
        $this->assertSame(30, $earned['points']);
        $this->assertSame(30, $earned['balance']);
        $this->assertSame($order->order_number, $earned['order_number']);

        // A manual adjustment by staff
        app(LoyaltyService::class)->adjust($this->makeStaff('store_manager'), $customer, -10, 'Correction');

        $kinds = $customer->notifications()->where('type', 'loyalty.points_changed')->get()
            ->map(fn ($notification) => [$notification->data['params']['kind'], $notification->data['params']['balance']])
            ->all();
        $this->assertEqualsCanonicalizing([['earned', 30], ['adjusted', 20]], $kinds);
    }

    public function test_redeeming_points_at_checkout_sends_no_points_notification(): void
    {
        $customer = $this->makeCustomer();
        app(LoyaltyService::class)->adjust($this->makeStaff('super_admin'), $customer, 500, 'Gift');
        $customer->notifications()->delete(); // forget the "adjusted" notification

        $this->placeOrder($customer, $this->makeProduct(['price' => 20]), 1, ['redeem_points' => 200]);

        $this->assertSame(['order.placed'], $this->keysFor($customer));
    }

    public function test_low_stock_alerts_only_when_an_order_crosses_the_threshold(): void
    {
        $productManager = $this->makeStaff('product_manager'); // inventory.update
        $orderStaff = $this->makeStaff('order_staff');         // no inventory.update
        $product = $this->makeProduct(['stock_quantity' => 7, 'low_stock_threshold' => 5]);

        $this->placeOrder($this->makeCustomer(), $product, 1); // 7 -> 6: still above
        $this->assertSame([], $this->keysFor($productManager));

        $this->placeOrder($this->makeCustomer(), $product, 1); // 6 -> 5: crosses the line
        $this->placeOrder($this->makeCustomer(), $product, 1); // 5 -> 4: already low, no new alert

        $alerts = $productManager->notifications()->where('type', 'staff.stock.low')->get();
        $this->assertCount(1, $alerts);
        $this->assertSame($product->id, $alerts->first()->data['params']['product_id']);
        $this->assertSame(5, $alerts->first()->data['params']['stock']);
        $this->assertNull($alerts->first()->data['params']['variant']);

        $this->assertSame(0, $orderStaff->notifications()->where('type', 'staff.stock.low')->count());
    }

    public function test_a_variant_low_stock_alert_uses_the_variant_stock_and_label(): void
    {
        $productManager = $this->makeStaff('product_manager');

        // Product stock 0 (it has variants), threshold 5. Variant M has 6.
        $product = $this->makeProduct(['stock_quantity' => 0, 'has_variants' => true, 'low_stock_threshold' => 5]);
        $size = ProductAttribute::firstOrCreate(['slug' => 'size'], ['name' => 'Size']);
        $valueM = AttributeValue::firstOrCreate(['attribute_id' => $size->id, 'value' => 'M']);
        $medium = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'TS-M-'.$product->id,
            'stock_quantity' => 6,
            'is_active' => true,
        ]);
        $medium->values()->attach($valueM->id);

        $customer = $this->makeCustomer();
        app(CartService::class)->addItem($customer, $product, 2, $medium->id);
        app(CheckoutService::class)->placeOrder($customer, $this->withExpectedTotal($customer, [
            'address_id' => $this->makeAddress($customer)->id,
            'payment_method' => 'cod',
            'idempotency_key' => (string) Str::uuid(),
        ]));

        $params = $this->paramsOf($productManager, 'staff.stock.low');
        $this->assertSame(4, $params['stock']);
        $this->assertSame('M', $params['variant']);
    }

    // ---- Reading notifications ----

    public function test_a_user_lists_only_their_own_notifications_with_the_unread_count(): void
    {
        $customer = $this->makeCustomer();
        $other = $this->makeCustomer();

        $this->placeOrder($customer, $this->makeProduct());
        $this->placeOrder($customer, $this->makeProduct());
        $this->placeOrder($other, $this->makeProduct());

        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.unread_count', 2)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.key', 'order.placed')
            ->assertJsonPath('data.0.read', false)
            ->assertJsonStructure(['data' => [['id', 'key', 'params' => ['order_id', 'order_number'], 'read', 'read_at', 'created_at']]]);

        // A small page for the bell still gives the full unread count
        $this->getJson('/api/v1/notifications?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.unread_count', 2);
    }

    public function test_marking_one_as_read_works_only_on_your_own(): void
    {
        $customer = $this->makeCustomer();
        $other = $this->makeCustomer();
        $this->placeOrder($customer, $this->makeProduct());
        $this->placeOrder($other, $this->makeProduct());

        $mine = $customer->notifications()->firstOrFail();
        $theirs = $other->notifications()->firstOrFail();

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/notifications/{$mine->id}/read")
            ->assertOk()
            ->assertJsonPath('data.read', true)
            ->assertJsonPath('meta.unread_count', 0);

        // Someone else's notification is "not found", and stays unread
        $this->postJson("/api/v1/notifications/{$theirs->id}/read")->assertNotFound();
        $this->assertNull($theirs->fresh()->read_at);

        // An unknown id
        $this->postJson('/api/v1/notifications/'.Str::uuid().'/read')->assertNotFound();

        // The unread filter now gives nothing
        $this->getJson('/api/v1/notifications?unread=1')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_mark_all_as_read_only_touches_your_own(): void
    {
        $staff = $this->makeStaff('order_staff');
        $customer = $this->makeCustomer();
        $this->placeOrder($customer, $this->makeProduct());
        $this->placeOrder($customer, $this->makeProduct());

        // Staff use the same endpoints for their own notifications
        Sanctum::actingAs($staff);
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('meta.unread_count', 2);

        $this->postJson('/api/v1/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('data.marked', 2)
            ->assertJsonPath('meta.unread_count', 0);

        $this->assertSame(0, $staff->unreadNotifications()->count());
        $this->assertSame(2, $customer->unreadNotifications()->count()); // untouched
    }

    public function test_guests_cannot_read_notifications(): void
    {
        $this->getJson('/api/v1/notifications')->assertUnauthorized();
        $this->postJson('/api/v1/notifications/read-all')->assertUnauthorized();
    }

    public function test_a_failed_checkout_leaves_no_notification(): void
    {
        $customer = $this->makeCustomer();
        $staff = $this->makeStaff('order_staff');
        $product = $this->makeProduct(['stock_quantity' => 1]);
        $this->putInCart($customer, $product, 3); // more than the stock

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/checkout', [
            'address_id' => $this->makeAddress($customer)->id,
            'payment_method' => 'cod',
            'expected_total' => 31.5,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertUnprocessable();

        $this->assertSame([], $this->keysFor($customer));
        $this->assertSame([], $this->keysFor($staff));
    }
}
