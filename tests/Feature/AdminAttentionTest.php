<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Review;
use App\Models\Role;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\FakesPayWay;
use Tests\TestCase;

// The admin menu badges: GET /admin/attention-counts, and the orders list with attention=1.
// A badge counts work that still waits for the staff. Only handling the record lowers it.
class AdminAttentionTest extends TestCase
{
    use FakesPayWay;

    private const URL = '/api/v1/admin/attention-counts';

    private ?User $manager = null;

    // ---- Helpers ----

    // The counts this person receives, e.g. ['orders' => 1, 'payments' => 0, 'reviews' => 0]
    private function countsFor(User $user): array
    {
        Sanctum::actingAs($user);

        return $this->getJson(self::URL)->assertOk()->json('data');
    }

    // The store manager sees all three counts
    private function assertCounts(int $orders, int $payments, int $reviews = 0): void
    {
        $this->manager ??= $this->makeStaff('store_manager');
        $this->assertSame(
            ['orders' => $orders, 'payments' => $payments, 'reviews' => $reviews],
            $this->countsFor($this->manager),
        );
    }

    // The ids of the orders list, in order
    private function orderIds(string $query): array
    {
        Sanctum::actingAs($this->makeStaff('order_staff'));

        return array_column($this->getJson("/api/v1/admin/orders{$query}")->assertOk()->json('data'), 'id');
    }

    private function codOrder(): Order
    {
        return $this->placeOrder($this->makeCustomer(), $this->makeProduct());
    }

    private function khqrOrder(): Order
    {
        return $this->placeOrder($this->makeCustomer(), $this->makeProduct(), 1, ['payment_method' => 'khqr']);
    }

    // Paid with the pretend bank
    private function paidOnlineOrder(): Order
    {
        $order = $this->khqrOrder();
        $this->sendConfirmation($this->confirmationPayload($order->payments()->firstOrFail()))->assertOk();

        return $order->fresh();
    }

    // Paid through (faked) PayWay: its refunds must be sent by hand
    private function paidPayWayOrder(): Order
    {
        $order = $this->khqrOrder();
        $this->payWaySays('APPROVED', (float) $order->total);
        $this->checkNow($order);
        $this->assertSame('paid', $order->fresh()->payment_status);

        return $order->fresh();
    }

    // PayWay received money in another currency: the payment is flagged
    private function flaggedOrder(): Order
    {
        $order = $this->khqrOrder();
        $this->payWaySays('APPROVED', (float) $order->total, currency: 'KHR');
        $this->checkNow($order);
        $this->assertTrue($this->paymentOf($order)->hasOpenFlag());

        return $order->fresh();
    }

    private function paymentOf(Order $order): Payment
    {
        return $order->payments()->firstOrFail();
    }

    private function setStatus(Order $order, string $status): void
    {
        Sanctum::actingAs($this->makeStaff('order_staff'));
        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => $status])->assertOk();
    }

    // A staff action on the payment of an order, as a super admin (who may do everything)
    private function onPayment(Order $order, string $action, array $body): void
    {
        Sanctum::actingAs($this->makeStaff('super_admin'));
        $this->postJson("/api/v1/admin/payments/{$this->paymentOf($order)->id}/{$action}", $body)->assertSuccessful();
    }

    // ---- Orders ----

    public function test_a_new_cash_order_counts_until_staff_confirm_it(): void
    {
        $this->assertCounts(0, 0);
        $order = $this->codOrder();
        $this->assertCounts(1, 0);

        // Looking at the list or at the order changes nothing
        $this->getJson('/api/v1/admin/orders')->assertOk();
        $this->getJson("/api/v1/admin/orders/{$order->id}")->assertOk();
        $this->assertCounts(1, 0);

        $this->setStatus($order, 'confirmed');
        $this->assertCounts(0, 0);
    }

    public function test_an_unpaid_online_order_does_not_count_until_it_is_paid(): void
    {
        $order = $this->khqrOrder();
        $this->assertCounts(0, 0);

        $payload = $this->confirmationPayload($this->paymentOf($order));
        $this->sendConfirmation($payload)->assertOk();
        $this->assertCounts(1, 0); // a normal payment is not work for the staff

        // The bank sends the same confirmation twice: still one order
        $this->sendConfirmation($payload);
        $this->assertCounts(1, 0);

        $this->setStatus($order, 'confirmed');
        $this->assertCounts(0, 0);
    }

    public function test_an_unpaid_online_order_that_expires_never_counts(): void
    {
        $order = $this->khqrOrder();
        $order->update(['payment_expires_at' => now()->subMinute()]);
        Artisan::call('orders:expire-unpaid');

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertCounts(0, 0);
    }

    public function test_a_cancelled_order_no_longer_counts(): void
    {
        $byStaff = $this->codOrder();
        $byCustomer = $this->codOrder();
        $this->assertCounts(2, 0);

        $this->setStatus($byStaff, 'cancelled');
        $this->assertCounts(1, 0);

        app(OrderService::class)->cancelByCustomer($byCustomer->user, $byCustomer->id);
        $this->assertCounts(0, 0);
    }

    public function test_a_delivered_cash_order_without_a_recorded_payment_does_not_count(): void
    {
        $order = $this->codOrder();
        foreach (['confirmed', 'processing', 'ready_to_ship', 'shipped', 'delivered'] as $status) {
            $this->setStatus($order, $status);
        }

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertCounts(0, 0);
    }

    // ---- The orders list with attention=1 ----

    public function test_the_orders_filter_returns_exactly_the_orders_of_the_badge(): void
    {
        $cash = $this->codOrder();
        $paid = $this->paidOnlineOrder();
        $this->khqrOrder();                             // not paid yet
        $this->setStatus($this->codOrder(), 'confirmed'); // already handled
        $this->setStatus($this->codOrder(), 'cancelled');

        $this->assertSame([$paid->id, $cash->id], $this->orderIds('?attention=1'));
        $this->assertSame(2, $this->countsFor($this->makeStaff('order_staff'))['orders']);

        // Together with other filters: both must be true
        $this->assertSame([$cash->id], $this->orderIds('?attention=1&payment_method=cod'));
        $this->assertSame([$paid->id], $this->orderIds('?attention=1&payment_status=paid'));
        $this->assertSame([], $this->orderIds('?attention=1&status=confirmed'));
        $this->assertSame([$cash->id], $this->orderIds("?attention=1&search={$cash->order_number}"));
        $this->assertSame([$cash->id], $this->orderIds('?attention=1&sort=oldest&per_page=1'));
    }

    public function test_the_orders_list_without_the_filter_is_unchanged(): void
    {
        $cash = $this->codOrder();
        $unpaid = $this->khqrOrder();

        foreach (['', '?attention=0', '?attention='] as $query) {
            $this->assertSame([$unpaid->id, $cash->id], $this->orderIds($query));
        }
        $this->getJson('/api/v1/admin/orders?attention=maybe')->assertUnprocessable()->assertJsonValidationErrors('attention');
    }

    // ---- Payments ----

    public function test_a_flagged_payment_counts_once_until_staff_decide(): void
    {
        $this->fakePayWay();
        $order = $this->flaggedOrder();
        $this->assertCounts(0, 1); // the order itself is still unpaid: only the payment is work

        // PayWay is asked again: the same flag, not a second one
        $this->travel(10)->seconds();
        $this->checkNow($order);
        $this->assertCounts(0, 1);

        $this->onPayment($order, 'review', ['note' => 'Checked in the portal']);
        $this->assertCounts(0, 0);
    }

    public function test_confirming_a_flagged_payment_moves_the_work_from_payments_to_orders(): void
    {
        $this->fakePayWay();
        $order = $this->flaggedOrder();
        $this->assertCounts(0, 1);

        $this->onPayment($order, 'confirm', ['note' => 'The money is there']);
        $this->assertCounts(1, 0);
    }

    public function test_a_payway_refund_counts_until_it_is_sent(): void
    {
        $this->fakePayWay();
        $order = $this->paidPayWayOrder();
        $this->assertCounts(1, 0);

        $this->onPayment($order, 'refund', ['reason' => 'Customer asked']);
        $this->assertCounts(0, 1); // the order is cancelled, the money must still be sent

        $this->onPayment($order, 'refund/complete', ['portal_reference' => 'RF-1']);
        $this->assertCounts(0, 0);
    }

    public function test_refunding_a_flagged_payment_stays_one_piece_of_work(): void
    {
        $this->fakePayWay();
        $order = $this->flaggedOrder();
        $this->assertCounts(0, 1);

        $this->onPayment($order, 'refund', ['reason' => 'Wrong currency']);
        $this->assertCounts(0, 1); // the flag is closed, its refund waits

        $this->onPayment($order, 'refund/complete', ['portal_reference' => 'RF-2']);
        $this->assertCounts(0, 0);
    }

    public function test_a_refund_that_is_done_at_once_never_counts(): void
    {
        $order = $this->paidOnlineOrder(); // the pretend bank
        $this->onPayment($order, 'refund', ['reason' => 'Customer asked']);

        $this->assertSame('completed', Refund::firstOrFail()->status);
        $this->assertCounts(0, 0);
    }

    // The normal steps never leave both open. If it ever happens, it is still one payment.
    public function test_a_payment_with_an_open_flag_and_a_waiting_refund_counts_once(): void
    {
        $this->fakePayWay();
        $order = $this->paidPayWayOrder();
        $this->onPayment($order, 'refund', ['reason' => 'Customer asked']);
        $this->paymentOf($order)->update(['flagged_at' => now(), 'flag_reason' => 'not_accepted']);

        $this->assertCounts(0, 1);
        // Each permission alone still sees its own half
        $this->assertSame(1, $this->countsFor($this->staffWith('payments.verify'))['payments']);
        $this->assertSame(1, $this->countsFor($this->staffWith('payments.refund'))['payments']);
    }

    // ---- Reviews ----

    public function test_only_pending_reviews_count_and_an_edited_one_counts_again(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct();
        $this->placeOrder($customer, $product)->update(['status' => 'delivered']);

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/products/{$product->id}/reviews", ['rating' => 5, 'comment' => 'Good'])->assertCreated();
        $review = Review::firstOrFail();
        $this->assertCounts(0, 0, 1);

        $this->patchJson("/api/v1/admin/reviews/{$review->id}/status", ['status' => 'approved'])->assertOk();
        $this->assertCounts(0, 0, 0);

        // The customer edits it: it waits for the staff again
        Sanctum::actingAs($customer);
        $this->patchJson("/api/v1/reviews/{$review->id}", ['rating' => 4, 'comment' => 'Edited'])->assertOk();
        $this->assertCounts(0, 0, 1);

        // The customer edits a review that already waits: still one
        Sanctum::actingAs($customer);
        $this->patchJson("/api/v1/reviews/{$review->id}", ['rating' => 3, 'comment' => 'Edited again'])->assertOk();
        $this->assertCounts(0, 0, 1);

        $this->patchJson("/api/v1/admin/reviews/{$review->id}/status", ['status' => 'hidden'])->assertOk();
        $this->assertCounts(0, 0, 0);

        $this->patchJson("/api/v1/admin/reviews/{$review->id}/status", ['status' => 'pending'])->assertOk();
        $this->assertCounts(0, 0, 1);
        $this->deleteJson("/api/v1/admin/reviews/{$review->id}")->assertOk();
        $this->assertCounts(0, 0, 0);
    }

    // ---- Who sees what ----

    // A staff member whose role gives only these permissions
    private function staffWith(string ...$permissions): User
    {
        $name = 'only_'.str_replace('.', '_', implode('_', $permissions));
        $role = Role::firstOrCreate(['name' => $name], ['display_name' => $name]);
        $role->permissions()->sync(DB::table('permissions')->whereIn('name', $permissions)->pluck('id'));

        return $this->makeStaff($name);
    }

    // One order, one flagged payment, one waiting refund and one pending review
    private function oneOfEach(): void
    {
        $this->fakePayWay();
        $order = $this->codOrder();
        $this->flaggedOrder();
        $refunded = $this->paidPayWayOrder();
        $this->onPayment($refunded, 'refund', ['reason' => 'Customer asked']);
        Review::create([
            'product_id' => $order->items()->value('product_id'),
            'user_id' => $order->user_id,
            'rating' => 5,
            'status' => 'pending',
        ]);
    }

    public function test_each_role_receives_only_the_counts_it_can_act_on(): void
    {
        $this->oneOfEach();
        $all = ['orders' => 1, 'payments' => 2, 'reviews' => 1];

        $this->assertSame($all, $this->countsFor($this->makeStaff('super_admin')));
        $this->assertSame($all, $this->countsFor($this->makeStaff('store_manager')));
        $this->assertSame(['orders' => 1], $this->countsFor($this->makeStaff('order_staff')));
        $this->assertSame(['reviews' => 1], $this->countsFor($this->makeStaff('customer_support')));

        // Nothing to act on: an empty object, not an error and not a list
        Sanctum::actingAs($this->makeStaff('product_manager'));
        $this->assertSame('{"data":{}}', $this->getJson(self::URL)->assertOk()->getContent());
    }

    public function test_every_permission_is_checked_by_itself(): void
    {
        $this->oneOfEach();

        $this->assertSame(['orders' => 1], $this->countsFor($this->staffWith('orders.update_status')));
        $this->assertSame(['payments' => 1], $this->countsFor($this->staffWith('payments.verify')));
        $this->assertSame(['payments' => 1], $this->countsFor($this->staffWith('payments.refund')));
        $this->assertSame(['payments' => 2], $this->countsFor($this->staffWith('payments.verify', 'payments.refund')));
        $this->assertSame(['reviews' => 1], $this->countsFor($this->staffWith('reviews.moderate')));
        // Seeing the pages is not enough
        $this->assertSame([], $this->countsFor($this->staffWith('orders.view', 'payments.view', 'reports.view')));
    }

    public function test_when_one_person_handles_the_work_everybody_sees_the_new_count(): void
    {
        $first = $this->makeStaff('order_staff');
        $second = $this->makeStaff('order_staff');
        $order = $this->codOrder();
        $this->codOrder();
        $this->assertSame(['orders' => 2], $this->countsFor($first));
        $this->assertSame(['orders' => 2], $this->countsFor($second));

        Sanctum::actingAs($first);
        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'confirmed'])->assertOk();

        $this->assertSame(['orders' => 1], $this->countsFor($first));
        $this->assertSame(['orders' => 1], $this->countsFor($second));
    }

    public function test_guests_customers_and_disabled_staff_are_refused(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();

        Sanctum::actingAs($this->makeCustomer());
        $this->getJson(self::URL)->assertForbidden()->assertExactJson(['message' => __('shop.auth.no_permission')]);

        $disabled = $this->makeStaff('super_admin');
        $disabled->update(['is_active' => false]);
        Sanctum::actingAs($disabled);
        $this->getJson(self::URL)->assertForbidden()->assertJsonMissingPath('data');
    }

    // ---- Speed ----

    public function test_the_number_of_queries_is_small_and_does_not_grow_with_the_orders(): void
    {
        $manager = $this->makeStaff('store_manager');
        $queries = function () use ($manager): int {
            Sanctum::actingAs($manager->fresh());
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson(self::URL)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $before = $queries();
        $this->placeManyOrders($this->makeCustomer(), $this->makeProduct(), 5);

        $this->assertSame($before, $queries());
        $this->assertLessThanOrEqual(8, $before); // is it staff, its permissions, and one query per count
    }
}
