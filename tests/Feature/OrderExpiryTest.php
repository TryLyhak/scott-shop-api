<?php

namespace Tests\Feature;

use App\Models\Order;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderExpiryTest extends TestCase
{
    // An online order whose payment time ran out a minute ago
    private function expiredOnlineOrder(int $quantity = 2, ?int $stock = 100): Order
    {
        $order = $this->placeOrder(
            $this->makeCustomer(),
            $this->makeProduct(['stock_quantity' => $stock]),
            $quantity,
            ['payment_method' => 'khqr']
        );
        $order->update(['payment_expires_at' => now()->subMinute()]);

        return $order;
    }

    public function test_an_unpaid_online_order_is_cancelled_and_its_stock_comes_back(): void
    {
        $order = $this->expiredOnlineOrder(2);
        $product = $order->items()->firstOrFail()->product;
        $this->assertEquals(98, $product->fresh()->stock_quantity);

        $this->artisan('orders:expire-unpaid')
            ->expectsOutputToContain('Cancelled 1 unpaid order(s).')
            ->assertSuccessful();

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('cancelled', $order->fresh()->payment_status);
        $this->assertSame('cancelled', $order->payments()->firstOrFail()->status);
        $this->assertEquals(100, $product->fresh()->stock_quantity);

        // The history says why, and no staff member is named
        $entry = $order->statusHistories()->where('to_status', 'cancelled')->firstOrFail();
        $this->assertSame('Payment window expired', $entry->note);
        $this->assertNull($entry->changed_by);
    }

    public function test_running_the_job_again_does_not_restore_the_stock_twice(): void
    {
        $order = $this->expiredOnlineOrder(2);
        $product = $order->items()->firstOrFail()->product;

        $this->artisan('orders:expire-unpaid')->assertSuccessful();
        $this->artisan('orders:expire-unpaid')
            ->expectsOutputToContain('Cancelled 0 unpaid order(s).')
            ->assertSuccessful();

        $this->assertEquals(100, $product->fresh()->stock_quantity);
    }

    public function test_an_order_that_is_not_due_yet_is_left_alone(): void
    {
        $order = $this->expiredOnlineOrder(1);
        $order->update(['payment_expires_at' => now()->addMinutes(5)]);

        $this->artisan('orders:expire-unpaid')
            ->expectsOutputToContain('Cancelled 0 unpaid order(s).')
            ->assertSuccessful();

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_a_paid_order_is_never_cancelled_by_the_job(): void
    {
        $order = $this->expiredOnlineOrder(1);

        $this->sendConfirmation($this->confirmationPayload($order->payments()->firstOrFail()))->assertOk();

        // Even with a deadline in the past, a paid order stays as it is
        $order->update(['payment_expires_at' => now()->subHour()]);

        $this->artisan('orders:expire-unpaid')
            ->expectsOutputToContain('Cancelled 0 unpaid order(s).')
            ->assertSuccessful();

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_cash_orders_are_never_cancelled_by_the_job(): void
    {
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct());

        // Cash orders have no deadline, but even if one were set, the job ignores them
        $order->update(['payment_expires_at' => now()->subHour()]);

        $this->artisan('orders:expire-unpaid')
            ->expectsOutputToContain('Cancelled 0 unpaid order(s).')
            ->assertSuccessful();

        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_orders_that_already_changed_are_left_alone_and_stock_is_not_restored_twice(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['stock_quantity' => 100]);

        $cancelledByStaff = $this->placeOrder($customer, $product, 1, ['payment_method' => 'khqr']);
        $movedForward = $this->placeOrder($customer, $product, 1, ['payment_method' => 'khqr']);
        $this->assertEquals(98, $product->fresh()->stock_quantity);

        // Staff cancelled the first one, so its stock is already back
        Sanctum::actingAs($this->makeStaff('order_staff'));
        $this->patchJson("/api/v1/admin/orders/{$cancelledByStaff->id}/status", ['status' => 'cancelled'])->assertOk();
        $this->assertEquals(99, $product->fresh()->stock_quantity);

        // The second one is no longer pending (an inconsistent state, but the job must not touch it)
        $movedForward->update(['status' => 'confirmed']);

        // Both deadlines are in the past
        Order::query()->update(['payment_expires_at' => now()->subHour()]);

        $this->artisan('orders:expire-unpaid')
            ->expectsOutputToContain('Cancelled 0 unpaid order(s).')
            ->assertSuccessful();

        $this->assertEquals(99, $product->fresh()->stock_quantity);
        $this->assertSame('confirmed', $movedForward->fresh()->status);
    }
}
