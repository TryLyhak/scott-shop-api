<?php

namespace Tests\Feature;

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// W4: staff hear about a customer's cancel (orders.view) and a new review waiting
// for approval (reviews.moderate). Only staff with the permission get them.
class StaffNotificationTest extends TestCase
{
    /** @return array<string, mixed> the params of the only notification with this key */
    private function onlyParams(User $user, string $key): array
    {
        $rows = $user->notifications()->where('type', $key)->get();
        $this->assertCount(1, $rows, "Expected one {$key} notification");

        return $rows->first()->data['params'];
    }

    public function test_staff_with_orders_view_hear_when_a_customer_cancels(): void
    {
        $orderStaff = $this->makeStaff('order_staff');           // orders.view
        $productManager = $this->makeStaff('product_manager');   // no orders.view
        $customer = $this->makeCustomer();
        $order = $this->placeOrder($customer, $this->makeProduct(['price' => 20]));

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/orders/{$order->id}/cancel")->assertOk();

        $params = $this->onlyParams($orderStaff, 'staff.order.cancelled');
        $this->assertSame($order->id, $params['order_id']);
        $this->assertSame($order->order_number, $params['order_number']);
        $this->assertSame(0, $productManager->notifications()->where('type', 'staff.order.cancelled')->count());
        // The customer gets no staff message
        $this->assertSame(0, $customer->notifications()->where('type', 'staff.order.cancelled')->count());
    }

    public function test_a_refused_cancel_sends_nothing(): void
    {
        $orderStaff = $this->makeStaff('order_staff');
        $customer = $this->makeCustomer();
        $order = $this->placeOrder($customer, $this->makeProduct());
        $order->update(['status' => 'confirmed']); // too late to cancel

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/orders/{$order->id}/cancel")->assertUnprocessable();

        $this->assertSame(0, $orderStaff->notifications()->where('type', 'staff.order.cancelled')->count());
    }

    public function test_staff_with_reviews_moderate_hear_about_a_new_review(): void
    {
        $support = $this->makeStaff('customer_support');  // reviews.moderate
        $orderStaff = $this->makeStaff('order_staff');     // no reviews.moderate
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['name' => 'Silver Ring']);
        $this->placeOrder($customer, $product)->update(['status' => 'delivered']);

        Sanctum::actingAs($customer);
        $reviewId = $this->postJson("/api/v1/products/{$product->id}/reviews", ['rating' => 4, 'comment' => 'Nice'])
            ->assertCreated()->json('data.id');

        $params = $this->onlyParams($support, 'staff.review.new');
        $this->assertSame($reviewId, $params['review_id']);
        $this->assertSame($product->id, $params['product_id']);
        $this->assertSame('Silver Ring', $params['product_name']);
        $this->assertSame(4, $params['rating']);
        $this->assertSame(0, $orderStaff->notifications()->where('type', 'staff.review.new')->count());
    }
}
