<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\DeliveryZone;
use App\Models\Order;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CheckoutTest extends TestCase
{
    // The request body of a checkout, with a new unique key unless the test gives one
    private function checkoutData(Address $address, array $overrides = []): array
    {
        return $this->withExpectedTotal($address->user, array_merge([
            'address_id'      => $address->id,
            'payment_method'  => 'cod',
            'idempotency_key' => Str::random(24),
        ], $overrides));
    }

    public function test_a_customer_can_place_a_cash_on_delivery_order(): void
    {
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $product = $this->makeProduct(['price' => 12, 'sku' => 'TEE-001', 'stock_quantity' => 100]);
        $this->putInCart($customer, $product, 2);

        Sanctum::actingAs($customer);

        $response = $this->postJson('/api/v1/checkout', $this->checkoutData($address, ['customer_note' => 'Please call first']))
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.payment_status', 'pending')
            ->assertJsonPath('data.payment_method', 'cod')
            ->assertJsonPath('data.shipping.province', 'Phnom Penh');

        $this->assertMatchesRegularExpression('/^SS-\d{8}-[A-Z0-9]{6}$/', $response->json('data.order_number'));

        // The money, worked out by the server: 2 x 12 plus 1.50 delivery in Phnom Penh
        $this->assertEquals(24, $response->json('data.subtotal'));
        $this->assertEquals(1.5, $response->json('data.delivery_fee'));
        $this->assertEquals(25.5, $response->json('data.total'));

        $order = Order::firstOrFail();
        $this->assertEquals($customer->id, $order->user_id);
        $this->assertSame('Please call first', $order->customer_note);
        $this->assertNull($order->payment_expires_at); // cash orders never expire

        // The order line is a copy of the product
        $item = $order->items()->firstOrFail();
        $this->assertSame($product->name, $item->product_name);
        $this->assertSame('TEE-001', $item->product_sku);
        $this->assertEquals(12, $item->unit_price);
        $this->assertEquals(2, $item->quantity);
        $this->assertEquals(24, $item->line_total);

        // The stock went down, and the cart became the order
        $this->assertEquals(98, $product->fresh()->stock_quantity);
        $this->assertDatabaseCount('cart_items', 0);

        // The first status entry and the pending cash payment
        $this->assertDatabaseHas('order_status_histories', ['order_id' => $order->id, 'to_status' => 'pending']);
        $payment = $order->payments()->firstOrFail();
        $this->assertSame('cod', $payment->method);
        $this->assertSame('pending', $payment->status);
        $this->assertEquals(25.5, $payment->amount);
        $this->assertNull($payment->merchant_reference);
        $this->assertFalse($payment->is_sandbox);
    }

    public function test_the_prices_of_an_order_are_frozen(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['price' => 12]);

        $order = $this->placeOrder($customer, $product, 2);

        // The shop raises the price afterwards
        $product->update(['price' => 99]);

        $this->assertEquals(12, $order->items()->firstOrFail()->unit_price);
        $this->assertEquals(25.5, $order->fresh()->total);
    }

    public function test_the_delivery_address_is_copied_into_the_order(): void
    {
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer, ['address_line' => 'No. 12, Street 51']);
        $product = $this->makeProduct();

        $order = $this->placeOrder($customer, $product);

        // The customer edits the saved address afterwards
        $address->update(['address_line' => 'Somewhere else']);

        $this->assertSame('No. 12, Street 51', $order->fresh()->shipping_address_line);
    }

    public function test_the_sale_price_is_used(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['price' => 20, 'sale_price' => 15]);

        $order = $this->placeOrder($customer, $product, 2);

        $this->assertEquals(30, $order->subtotal);
        $this->assertEquals(15, $order->items()->firstOrFail()->unit_price);
        $this->assertEquals(31.5, $order->total);
    }

    public function test_the_delivery_fee_follows_the_zone_and_the_free_delivery_minimum(): void
    {
        // [province, unit price, quantity, expected fee]
        $cases = [
            ['Phnom Penh', 24.99, 2, 1.5],   // 49.98: just under the minimum of 50
            ['Phnom Penh', 25.00, 2, 0],     // exactly 50: free
            ['Siem Reap', 10, 1, 3],         // the "Provinces" zone
            ['Siem Reap', 30, 2, 0],         // 60: free in this zone too
        ];

        foreach ($cases as [$province, $price, $quantity, $expectedFee]) {
            $customer = $this->makeCustomer();
            $address = $this->makeAddress($customer, ['province' => $province]);
            $product = $this->makeProduct(['price' => $price]);
            $this->putInCart($customer, $product, $quantity);

            Sanctum::actingAs($customer);

            $response = $this->postJson('/api/v1/checkout', $this->checkoutData($address))->assertCreated();

            $this->assertEquals(
                $expectedFee,
                $response->json('data.delivery_fee'),
                "Delivery fee for {$province}, {$quantity} x {$price}"
            );
        }
    }

    public function test_sending_the_same_checkout_twice_creates_one_order(): void
    {
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $product = $this->makeProduct(['stock_quantity' => 100]);
        $this->putInCart($customer, $product, 2);

        Sanctum::actingAs($customer);

        $data = $this->checkoutData($address, ['idempotency_key' => 'same-key-0123456789ab']);

        $first = $this->postJson('/api/v1/checkout', $data)->assertCreated();
        $second = $this->postJson('/api/v1/checkout', $data)
            ->assertOk()
            ->assertJson(['message' => 'This order was already placed']);

        $this->assertSame($first->json('data.order_number'), $second->json('data.order_number'));
        $this->assertDatabaseCount('orders', 1);

        // The stock went down once, not twice
        $this->assertEquals(98, $product->fresh()->stock_quantity);
    }

    public function test_an_empty_cart_cannot_check_out(): void
    {
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);

        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout', $this->checkoutData($address))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cart');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_a_stock_problem_refuses_the_order_and_changes_nothing(): void
    {
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $product = $this->makeProduct(['stock_quantity' => 10]);
        $this->putInCart($customer, $product, 5);

        // After the customer filled the cart, the stock dropped
        $product->update(['stock_quantity' => 2]);

        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout', $this->checkoutData($address))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cart');

        // Nothing was created or changed
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertEquals(2, $product->fresh()->stock_quantity);
        $this->assertDatabaseCount('cart_items', 1);
    }

    public function test_an_archived_product_cannot_be_ordered(): void
    {
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $product = $this->makeProduct();
        $this->putInCart($customer, $product, 1);

        $product->update(['status' => 'archived']);

        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout', $this->checkoutData($address))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cart');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_the_address_of_another_customer_cannot_be_used(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct();
        $this->putInCart($customer, $product, 1);

        $stranger = $this->makeCustomer();
        $strangersAddress = $this->makeAddress($stranger);

        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout', $this->checkoutData($strangersAddress))->assertNotFound();

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_a_switched_off_delivery_zone_stops_the_checkout(): void
    {
        DeliveryZone::where('name', 'Provinces')->update(['is_active' => false]);

        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer, ['province' => 'Siem Reap']);
        $product = $this->makeProduct(['stock_quantity' => 100]);
        $this->putInCart($customer, $product, 1);

        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout', $this->checkoutData($address))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('address_id');

        $this->assertDatabaseCount('orders', 0);
        $this->assertEquals(100, $product->fresh()->stock_quantity);
        $this->assertDatabaseCount('cart_items', 1);
    }

    public function test_an_online_order_waits_for_payment_in_a_labeled_sandbox(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct();

        $order = $this->placeOrder($customer, $product, 1, ['payment_method' => 'khqr']);

        $this->assertSame('pending', $order->payment_status);

        // It must be paid within the window, or it is cancelled automatically
        $this->assertNotNull($order->payment_expires_at);
        $this->assertTrue($order->payment_expires_at->isFuture());
        $this->assertTrue($order->payment_expires_at->lessThanOrEqualTo(now()->addMinutes(15)->addSeconds(5)));

        $payment = $order->payments()->firstOrFail();
        $this->assertTrue($payment->is_sandbox);
        $this->assertStringStartsWith('PAY-', $payment->merchant_reference);
        $this->assertStringStartsWith('SANDBOX-PAYMENT|KHQR|', $payment->qr_payload);
    }

    public function test_online_payment_is_refused_when_no_gateway_is_available(): void
    {
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $product = $this->makeProduct(['stock_quantity' => 100]);
        $this->putInCart($customer, $product, 1);

        // Live mode without a live gateway: an online payment cannot start
        config(['payments.mode' => 'live']);

        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout', $this->checkoutData($address, ['payment_method' => 'khqr']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method');

        // Nothing was created or changed
        $this->assertDatabaseCount('orders', 0);
        $this->assertEquals(100, $product->fresh()->stock_quantity);
        $this->assertDatabaseCount('cart_items', 1);

        // Cash on delivery still works
        $this->postJson('/api/v1/checkout', $this->checkoutData($address))->assertCreated();
    }

    public function test_the_checkout_request_is_validated(): void
    {
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $product = $this->makeProduct();
        $this->putInCart($customer, $product, 1);

        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout', $this->checkoutData($address, ['payment_method' => 'paypal']))
            ->assertUnprocessable()->assertJsonValidationErrors('payment_method');

        $this->postJson('/api/v1/checkout', ['address_id' => $address->id, 'payment_method' => 'cod'])
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');

        $this->postJson('/api/v1/checkout', $this->checkoutData($address, ['idempotency_key' => 'short']))
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');

        $this->postJson('/api/v1/checkout', $this->checkoutData($address, ['idempotency_key' => 'has spaces and !! symbols']))
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');

        $this->assertDatabaseCount('orders', 0);
    }
}
