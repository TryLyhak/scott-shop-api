<?php

namespace Tests\Feature;

use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderTest extends TestCase
{
    public function test_a_customer_sees_only_their_own_orders(): void
    {
        $mine = $this->makeCustomer();
        $other = $this->makeCustomer();
        $product = $this->makeProduct();

        $myOrder = $this->placeOrder($mine, $product);
        $this->placeOrder($other, $product);

        Sanctum::actingAs($mine);

        $this->getJson('/api/v1/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_number', $myOrder->order_number);
    }

    public function test_an_order_page_shows_items_history_and_payments(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->placeOrder($customer, $this->makeProduct(['name' => 'Blue Mug', 'price' => 12]), 2);

        Sanctum::actingAs($customer);

        $this->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.can_cancel', true)
            ->assertJsonPath('data.items.0.product_name', 'Blue Mug')
            ->assertJsonCount(1, 'data.status_history')
            ->assertJsonCount(1, 'data.payments');
    }

    public function test_an_order_item_links_to_its_product_only_while_the_shop_shows_it(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct();
        $order = $this->placeOrder($customer, $product);
        $url = "/api/v1/orders/{$order->id}";

        Sanctum::actingAs($customer);
        $this->getJson($url)->assertOk()->assertJsonPath('data.items.0.product_slug', $product->slug);

        // Sold out: the product page still opens
        $product->update(['stock_quantity' => 0]);
        $this->getJson($url)->assertJsonPath('data.items.0.product_slug', $product->slug);

        // Archived: no link, but the item stays in the order
        $product->update(['status' => 'archived']);
        $this->getJson($url)
            ->assertJsonPath('data.items.0.product_slug', null)
            ->assertJsonPath('data.items.0.product_name', $product->name);

        // Its category is hidden from the shop: no link either
        $product->update(['status' => 'active']);
        $product->category->update(['is_active' => false]);
        $this->getJson($url)->assertJsonPath('data.items.0.product_slug', null);
    }

    public function test_the_product_link_is_still_there_after_the_customer_cancels(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct();
        $order = $this->placeOrder($customer, $product);

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/orders/{$order->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.items.0.product_slug', $product->slug);
    }

    public function test_a_customer_cannot_see_or_cancel_the_order_of_another_customer(): void
    {
        $owner = $this->makeCustomer();
        $product = $this->makeProduct(['stock_quantity' => 100]);
        $order = $this->placeOrder($owner, $product, 2);

        Sanctum::actingAs($this->makeCustomer());

        // It looks as if the order does not exist
        $this->getJson("/api/v1/orders/{$order->id}")->assertNotFound();
        $this->postJson("/api/v1/orders/{$order->id}/cancel")->assertNotFound();

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertEquals(98, $product->fresh()->stock_quantity);
    }

    public function test_a_customer_can_cancel_a_pending_order_and_the_stock_comes_back(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['stock_quantity' => 100]);
        $order = $this->placeOrder($customer, $product, 2);
        $this->assertEquals(98, $product->fresh()->stock_quantity);

        Sanctum::actingAs($customer);

        $this->postJson("/api/v1/orders/{$order->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.payment_status', 'cancelled')
            ->assertJsonPath('data.can_cancel', false);

        $this->assertEquals(100, $product->fresh()->stock_quantity);
        $this->assertSame('cancelled', $order->payments()->firstOrFail()->status);

        // The history records it, and no staff member made the change
        $this->assertDatabaseCount('order_status_histories', 2);
        $entry = $order->statusHistories()->where('to_status', 'cancelled')->firstOrFail();
        $this->assertSame('Cancelled by the customer', $entry->note);
        $this->assertNull($entry->changed_by);
    }

    public function test_cancelling_twice_does_not_restore_the_stock_twice(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['stock_quantity' => 100]);
        $order = $this->placeOrder($customer, $product, 2);

        Sanctum::actingAs($customer);

        $this->postJson("/api/v1/orders/{$order->id}/cancel")->assertOk();
        $this->postJson("/api/v1/orders/{$order->id}/cancel")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order');

        $this->assertEquals(100, $product->fresh()->stock_quantity);
    }

    public function test_an_order_that_staff_already_confirmed_cannot_be_cancelled_online(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['stock_quantity' => 100]);
        $order = $this->placeOrder($customer, $product, 2);

        // Staff confirmed it a moment ago
        $order->update(['status' => 'confirmed']);

        Sanctum::actingAs($customer);

        $this->postJson("/api/v1/orders/{$order->id}/cancel")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order');

        $this->assertSame('confirmed', $order->fresh()->status);
        $this->assertEquals(98, $product->fresh()->stock_quantity);
    }

    public function test_an_order_with_a_payment_cannot_be_cancelled_online(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['stock_quantity' => 100]);
        $order = $this->placeOrder($customer, $product, 2);

        // Money has been received, so only staff can cancel it (after a refund)
        $order->update(['payment_status' => 'paid']);

        Sanctum::actingAs($customer);

        $this->postJson("/api/v1/orders/{$order->id}/cancel")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order');

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertEquals(98, $product->fresh()->stock_quantity);
    }

    public function test_an_unpaid_online_order_can_be_cancelled(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['stock_quantity' => 100]);
        $order = $this->placeOrder($customer, $product, 1, ['payment_method' => 'khqr']);

        Sanctum::actingAs($customer);

        $this->postJson("/api/v1/orders/{$order->id}/cancel")->assertOk();

        $this->assertEquals(100, $product->fresh()->stock_quantity);
        $this->assertSame('cancelled', $order->payments()->firstOrFail()->status);
    }

    public function test_the_qr_code_is_shown_only_while_the_payment_is_pending(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->placeOrder($customer, $this->makeProduct(), 1, ['payment_method' => 'khqr']);

        Sanctum::actingAs($customer);

        $pending = $this->getJson("/api/v1/orders/{$order->id}")->assertOk();
        $this->assertStringStartsWith('SANDBOX-PAYMENT|KHQR|', $pending->json('data.payments.0.qr_payload'));

        // The bank confirms the payment
        $payment = $order->payments()->firstOrFail();
        $this->sendConfirmation($this->confirmationPayload($payment))->assertOk();

        $this->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.can_cancel', false)
            ->assertJsonPath('data.payments.0.qr_payload', null);
    }
}
