<?php

namespace Tests\Feature;

use App\Events\AdminCountsChanged;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\ReturnRequest;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// The customer asks to send a delivered order back, and staff answer
class ReturnRequestTest extends TestCase
{
    private function deliveredOrder(User $customer): Order
    {
        $order = $this->placeOrder($customer, $this->makeProduct());
        $staff = $this->makeStaff('store_manager');

        foreach (['confirmed', 'processing', 'ready_to_ship', 'shipped', 'delivered'] as $status) {
            app(OrderService::class)->changeStatus($staff, $order->id, $status, null);
        }

        return $order->fresh();
    }

    private function ask(Order $order, array $data = ['reason' => 'damaged', 'note' => 'The box was broken.'])
    {
        return $this->postJson("/api/v1/orders/{$order->id}/return-request", $data);
    }

    public function test_a_customer_asks_to_return_a_delivered_order(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->deliveredOrder($customer);
        $support = $this->makeStaff('customer_support'); // has orders.view
        $catalog = $this->makeStaff('product_manager');  // has not
        Sanctum::actingAs($customer);

        $this->getJson("/api/v1/orders/{$order->id}")
            ->assertJsonPath('data.can_request_return', true)
            ->assertJsonPath('data.return_request', null);

        $this->ask($order)
            ->assertCreated()
            ->assertJsonPath('data.can_request_return', false)
            ->assertJsonPath('data.return_request.status', 'requested')
            ->assertJsonPath('data.return_request.reason', 'damaged')
            ->assertJsonPath('data.return_request.note', 'The box was broken.');

        // Only a question: the order, its money and its status are untouched
        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertSame($order->payment_status, $order->fresh()->payment_status);
        $this->assertDatabaseCount('refunds', 0);

        $keys = fn (User $user) => $user->notifications()->get()->pluck('data.key')->all();
        $this->assertContains('staff.order.return_requested', $keys($support));
        $this->assertNotContains('staff.order.return_requested', $keys($catalog));
    }

    public function test_an_order_can_be_asked_for_only_once(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->deliveredOrder($customer);
        Sanctum::actingAs($customer);

        $this->ask($order)->assertCreated();
        $this->ask($order)->assertUnprocessable()->assertJsonValidationErrors('order');

        $this->assertSame(1, ReturnRequest::count());
    }

    public function test_only_a_delivered_order_can_be_returned(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->placeOrder($customer, $this->makeProduct());
        Sanctum::actingAs($customer);

        $this->getJson("/api/v1/orders/{$order->id}")
            ->assertJsonPath('data.can_request_return', false)
            ->assertJsonPath('data.return_until', null);
        $this->ask($order)->assertUnprocessable()->assertJsonValidationErrors('order');
        $this->assertSame(0, ReturnRequest::count());
    }

    public function test_the_time_to_ask_ends_seven_days_after_the_delivery(): void
    {
        $this->freezeSecond();
        $customer = $this->makeCustomer();
        $order = $this->deliveredOrder($customer);
        Sanctum::actingAs($customer);

        $this->travel(7 * 24 * 60 - 1)->minutes();
        $this->getJson("/api/v1/orders/{$order->id}")->assertJsonPath('data.can_request_return', true);

        $this->travel(2)->minutes();
        $this->getJson("/api/v1/orders/{$order->id}")->assertJsonPath('data.can_request_return', false);
        $this->ask($order)->assertUnprocessable()->assertJsonValidationErrors('order');
        $this->assertSame(0, ReturnRequest::count());
    }

    public function test_nobody_can_ask_for_the_order_of_somebody_else(): void
    {
        $order = $this->deliveredOrder($this->makeCustomer());

        $this->ask($order)->assertUnauthorized();
        Sanctum::actingAs($this->makeCustomer());
        $this->ask($order)->assertNotFound();
        $this->assertSame(0, ReturnRequest::count());
    }

    public function test_the_reason_and_the_note_are_checked(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->deliveredOrder($customer);
        Sanctum::actingAs($customer);

        $this->ask($order, [])->assertJsonValidationErrors('reason');
        $this->ask($order, ['reason' => 'free_money', 'note' => 'x'])->assertJsonValidationErrors('reason');
        $this->ask($order, ['reason' => 'wrong_item'])->assertJsonValidationErrors(['note' => 'Please tell us what is wrong.']);
        $this->ask($order, ['reason' => 'damaged', 'note' => str_repeat('a', 1001)])->assertJsonValidationErrors('note');

        // The customer cannot decide their own request
        $this->ask($order, ['reason' => 'changed_mind', 'status' => 'approved', 'staff_message' => 'Yes'])
            ->assertCreated()
            ->assertJsonPath('data.return_request.status', 'requested')
            ->assertJsonPath('data.return_request.staff_message', null);
    }

    // ---- The answer of the staff ----

    // A delivered order with an open request
    private function askedOrder(?User $customer = null): Order
    {
        $order = $this->deliveredOrder($customer ?? $this->makeCustomer());
        $order->returnRequest()->create(['reason' => 'damaged', 'note' => 'Broken']);

        return $order;
    }

    private function answer(Order $order, string $role, array $data = ['decision' => 'approved', 'message' => 'Send it to our shop.'])
    {
        Sanctum::actingAs($this->makeStaff($role));

        return $this->patchJson("/api/v1/admin/orders/{$order->id}/return-request", $data);
    }

    private function ordersCount(): int
    {
        Sanctum::actingAs($this->makeStaff('order_staff'));

        return $this->getJson('/api/v1/admin/attention-counts')->assertOk()->json('data.orders');
    }

    private function listed(string $query): array
    {
        return array_column($this->getJson("/api/v1/admin/orders?{$query}")->assertOk()->json('data'), 'id');
    }

    public function test_staff_approve_a_request_and_the_customer_sees_the_message(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->askedOrder($customer);

        $this->answer($order, 'order_staff')
            ->assertOk()
            ->assertJsonPath('data.status', 'delivered') // the goods are not back yet
            ->assertJsonPath('data.return_request.status', 'approved')
            ->assertJsonPath('data.return_request.staff_message', 'Send it to our shop.');

        $this->assertDatabaseCount('refunds', 0); // no money moves
        $log = AuditLog::where('action', 'order.return_approved')->sole();
        $this->assertSame('Send it to our shop.', $log->metadata['note']);
        $this->assertContains('return.approved', $customer->notifications()->get()->pluck('data.key')->all());

        Sanctum::actingAs($customer);
        $shown = $this->getJson("/api/v1/orders/{$order->id}")->assertOk()->json('data.return_request');
        $this->assertSame('Send it to our shop.', $shown['staff_message']);
        $this->assertArrayNotHasKey('decided_by', $shown); // staff names stay inside the shop
    }

    public function test_a_refused_request_is_final(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->askedOrder($customer);

        $this->answer($order, 'order_staff', ['decision' => 'refused', 'message' => 'It was used.'])->assertOk();
        $this->answer($order, 'order_staff')->assertUnprocessable()->assertJsonValidationErrors('order');

        $this->assertSame('refused', $order->returnRequest()->value('status'));
        $this->assertSame(1, AuditLog::where('action', 'like', 'order.return_%')->count());
        Sanctum::actingAs($customer);
        $this->ask($order)->assertUnprocessable(); // the customer cannot ask again
    }

    public function test_an_answer_needs_the_permission_a_decision_and_a_message(): void
    {
        $order = $this->askedOrder();

        $this->answer($order, 'customer_support')->assertForbidden(); // may look, not decide
        $this->answer($order, 'order_staff', [])->assertJsonValidationErrors(['decision', 'message']);
        $this->answer($order, 'order_staff', ['decision' => 'requested', 'message' => 'x'])->assertJsonValidationErrors('decision');
        $this->answer($order, 'order_staff', ['decision' => 'approved', 'message' => '  '])->assertJsonValidationErrors('message');
        Sanctum::actingAs($order->user);
        $this->patchJson("/api/v1/admin/orders/{$order->id}/return-request", ['decision' => 'approved', 'message' => 'x'])->assertForbidden();

        $this->assertSame('requested', $order->returnRequest()->value('status'));
        $this->answer($this->deliveredOrder($this->makeCustomer()), 'order_staff')->assertUnprocessable(); // nobody asked
    }

    public function test_the_badge_and_the_filters_follow_the_request(): void
    {
        $order = $this->askedOrder();
        $this->deliveredOrder($this->makeCustomer()); // nobody asked: never listed below

        $this->assertSame(1, $this->ordersCount());
        $this->assertSame([$order->id], $this->listed('attention=1'));
        $this->assertSame([$order->id], $this->listed('return_request=requested'));
        $this->assertSame([], $this->listed('return_request=approved'));
        $this->assertSame([], $this->listed('attention=1&status=pending')); // both filters must be true

        Event::fake([AdminCountsChanged::class]);
        $this->answer($order, 'order_staff')->assertOk();
        Event::assertDispatched(AdminCountsChanged::class);

        $this->assertSame(0, $this->ordersCount());
        $this->assertSame([$order->id], $this->listed('return_request=approved'));
    }

    // The whole way: asked, approved, cash recorded, refunded
    public function test_the_refund_after_an_approval_ends_the_return(): void
    {
        $order = $this->askedOrder();
        $this->answer($order, 'store_manager')->assertOk();
        $this->postJson("/api/v1/admin/orders/{$order->id}/payments/cod", ['amount' => (float) $order->total])->assertOk();
        $payment = $order->payments()->sole();

        $this->postJson("/api/v1/admin/payments/{$payment->id}/refund", ['reason' => 'Return'])->assertSuccessful();

        $this->assertSame(['returned', 'refunded'], [$order->fresh()->status, $order->fresh()->payment_status]);
        $this->assertSame([], $this->listed('return_request=approved'));
    }

    public function test_taking_the_order_back_without_an_answer_closes_the_request(): void
    {
        $order = $this->askedOrder();
        $staff = $this->makeStaff('order_staff');
        $this->assertSame(1, $this->ordersCount());

        app(OrderService::class)->changeStatus($staff, $order->id, 'returned', null);

        $this->assertSame(0, $this->ordersCount());
        $this->assertSame(['approved', $staff->id], [$order->returnRequest->status, $order->returnRequest->decided_by]);
    }
}
